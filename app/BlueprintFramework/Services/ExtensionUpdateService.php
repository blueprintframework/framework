<?php

namespace Pterodactyl\BlueprintFramework\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Pterodactyl\Models\ExtensionCachedMetadata;
use Pterodactyl\BlueprintFramework\Libraries\ExtensionLibrary\Console\BlueprintConsoleLibrary as BlueprintExtensionLibrary;

/**
 * Resolves remote extension version metadata and installs updates via Blueprint CLI.
 *
 * Sources (in order):
 *  1. Blueprint marketplace (`/api/extensions/latest`)
 *  2. conf.yml `info.repository` (`owner/repo`) or GitHub URL in `info.website`
 */
class ExtensionUpdateService
{
  /** @var bool Stop further GitHub calls in this process after a rate-limit response. */
  private static bool $githubRateLimited = false;

  /** Fresh lock age under this many seconds is treated as an active Blueprint operation. */
  private const LOCK_STALE_SECONDS = 1800;

  public static function githubRateLimited(): bool
  {
    return self::$githubRateLimited;
  }

  public static function resetGithubRateLimitState(): void
  {
    self::$githubRateLimited = false;
  }

  /**
   * Strip a leading "v" / "V" and trim so "v1.2.0" and "1.2.0" compare equal.
   */
  public static function normalizeVersion(?string $version): string
  {
    $version = trim((string) $version);
    if ($version === '') {
      return '';
    }

    return (string) preg_replace('/^[vV]/', '', $version);
  }

  /**
   * Whether cached metadata indicates a newer remote version than $localVersion.
   */
  public static function isUpdateAvailable(?array $metadata, string $localVersion): bool
  {
    if ($metadata === null) {
      return false;
    }

    $latest = self::normalizeVersion($metadata['latest_version'] ?? null);
    $local = self::normalizeVersion($localVersion !== '' ? $localVersion : ($metadata['local_version'] ?? ''));

    if ($latest === '' || $local === '') {
      return false;
    }

    if ($latest === $local) {
      return false;
    }

    // Prefer semver-ish compare; fall back to inequality for odd tags (e.g. "2.2-3").
    if (preg_match('/^\d+(\.\d+){0,3}([-.][0-9A-Za-z.]+)?$/', $latest)
      && preg_match('/^\d+(\.\d+){0,3}([-.][0-9A-Za-z.]+)?$/', $local)) {
      return version_compare($latest, $local, '>');
    }

    return $latest !== $local;
  }

  /**
   * Extract "owner/repo" from conf info.repository or a github.com website URL.
   */
  public static function resolveGithubRepository(array $info): ?string
  {
    $repository = trim((string) ($info['repository'] ?? ''));
    if ($repository !== '' && preg_match('#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#', $repository)) {
      return $repository;
    }

    $website = trim((string) ($info['website'] ?? ''));
    if ($website !== '' && preg_match('#github\.com/([A-Za-z0-9_.-]+)/([A-Za-z0-9_.-]+)#i', $website, $m)) {
      return $m[1] . '/' . rtrim($m[2], '.git');
    }

    return null;
  }

  /**
   * Extract owner/repo from a marketplace platforms.GITHUB.url value.
   */
  public static function resolveGithubRepositoryFromUrl(?string $url): ?string
  {
    $url = trim((string) $url);
    if ($url === '') {
      return null;
    }

    if (preg_match('#github\.com/([A-Za-z0-9_.-]+)/([A-Za-z0-9_.-]+)#i', $url, $m)) {
      return $m[1] . '/' . rtrim($m[2], '.git');
    }

    return null;
  }

  /**
   * Headers for GitHub API calls. Uses BLUEPRINT_GITHUB_TOKEN or GITHUB_TOKEN when set.
   *
   * @return array<string, string>
   */
  public static function githubHeaders(string $accept = 'application/vnd.github+json'): array
  {
    $headers = [
      'Accept' => $accept,
      'User-Agent' => 'BlueprintFramework-MetadataCache',
    ];

    $token = getenv('BLUEPRINT_GITHUB_TOKEN') ?: getenv('GITHUB_TOKEN') ?: '';
    if (is_string($token) && $token !== '') {
      $headers['Authorization'] = 'Bearer ' . $token;
    }

    return $headers;
  }

  /**
   * Resolve the commit SHA for owner/repo at a ref (tag, branch, or SHA).
   */
  public static function resolveGithubCommitSha(string $repository, string $ref): ?string
  {
    if ($ref === '' || self::$githubRateLimited) {
      return null;
    }

    $response = Http::withHeaders(self::githubHeaders())->timeout(8)
      ->get('https://api.github.com/repos/' . $repository . '/commits/' . rawurlencode($ref));

    if (self::markGithubRateLimitedIfNeeded($response)) {
      return null;
    }

    if (!$response->successful()) {
      return null;
    }

    $sha = (string) ($response->json('sha') ?? '');

    return preg_match('/^[a-f0-9]{40}$/i', $sha) ? strtolower($sha) : null;
  }

  /**
   * Attach commit SHA to a ref payload when resolvable.
   *
   * @param  array{version: string, url: string, ref: string, ref_type: string}  $payload
   * @return array{version: string, url: string, ref: string, ref_type: string, sha?: string}
   */
  private static function withCommitSha(string $repository, array $payload): array
  {
    $sha = self::resolveGithubCommitSha($repository, $payload['ref']);
    if ($sha !== null) {
      $payload['sha'] = $sha;
    }

    return $payload;
  }

  /**
   * Fetch the latest published version for an owner/repo.
   *
   * Order: GitHub Releases → tags → conf.yml version on the default branch.
   *
   * @return array{version: string, url: string, ref: string, ref_type: string, sha?: string}|null
   */
  public static function fetchGithubLatestRelease(string $repository): ?array
  {
    if (self::$githubRateLimited) {
      return null;
    }

    $headers = self::githubHeaders();

    $response = Http::withHeaders($headers)->timeout(8)
      ->get('https://api.github.com/repos/' . $repository . '/releases/latest');

    if (self::markGithubRateLimitedIfNeeded($response)) {
      return null;
    }

    if ($response->successful()) {
      $data = $response->json();
      $tag = (string) ($data['tag_name'] ?? '');
      if ($tag !== '') {
        return self::withCommitSha($repository, [
          'version' => $tag,
          'url' => (string) ($data['html_url'] ?? ('https://github.com/' . $repository . '/releases/latest')),
          'ref' => $tag,
          'ref_type' => 'tag',
        ]);
      }
    }

    // Some repos only push tags (no GitHub "Releases" UI entry).
    $tags = Http::withHeaders($headers)->timeout(8)->get(
      'https://api.github.com/repos/' . $repository . '/tags',
      ['per_page' => 1]
    );

    if (self::markGithubRateLimitedIfNeeded($tags)) {
      return null;
    }

    if ($tags->successful()) {
      $list = $tags->json();
      if (is_array($list) && isset($list[0]['name'])) {
        $tag = (string) $list[0]['name'];
        $payload = [
          'version' => $tag,
          'url' => 'https://github.com/' . $repository . '/releases/tag/' . rawurlencode($tag),
          'ref' => $tag,
          'ref_type' => 'tag',
        ];
        $commitSha = (string) ($list[0]['commit']['sha'] ?? '');
        if (preg_match('/^[a-f0-9]{40}$/i', $commitSha)) {
          $payload['sha'] = strtolower($commitSha);
        } else {
          $payload = self::withCommitSha($repository, $payload);
        }

        return $payload;
      }
    }

    // Private/extension repos often ship version only inside conf.yml (no tags/releases).
    $repoInfo = Http::withHeaders($headers)->timeout(8)
      ->get('https://api.github.com/repos/' . $repository);

    if (self::markGithubRateLimitedIfNeeded($repoInfo)) {
      return null;
    }

    $defaultBranch = 'main';
    if ($repoInfo->successful()) {
      $defaultBranch = (string) ($repoInfo->json('default_branch') ?: 'main');
    }

    foreach (['conf.yml', 'conf.yaml'] as $confName) {
      $raw = Http::withHeaders(self::githubHeaders('application/vnd.github.raw'))->timeout(8)->get(
        'https://api.github.com/repos/' . $repository . '/contents/' . $confName,
        ['ref' => $defaultBranch]
      );

      if (self::markGithubRateLimitedIfNeeded($raw)) {
        return null;
      }

      if (!$raw->successful()) {
        continue;
      }

      $body = $raw->body();
      if (preg_match('/^\s*version:\s*["\']?([^"\'\n#]+)/m', $body, $m)) {
        $version = trim($m[1]);
        if ($version !== '') {
          return self::withCommitSha($repository, [
            'version' => $version,
            'url' => 'https://github.com/' . $repository,
            'ref' => $defaultBranch,
            'ref_type' => 'branch',
          ]);
        }
      }
    }

    return null;
  }

  /**
   * Resolve a git ref that matches the advertised version (tag preferred).
   *
   * @return array{ref: string, ref_type: string, sha?: string}|null
   */
  public static function resolveGithubRefForVersion(string $repository, string $version): ?array
  {
    $version = trim($version);
    if ($version === '' || self::$githubRateLimited) {
      return null;
    }

    $headers = self::githubHeaders();

    $candidates = array_values(array_unique(array_filter([
      $version,
      'v' . self::normalizeVersion($version),
      self::normalizeVersion($version),
    ])));

    foreach ($candidates as $candidate) {
      $tag = Http::withHeaders($headers)->timeout(8)
        ->get('https://api.github.com/repos/' . $repository . '/git/ref/tags/' . rawurlencode($candidate));

      if (self::markGithubRateLimitedIfNeeded($tag)) {
        return null;
      }

      if ($tag->successful()) {
        $payload = ['ref' => $candidate, 'ref_type' => 'tag'];
        $sha = self::resolveGithubCommitSha($repository, $candidate);
        if ($sha !== null) {
          $payload['sha'] = $sha;
        }

        return $payload;
      }
    }

    return null;
  }

  /**
   * Only allow installs from the extension's configured GitHub source (conf and/or
   * marketplace GITHUB platform captured at metadata refresh time).
   *
   * @return array{ok: bool, message?: string}
   */
  public static function assertTrustedRepository(string $repository, array $info, array $meta): array
  {
    if (!preg_match('#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#', $repository)) {
      return ['ok' => false, 'message' => 'Invalid GitHub repository name.'];
    }

    $repository = strtolower($repository);
    $trusted = [];

    $confRepo = self::resolveGithubRepository($info);
    if ($confRepo !== null) {
      $trusted[] = strtolower($confRepo);
    }

    $metaTrusted = strtolower(trim((string) ($meta['trusted_repository'] ?? '')));
    if ($metaTrusted !== '' && preg_match('#^[a-z0-9_.-]+/[a-z0-9_.-]+$#', $metaTrusted)) {
      // If conf declares a repo, metadata may only reinforce the same source.
      if ($confRepo === null || $metaTrusted === strtolower($confRepo)) {
        $trusted[] = $metaTrusted;
      }
    }

    $trusted = array_values(array_unique($trusted));
    if ($trusted === []) {
      return [
        'ok' => false,
        'message' => 'No trusted GitHub source is configured for this extension.',
      ];
    }

    if (!in_array($repository, $trusted, true)) {
      return [
        'ok' => false,
        'message' => 'Refusing to install from untrusted repository "' . $repository . '".',
      ];
    }

    return ['ok' => true];
  }

  /**
   * Verify a cloned worktree HEAD matches the pinned commit SHA from metadata.
   *
   * @return array{ok: bool, message?: string, sha?: string}
   */
  public static function assertClonedCommitSha(string $workDir, string $expectedSha): array
  {
    $expectedSha = strtolower(trim($expectedSha));
    if (!preg_match('/^[a-f0-9]{40}$/', $expectedSha)) {
      return ['ok' => false, 'message' => 'Pinned git commit SHA is missing or invalid.'];
    }

    $head = Process::timeout(30)->path($workDir)->run(['git', 'rev-parse', 'HEAD']);
    if (!$head->successful()) {
      return ['ok' => false, 'message' => 'Could not read cloned commit SHA.'];
    }

    $actual = strtolower(trim($head->output()));
    if (!hash_equals($expectedSha, $actual)) {
      return [
        'ok' => false,
        'message' => 'Cloned commit SHA does not match the pinned update SHA.',
        'sha' => $actual,
      ];
    }

    return ['ok' => true, 'sha' => $actual];
  }

  /**
   * @param  \Illuminate\Http\Client\Response  $response
   */
  private static function markGithubRateLimitedIfNeeded($response): bool
  {
    if ($response->status() !== 403) {
      return false;
    }

    $body = strtolower((string) $response->body());
    if (str_contains($body, 'rate limit')) {
      self::$githubRateLimited = true;

      return true;
    }

    return false;
  }

  /**
   * Pick a sensible "get the update" URL from marketplace extension payload.
   */
  public static function marketplaceUpdateUrl(array $extension, string $identifier): string
  {
    $platforms = $extension['platforms'] ?? [];
    if (is_array($platforms)) {
      foreach (['GITHUB', 'BUILTBYBIT', 'SOURCEXCHANGE'] as $key) {
        if (!empty($platforms[$key]['url'])) {
          $url = (string) $platforms[$key]['url'];
          if ($key === 'GITHUB') {
            return rtrim($url, '/') . '/releases/latest';
          }

          return $url;
        }
      }
    }

    return 'https://blueprint.zip/browse?extension=' . rawurlencode($identifier);
  }

  /**
   * Resolve panel file ownership from `.blueprintrc`, falling back to Blueprint defaults.
   */
  public static function resolveOwnership(string $panelRoot): string
  {
    $rc = $panelRoot . '/.blueprintrc';
    if (is_file($rc)) {
      $contents = (string) file_get_contents($rc);
      if (preg_match('/^\s*OWNERSHIP\s*=\s*"([^"]+)"/m', $contents, $m)) {
        $ownership = trim($m[1]);
        if (preg_match('/^[A-Za-z0-9_.-]+:[A-Za-z0-9_.-]+$/', $ownership)) {
          return $ownership;
        }
      }
    }

    return 'www-data:www-data';
  }

  /**
   * Find the directory that contains conf.yml inside a downloaded extension tree.
   */
  public static function findExtensionSourceDir(string $root): ?string
  {
    if (is_file($root . '/conf.yml')) {
      return $root;
    }

    $iterator = new \RecursiveIteratorIterator(
      new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)
    );
    foreach ($iterator as $file) {
      if ($file->isFile() && $file->getFilename() === 'conf.yml') {
        return $file->getPath();
      }
    }

    return null;
  }

  /**
   * Read version: from a conf.yml string.
   */
  public static function parseConfVersion(string $conf): ?string
  {
    if (preg_match('/^\s*version:\s*["\']?([^"\'\n#]+)/m', $conf, $m)) {
      $version = trim($m[1]);

      return $version !== '' ? $version : null;
    }

    return null;
  }

  /**
   * Persist update progress onto cached metadata without wiping version fields.
   */
  public static function setUpdateStatus(string $identifier, string $status, ?string $message = null): void
  {
    $row = ExtensionCachedMetadata::where('identifier', $identifier)->first();
    $meta = [];
    if ($row) {
      $meta = is_array($row->metadata) ? $row->metadata : (json_decode((string) $row->metadata, true) ?: []);
    }

    $meta['update_status'] = $status;
    if ($message !== null) {
      $meta['update_message'] = $message;
    } else {
      unset($meta['update_message']);
    }
    $meta['update_status_at'] = now()->toIso8601String();

    ExtensionCachedMetadata::updateOrCreate(
      ['identifier' => $identifier],
      ['metadata' => $meta, 'fetched_at' => $row?->fetched_at ?? now()]
    );
  }

  /**
   * Clear an active Blueprint lock only when it is stale.
   *
   * @return array{ok: bool, message?: string}
   */
  public static function clearStaleLock(string $lockFile): array
  {
    if (!is_file($lockFile)) {
      return ['ok' => true];
    }

    $mtime = @filemtime($lockFile);
    $age = is_int($mtime) ? (time() - $mtime) : 0;
    if ($age < self::LOCK_STALE_SECONDS) {
      return [
        'ok' => false,
        'message' => 'Another Blueprint operation appears to be in progress (lock file is recent). Try again later.',
      ];
    }

    @unlink($lockFile);

    return ['ok' => true];
  }

  /**
   * Create a backup of the installed extension tree and optional .blueprint package.
   *
   * @return array{ok: bool, path?: string, message?: string}
   */
  public static function createExtensionBackup(string $panelRoot, string $identifier, string $blueprintFile): array
  {
    $backupRoot = sys_get_temp_dir() . '/bp-backup-' . $identifier . '-' . getmypid() . '-' . time();
    if (!@mkdir($backupRoot, 0700, true) && !is_dir($backupRoot)) {
      return ['ok' => false, 'message' => 'Could not create extension backup directory.'];
    }

    $extDir = $panelRoot . '/.blueprint/extensions/' . $identifier;
    if (is_dir($extDir)) {
      $copy = Process::timeout(180)->run(['cp', '-a', $extDir, $backupRoot . '/extension']);
      if (!$copy->successful()) {
        Process::timeout(60)->run(['rm', '-rf', $backupRoot]);

        return [
          'ok' => false,
          'message' => 'Could not back up the installed extension before updating.',
          'path' => $backupRoot,
        ];
      }
    }

    if (is_file($blueprintFile)) {
      if (!@copy($blueprintFile, $backupRoot . '/' . $identifier . '.blueprint')) {
        Process::timeout(60)->run(['rm', '-rf', $backupRoot]);

        return ['ok' => false, 'message' => 'Could not back up the existing .blueprint package.'];
      }
    }

    return ['ok' => true, 'path' => $backupRoot];
  }

  /**
   * Restore extension files from a backup created by createExtensionBackup().
   */
  public static function restoreExtensionBackup(string $panelRoot, string $identifier, string $blueprintFile, string $backupRoot): void
  {
    $extDir = $panelRoot . '/.blueprint/extensions/' . $identifier;
    $backupExt = $backupRoot . '/extension';
    $backupPackage = $backupRoot . '/' . $identifier . '.blueprint';

    if (is_dir($backupExt)) {
      if (is_dir($extDir)) {
        Process::timeout(180)->run(['rm', '-rf', $extDir]);
      }
      Process::timeout(180)->run(['cp', '-a', $backupExt, $extDir]);
    }

    if (is_file($backupPackage)) {
      @copy($backupPackage, $blueprintFile);
    }
  }

  /**
   * Zip an extension source directory into $target atomically (temp file → rename).
   *
   * @return array{ok: bool, message?: string, output?: string}
   */
  public static function packageExtensionAtomically(string $sourceDir, string $targetBlueprintFile): array
  {
    if (!is_dir($sourceDir)) {
      return ['ok' => false, 'message' => 'Extension source directory does not exist.'];
    }

    $tmp = $targetBlueprintFile . '.tmp.' . getmypid();
    @unlink($tmp);

    try {
      $zip = Process::timeout(120)->path($sourceDir)->run([
        'zip', '-qr', $tmp, '.',
        '-x', '*.git*',
        '-x', 'node_modules/*',
        '-x', '*.dist/*',
      ]);
    } catch (\Throwable $e) {
      @unlink($tmp);

      return [
        'ok' => false,
        'message' => 'Could not package extension into a .blueprint file. Is `zip` installed?',
        'output' => $e->getMessage(),
      ];
    }

    if (!$zip->successful() || !is_file($tmp)) {
      @unlink($tmp);

      return [
        'ok' => false,
        'message' => 'Could not package extension into a .blueprint file. Is `zip` installed?',
        'output' => $zip->errorOutput() ?: $zip->output(),
      ];
    }

    // Prefer atomic replace; fall back to unlink+rename on platforms without rename-over-file.
    if (is_file($targetBlueprintFile)) {
      if (!@rename($tmp, $targetBlueprintFile)) {
        @unlink($targetBlueprintFile);
        if (!@rename($tmp, $targetBlueprintFile)) {
          @unlink($tmp);

          return ['ok' => false, 'message' => 'Could not replace the existing .blueprint package.'];
        }
      }
    } elseif (!@rename($tmp, $targetBlueprintFile)) {
      @unlink($tmp);

      return ['ok' => false, 'message' => 'Could not write the .blueprint package.'];
    }

    return ['ok' => true];
  }

  /**
   * Clone a GitHub repository at a specific ref (tag or branch).
   *
   * @return array{ok: bool, message?: string, output?: string}
   */
  public static function cloneGithubRef(string $repository, string $ref, string $workDir): array
  {
    // --branch accepts branch names and tags. Depth-1 keeps installs light.
    $clone = Process::timeout(180)->run([
      'git', 'clone', '--depth', '1', '--branch', $ref,
      'https://github.com/' . $repository . '.git',
      $workDir,
    ]);

    if (!$clone->successful()) {
      return [
        'ok' => false,
        'message' => 'Could not download extension sources from GitHub at ref "' . $ref . '".',
        'output' => $clone->errorOutput() ?: $clone->output(),
      ];
    }

    return ['ok' => true];
  }

  /**
   * Download sources matching cached metadata and run `blueprint -install`.
   *
   * Requires the Blueprint CLI (`blueprint`) on PATH.
   *
   * @return array{ok: bool, message: string, output?: string}
   */
  public static function installUpdate(string $identifier): array
  {
    if (!preg_match('/^[a-zA-Z0-9_-]+$/', $identifier)) {
      return ['ok' => false, 'message' => 'Invalid extension identifier.'];
    }

    $cli = Process::timeout(10)->run(['bash', '-lc', 'command -v blueprint']);
    if (!$cli->successful() || trim($cli->output()) === '') {
      return [
        'ok' => false,
        'message' => 'Blueprint CLI was not found on PATH. Install Blueprint before updating extensions from the panel.',
      ];
    }

    /** @var BlueprintExtensionLibrary $blueprint */
    $blueprint = app(BlueprintExtensionLibrary::class);
    if (!$blueprint->extension($identifier)) {
      return ['ok' => false, 'message' => 'Extension is not installed.'];
    }

    $config = $blueprint->extensionConfig($identifier);
    $info = is_array($config) ? ($config['info'] ?? []) : [];
    $info = is_array($info) ? $info : [];

    $metaRow = ExtensionCachedMetadata::where('identifier', $identifier)->value('metadata');
    if (is_string($metaRow)) {
      $metaRow = json_decode($metaRow, true);
    }
    $meta = is_array($metaRow) ? $metaRow : [];

    $expectedVersion = (string) ($meta['latest_version'] ?? '');
    // Resolve candidate repo only from conf / trusted metadata — never from request input.
    $repository = self::resolveGithubRepository($info);
    if ($repository === null && !empty($meta['trusted_repository'])) {
      $repository = self::resolveGithubRepository(['repository' => (string) $meta['trusted_repository']]);
    }
    if ($repository === null && !empty($meta['repository'])) {
      $repository = self::resolveGithubRepository(['repository' => (string) $meta['repository']]);
    }

    $ref = (string) ($meta['git_ref'] ?? '');
    $refType = (string) ($meta['git_ref_type'] ?? '');
    $expectedSha = strtolower(trim((string) ($meta['git_sha'] ?? '')));

    // Marketplace entries only auto-install when a GitHub platform/repo can be resolved.
    if ($repository === null && (($meta['source'] ?? '') === 'marketplace')) {
      return [
        'ok' => false,
        'message' => 'This marketplace extension has no GitHub source for automatic install. Download the .blueprint package manually, place it in the panel root, then run blueprint -install ' . $identifier . '.',
      ];
    }

    if ($repository !== null) {
      $trust = self::assertTrustedRepository($repository, $info, $meta);
      if (!$trust['ok']) {
        return ['ok' => false, 'message' => $trust['message'] ?? 'Untrusted repository.'];
      }
    }

    $panelRoot = base_path();
    $blueprintFile = $panelRoot . '/' . $identifier . '.blueprint';
    $lockFile = $panelRoot . '/.blueprint/lock';
    $workDir = sys_get_temp_dir() . '/bp-update-' . $identifier . '-' . getmypid();
    $backupRoot = null;

    self::setUpdateStatus($identifier, 'running');

    try {
      $lock = self::clearStaleLock($lockFile);
      if (!$lock['ok']) {
        self::setUpdateStatus($identifier, 'failed', $lock['message'] ?? null);

        return ['ok' => false, 'message' => $lock['message'] ?? 'Blueprint lock is held.'];
      }

      $backup = self::createExtensionBackup($panelRoot, $identifier, $blueprintFile);
      if (!$backup['ok']) {
        self::setUpdateStatus($identifier, 'failed', $backup['message'] ?? null);

        return ['ok' => false, 'message' => $backup['message'] ?? 'Backup failed.'];
      }
      $backupRoot = $backup['path'] ?? null;

      if ($repository !== null) {
        if ($ref === '' || ($refType !== 'tag' && $refType !== 'branch')) {
          if ($expectedVersion !== '') {
            $resolved = self::resolveGithubRefForVersion($repository, $expectedVersion);
            if ($resolved !== null) {
              $ref = $resolved['ref'];
              $refType = $resolved['ref_type'];
              if (!empty($resolved['sha'])) {
                $expectedSha = strtolower((string) $resolved['sha']);
              }
            }
          }
          if ($ref === '') {
            $latest = self::fetchGithubLatestRelease($repository);
            if ($latest === null) {
              self::setUpdateStatus($identifier, 'failed', 'Could not resolve a GitHub ref for this update.');

              return ['ok' => false, 'message' => 'Could not resolve a GitHub ref for this update.'];
            }
            $ref = $latest['ref'];
            $refType = $latest['ref_type'];
            if (!empty($latest['sha'])) {
              $expectedSha = strtolower((string) $latest['sha']);
            }
            if ($expectedVersion === '') {
              $expectedVersion = $latest['version'];
            }
          }
        }

        if ($expectedSha === '' || !preg_match('/^[a-f0-9]{40}$/', $expectedSha)) {
          $expectedSha = (string) (self::resolveGithubCommitSha($repository, $ref) ?? '');
        }
        if ($expectedSha === '' || !preg_match('/^[a-f0-9]{40}$/', $expectedSha)) {
          self::setUpdateStatus($identifier, 'failed', 'Could not pin a commit SHA for this update.');

          return [
            'ok' => false,
            'message' => 'Could not pin a commit SHA for this update. Refusing to install without integrity metadata.',
          ];
        }

        if (is_dir($workDir)) {
          Process::timeout(60)->run(['rm', '-rf', $workDir]);
        }

        $clone = self::cloneGithubRef($repository, $ref, $workDir);
        if (!$clone['ok']) {
          self::setUpdateStatus($identifier, 'failed', $clone['message'] ?? null);

          return [
            'ok' => false,
            'message' => $clone['message'] ?? 'GitHub clone failed.',
            'output' => $clone['output'] ?? null,
          ];
        }

        $shaCheck = self::assertClonedCommitSha($workDir, $expectedSha);
        if (!$shaCheck['ok']) {
          self::setUpdateStatus($identifier, 'failed', $shaCheck['message'] ?? null);

          return [
            'ok' => false,
            'message' => $shaCheck['message'] ?? 'Commit SHA verification failed.',
          ];
        }

        $sourceDir = self::findExtensionSourceDir($workDir);
        if ($sourceDir === null) {
          self::setUpdateStatus($identifier, 'failed', 'Downloaded sources are missing conf.yml.');

          return ['ok' => false, 'message' => 'Downloaded sources are missing conf.yml.'];
        }

        $confBody = (string) file_get_contents($sourceDir . '/conf.yml');
        $clonedVersion = self::parseConfVersion($confBody);
        if (
          $expectedVersion !== ''
          && $clonedVersion !== null
          && self::normalizeVersion($clonedVersion) !== self::normalizeVersion($expectedVersion)
        ) {
          self::setUpdateStatus(
            $identifier,
            'failed',
            'Downloaded sources version (' . $clonedVersion . ') does not match update target (' . $expectedVersion . ').'
          );

          return [
            'ok' => false,
            'message' => 'Downloaded sources version (' . $clonedVersion . ') does not match update target (' . $expectedVersion . '). Refused to install mismatched code.',
          ];
        }

        $pack = self::packageExtensionAtomically($sourceDir, $blueprintFile);
        if (!$pack['ok']) {
          self::setUpdateStatus($identifier, 'failed', $pack['message'] ?? null);

          return [
            'ok' => false,
            'message' => $pack['message'] ?? 'Packaging failed.',
            'output' => $pack['output'] ?? null,
          ];
        }

        $packageSha = is_file($blueprintFile) ? hash_file('sha256', $blueprintFile) : false;
        if (is_string($packageSha) && $packageSha !== '') {
          // Record integrity hash on status metadata for audit; optional expected hash may be enforced later.
          $meta['package_sha256'] = $packageSha;
          ExtensionCachedMetadata::where('identifier', $identifier)->update([
            'metadata' => array_merge($meta, [
              'update_status' => 'running',
              'package_sha256' => $packageSha,
              'git_sha' => $expectedSha,
            ]),
          ]);
        }
      } elseif (!is_file($blueprintFile)) {
        self::setUpdateStatus($identifier, 'failed', 'No GitHub repository configured and no local .blueprint package found.');

        return [
          'ok' => false,
          'message' => 'No GitHub repository configured and no local .blueprint package found.',
        ];
      }

      $install = Process::timeout(900)->path($panelRoot)->env([
        'HOME' => getenv('HOME') ?: '/tmp',
        'PATH' => getenv('PATH') ?: '/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin',
      ])->run(['blueprint', '-install', $identifier]);

      $output = trim(($install->output() ?: '') . "\n" . ($install->errorOutput() ?: ''));
      $success = $install->successful() || str_contains($output, 'SUCCESS:');

      if (!$success) {
        if (is_string($backupRoot) && is_dir($backupRoot)) {
          self::restoreExtensionBackup($panelRoot, $identifier, $blueprintFile, $backupRoot);
        }
        self::setUpdateStatus($identifier, 'failed', 'Extension update failed during blueprint install.');

        return [
          'ok' => false,
          'message' => 'Extension update failed during blueprint install. Previous files were restored from backup when possible.',
          'output' => $output,
        ];
      }

      // Keep repository hint for future checks if install rewrote conf.yml.
      if ($repository !== null) {
        $confPath = $panelRoot . '/.blueprint/extensions/' . $identifier . '/private/.store/conf.yml';
        if (is_file($confPath)) {
          $conf = file_get_contents($confPath);
          if (is_string($conf) && !str_contains($conf, 'repository:')) {
            $conf = preg_replace(
              '/^(\s*version:\s*.+)$/m',
              '$1' . "\n  repository: \"" . $repository . "\"",
              $conf,
              1
            );
            if (is_string($conf)) {
              file_put_contents($confPath, $conf);
            }
          }
        }
      }

      // Blueprint install may chown panel files; restore configured ownership for runtime dirs.
      $ownership = self::resolveOwnership($panelRoot);
      Process::timeout(120)->run([
        'chown', '-R', $ownership,
        $panelRoot . '/storage',
        $panelRoot . '/bootstrap/cache',
      ]);

      self::setUpdateStatus($identifier, 'success', 'Extension updated successfully.');

      return [
        'ok' => true,
        'message' => 'Extension updated successfully.',
        'output' => $output,
      ];
    } catch (\Throwable $e) {
      if (is_string($backupRoot) && is_dir($backupRoot)) {
        self::restoreExtensionBackup($panelRoot, $identifier, $blueprintFile, $backupRoot);
      }
      self::setUpdateStatus($identifier, 'failed', $e->getMessage());

      return [
        'ok' => false,
        'message' => 'Extension update failed: ' . $e->getMessage(),
      ];
    } finally {
      if (is_dir($workDir)) {
        Process::timeout(60)->run(['rm', '-rf', $workDir]);
      }
      if (is_string($backupRoot) && is_dir($backupRoot)) {
        Process::timeout(60)->run(['rm', '-rf', $backupRoot]);
      }
    }
  }
}

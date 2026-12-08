<?php

namespace Pterodactyl\BlueprintFramework\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Pterodactyl\BlueprintFramework\Libraries\ExtensionLibrary\Console\BlueprintConsoleLibrary as BlueprintExtensionLibrary;

/**
 * Resolves remote extension version metadata and compares it to the installed version.
 *
 * Sources (in order):
 *  1. Blueprint marketplace (`/api/extensions/latest`)
 *  2. conf.yml `info.repository` (`owner/repo`) or GitHub URL in `info.website`
 */
class ExtensionUpdateService
{
  /** @var bool Stop further GitHub calls in this process after a rate-limit response. */
  private static bool $githubRateLimited = false;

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
   * Fetch the latest published version for an owner/repo.
   *
   * Order: GitHub Releases → tags → conf.yml version on the default branch.
   *
   * @return array{version: string, url: string}|null
   */
  public static function fetchGithubLatestRelease(string $repository): ?array
  {
    if (self::$githubRateLimited) {
      return null;
    }

    $headers = [
      'Accept' => 'application/vnd.github+json',
      'User-Agent' => 'BlueprintFramework-MetadataCache',
    ];

    $response = Http::withHeaders($headers)->timeout(8)
      ->get('https://api.github.com/repos/' . $repository . '/releases/latest');

    if (self::markGithubRateLimitedIfNeeded($response)) {
      return null;
    }

    if ($response->successful()) {
      $data = $response->json();
      $tag = (string) ($data['tag_name'] ?? '');
      if ($tag !== '') {
        return [
          'version' => $tag,
          'url' => (string) ($data['html_url'] ?? ('https://github.com/' . $repository . '/releases/latest')),
        ];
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

        return [
          'version' => $tag,
          'url' => 'https://github.com/' . $repository . '/releases/tag/' . rawurlencode($tag),
        ];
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
      $raw = Http::withHeaders([
        'User-Agent' => 'BlueprintFramework-MetadataCache',
        'Accept' => 'application/vnd.github.raw',
      ])->timeout(8)->get(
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
          return [
            'version' => $version,
            'url' => 'https://github.com/' . $repository,
          ];
        }
      }
    }

    return null;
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
   * Download the latest extension sources (GitHub) and run `blueprint -install`.
   *
   * Requires the Blueprint CLI (`blueprint`) on PATH. Intended for admin-triggered updates.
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
    $repository = self::resolveGithubRepository(is_array($info) ? $info : []);

    $panelRoot = base_path();
    $blueprintFile = $panelRoot . '/' . $identifier . '.blueprint';
    $lockFile = $panelRoot . '/.blueprint/lock';
    $workDir = sys_get_temp_dir() . '/bp-update-' . $identifier . '-' . getmypid();

    try {
      // Stale lock files block CLI installs after interrupted runs.
      if (is_file($lockFile)) {
        @unlink($lockFile);
      }

      if ($repository !== null) {
        $clone = Process::timeout(180)->run([
          'git', 'clone', '--depth', '1',
          'https://github.com/' . $repository . '.git',
          $workDir,
        ]);
        if (!$clone->successful()) {
          return [
            'ok' => false,
            'message' => 'Could not download extension sources from GitHub.',
            'output' => $clone->errorOutput() ?: $clone->output(),
          ];
        }

        $sourceDir = self::findExtensionSourceDir($workDir);
        if ($sourceDir === null) {
          return ['ok' => false, 'message' => 'Downloaded sources are missing conf.yml.'];
        }

        @unlink($blueprintFile);
        $zip = Process::timeout(120)->path($sourceDir)->run([
          'zip', '-qr', $blueprintFile, '.',
          '-x', '*.git*',
          '-x', 'node_modules/*',
          '-x', '*.dist/*',
        ]);
        if (!$zip->successful() || !is_file($blueprintFile)) {
          return [
            'ok' => false,
            'message' => 'Could not package extension into a .blueprint file. Is `zip` installed?',
            'output' => $zip->errorOutput() ?: $zip->output(),
          ];
        }
      } elseif (!is_file($blueprintFile)) {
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
        return [
          'ok' => false,
          'message' => 'Extension update failed during blueprint install.',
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
      // Best-effort: may no-op when the PHP process cannot change ownership.
      $ownership = self::resolveOwnership($panelRoot);
      Process::timeout(120)->run([
        'chown', '-R', $ownership,
        $panelRoot . '/storage',
        $panelRoot . '/bootstrap/cache',
      ]);

      return [
        'ok' => true,
        'message' => 'Extension updated successfully.',
        'output' => $output,
      ];
    } finally {
      if (is_dir($workDir)) {
        Process::timeout(60)->run(['rm', '-rf', $workDir]);
      }
    }
  }
}

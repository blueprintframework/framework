<?php

// This command fetches extension metadata on a schedule, to then provide administrators
// with stuff like latest version info, update URLs, and maybe more in the future.
//
// Sources:
//  1. blueprint.zip/api/extensions/latest (+ /api/extensions for platform links)
//  2. GitHub releases/tags when conf.yml has info.repository or a GitHub info.website
//
// Then:
//  - figure out which installed extensions have remote version data
//  - flush metadata table
//  - write metadata table

namespace Pterodactyl\Console\Commands\BlueprintFramework;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Pterodactyl\Models\ExtensionCachedMetadata;
use Pterodactyl\BlueprintFramework\Services\ExtensionUpdateService;
use Pterodactyl\BlueprintFramework\Services\PlaceholderService\BlueprintPlaceholderService;
use Pterodactyl\BlueprintFramework\Libraries\ExtensionLibrary\Console\BlueprintConsoleLibrary as BlueprintExtensionLibrary;

class MetadataCacheCommand extends Command
{
  protected $description = 'Refreshes extension metadata';
  protected $signature = 'bp:meta {identifier?}';

  public function __construct(
    private BlueprintPlaceholderService $PlaceholderService,
    private BlueprintExtensionLibrary $blueprint,
  ) {
    parent::__construct();
  }

  public function handle()
  {
    if (! $this->blueprint->dbGet('blueprint', 'flags:remote_metadata')) {
      $this->error('remote_metadata flag set to false');

      return 1;
    }

    $now = now();
    $rows = [];
    $installedExtensions = array_values(array_filter(
      $this->blueprint->extensions(),
      fn ($id) => is_string($id) && $id !== '' && $id !== 'blueprint'
    ));

    $only = $this->argument('identifier');
    if (is_string($only) && $only !== '') {
      if (!in_array($only, $installedExtensions, true)) {
        $this->error('extension not installed: ' . $only);

        return 1;
      }
      $installedExtensions = [$only];
    }

    if ($installedExtensions === []) {
      $this->info('no extensions installed');

      return 0;
    }

    $apiBase = rtrim((string) $this->PlaceholderService->api_url(), '/');

    // Marketplace latest versions map: { identifier: "1.2.3", ... }
    $remoteVersionsData = [];
    $res = Http::timeout(12)->get($apiBase . '/api/extensions/latest');
    if ($res->successful()) {
      $decoded = json_decode($res->body(), true);
      if (is_array($decoded)) {
        $remoteVersionsData = $decoded;
      }
    } else {
      $this->warn('failed to fetch marketplace extension versions');
    }

    // Marketplace catalog (for platform / update URLs), keyed by identifier
    $marketplaceById = [];
    $catalog = Http::timeout(20)->withHeaders([
      'User-Agent' => 'BlueprintFramework-MetadataCache',
      'Accept' => 'application/json',
    ])->get($apiBase . '/api/extensions');
    if ($catalog->successful()) {
      $list = $catalog->json();
      if (is_array($list)) {
        foreach ($list as $item) {
          if (is_array($item) && !empty($item['identifier'])) {
            $marketplaceById[(string) $item['identifier']] = $item;
          }
        }
      }
    }

    ExtensionUpdateService::resetGithubRateLimitState();

    $matched = 0;
    $githubMatched = 0;
    $unmatched = 0;
    $retained = 0;

    $existing = ExtensionCachedMetadata::query()
      ->whereIn('identifier', $installedExtensions)
      ->get()
      ->keyBy('identifier');

    foreach ($installedExtensions as $identifier) {
      $localExtension = $this->blueprint->extensionConfig($identifier);
      if (!is_array($localExtension) || empty($localExtension['info']) || !is_array($localExtension['info'])) {
        continue;
      }

      $info = $localExtension['info'];
      $localVersion = (string) ($info['version'] ?? '');
      $latestVersion = null;
      $updateUrl = null;
      $source = null;

      if (isset($remoteVersionsData[$identifier]) && is_scalar($remoteVersionsData[$identifier])) {
        $latestVersion = (string) $remoteVersionsData[$identifier];
        $source = 'marketplace';
        $updateUrl = ExtensionUpdateService::marketplaceUpdateUrl(
          $marketplaceById[$identifier] ?? [],
          $identifier
        );
        $matched++;
      } elseif (!ExtensionUpdateService::githubRateLimited()) {
        $repository = ExtensionUpdateService::resolveGithubRepository($info);
        if ($repository !== null) {
          $release = ExtensionUpdateService::fetchGithubLatestRelease($repository);
          if ($release !== null) {
            $latestVersion = $release['version'];
            $updateUrl = $release['url'];
            $source = 'github';
            $githubMatched++;
          }
        }
      }

      if ($latestVersion === null) {
        // Keep previous cache on transient failures (e.g. GitHub rate limit).
        if ($existing->has($identifier)) {
          $prev = $existing[$identifier]->metadata ?? [];
          if (is_array($prev) && !empty($prev['latest_version'])) {
            $prev['local_version'] = $localVersion;
            $prev['update_available'] = ExtensionUpdateService::isUpdateAvailable($prev, $localVersion);
            $prev['install_command'] = 'blueprint -install ' . $identifier;
            $rows[] = [
              'identifier' => $identifier,
              'metadata' => json_encode($prev),
              'fetched_at' => $existing[$identifier]->fetched_at,
              'created_at' => $existing[$identifier]->created_at ?? $now,
              'updated_at' => $now,
            ];
            $retained++;
            continue;
          }
        }
        $unmatched++;
        continue;
      }

      $metadata = [
        'latest_version' => $latestVersion,
        'local_version' => $localVersion,
        'update_available' => ExtensionUpdateService::isUpdateAvailable(
          ['latest_version' => $latestVersion],
          $localVersion
        ),
        'update_url' => $updateUrl,
        'source' => $source,
        'install_command' => 'blueprint -install ' . $identifier,
      ];

      $rows[] = [
        'identifier' => $identifier,
        'metadata' => json_encode($metadata),
        'fetched_at' => $now,
        'created_at' => $existing[$identifier]->created_at ?? $now,
        'updated_at' => $now,
      ];
    }

    $table = (new ExtensionCachedMetadata())->getTable();
    $single = is_string($only) && $only !== '';

    DB::transaction(function () use ($rows, $table, $installedExtensions, $single) {
      // Full refresh: drop metadata for removed extensions.
      // Single-extension refresh: only upsert that row.
      if (!$single) {
        DB::table($table)->whereNotIn('identifier', $installedExtensions)->delete();
      }

      foreach ($rows as $row) {
        DB::table($table)->updateOrInsert(
          ['identifier' => $row['identifier']],
          $row
        );
      }
    });

    if (ExtensionUpdateService::githubRateLimited()) {
      $this->warn('GitHub API rate limit hit; kept previous metadata where possible');
    }

    if ($rows === []) {
      $this->info(sprintf(
        'no remote version data for %d installed extension(s); set info.repository or a GitHub info.website in conf.yml for private extensions.',
        count($installedExtensions)
      ));

      return 0;
    }

    $this->info(sprintf(
      'updated extension cached metadata (%d rows; marketplace=%d github=%d retained=%d unmatched=%d)',
      count($rows),
      $matched,
      $githubMatched,
      $retained,
      $unmatched
    ));

    return 0;
  }
}

<?php

namespace Pterodactyl\Http\Controllers\Admin;

use Illuminate\View\View;
use Illuminate\Http\RedirectResponse;
use Database\Seeders\BlueprintSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\View\Factory as ViewFactory;
use Pterodactyl\Http\Controllers\Controller;
use Pterodactyl\Models\ExtensionCachedMetadata;
use Pterodactyl\Services\Helpers\SoftwareVersionService;
use Pterodactyl\Jobs\BlueprintFramework\InstallExtensionUpdateJob;
use Pterodactyl\BlueprintFramework\Services\ExtensionUpdateService;
use Pterodactyl\BlueprintFramework\Services\PlaceholderService\BlueprintPlaceholderService;
use Pterodactyl\BlueprintFramework\Libraries\ExtensionLibrary\Admin\BlueprintAdminLibrary as BlueprintExtensionLibrary;

class ExtensionsController extends Controller
{
  /**
   * ExtensionsController constructor.
   */
  public function __construct(
    private SoftwareVersionService $version,
    private ViewFactory $view,
    private BlueprintExtensionLibrary $blueprint,
    private BlueprintPlaceholderService $PlaceholderService,
    private BlueprintSeeder $seeder,
  )
  {}

  /**
   * Return the admin index view.
   */
  public function index(): View
  {
    $configuration = $this->blueprint->dbGetMany('blueprint');
    $defaults = [];

    if (($configuration['internal:version:latest'] ?? false) === false) {
      Artisan::call('bp:version:cache');
      $latestBlueprintVersion = $this->blueprint->dbGet('blueprint', 'internal:version:latest');
    } else {
      $latestBlueprintVersion = $configuration['internal:version:latest'];
    }

    // Get defaults for each flag
    foreach ($configuration as $key => $value) {
      if (strpos($key, 'flags:') === 0) {
        $defaults[$key] = $this->seeder->getDefaultsForFlag($key);
      }
    }

    $metadata = [];
    $updatesAvailable = 0;
    if ($this->blueprint->dbGet('blueprint', 'flags:remote_metadata')) {
      $metadata = ExtensionCachedMetadata::whereIn('identifier', $this->blueprint->extensions())
        ->get()
        ->keyBy('identifier')
        ->map(fn ($m) => $m->metadata)
        ->toArray();

      foreach ($this->blueprint->extensionsConfigs() as $extension) {
        $info = $extension['info'] ?? null;
        if (!is_array($info) || empty($info['identifier'])) {
          continue;
        }
        $id = $info['identifier'];
        $meta = $metadata[$id] ?? null;
        if (ExtensionUpdateService::isUpdateAvailable($meta, (string) ($info['version'] ?? ''))) {
          $updatesAvailable++;
        }
      }
    }

    return $this->view->make('admin.extensions', [
      'blueprint' => $this->blueprint,
      'PlaceholderService' => $this->PlaceholderService,
      'configuration' => $configuration,
      'latestBlueprintVersion' => $latestBlueprintVersion,
      'defaults' => $defaults,
      'seeder' => $this->seeder,
      'metadata' => $metadata,
      'updatesAvailable' => $updatesAvailable,

      'version' => $this->version,
      'root' => "/admin/extensions",
    ]);
  }

  /**
   * Manually refresh cached extension metadata (marketplace + GitHub fallbacks).
   */
  public function refreshMetadata(): RedirectResponse
  {
    if (!$this->blueprint->dbGet('blueprint', 'flags:remote_metadata')) {
      return redirect()->route('admin.extensions')->with(
        'bp_flash_error',
        'Turn on remote_metadata in Blueprint flags first.'
      );
    }

    $exit = Artisan::call('bp:meta');
    $output = strtolower(Artisan::output());

    if ($exit !== 0) {
      return redirect()->route('admin.extensions')->with(
        'bp_flash_error',
        'Could not check for extension updates. Try again later.'
      );
    }

    $updates = 0;
    $metadata = ExtensionCachedMetadata::whereIn('identifier', $this->blueprint->extensions())
      ->get()
      ->keyBy('identifier')
      ->map(fn ($m) => $m->metadata)
      ->toArray();

    foreach ($this->blueprint->extensionsConfigs() as $extension) {
      $info = $extension['info'] ?? null;
      if (!is_array($info) || empty($info['identifier'])) {
        continue;
      }
      $id = $info['identifier'];
      if (ExtensionUpdateService::isUpdateAvailable($metadata[$id] ?? null, (string) ($info['version'] ?? ''))) {
        $updates++;
      }
    }

    if (str_contains($output, 'rate limit')) {
      $message = $updates > 0
        ? "Update check partially completed ({$updates} update" . ($updates === 1 ? '' : 's') . ' available). Some sources were rate-limited.'
        : 'Update check partially completed. Some sources were rate-limited; try again later.';
    } elseif ($updates > 0) {
      $message = "{$updates} extension" . ($updates === 1 ? '' : 's') . ' can be updated.';
    } else {
      $message = 'All checked extensions are up to date.';
    }

    return redirect()->route('admin.extensions')->with('bp_flash_success', $message);
  }

  /**
   * Refresh metadata for a single installed extension.
   */
  public function refreshExtensionMetadata(string $identifier): RedirectResponse
  {
    $redirect = redirect()->route("admin.extensions.{$identifier}.index");

    if (!$this->blueprint->extension($identifier)) {
      return $redirect->with('bp_flash_error', 'Extension not found.');
    }

    if (!$this->blueprint->dbGet('blueprint', 'flags:remote_metadata')) {
      return $redirect->with(
        'bp_flash_error',
        'Turn on remote_metadata in Blueprint flags first.'
      );
    }

    $exit = Artisan::call('bp:meta', ['identifier' => $identifier]);
    $output = strtolower(Artisan::output());

    if ($exit !== 0) {
      return $redirect->with(
        'bp_flash_error',
        'Could not check for updates. Try again later.'
      );
    }

    $config = $this->blueprint->extensionConfig($identifier);
    $localVersion = (string) ($config['info']['version'] ?? '');
    $meta = ExtensionCachedMetadata::where('identifier', $identifier)->value('metadata');
    if (is_string($meta)) {
      $meta = json_decode($meta, true);
    }

    if (!is_array($meta) || empty($meta['latest_version'])) {
      $message = str_contains($output, 'rate limit')
        ? 'Could not reach the update source (rate limited). Try again later.'
        : 'No remote version info found for this extension.';

      return $redirect->with('bp_flash_error', $message);
    }

    if (ExtensionUpdateService::isUpdateAvailable($meta, $localVersion)) {
      return $redirect->with(
        'bp_flash_success',
        'Update available: ' . $meta['latest_version'] . ' (installed ' . $localVersion . ').'
      );
    }

    return $redirect->with(
      'bp_flash_success',
      'This extension is up to date (' . $localVersion . ').'
    );
  }

  /**
   * Queue an extension update (Blueprint CLI). Avoids long-running HTTP installs.
   */
  public function installExtensionUpdate(string $identifier): RedirectResponse
  {
    $redirect = redirect()->route("admin.extensions.{$identifier}.index");

    if (!$this->blueprint->extension($identifier)) {
      return $redirect->with('bp_flash_error', 'Extension not found.');
    }

    if (!$this->blueprint->dbGet('blueprint', 'flags:remote_metadata')) {
      return $redirect->with(
        'bp_flash_error',
        'Turn on remote_metadata in Blueprint flags first.'
      );
    }

    // Only allow when cached metadata says a newer version exists.
    $config = $this->blueprint->extensionConfig($identifier);
    $localVersion = (string) ($config['info']['version'] ?? '');
    $meta = ExtensionCachedMetadata::where('identifier', $identifier)->value('metadata');
    if (is_string($meta)) {
      $meta = json_decode($meta, true);
    }
    if (!ExtensionUpdateService::isUpdateAvailable(is_array($meta) ? $meta : null, $localVersion)) {
      return $redirect->with('bp_flash_error', 'No update is available for this extension.');
    }

    $status = is_array($meta) ? ($meta['update_status'] ?? null) : null;
    if (in_array($status, ['queued', 'running'], true)) {
      return $redirect->with(
        'bp_flash_error',
        'An update for this extension is already in progress.'
      );
    }

    ExtensionUpdateService::setUpdateStatus($identifier, 'queued', 'Waiting for worker…');

    // Prefer a real queue worker. On sync drivers, run after the HTTP response
    // so nginx/php-fpm timeouts are less likely to kill the install mid-flight.
    if (config('queue.default') === 'sync') {
      InstallExtensionUpdateJob::dispatchAfterResponse($identifier);
      $message = 'Update started in the background. Refresh this page in a minute.';
    } else {
      InstallExtensionUpdateJob::dispatch($identifier);
      $message = 'Update queued. Refresh this page shortly (requires a queue worker).';
    }

    return $redirect->with('bp_flash_success', $message);
  }
}

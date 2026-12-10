<?php

namespace Pterodactyl\Jobs\BlueprintFramework;

use Illuminate\Bus\Queueable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Queue\SerializesModels;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Pterodactyl\BlueprintFramework\Services\ExtensionUpdateService;

class InstallExtensionUpdateJob implements ShouldQueue
{
  use Dispatchable;
  use InteractsWithQueue;
  use Queueable;
  use SerializesModels;

  /**
   * Blueprint installs can take several minutes (yarn/build steps).
   */
  public int $timeout = 900;

  public function __construct(public string $identifier)
  {
    $this->queue = 'standard';
  }

  public function handle(): void
  {
    $result = ExtensionUpdateService::installUpdate($this->identifier);

    // Refresh version metadata after the attempt (success or failure).
    Artisan::call('bp:meta', ['identifier' => $this->identifier]);

    if (!$result['ok']) {
      ExtensionUpdateService::setUpdateStatus(
        $this->identifier,
        'failed',
        $result['message'] ?? 'Extension update failed.'
      );
    }
  }
}

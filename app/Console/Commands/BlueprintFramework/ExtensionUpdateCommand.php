<?php

namespace Pterodactyl\Console\Commands\BlueprintFramework;

use Illuminate\Console\Command;
use Pterodactyl\BlueprintFramework\Services\ExtensionUpdateService;
use Pterodactyl\BlueprintFramework\Libraries\ExtensionLibrary\Console\BlueprintConsoleLibrary as BlueprintExtensionLibrary;

class ExtensionUpdateCommand extends Command
{
  protected $signature = 'bp:extension:update {identifier : Extension identifier to update}';

  protected $description = 'Download and install an available extension update via Blueprint CLI';

  public function __construct(
    private BlueprintExtensionLibrary $blueprint,
  ) {
    parent::__construct();
  }

  public function handle(): int
  {
    $identifier = (string) $this->argument('identifier');

    if (!$this->blueprint->dbGet('blueprint', 'flags:remote_metadata')) {
      $this->error('remote_metadata flag set to false');

      return 1;
    }

    if (!$this->blueprint->extension($identifier)) {
      $this->error('extension not installed: ' . $identifier);

      return 1;
    }

    $this->info('Updating ' . $identifier . '…');
    $result = ExtensionUpdateService::installUpdate($identifier);

    if (!empty($result['output'])) {
      $this->line($result['output']);
    }

    if (!$result['ok']) {
      $this->error($result['message']);

      return 1;
    }

    $this->info($result['message']);
    $this->call('bp:meta', ['identifier' => $identifier]);

    return 0;
  }
}

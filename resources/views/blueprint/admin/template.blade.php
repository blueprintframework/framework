@section("extension.header")
  @if(session('bp_flash_success'))
    <div class="alert alert-success" style="border-radius:8px;">{{ session('bp_flash_success') }}</div>
  @endif
  @if(session('bp_flash_error'))
    <div class="alert alert-danger" style="border-radius:8px;">{{ session('bp_flash_error') }}</div>
  @endif

  <img src="{{ $EXTENSION_ICON }}" alt="{{ $EXTENSION_ID }}" style="float:left;width:30px;height:30px;border-radius:3px;margin-right:5px;"/>

  <button class="btn btn-gray-alt pull-right" style="padding: 5px 10px; margin-left: 7px" data-toggle="modal" data-target="#extensionConfigModal">
    <i class="bi bi-gear-fill"></i>
  </button>

  @if($EXTENSION_WEBSITE != "[website]")
    <a href="{{ $EXTENSION_WEBSITE }}" target="_blank">
      <button class="btn btn-gray-alt pull-right" style="padding: 5px 10px">
        <i class="{{ $EXTENSION_WEBICON }}"></i>
      </button>
    </a>
  @endif

  <h1 ext-title style="margin-top: 0px !important;">
    <span style="overflow: hidden; text-overflow: ellipsis; white-space: nowrap;">{{ $EXTENSION_NAME }}</span>
    <tag mg-left>
      {{ $EXTENSION_VERSION }}
    </tag>

    <?php
      $meta = $blueprint->extensionMetadata($EXTENSION_ID);
      $latest = !\Pterodactyl\BlueprintFramework\Services\ExtensionUpdateService::isUpdateAvailable(
        $meta,
        (string) $EXTENSION_VERSION
      );
      $updateUrl = is_array($meta) ? ($meta['update_url'] ?? null) : null;
      $installCommand = is_array($meta)
        ? ($meta['install_command'] ?? ('blueprint -install ' . $EXTENSION_ID))
        : ('blueprint -install ' . $EXTENSION_ID);
      $updateStatus = is_array($meta) ? ($meta['update_status'] ?? null) : null;
      $updateBusy = in_array($updateStatus, ['queued', 'running'], true);
    ?>

    @if(!$latest)
    <tag mg-left green style="font-weight: 700">
      <i class="bi bi-caret-up-fill blueprint-extension-title-tag-icon"></i> {{ $meta['latest_version'] }}
    </tag>
    @endif
  </h1>

  @if($updateBusy)
    <div class="alert alert-info" style="border-radius:8px; margin-top:8px;">
      Update {{ $updateStatus === 'running' ? 'in progress' : 'queued' }}…
      @if(!empty($meta['update_message'])) {{ $meta['update_message'] }} @endif
      Refresh this page shortly.
    </div>
  @elseif($updateStatus === 'failed' && !empty($meta['update_message']))
    <div class="alert alert-danger" style="border-radius:8px; margin-top:8px;">
      Last update failed: {{ $meta['update_message'] }}
    </div>
  @endif

  @if(!$latest && !$updateBusy)
    <div style="margin: 8px 0 12px; display:flex; gap:6px; flex-wrap:wrap; align-items:center;">
      <form action="{{ route('admin.extensions.install', ['identifier' => $EXTENSION_ID]) }}" method="POST" style="display:inline;" class="extension-install-form" data-extension-name="{{ $EXTENSION_NAME }}" data-latest-version="{{ $meta['latest_version'] }}">
        {{ csrf_field() }}
        <button type="submit" class="btn btn-sm btn-success" style="border-radius:6px;">
          <i class="bi bi-download"></i> Update to {{ $meta['latest_version'] }}
        </button>
      </form>
      @if(!empty($updateUrl))
        <a class="btn btn-sm btn-default" href="{{ $updateUrl }}" target="_blank" rel="noopener noreferrer" style="border-radius:6px;">
          <i class="bi bi-box-arrow-up-right"></i> Open source
        </a>
      @endif
      <button type="button" class="btn btn-sm btn-default extension-update-cmd" data-install-command="{{ $installCommand }}" style="border-radius:6px;">
        <i class="bi bi-terminal"></i> Copy install command
      </button>
    </div>
  @endif
@endsection

@section("extension.description")
  <p class="ext-description">{{ $EXTENSION_DESCRIPTION }}</p>
@endsection

@section("extension.config")
  <?php
  use Pterodactyl\Models\Egg;
  $eggs = Egg::all();
  $remoteMetadataEnabled = (bool) $blueprint->dbGet('blueprint', 'flags:remote_metadata');
  ?>
  <div class="modal fade" id="extensionConfigModal" tabindex="-1" role="dialog">
    <div class="modal-dialog" role="document">
      <div class="modal-content" style="background-color:transparent">
          <div class="modal-header" style="border-color:transparent; border-radius:12px 12px 5px 5px; margin-bottom: 8px">
            <button type="button" class="close" data-dismiss="modal" aria-label="Close" style="color:#fff;box-shadow:none"><span aria-hidden="true"><i class="bi bi-x"></i></span></button>
            <h3 class="modal-title">
              <img src="{{ $EXTENSION_ICON }}" alt="logo" height="34" width="34" class="pull-left" style="border-radius:3px;margin-right:10px"/>
              Configure <b>{{ $EXTENSION_NAME }}</b>
            </h3>
          </div>

          <div class="modal-body" style="border-color:transparent; border-radius:12px 12px 5px 5px; margin-bottom: 8px">
            <h4><b>Updates</b></h4>
            <p class="text-muted text-left">Check for a newer version, then install it from this panel.</p>
            <div style="display:flex; gap:8px; flex-wrap:wrap; margin-bottom: 18px;">
              <form action="{{ route('admin.extensions.metadata.refresh.one', ['identifier' => $EXTENSION_ID]) }}" method="POST">
                {{ csrf_field() }}
                <button type="submit" class="btn btn-default btn-sm" style="border-radius:6px;" @if(!$remoteMetadataEnabled) disabled title="Turn on remote_metadata in Blueprint flags first" @endif>
                  <i class="bi bi-arrow-repeat"></i>
                  Check for update
                </button>
              </form>
              @if(!$latest && !$updateBusy)
                <form action="{{ route('admin.extensions.install', ['identifier' => $EXTENSION_ID]) }}" method="POST" class="extension-install-form" data-extension-name="{{ $EXTENSION_NAME }}" data-latest-version="{{ $meta['latest_version'] }}">
                  {{ csrf_field() }}
                  <button type="submit" class="btn btn-success btn-sm" style="border-radius:6px;">
                    <i class="bi bi-download"></i>
                    Update to {{ $meta['latest_version'] }}
                  </button>
                </form>
              @endif
            </div>

            <hr style="border-color:#33404d; margin-top: 0;">

            <form action="/admin/extensions/blueprint/config" method="POST" autocomplete="off" id="extension-config-form">
            <h4><b>Permissions</b></h4>
            <p class="text-muted text-left">Configure what elements this extension can or can't edit/extend on your Pterodactyl panel.</p><br>

            <div class="row">
              <div class="col-xs-6">
                <label class="control-label">Admin layouts</label>
                <select class="form-control" name="{{ $EXTENSION_ID }}_adminlayouts" style="border-radius:6px">
                  <option value="1" @if($blueprint->dbGet('blueprint', 'extensionconfig_'.$EXTENSION_ID.'_adminlayouts') != "0") selected @endif>Allowed</option>
                  <option value="0" @if($blueprint->dbGet('blueprint', 'extensionconfig_'.$EXTENSION_ID.'_adminlayouts') == "0") selected @endif>Blocked</option>
                </select>
                <p class="text-muted small">Allow this extension to extend the admin panel layouts.</p>
              </div>
              <div class="col-xs-6">
                <label class="control-label">Dashboard wrapper</label>
                <select class="form-control" name="{{ $EXTENSION_ID }}_dashboardwrapper" style="border-radius:6px">
                  <option value="1" @if($blueprint->dbGet('blueprint', 'extensionconfig_'.$EXTENSION_ID.'_dashboardwrapper') != "0") selected @endif>Allowed</option>
                  <option value="0" @if($blueprint->dbGet('blueprint', 'extensionconfig_'.$EXTENSION_ID.'_dashboardwrapper') == "0") selected @endif>Blocked</option>
                </select>
                <p class="text-muted small">Allow this extension to extend the dashboard's blade wrapper.</p>
              </div>
            </div>

            <div class="row">
              <div class="col-xs-12">
                <label class="control-label">Route eggs</label>
                <select multiple class="eggOptions form-control" name="{{ $EXTENSION_ID }}_eggs[]">
                  <option value="-1" @if(in_array('-1', json_decode($blueprint->dbGet('blueprint', 'extensionconfig_'.$EXTENSION_ID.'_eggs') ?: '["-1"]'))) selected @endif>Show on all eggs</option>
                  @foreach ($eggs as $egg)
                    <option value="{{ $egg->id }}" @if(in_array(strval($egg->id), json_decode($blueprint->dbGet('blueprint', 'extensionconfig_'.$EXTENSION_ID.'_eggs') ?: '["-1"]'))) selected @endif>{{ $egg->name }}</option>
                  @endforeach
                </select>
                <p class="text-muted small">Choose on which Pterodactyl eggs this extension should be able to add new pages on.</p>
              </div>
            </div>

          <div class="modal-footer" style="border-color:transparent; border-radius:5px 5px 12px 12px; margin: 0 -15px -15px; padding: 15px;">
            {{ csrf_field() }}
            <input type="hidden" name="_identifier" value="{{ $EXTENSION_ID }}">
            <input type="hidden" name="_method" value="PATCH">
            <div class="row">
              <div class="col-sm-10">
                <p class="text-muted small text-left">This settings dialog was automatically generated by Blueprint. Unsaved changes will be lost when updating this extension's configuration.</p>
              </div>
              <div class="col-sm-2">
                <button type="submit" class="btn btn-primary btn-sm" style="width:100%; margin-top:10px; margin-bottom:10px; border-radius:6px">Save</button>
              </div>
            </div>
          </div>
            </form>
          </div>
      </div>
    </div>
  </div>
@endsection

@section('footer-scripts')
  @parent
  <script>
    $('.eggOptions').select2();
    document.querySelectorAll('.extension-update-cmd').forEach((button) => {
      button.addEventListener('click', async (event) => {
        event.preventDefault();
        const command = button.getAttribute('data-install-command') || '';
        try {
          await navigator.clipboard.writeText(command);
          const previous = button.innerHTML;
          button.innerHTML = '<i class="bi bi-check2"></i> Copied';
          setTimeout(() => { button.innerHTML = previous; }, 1200);
        } catch (err) {
          window.prompt('Copy install command:', command);
        }
      });
    });

    document.querySelectorAll('form.extension-install-form').forEach((form) => {
      form.addEventListener('submit', (event) => {
        if (form.dataset.confirmed === '1') {
          return;
        }
        event.preventDefault();

        const name = form.getAttribute('data-extension-name') || 'this extension';
        const version = form.getAttribute('data-latest-version') || '';
        const button = form.querySelector('button[type="submit"]');

        swal({
          title: 'Update ' + name + '?',
          text: version
            ? ('Install version ' + version + '. This will reinstall the extension.')
            : 'This will reinstall the extension.',
          type: 'warning',
          showCancelButton: true,
          confirmButtonColor: '#5cb85c',
          confirmButtonText: 'Update',
          cancelButtonText: 'Cancel',
          closeOnConfirm: true,
        }, function () {
          form.dataset.confirmed = '1';
          if (button) {
            button.disabled = true;
            button.innerHTML = '<i class="bi bi-hourglass-split"></i> Updating…';
          }
          form.submit();
        });
      });
    });
  </script>
  <style>
    .select2-selection {
      border-radius: 6px !important;
    }
    .select2-container--open .select2-selection {
      border-bottom-left-radius: 0px !important;
      border-bottom-right-radius: 0px !important;
    }

    section.content { padding-top: 7px !important; }
    section.content-header > h1 { margin-top: 3px !important; }
    .ext-description { padding-bottom: 10px; }
  </style>
@endsection

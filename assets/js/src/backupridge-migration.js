/**
 * BackupRidge Migration UI — key panel and wizard interactions.
 *
 * Handles: generate/regenerate migration key, reveal/copy key,
 * mode selector for push wizard, post-clone action visibility,
 * production push confirmation gate.
 */
(function ($) {
  'use strict';

  if (typeof window.BackupridgeAdmin === 'undefined') {
    return;
  }

  var Migration = {};
  window.BackupridgeAdmin = window.BackupridgeAdmin || {};
  window.BackupridgeAdmin.Migration = Migration;

  function nonce() {
    return (backupridgeAdmin && backupridgeAdmin.migrationNonce) ? backupridgeAdmin.migrationNonce : '';
  }

  function ajax(action, data, callback) {
    var payload = $.extend({ nonce: nonce() }, data || {});
    $.post(backupridgeAdmin.ajaxUrl, $.extend({ action: action }, payload), function (res) {
      if (callback) callback(res);
    }).fail(function (xhr) {
      if (!callback) return;
      // wp_send_json_error() with a 4xx/5xx status lands here; keep the server's
      // explanation instead of hiding it behind a generic message (#1495).
      var res = xhr && xhr.responseJSON;
      if (res && res.data && res.data.message) {
        callback(res);
        return;
      }
      callback({ success: false, data: { message: 'Request failed.' } });
    });
  }
  Migration.ajax = ajax;

  // -------------------------------------------------------------------------
  // Migration Key Panel
  // -------------------------------------------------------------------------

  function initKeyPanel() {
    var $panel = $('.backupridge-migration-key-panel');
    if (!$panel.length) return;

    // Generate key.
    $panel.on('click', '[data-backupridge-generate-migration-key]', function () {
      var $btn = $(this);
      $btn.prop('disabled', true).addClass('backupridge-btn--loading');

      ajax('backupridge_generate_migration_key', {}, function (res) {
        $btn.prop('disabled', false).removeClass('backupridge-btn--loading');
        if (res.success && res.data && res.data.key) {
          renderKeyActive($panel, res.data.key, res.data.expiry);
        } else {
          var msg = (res.data && res.data.message) ? res.data.message : 'Could not generate key.';
          if (window.BackupridgeAdmin.Toast) {
            window.BackupridgeAdmin.Toast.show('error', msg);
          }
        }
      });
    });

    // Regenerate key.
    $panel.on('click', '[data-backupridge-regenerate-migration-key]', function () {
      var $btn = $(this);
      $btn.prop('disabled', true).addClass('backupridge-btn--loading');

      ajax('backupridge_generate_migration_key', {}, function (res) {
        $btn.prop('disabled', false).removeClass('backupridge-btn--loading');
        if (res.success && res.data && res.data.key) {
          renderKeyActive($panel, res.data.key, res.data.expiry);
        } else {
          var msg = (res.data && res.data.message) ? res.data.message : 'Could not regenerate key.';
          if (window.BackupridgeAdmin.Toast) {
            window.BackupridgeAdmin.Toast.show('error', msg);
          }
        }
      });
    });

    // Reveal/hide key.
    $panel.on('click', '[data-backupridge-reveal-migration-key]', function () {
      var $input = $panel.find('[data-backupridge-migration-key-placeholder]');
      var $btn = $(this);
      if ($input.attr('type') === 'password') {
        $input.attr('type', 'text');
        $btn.find('.dashicons').removeClass('dashicons-visibility').addClass('dashicons-hidden');
        $btn.attr('aria-label', 'Hide migration key');
      } else {
        $input.attr('type', 'password');
        $btn.find('.dashicons').removeClass('dashicons-hidden').addClass('dashicons-visibility');
        $btn.attr('aria-label', 'Reveal migration key');
      }
    });

    // Copy key.
    $panel.on('click', '[data-backupridge-copy-migration-key]', function () {
      var $input = $panel.find('[data-backupridge-migration-key-placeholder]');
      var val = $input.val() || $input.data('key-value') || '';
      if (!val) return;
      if (navigator.clipboard) {
        navigator.clipboard.writeText(val).then(function () {
          if (window.BackupridgeAdmin.Toast) {
            window.BackupridgeAdmin.Toast.show('success', 'Migration key copied.');
          }
        });
      } else {
        $input.attr('type', 'text')[0].select();
        document.execCommand('copy');
        $input.attr('type', 'password');
        if (window.BackupridgeAdmin.Toast) {
          window.BackupridgeAdmin.Toast.show('success', 'Migration key copied.');
        }
      }
    });
  }

  function renderKeyActive($panel, key, expiry) {
    var $body = $panel.find('.backupridge-migration-key-panel__body');
    var expiryText = '';
    if (expiry) {
      var d = new Date(expiry * 1000);
      expiryText = d.toLocaleString();
    }
    $body.html(
      '<div class="backupridge-migration-key-panel__active" id="backupridge-migration-key-active">' +
        '<div class="backupridge-form-group">' +
          '<label class="backupridge-form-group__label">Active Migration Key</label>' +
          '<div class="backupridge-migration-key-panel__key-row">' +
            '<input type="password" class="backupridge-input backupridge-migration-key-panel__key-input"' +
              ' readonly autocomplete="off"' +
              ' data-backupridge-migration-key-placeholder data-key-value="' + escAttr(key) + '" value="' + escAttr(key) + '" />' +
            '<button type="button" class="backupridge-btn backupridge-btn--ghost backupridge-migration-key-panel__reveal-btn"' +
              ' aria-label="Reveal migration key" data-backupridge-reveal-migration-key>' +
              '<span class="dashicons dashicons-visibility" aria-hidden="true"></span></button>' +
            '<button type="button" class="backupridge-btn backupridge-btn--ghost backupridge-migration-key-panel__copy-btn"' +
              ' aria-label="Copy migration key" data-backupridge-copy-migration-key>' +
              '<span class="dashicons dashicons-clipboard" aria-hidden="true"></span></button>' +
          '</div>' +
          (expiryText ? '<p class="backupridge-form-group__help">Expires on ' + escHtml(expiryText) + '.</p>' : '') +
        '</div>' +
        '<button type="button" class="backupridge-btn backupridge-btn--secondary backupridge-migration-key-panel__regenerate-btn"' +
          ' data-backupridge-regenerate-migration-key>Regenerate Key</button>' +
      '</div>'
    );
  }

  // -------------------------------------------------------------------------
  // Push wizard mode selector
  // -------------------------------------------------------------------------

  function initPushWizardModeSelector() {
    var $wizard = $('[data-backupridge-push-wizard]');
    if (!$wizard.length) return;

    $('[data-backupridge-push-mode-selector]').on('change', 'input[name="backupridge_push_mode"]', function () {
      var mode = $(this).val();
      updateWizardMode($wizard, mode);
    });

    // Production push confirmation gate.
    $wizard.on('input', '[data-backupridge-push-production-confirm]', function () {
      var val = $(this).val();
      var $startBtn = $wizard.find('[data-backupridge-push-start]');
      if (val === 'PUSH TO PRODUCTION') {
        $startBtn.prop('disabled', false);
      } else {
        $startBtn.prop('disabled', true);
      }
    });

    // Initialize to current mode.
    var currentMode = $('[data-backupridge-push-mode-selector] input[name="backupridge_push_mode"]:checked').val() || 'push';
    updateWizardMode($wizard, currentMode);
  }

  function updateWizardMode($wizard, mode) {
    var $stagingActions = $wizard.find('[data-backupridge-push-staging-actions]');
    var $productionWarning = $wizard.find('[data-backupridge-push-production-warning]');
    var $startBtn = $wizard.find('[data-backupridge-push-start]');

    if (mode === 'staging') {
      $stagingActions.removeAttr('hidden');
      $productionWarning.attr('hidden', '');
      $startBtn.prop('disabled', false);
    } else if (mode === 'production') {
      $stagingActions.attr('hidden', '');
      $productionWarning.removeAttr('hidden');
      // Disable start until confirmation phrase is typed.
      var confirmVal = $wizard.find('[data-backupridge-push-production-confirm]').val() || '';
      $startBtn.prop('disabled', confirmVal !== 'PUSH TO PRODUCTION');
    } else {
      $stagingActions.attr('hidden', '');
      $productionWarning.attr('hidden', '');
      $startBtn.prop('disabled', false);
    }
  }

  // -------------------------------------------------------------------------
  // Utility
  // -------------------------------------------------------------------------

  // -------------------------------------------------------------------------
  // Push wizard flow (connect → preflight → configure → confirm → progress → complete)
  // -------------------------------------------------------------------------

  var pushPollTimer = null;

  function showPushStep($wizard, step) {
    $wizard.find('[data-backupridge-push-step]').each(function () {
      var $s = $(this);
      if ($s.attr('data-backupridge-push-step') === step) {
        $s.removeAttr('hidden');
      } else {
        $s.attr('hidden', '');
      }
    });
  }

  function renderPreflight($wizard, preflight) {
    var $results = $wizard.find('[data-backupridge-push-preflight-results]');
    var html = '';
    $.each(preflight || {}, function (name, check) {
      var ok = check && check.status === 'pass';
      var warn = check && check.status === 'warn';
      var cls = ok ? 'is-pass' : (warn ? 'is-warn' : 'is-fail');
      var icon = ok ? 'yes-alt' : (warn ? 'warning' : 'dismiss');
      html += '<div class="backupridge-preflight-check ' + cls + '">' +
        '<span class="dashicons dashicons-' + icon + '" aria-hidden="true"></span> ' +
        '<strong>' + escHtml(name) + '</strong>' +
        (check && check.message ? ': ' + escHtml(check.message) : '') +
        '</div>';
    });
    $results.html(html || '<p>' + escHtml('No preflight data returned.') + '</p>');
  }

  function collectPushPayload($wizard) {
    var components = [];
    $wizard.find('[data-backupridge-push-component]:checked').each(function () {
      components.push($(this).val());
    });
    var actions = [];
    $wizard.find('[data-backupridge-post-clone-action]:checked').each(function () {
      actions.push($(this).val());
    });
    return {
      destination_url: ($wizard.find('[data-backupridge-push-destination-url]').val() || '').trim(),
      migration_key: ($wizard.find('[data-backupridge-push-migration-key]').val() || '').trim(),
      mode: $('[data-backupridge-push-mode-selector] input[name="backupridge_push_mode"]:checked').val() || 'push',
      components: components,
      staging_actions: actions,
      production_confirmation: $wizard.find('[data-backupridge-push-production-confirm]').val() || '',
      http_confirmed: $wizard.find('[data-backupridge-push-http-ack]').is(':checked') ? '1' : '',
      pre_snapshot: $wizard.find('[data-backupridge-push-pre-snapshot]').is(':checked') ? '1' : '',
    };
  }

  // Parse a URL's scheme/host without a network request (an anchor element resolves it the
  // same way the browser would, including relative/garbage input).
  function parseDestinationUrl(url) {
    var a = document.createElement('a');
    a.href = url;
    return {
      scheme: (a.protocol || '').replace(':', '').toLowerCase(),
      host: (a.hostname || '').toLowerCase(),
    };
  }

  // Client-side mirror of MigrationAjaxHandler::is_local_migration_destination() (#936) --
  // best-effort only, purely to skip friction for obviously-local dev/staging targets. The
  // server re-checks independently and is the actual gate.
  function isLocalMigrationHost(host) {
    if (!host) return false;
    if (host === 'localhost' || /\.(test|local)$/.test(host)) return true;
    if (host === '::1' || /^127\./.test(host)) return true;
    if (/^10\./.test(host)) return true;
    if (/^192\.168\./.test(host)) return true;
    if (/^172\.(1[6-9]|2\d|3[0-1])\./.test(host)) return true;
    return false;
  }

  // Whether the push wizard's plain-http warning + confirmation checkbox should be shown for
  // the destination URL currently typed into the Connect step (#936).
  function destinationNeedsHttpConfirmation($wizard) {
    var url = ($wizard.find('[data-backupridge-push-destination-url]').val() || '').trim();
    if (!url) return false;
    var parsed = parseDestinationUrl(url);
    return parsed.scheme === 'http' && !isLocalMigrationHost(parsed.host);
  }

  function updateHttpWarning($wizard) {
    var needsConfirmation = destinationNeedsHttpConfirmation($wizard);
    var $ack = $wizard.find('[data-backupridge-push-http-ack]');
    $wizard.find('[data-backupridge-push-http-warning]').attr('hidden', needsConfirmation ? null : '');
    $wizard.find('[data-backupridge-push-http-ack-row]').attr('hidden', needsConfirmation ? null : '');
    if (!needsConfirmation) $ack.prop('checked', false);
    $wizard.find('[data-backupridge-push-connect]').prop('disabled', needsConfirmation && !$ack.is(':checked'));
  }

  function appendPushLog($wizard, lines) {
    var $log = $wizard.find('[data-backupridge-push-log]');
    if (!$log.length || !lines || !lines.length) return;
    var rendered = $log.data('backupridgeRenderedLines') || 0;
    for (var i = rendered; i < lines.length; i++) {
      var line = lines[i] || {};
      $log.append('<div class="backupridge-migration-push-wizard__log-line">' + escHtml(line.msg || '') + '</div>');
    }
    $log.data('backupridgeRenderedLines', lines.length);
    $log.scrollTop($log.prop('scrollHeight'));
  }

  function renderPushProgress($wizard, status) {
    var progress = Math.max(0, Math.min(100, parseInt(status.progress, 10) || 0));
    var $bar = $wizard.find('[data-backupridge-push-progress-bar]');
    $bar.attr('aria-valuenow', progress);
    $bar.find('.backupridge-progress-bar__fill').css('width', progress + '%');
    $wizard.find('[data-backupridge-push-progress-label]').text(status.message || '');
    appendPushLog($wizard, status.log);
  }

  function renderPushComplete($wizard, status) {
    var $health = $wizard.find('[data-backupridge-push-health-checks]');
    var html = '';
    $.each((status && status.health) || {}, function (name, check) {
      var ok = check && (check.status === 'pass' || check.status === 'ok');
      html += '<div class="backupridge-preflight-check ' + (ok ? 'is-pass' : 'is-warn') + '">' +
        '<span class="dashicons dashicons-' + (ok ? 'yes-alt' : 'warning') + '" aria-hidden="true"></span> ' +
        '<strong>' + escHtml(name) + '</strong>' +
        (check && check.message ? ': ' + escHtml(check.message) : '') +
        '</div>';
    });
    if (html) $health.html(html);
    var destination = status && status.destination_url;
    var $view = $wizard.find('[data-backupridge-push-view-destination]');
    if (destination && $view.length) {
      $view.attr('href', destination).removeAttr('hidden');
    }
    // Restore point taken on the destination before it was overwritten (#323): say where
    // the rollback lives -- the source can't trigger it (the migration key is burned).
    var restorePoint = status && status.restore_point;
    var $rp = $wizard.find('[data-backupridge-push-restore-point]');
    if (restorePoint && restorePoint.job_id && $rp.length) {
      var $rpLink = $rp.find('[data-backupridge-push-restore-point-link]');
      if (destination) {
        $rpLink.attr('href', destination.replace(/\/+$/, '') + '/wp-admin/admin.php?page=backupridge-dashboard&restore_point=' +
          encodeURIComponent(restorePoint.job_id)).removeAttr('hidden');
      }
      $rp.removeAttr('hidden');
    } else {
      $rp.attr('hidden', 'hidden');
    }
    showPushStep($wizard, 'complete');
  }

  function pollPushStatus($wizard, jobId) {
    ajax('backupridge_get_migration_status', { migration_id: jobId }, function (res) {
      var status = (res && res.success && res.data) ? res.data : null;
      if (!status) {
        pushPollTimer = window.setTimeout(function () { pollPushStatus($wizard, jobId); }, 5000);
        return;
      }
      renderPushProgress($wizard, status);
      if (status.status === 'complete') {
        renderPushComplete($wizard, status);
        return;
      }
      if (status.status === 'failed' || status.status === 'cancelled') {
        $wizard.find('[data-backupridge-push-progress-label]').text(status.error || status.message || 'Migration failed.');
        $wizard.find('[data-backupridge-push-progress-bar]').addClass('is-error');
        return;
      }
      pushPollTimer = window.setTimeout(function () { pollPushStatus($wizard, jobId); }, 3000);
    });
  }

  function initPushWizardFlow() {
    var $wizard = $('[data-backupridge-push-wizard]');
    if (!$wizard.length) return;

    // Step navigation for back/continue buttons.
    $wizard.on('click', '[data-backupridge-push-back]', function () {
      showPushStep($wizard, $(this).attr('data-backupridge-push-back'));
    });
    $wizard.on('click', '[data-backupridge-push-continue]', function () {
      var target = $(this).attr('data-backupridge-push-continue');
      if (target === 'confirm') {
        var payload = collectPushPayload($wizard);
        var summary = 'Mode: ' + payload.mode + ' — Destination: ' + payload.destination_url +
          ' — Components: ' + (payload.components.join(', ') || 'none');
        $wizard.find('[data-backupridge-push-summary]').text(summary);
      }
      showPushStep($wizard, target);
    });

    // Show/hide the plain-http warning + confirmation checkbox as the destination URL changes.
    $wizard.on('input', '[data-backupridge-push-destination-url]', function () {
      updateHttpWarning($wizard);
    });
    $wizard.on('change', '[data-backupridge-push-http-ack]', function () {
      updateHttpWarning($wizard);
    });
    updateHttpWarning($wizard);

    // Connect: probe handshake + preflight.
    $wizard.on('click', '[data-backupridge-push-connect]', function () {
      $(this).prop('disabled', true);
      var payload = collectPushPayload($wizard);
      ajax('backupridge_push_preflight', {
        destination_url: payload.destination_url,
        migration_key: payload.migration_key,
        http_confirmed: payload.http_confirmed,
      }, function (res) {
        updateHttpWarning($wizard);
        if (res && res.success) {
          renderPreflight($wizard, res.data.preflight);
          showPushStep($wizard, 'preflight');
          $wizard.find('[data-backupridge-push-continue="configure"]').prop('disabled', !!res.data.has_fail);
        } else if (res && res.data && res.data.requires_http_confirmation) {
          // Server disagreed with our local-host heuristic (or the field was blank when we
          // last checked it) -- force the warning open so the checkbox is there to check.
          $wizard.find('[data-backupridge-push-http-warning]').removeAttr('hidden');
          $wizard.find('[data-backupridge-push-http-ack-row]').removeAttr('hidden');
          $wizard.find('[data-backupridge-push-connect]').prop('disabled', true);
          window.alert(res.data.message || 'Connection failed.');
        } else {
          var msg = (res && res.data && res.data.message) ? res.data.message : 'Connection failed.';
          $wizard.find('[data-backupridge-push-preflight-results]').html(
            '<div class="backupridge-preflight-check is-fail"><span class="dashicons dashicons-dismiss" aria-hidden="true"></span> ' + escHtml(msg) + '</div>'
          );
          showPushStep($wizard, 'preflight');
          $wizard.find('[data-backupridge-push-continue="configure"]').prop('disabled', true);
        }
      });
    });

    // Start the migration.
    $wizard.on('click', '[data-backupridge-push-start]', function () {
      var $btn = $(this).prop('disabled', true);
      var payload = collectPushPayload($wizard);
      ajax('backupridge_start_migration', payload, function (res) {
        if (res && res.success && res.data && res.data.job_id) {
          showPushStep($wizard, 'progress');
          pollPushStatus($wizard, res.data.job_id);
        } else {
          $btn.prop('disabled', false);
          var msg = (res && res.data && res.data.message) ? res.data.message : 'Could not start the migration.';
          if (res && res.data && res.data.requires_http_confirmation) {
            showPushStep($wizard, 'connect');
            $wizard.find('[data-backupridge-push-http-warning]').removeAttr('hidden');
            $wizard.find('[data-backupridge-push-http-ack-row]').removeAttr('hidden');
          }
          window.alert(msg);
        }
      });
    });

    // Start over from the complete step.
    $wizard.on('click', '[data-backupridge-push-start-over]', function () {
      if (pushPollTimer) window.clearTimeout(pushPollTimer);
      $wizard.find('[data-backupridge-push-log]').empty().removeData('backupridgeRenderedLines');
      $wizard.find('[data-backupridge-push-progress-bar]').removeClass('is-error').attr('aria-valuenow', 0)
        .find('.backupridge-progress-bar__fill').css('width', '0%');
      showPushStep($wizard, 'connect');
    });
  }

  function escAttr(str) {
    return String(str)
      .replace(/&/g, '&amp;')
      .replace(/"/g, '&quot;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;');
  }

  function escHtml(str) {
    return String(str)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;');
  }

  // -------------------------------------------------------------------------
  // Init
  // -------------------------------------------------------------------------

  $(document).ready(function () {
    initKeyPanel();
    initPushWizardModeSelector();
    initPushWizardFlow();
  });

}(jQuery));

/**
 * BackupRidge - Settings Page JavaScript
 * Version: 1.0.0
 */

(function() {
  'use strict';

  window.backupridgeAdmin = window.backupridgeAdmin || {};
  backupridgeAdmin.Settings = backupridgeAdmin.Settings || {};

  /** Default fetch timeout (ms) for Settings requests. */
  var BACKUPRIDGE_SETTINGS_FETCH_TIMEOUT_MS = 90000;

  /**
   * Fetch with timeout. Uses backupridgeAdmin.Core.fetchWithTimeout when available.
   *
   * @param {string} url   URL to fetch.
   * @param {Object} opts  Fetch options.
   * @param {number} ms    Timeout in milliseconds (default BACKUPRIDGE_SETTINGS_FETCH_TIMEOUT_MS).
   * @return {Promise<Response>}
   */
  function fetchWithTimeout(url, opts, ms) {
    var timeout = typeof ms === 'number' && ms > 0 ? ms : BACKUPRIDGE_SETTINGS_FETCH_TIMEOUT_MS;
    if (window.backupridgeAdmin && backupridgeAdmin.Core && typeof backupridgeAdmin.Core.fetchWithTimeout === 'function') {
      return backupridgeAdmin.Core.fetchWithTimeout(url, opts, timeout);
    }
    return fetch(url, opts);
  }

  /**
   * Localized string from backupridgeAdmin.i18n (Settings page toasts and fallbacks).
   *
   * @param {string} key Translation key.
   * @param {string} fallback English fallback.
   * @return {string}
   */
  function settingsTr(key, fallback) {
    var i18n = (typeof backupridgeAdmin !== 'undefined' && backupridgeAdmin.i18n) ? backupridgeAdmin.i18n : {};
    return i18n[key] || fallback;
  }

  /**
   * Localized string with sprintf-style placeholders (%s, %d, %1$d …).
   *
   * @param {string} key Translation key.
   * @param {string} fallback English fallback.
   * @param {...*} args Replacement values in order.
   * @return {string}
   */
  function settingsTrFmt(key, fallback) {
    var out = settingsTr(key, fallback);
    var args = Array.prototype.slice.call(arguments, 2);
    if (args.length === 0) {
      return out;
    }
    out = out.replace(/%(\d+)\$[sd]/g, function(_, numStr) {
      var idx = parseInt(numStr, 10) - 1;
      return args[idx] !== undefined && args[idx] !== null ? String(args[idx]) : '';
    });
    var i = 0;
    out = out.replace(/%[sd]/g, function() {
      var v = args[i];
      i += 1;
      return v !== undefined && v !== null ? String(v) : '';
    });
    return out;
  }

  /**
   * Escape minimal HTML for dynamic table cell text.
   *
   * @param {*} value Raw value.
   * @return {string}
   */
  function escapeHtmlCell(value) {
    return String(value).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
  }

  /**
   * Human-readable byte size for the retention preview table/footer (#414).
   *
   * @param {*} bytes Raw byte count.
   * @return {string}
   */
  function formatRetentionBytes(bytes) {
    var n = Number(bytes) || 0;
    if (n <= 0) {
      return '0 B';
    }
    var units = ['B', 'KB', 'MB', 'GB', 'TB'];
    var i = Math.min(Math.floor(Math.log(n) / Math.log(1024)), units.length - 1);
    var value = n / Math.pow(1024, i);
    return (i === 0 ? value : value.toFixed(1)) + ' ' + units[i];
  }

  /**
   * Clamp upload chunk size field to PHP upload_max_filesize / post_max_size (see PhpUploadLimits).
   */
  backupridgeAdmin.Settings.applyUploadChunkLimitUI = function() {
    var input = document.getElementById('backupridge-upload-chunk-size');
    if (!input || typeof backupridgeAdmin === 'undefined' || !backupridgeAdmin.uploadImportChunkLimits) {
      return;
    }
    var cap = parseInt(backupridgeAdmin.uploadImportChunkLimits.effective_max_chunk_mb, 10);
    if (!(cap > 0)) {
      return;
    }
    var maxAttr = Math.min(100, cap);
    input.setAttribute('max', String(maxAttr));
    var v = parseInt(input.value, 10);
    if (v > maxAttr) {
      input.value = String(maxAttr);
    }
  };

  /**
   * Load SHOW TABLES names for the table exclusions field (Settings → Database).
   *
   * @return {void}
   */
  backupridgeAdmin.Settings.initDbTableExclusionHelper = function() {
    var btn = document.getElementById('backupridge-list-db-tables-btn');
    var wrap = document.getElementById('backupridge-db-tables-list-wrap');
    var listEl = document.getElementById('backupridge-db-tables-list');
    var input = document.getElementById('backupridge-db-table-exclusions');
    if (!btn || !wrap || !listEl || !input) {
      return;
    }
    var i18n = (typeof backupridgeAdmin !== 'undefined' && backupridgeAdmin.i18n) ? backupridgeAdmin.i18n : {};
    btn.addEventListener('click', function() {
      if (!backupridgeAdmin.Core || !backupridgeAdmin.Core.ajax) {
        return;
      }
      btn.disabled = true;
      listEl.textContent = '';
      var loadingP = document.createElement('p');
      loadingP.className = 'backupridge-form-group__help';
      loadingP.textContent = i18n.loading ? i18n.loading : settingsTr('loading', 'Loading...');
      listEl.appendChild(loadingP);
      wrap.style.display = '';
      backupridgeAdmin.Core.ajax('backupridge_list_db_tables', {}, function(res) {
        btn.disabled = false;
        listEl.textContent = '';
        if (!res || !res.success || !res.data || !Array.isArray(res.data.tables)) {
          var errMsg = (res && res.data && typeof res.data.message === 'string') ? res.data.message : (i18n.dbTablesLoadFailed ? i18n.dbTablesLoadFailed : 'Could not load table list.');
          var errP = document.createElement('p');
          errP.className = 'backupridge-form-group__help backupridge-form-group__help--error';
          errP.textContent = errMsg;
          listEl.appendChild(errP);
          return;
        }
        var tables = res.data.tables;
        var totalTables = typeof res.data.total_tables === 'number' ? res.data.total_tables : tables.length;
        tables.forEach(function(tbl) {
          var chip = document.createElement('button');
          chip.type = 'button';
          chip.className = 'backupridge-btn backupridge-btn--secondary backupridge-btn--sm backupridge-db-table-chip';
          var addPrefix = i18n.dbTableAddToExclusions ? i18n.dbTableAddToExclusions : 'Add to exclusions';
          chip.setAttribute('aria-label', addPrefix + ': ' + tbl);
          chip.textContent = tbl;
          chip.addEventListener('click', function() {
            var cur = input.value.trim();
            var parts = cur ? cur.split(',').map(function(s) { return s.trim(); }).filter(function(s) { return s.length > 0; }) : [];
            var i;
            for (i = 0; i < parts.length; i++) {
              if (parts[i] === tbl) {
                return;
              }
            }
            parts.push(tbl);
            input.value = parts.join(',');
            input.dispatchEvent(new Event('input', { bubbles: true }));
            input.dispatchEvent(new Event('change', { bubbles: true }));
          });
          listEl.appendChild(chip);
        });
        if (totalTables > tables.length && i18n.dbTablesListingPartial) {
          var note = document.createElement('p');
          note.className = 'backupridge-form-group__help backupridge-text-secondary backupridge-mt-sm backupridge-mb-0';
          note.textContent = i18n.dbTablesListingPartial
            .replace('%1$d', String(tables.length))
            .replace('%2$d', String(totalTables));
          listEl.appendChild(note);
        }
      });
    });
  };

  /**
   * Initialize settings page
   */
  backupridgeAdmin.Settings.init = function() {
    if (backupridgeAdmin.State) {
      backupridgeAdmin.State.settingsFormSnapshotReady = false;
    }
    this.bindEvents();
    this.initCollapsibles();
    this.initDbTableExclusionHelper();
    this.injectScheduleStorageCheckboxes();
    this.populateFormFromSettings();
    this.applyUploadChunkLimitUI();
    this.initTimePicker();
    this.initScheduleTimingUI();
    this.initFilenamePrefixUI();
    this.initCompressionLevelDisplay();
    this.updateNextRunDisplay();
    this.initAdvancedSchedules();
    this.initWebhooksUI();
    this.initLicenseGatedToggles();
    this.initIncrementalScheduleWarning();
    // Snapshot form after populate so dirty check only triggers on real changes.
    const form = document.getElementById('backupridge-settings-form');
    if (form && backupridgeAdmin.Forms && typeof backupridgeAdmin.Forms.storeInitialValues === 'function') {
      backupridgeAdmin.Forms.storeInitialValues(form);
      if (backupridgeAdmin.State) {
        backupridgeAdmin.State.settingsFormSnapshotReady = true;
      }
    }
    this.clearSettingsDirtyVisualState();
    this.bindUnsavedChangesModal();
    this.bindBeforeUnloadWarning();
    this.initSettingsSearch();
    this.initWebhookToggle();
    this.initDeleteRemoteOnUninstallToggle();
    this.initEncryptionKeyImport();
    this.initSettingsKeyboardSave();
  };

  /**
   * Ctrl/Cmd+S saves settings when the form has unsaved changes (not while typing is skipped by Core guard).
   */
  backupridgeAdmin.Settings.initSettingsKeyboardSave = function() {
    if (backupridgeAdmin.Settings._keyboardSaveShortcutBound) {
      return;
    }
    var form = document.getElementById('backupridge-settings-form');
    if (!form) {
      return;
    }
    backupridgeAdmin.Settings._keyboardSaveShortcutBound = true;
    document.addEventListener('keydown', function(e) {
      if (!e.ctrlKey && !e.metaKey) {
        return;
      }
      if ('s' !== e.key && 'S' !== e.key) {
        return;
      }
      if (!backupridgeAdmin.Core || typeof backupridgeAdmin.Core.isShortcutTargetTypingContext !== 'function') {
        return;
      }
      if (backupridgeAdmin.Core.isShortcutTargetTypingContext(e.target)) {
        return;
      }
      e.preventDefault();
      if (!backupridgeAdmin.State || !backupridgeAdmin.State.settingsDirty) {
        return;
      }
      backupridgeAdmin.Settings.handleSave();
    });
  };

  /**
   * Human-readable label for ZIP compression level (0–9).
   *
   * @param {string|number} level Slider value.
   * @return {string}
   */
  backupridgeAdmin.Settings.getCompressionLevelDescription = function(level) {
    var n = parseInt(String(level), 10);
    if (isNaN(n)) {
      n = 0;
    }
    var i18n = (window.backupridgeAdmin && window.backupridgeAdmin.i18n) ? window.backupridgeAdmin.i18n : {};
    function tr(key, fallback) {
      return i18n[key] || fallback;
    }
    if (0 === n) {
      return tr('compression_level_none', 'None (store only)');
    }
    if (n <= 3) {
      return tr('compression_level_fast', 'Fast');
    }
    if (n <= 6) {
      return tr('compression_level_balanced', 'Balanced');
    }
    if (n <= 8) {
      return tr('compression_level_high', 'High');
    }
    return tr('compression_level_maximum', 'Maximum');
  };

  /**
   * Keep compression value text synced with range input.
   */
  backupridgeAdmin.Settings.initCompressionLevelDisplay = function() {
    var slider = document.getElementById('backupridge-compression-level');
    var valueEl = document.getElementById('backupridge-compression-level-value');
    var descEl = document.getElementById('backupridge-compression-level-desc');
    if (!slider || !valueEl) {
      return;
    }
    var sync = function() {
      var v = String(slider.value || '0');
      valueEl.textContent = v;
      if (descEl) {
        descEl.textContent = ' \u2014 ' + backupridgeAdmin.Settings.getCompressionLevelDescription(v);
      }
    };
    sync();
    slider.addEventListener('input', sync);
    slider.addEventListener('change', sync);
  };

  /**
   * Show or hide the webhook URL field based on the webhook toggle state.
   */
  backupridgeAdmin.Settings.syncWebhookToggle = function() {
    var toggle = document.getElementById('backupridge-webhook-enabled');
    var group = document.getElementById('backupridge-webhook-url-group');
    if (!toggle || !group) return;
    var enabled = toggle.checked;
    group.style.display = enabled ? '' : 'none';
  };

  /**
   * Show or hide the "also delete remote backups" toggle based on whether
   * "Delete all data on uninstall" is enabled -- the remote-deletion setting is only
   * meaningful (and only takes effect) when the parent flag is also on (#826).
   */
  backupridgeAdmin.Settings.syncDeleteRemoteOnUninstallToggle = function() {
    var parent = document.getElementById('backupridge-delete-on-uninstall');
    var group = document.getElementById('backupridge-delete-remote-on-uninstall-group');
    if (!parent || !group) return;
    group.style.display = parent.checked ? '' : 'none';
  };

  /**
   * Bind the delete-on-uninstall toggle so the nested remote-deletion toggle's
   * visibility stays in sync as the parent changes.
   */
  backupridgeAdmin.Settings.initDeleteRemoteOnUninstallToggle = function() {
    var parent = document.getElementById('backupridge-delete-on-uninstall');
    if (!parent) return;
    var self = this;
    parent.addEventListener('change', function() {
      self.syncDeleteRemoteOnUninstallToggle();
    });
  };

  /**
   * Bind webhook toggle change event.
   */
  backupridgeAdmin.Settings.initWebhookToggle = function() {
    var toggle = document.getElementById('backupridge-webhook-enabled');
    if (!toggle) return;
    this.syncWebhookToggle();
    var self = this;
    toggle.addEventListener('change', function() {
      self.syncWebhookToggle();
    });
  };

  /**
   * Encryption key import (#775): reveal the paste-key row, and send it to
   * backupridge_import_encryption_key on submit.
   */
  backupridgeAdmin.Settings.initEncryptionKeyImport = function() {
    var showBtn = document.getElementById('backupridge-show-import-encryption-key-btn');
    var row = document.getElementById('backupridge-import-encryption-key-row');
    if (showBtn && row && showBtn.getAttribute('data-bound') !== '1') {
      showBtn.setAttribute('data-bound', '1');
      showBtn.addEventListener('click', function() {
        row.style.display = row.style.display === 'none' ? '' : 'none';
      });
    }

    var importBtn = document.getElementById('backupridge-import-encryption-key-btn');
    var input = document.getElementById('backupridge-import-encryption-key-input');
    var statusEl = document.getElementById('backupridge-import-encryption-key-status');
    if (!importBtn || !input || importBtn.getAttribute('data-bound') === '1') {
      return;
    }
    importBtn.setAttribute('data-bound', '1');
    importBtn.addEventListener('click', function() {
      var key = input.value.trim();
      if (!key) {
        return;
      }
      importBtn.disabled = true;
      if (statusEl) statusEl.textContent = '';
      backupridgeAdmin.Core.ajax('backupridge_import_encryption_key', { key: key }, function(response) {
        importBtn.disabled = false;
        var message = response && response.data && response.data.message
          ? response.data.message
          : (response && response.success ? 'Done.' : 'Import failed.');
        if (statusEl) statusEl.textContent = message;
        if (response && response.success) {
          input.value = '';
        }
      });
    });
  };

  /**
   * Cache of the last-loaded advanced schedules list, keyed by schedule ID (see loadSchedules).
   */
  backupridgeAdmin.Settings._schedulesCache = {};

  /**
   * Whether any enabled schedule explicitly overrides incremental_enabled to false, i.e. runs
   * full backups on its own regardless of the global incremental toggle.
   *
   * @param {Object} schedules Schedules keyed by ID, as returned by backupridge_list_schedules.
   * @return {boolean}
   */
  backupridgeAdmin.Settings.hasFullBackupSchedule = function(schedules) {
    return Object.keys(schedules || {}).some(function(id) {
      var s = schedules[id];
      return !!(s && s.enabled && s.settings_override && s.settings_override.incremental_enabled === false);
    });
  };

  /**
   * Show a warning when incremental backups are enabled without any mechanism that guarantees
   * a full backup: automatic re-baselining is off (max generations = 0) and no schedule runs
   * full backups on its own (#331).
   */
  backupridgeAdmin.Settings.updateIncrementalScheduleWarning = function() {
    var warningEl = document.getElementById('backupridge-incremental-no-full-schedule-warning');
    if (!warningEl) return;
    var enabledEl = document.getElementById('backupridge-incremental-enabled');
    var maxGenEl = document.getElementById('backupridge-incremental-max-generations');
    var incrementalEnabled = !!(enabledEl && enabledEl.checked);
    var maxGenerations = maxGenEl ? parseInt(maxGenEl.value, 10) || 0 : 0;
    var atRisk = incrementalEnabled
      && maxGenerations <= 0
      && !backupridgeAdmin.Settings.hasFullBackupSchedule(backupridgeAdmin.Settings._schedulesCache);
    warningEl.style.display = atRisk ? '' : 'none';
  };

  /**
   * Bind change listeners that recompute the incremental/full-schedule warning (#331).
   */
  backupridgeAdmin.Settings.initIncrementalScheduleWarning = function() {
    var enabledEl = document.getElementById('backupridge-incremental-enabled');
    var maxGenEl = document.getElementById('backupridge-incremental-max-generations');
    if (!enabledEl && !maxGenEl) return;
    var update = backupridgeAdmin.Settings.updateIncrementalScheduleWarning;
    if (enabledEl) enabledEl.addEventListener('change', update);
    if (maxGenEl) maxGenEl.addEventListener('input', update);
    update();
  };

  /**
   * Inject checkboxes for configured storage providers into Schedule "Storage:" fieldset.
   */
  backupridgeAdmin.Settings.injectScheduleStorageCheckboxes = function() {
    const form = document.getElementById('backupridge-settings-form');
    if (!form || typeof backupridgeAdmin === 'undefined' || !backupridgeAdmin.settings || !backupridgeAdmin.settings.storage_providers) return;

    const localInput = form.querySelector('input[name="schedule_storage[]"][value="local"]');
    if (!localInput || !localInput.closest('.backupridge-checkbox-group')) return;

    const group = localInput.closest('.backupridge-checkbox-group');
    Object.keys(backupridgeAdmin.settings.storage_providers).forEach(function(providerId) {
      if (providerId === 'local') return;
      var provider = backupridgeAdmin.settings.storage_providers[providerId];
      var name = (provider && provider.name) ? provider.name : providerId;
      var provStatus = provider ? provider.status : '';
      var isUnavailable = provStatus === 'unavailable' || provStatus === 'key_mismatch';
      var label = document.createElement('label');
      label.className = 'backupridge-checkbox' + (isUnavailable ? ' backupridge-checkbox--disabled' : '');
      var input = document.createElement('input');
      input.type = 'checkbox';
      input.name = 'schedule_storage[]';
      input.value = providerId;
      if (isUnavailable) {
        input.disabled = true;
        input.title = provStatus === 'key_mismatch'
          ? settingsTr('providerKeyMismatchHint', 'Encryption key mismatch — re-enter credentials to re-enable')
          : settingsTr('providerUnavailableHint', 'Unavailable — test connection to re-enable');
      }
      var span = document.createElement('span');
      span.textContent = name;
      if (isUnavailable) {
        var badgeText = provStatus === 'key_mismatch'
          ? escapeHtmlCell(settingsTr('providerKeyMismatchBadge', 'Key mismatch'))
          : escapeHtmlCell(settingsTr('providerUnavailableBadge', 'Unavailable'));
        span.innerHTML += ' <span class="backupridge-badge backupridge-badge--error backupridge-badge--inline">' + badgeText + '</span>';
      }
      label.appendChild(input);
      label.appendChild(span);
      group.appendChild(label);
    });
  };

  /** Debounce timer for free-tier filename prefix preview. */
  var backupridgeFilenamePrefixPreviewDebounce = null;

  /**
   */
  backupridgeAdmin.Settings.initFilenamePrefixUI = function() {
    var wrap = document.getElementById('backupridge-filename-prefix-setting');
    var select = document.getElementById('backupridge-filename-prefix');
    var previewEl = document.getElementById('backupridge-filename-prefix-preview');
    if (!wrap || !select || !previewEl) {
      return;
    }
    var schedule = function() {
      if (backupridgeFilenamePrefixPreviewDebounce) {
        clearTimeout(backupridgeFilenamePrefixPreviewDebounce);
      }
      backupridgeFilenamePrefixPreviewDebounce = setTimeout(function() {
        backupridgeFilenamePrefixPreviewDebounce = null;
        backupridgeAdmin.Settings.updateFilenamePrefixPreview();
      }, 300);
    };
    select.addEventListener('change', schedule);
    schedule();
  };

  /**
   */
  backupridgeAdmin.Settings.updateFilenamePrefixPreview = function() {
    var select = document.getElementById('backupridge-filename-prefix');
    var previewEl = document.getElementById('backupridge-filename-prefix-preview');
    if (!select || !previewEl) return;
    var key = select.value || 'backupridge';
    if (!window.backupridgeAdmin || !backupridgeAdmin.Core || typeof backupridgeAdmin.Core.ajax !== 'function') {
      previewEl.textContent = '';
      return;
    }
    backupridgeAdmin.Core.ajax('backupridge_preview_filename_prefix', { prefix_key: key }, function(response) {
      if (response.success && response.data && response.data.preview) {
        previewEl.textContent = response.data.preview;
      } else {
        previewEl.textContent = '';
      }
    });
  };

  /**
   * Populate form fields from backupridgeAdmin.settings (backend data).
   */
  backupridgeAdmin.Settings.populateFormFromSettings = function() {
    if (!window.backupridgeAdmin || !window.backupridgeAdmin.settings) return;
    var s = window.backupridgeAdmin.settings;

    var el;
    if (s.schedule_enabled !== undefined) {
      el = document.getElementById('backupridge-schedule-enabled');
      if (el) el.checked = !!s.schedule_enabled;
    }
    if (s.schedule_frequency) {
      el = document.getElementById('backupridge-schedule-frequency');
      if (el) el.value = s.schedule_frequency;
    }
    if (s.schedule_timing_mode) {
      el = document.getElementById('backupridge-schedule-timing-cron');
      if (el) el.checked = s.schedule_timing_mode === 'cron';
      el = document.getElementById('backupridge-schedule-timing-preset');
      if (el) el.checked = s.schedule_timing_mode !== 'cron';
    }
    if (s.schedule_cron_expression !== undefined) {
      el = document.getElementById('backupridge-schedule-cron-expression');
      if (el) el.value = s.schedule_cron_expression || '';
    }
    if (s.schedule_weekday !== undefined) {
      el = document.getElementById('backupridge-schedule-weekday');
      if (el) el.value = String(s.schedule_weekday);
    }
    if (s.schedule_month_day !== undefined) {
      el = document.getElementById('backupridge-schedule-month-day');
      if (el) el.value = String(s.schedule_month_day);
    }
    if (backupridgeAdmin.Settings.syncScheduleTimingUI) {
      backupridgeAdmin.Settings.syncScheduleTimingUI();
    }
    if (s.schedule_backup_type) {
      el = document.querySelector('input[name="schedule_backup_type"][value="' + s.schedule_backup_type + '"]');
      if (el) el.checked = true;
    }
    if (s.schedule_time_format !== undefined) {
      var r24 = document.getElementById('backupridge-schedule-time-format-24h');
      var r12fmt = document.getElementById('backupridge-schedule-time-format-12h');
      if (r24 && r12fmt) {
        if ('12h' === s.schedule_time_format) {
          r12fmt.checked = true;
          r24.checked = false;
        } else {
          r24.checked = true;
          r12fmt.checked = false;
        }
      }
    }
    if (s.schedule_start_time !== undefined) {
      el = document.getElementById('backupridge-schedule-start-time');
      if (el) {
        el.value = backupridgeAdmin.Settings.normalizeScheduleTimeValue(s.schedule_start_time || '00:00');
      }
    }
    if (s.schedule_storage && Array.isArray(s.schedule_storage)) {
      var formEl = document.getElementById('backupridge-settings-form');
      if (formEl) {
        formEl.querySelectorAll('input[name="schedule_storage[]"]').forEach(function(inp) {
          inp.checked = s.schedule_storage.indexOf(inp.value) !== -1;
        });
      }
    }
    if (s.components && typeof s.components === 'object') {
      formEl = document.getElementById('backupridge-settings-form');
      if (formEl) {
        formEl.querySelectorAll('input[name="components[]"]').forEach(function(inp) {
          var v = inp.value;
          var on = !!s.components[v];
          if (!on && v === 'wp_content_other') {
            on = !!s.components.other;
          }
          if (!on && v === 'wp_core') {
            on = !!s.components.core;
          }
          inp.checked = on;
        });
      }
    }
    if (s.custom_exclusion_patterns !== undefined) {
      el = document.getElementById('backupridge-custom-exclusions');
      if (el) el.value = typeof s.custom_exclusion_patterns === 'string' ? s.custom_exclusion_patterns : (Array.isArray(s.custom_exclusion_patterns) ? s.custom_exclusion_patterns.join('\n') : '');
    }
    if (s.exclude_files_larger_than_mb !== undefined) {
      el = document.getElementById('backupridge-exclude-large-files');
      if (el) el.value = String(s.exclude_files_larger_than_mb);
    }
    if (s.skip_compression_extensions !== undefined) {
      el = document.getElementById('backupridge-skip-compression');
      if (el) el.value = s.skip_compression_extensions || '';
    }
    if (s.db_method !== undefined) {
      el = document.getElementById('backupridge-db-method');
      if (el) el.value = s.db_method;
    }
    if (s.incremental_enabled !== undefined) {
      el = document.getElementById('backupridge-incremental-enabled');
      if (el) el.checked = !!s.incremental_enabled;
    }
    if (s.incremental_max_generations !== undefined) {
      el = document.getElementById('backupridge-incremental-max-generations');
      if (el) el.value = String(s.incremental_max_generations);
    }
    if (s.encrypt_archive !== undefined) {
      el = document.getElementById('backupridge-encrypt-archive');
      if (el) el.checked = !!s.encrypt_archive;
    }
    if (s.local_backup_subdirectory !== undefined) {
      el = document.getElementById('backupridge-local-backup-subdirectory');
      if (el) el.value = s.local_backup_subdirectory || '';
    }
    if (s.filename_prefix !== undefined) {
      el = document.getElementById('backupridge-filename-prefix');
      if (el) {
        el.value = s.filename_prefix || 'backupridge';
        if (backupridgeAdmin.Settings.updateFilenamePrefixPreview) {
          backupridgeAdmin.Settings.updateFilenamePrefixPreview();
        }
      }
    }
    if (s.archive_max_size_mb !== undefined) {
      el = document.getElementById('backupridge-archive-max-size');
      if (el) el.value = String(s.archive_max_size_mb);
    }
    if (s.compression_level !== undefined) {
      el = document.getElementById('backupridge-compression-level');
      if (el) {
        el.value = String(s.compression_level);
        var compressionValue = document.getElementById('backupridge-compression-level-value');
        if (compressionValue) {
          compressionValue.textContent = String(s.compression_level);
        }
      }
    }
    if (s.retention_count !== undefined) {
      el = document.getElementById('backupridge-retention-count');
      if (el) el.value = String(s.retention_count);
    }
    if (s.log_retention_days !== undefined) {
      el = document.getElementById('backupridge-log-retention');
      if (el) el.value = String(s.log_retention_days);
    }
    if (s.notification_email !== undefined) {
      el = document.getElementById('backupridge-notification-email');
      if (el) el.value = s.notification_email || '';
    }
    if (s.pre_update_snapshot_enabled !== undefined) {
      el = document.getElementById('backupridge-pre-update-snapshot-enabled');
      if (el) el.checked = !!s.pre_update_snapshot_enabled;
    }
    if (s.pre_update_snapshot_include_database !== undefined) {
      el = document.getElementById('backupridge-pre-update-snapshot-include-database');
      if (el) el.checked = !!s.pre_update_snapshot_include_database;
    }
    if (s.pre_update_snapshot_protect_themes_core !== undefined) {
      el = document.getElementById('backupridge-pre-update-snapshot-protect-themes-core');
      if (el) el.checked = !!s.pre_update_snapshot_protect_themes_core;
    }
    if (s.self_healing_enabled !== undefined) {
      el = document.getElementById('backupridge-self-healing-enabled');
      if (el) el.checked = !!s.self_healing_enabled;
    }
    if (s.self_healing_loopback_enabled !== undefined) {
      el = document.getElementById('backupridge-self-healing-loopback-enabled');
      if (el) el.checked = !!s.self_healing_loopback_enabled;
    }
    if (s.self_healing_sentinel_enabled !== undefined) {
      el = document.getElementById('backupridge-self-healing-sentinel-enabled');
      if (el) el.checked = !!s.self_healing_sentinel_enabled;
    }
    if (s.self_healing_dropin_enabled !== undefined) {
      el = document.getElementById('backupridge-self-healing-dropin-enabled');
      if (el) el.checked = !!s.self_healing_dropin_enabled;
    }
    if (s.email_on_success !== undefined) {
      el = document.getElementById('backupridge-email-on-success');
      if (el) el.checked = !!s.email_on_success;
    }
    if (s.email_on_failure !== undefined) {
      el = document.getElementById('backupridge-email-on-failure');
      if (el) el.checked = !!s.email_on_failure;
    }
    if (s.webhook_enabled !== undefined) {
      el = document.getElementById('backupridge-webhook-enabled');
      if (el) el.checked = !!s.webhook_enabled;
    }
    if (s.webhook_on_success !== undefined) {
      el = document.getElementById('backupridge-webhook-on-success');
      if (el) el.checked = !!s.webhook_on_success;
    }
    if (s.webhook_on_failure !== undefined) {
      el = document.getElementById('backupridge-webhook-on-failure');
      if (el) el.checked = !!s.webhook_on_failure;
    }
    if (s.webhook_url !== undefined) {
      el = document.getElementById('backupridge-webhook-url');
      if (el) el.value = s.webhook_url || '';
    }
    if (s.webhook_format !== undefined) {
      el = document.getElementById('backupridge-webhook-format');
      if (el) el.value = s.webhook_format || 'generic';
    }
    backupridgeAdmin.Settings.syncWebhookToggle();
    if (s.db_chunk_size !== undefined) {
      el = document.getElementById('backupridge-db-chunk-size');
      if (el) el.value = String(s.db_chunk_size);
    }
    if (s.db_insert_buffer_kb !== undefined) {
      el = document.getElementById('backupridge-db-insert-buffer');
      if (el) el.value = String(s.db_insert_buffer_kb);
    }
    if (s.db_table_exclusions !== undefined) {
      el = document.getElementById('backupridge-db-table-exclusions');
      if (el) el.value = s.db_table_exclusions || '';
    }
    if (s.file_batch_size !== undefined) {
      el = document.getElementById('backupridge-file-batch-size');
      if (el) el.value = String(s.file_batch_size);
    }
    if (s.backup_intensity !== undefined) {
      el = document.getElementById('backupridge-backup-intensity');
      if (el) el.value = s.backup_intensity || 'unrestricted';
    }
    if (s.resumption_slice_seconds !== undefined) {
      el = document.getElementById('backupridge-resumption-slice-seconds');
      if (el) el.value = String(s.resumption_slice_seconds);
    }
    if (s.resume_interval_initial !== undefined) {
      el = document.getElementById('backupridge-resume-interval-initial');
      if (el) el.value = String(s.resume_interval_initial);
    }
    if (s.resume_interval_min !== undefined) {
      el = document.getElementById('backupridge-resume-interval-min');
      if (el) el.value = String(s.resume_interval_min);
    }
    if (s.resume_interval_max !== undefined) {
      el = document.getElementById('backupridge-resume-interval-max');
      if (el) el.value = String(s.resume_interval_max);
    }
    if (s.resume_max_attempts !== undefined) {
      el = document.getElementById('backupridge-resume-max-attempts');
      if (el) el.value = String(s.resume_max_attempts);
    }
    if (s.overlap_detection_window !== undefined) {
      el = document.getElementById('backupridge-overlap-window');
      if (el) el.value = String(s.overlap_detection_window);
    }
    if (s.stale_job_threshold !== undefined) {
      el = document.getElementById('backupridge-stale-job-threshold');
      if (el) el.value = String(s.stale_job_threshold);
    }
    if (s.upload_chunk_size_mb !== undefined) {
      el = document.getElementById('backupridge-upload-chunk-size');
      if (el) el.value = String(s.upload_chunk_size_mb);
    }
    if (s.upload_max_retries !== undefined) {
      el = document.getElementById('backupridge-upload-max-retries');
      if (el) el.value = String(s.upload_max_retries);
    }
    if (s.upload_retry_delay !== undefined) {
      el = document.getElementById('backupridge-upload-retry-delay');
      if (el) el.value = String(s.upload_retry_delay);
    }
    if (s.provider_upload_max_retries !== undefined) {
      el = document.getElementById('backupridge-provider-upload-max-retries');
      if (el) el.value = String(s.provider_upload_max_retries);
    }
    if (s.provider_upload_retry_delay !== undefined) {
      el = document.getElementById('backupridge-provider-upload-retry-delay');
      if (el) el.value = String(s.provider_upload_retry_delay);
    }
    if (s.parallel_uploads !== undefined) {
      el = document.getElementById('backupridge-parallel-uploads');
      if (el) el.checked = !!s.parallel_uploads;
    }
    if (s.parallel_upload_max !== undefined) {
      el = document.getElementById('backupridge-parallel-upload-max');
      if (el) el.value = String(s.parallel_upload_max);
    }
    if (s.upload_delete_local !== undefined) {
      el = document.getElementById('backupridge-upload-delete-local');
      if (el) el.checked = !!s.upload_delete_local;
    }
    if (s.rolling_upload_enabled !== undefined) {
      el = document.getElementById('backupridge-rolling-upload-enabled');
      if (el) el.checked = !!s.rolling_upload_enabled;
    }
    if (s.performance_preset !== undefined) {
      var presetSelect = document.getElementById('backupridge-performance-preset');
      if (presetSelect) {
        presetSelect.value = s.performance_preset || '';
      }
      backupridgeAdmin.Settings.setPerformancePresetValue(s.performance_preset || '');
      backupridgeAdmin.Settings.updatePresetDescription(s.performance_preset || '', null);
    }
    if (s.delete_data_on_uninstall !== undefined) {
      el = document.getElementById('backupridge-delete-on-uninstall');
      if (el) el.checked = !!s.delete_data_on_uninstall;
    }
    if (s.delete_remote_backups_on_uninstall !== undefined) {
      el = document.getElementById('backupridge-delete-remote-on-uninstall');
      if (el) el.checked = !!s.delete_remote_backups_on_uninstall;
    }
    backupridgeAdmin.Settings.syncDeleteRemoteOnUninstallToggle();
    if (s.download_rate_limit_kbs !== undefined) {
      el = document.getElementById('backupridge-download-rate-limit');
      if (el) el.value = String(s.download_rate_limit_kbs);
    }
    backupridgeAdmin.Settings.updatePerformancePresetBadge();
  };

  /**
   * Map preset setting keys to form element IDs (same as populateFormFromSettings).
   */
  backupridgeAdmin.Settings.presetKeyToId = {
    archive_max_size_mb: 'backupridge-archive-max-size',
    db_chunk_size: 'backupridge-db-chunk-size',
    db_insert_buffer_kb: 'backupridge-db-insert-buffer',
    file_batch_size: 'backupridge-file-batch-size',
    backup_intensity: 'backupridge-backup-intensity',
    resumption_slice_seconds: 'backupridge-resumption-slice-seconds',
    resume_interval_initial: 'backupridge-resume-interval-initial',
    resume_interval_min: 'backupridge-resume-interval-min',
    resume_interval_max: 'backupridge-resume-interval-max',
    resume_max_attempts: 'backupridge-resume-max-attempts',
    upload_chunk_size_mb: 'backupridge-upload-chunk-size',
    compression_level: 'backupridge-compression-level'
  };

  /**
   * Update persisted performance preset value (hidden field).
   *
   * @param {string} key Preset key.
   */
  backupridgeAdmin.Settings.setPerformancePresetValue = function(key) {
    var hidden = document.getElementById('backupridge-performance-preset-value');
    if (hidden) {
      hidden.value = key || '';
      hidden.dispatchEvent(new Event('input', { bubbles: true }));
    }
    backupridgeAdmin.Settings.updatePerformancePresetBadge();
  };

  /**
   * Human label for a performance preset key (matches select option text).
   *
   * @param {string} key Preset value.
   * @return {string} Label.
   */
  backupridgeAdmin.Settings.getPerformancePresetLabel = function(key) {
    if (!key) {
      return '';
    }
    var sel = document.getElementById('backupridge-performance-preset');
    if (!sel) {
      return key;
    }
    var opts = sel.querySelectorAll('option');
    var i;
    for (i = 0; i < opts.length; i++) {
      if (opts[i].value === key) {
        return (opts[i].textContent || '').trim();
      }
    }
    return key;
  };

  /**
   * Show or hide the "Currently using: …" preset badge (UX 2.6.2).
   *
   * @return {void}
   */
  backupridgeAdmin.Settings.updatePerformancePresetBadge = function() {
    var el = document.getElementById('backupridge-performance-preset-active');
    if (!el) {
      return;
    }
    var hidden = document.getElementById('backupridge-performance-preset-value');
    var presetKey = hidden && hidden.value ? hidden.value : '';
    if (!presetKey) {
      el.textContent = '';
      el.setAttribute('hidden', 'hidden');
      return;
    }
    var label = backupridgeAdmin.Settings.getPerformancePresetLabel(presetKey);
    var prefix = (window.backupridgeAdmin && window.backupridgeAdmin.i18n && window.backupridgeAdmin.i18n.performancePresetActivePrefix)
      ? window.backupridgeAdmin.i18n.performancePresetActivePrefix
      : 'Currently using:';
    el.textContent = prefix + ' ' + label;
    el.removeAttribute('hidden');
  };

  /**
   * Append one exclusion pattern line if not already present (UX 2.3.2 presets).
   *
   * @param {string} pattern PCRE line to add.
   * @return {void}
   */
  backupridgeAdmin.Settings.appendExclusionPatternLine = function(pattern) {
    var ta = document.getElementById('backupridge-custom-exclusions');
    if (!ta || !pattern) {
      return;
    }
    var p = String(pattern).trim();
    if (!p) {
      return;
    }
    var raw = ta.value.split(/\r?\n/);
    var i;
    var lines = [];
    for (i = 0; i < raw.length; i++) {
      lines.push(String(raw[i]).trim());
    }
    for (i = 0; i < lines.length; i++) {
      if (lines[i] === p) {
        return;
      }
    }
    ta.value = ta.value.replace(/\s*$/, '') + (ta.value.trim() ? '\n' : '') + p;
    ta.dispatchEvent(new Event('input', { bubbles: true }));
    if (this.handleFormChange) {
      this.handleFormChange();
    }
  };

  /**
   * Update preset description help text.
   *
   * @param {string} key Preset key.
   * @param {string|null} recommendedPreset Optional baseline preset from auto-detect.
   */
  backupridgeAdmin.Settings.updatePresetDescription = function(key, recommendedPreset) {
    var descEl = document.getElementById('backupridge-preset-description');
    if (!descEl) return;

    if (!key) {
      descEl.textContent = settingsTr('performancePresetIntro', 'Apply a preset to fill the performance-related fields below. You can then adjust and save.');
      return;
    }

    if (key === 'auto_detect') {
      var base = '';
      if (recommendedPreset && window.backupridgeAdmin && window.backupridgeAdmin.presets && window.backupridgeAdmin.presets[recommendedPreset]) {
        base = window.backupridgeAdmin.presets[recommendedPreset].label || recommendedPreset;
      }
      descEl.textContent = base
        ? settingsTrFmt('performancePresetAutoDetectWithBaseline', 'Auto-detect applied (baseline: %s). Review and save.', base)
        : settingsTr('performancePresetAutoDetectSimple', 'Auto-detect applied. Review and save.');
      return;
    }

    if (window.backupridgeAdmin && window.backupridgeAdmin.presets && window.backupridgeAdmin.presets[key] && window.backupridgeAdmin.presets[key].description) {
      descEl.textContent = window.backupridgeAdmin.presets[key].description;
      return;
    }
  };

  /**
   * Apply a performance preset to the form (fills performance-related fields only).
   *
   * @param {Object} settings Preset settings object (key => value).
   */
  backupridgeAdmin.Settings.applyPresetToForm = function(settings) {
    var map = this.presetKeyToId;
    var key;
    for (key in settings) {
      if (Object.prototype.hasOwnProperty.call(settings, key) && map[key]) {
        var el = document.getElementById(map[key]);
        if (el) {
          el.value = String(settings[key]);
          el.dispatchEvent(new Event('input', { bubbles: true }));
        }
      }
    }
  };

  /**
   * Handle performance preset dropdown change: apply preset and update description.
   */
  backupridgeAdmin.Settings.handlePresetChange = function() {
    var select = document.getElementById('backupridge-performance-preset');
    if (!select || !window.backupridgeAdmin || !window.backupridgeAdmin.presets) return;
    var key = select.value;
    if (!key) return;
    if (key === 'auto_detect') {
      // Auto-detect is applied via the button; keep selection and persist value.
      this.setPerformancePresetValue('auto_detect');
      this.updatePresetDescription('auto_detect', null);
      this.handleFormChange();
      return;
    }
    var preset = window.backupridgeAdmin.presets[key];
    if (!preset || !preset.settings) return;
    this.applyPresetToForm(preset.settings);
    this.setPerformancePresetValue(key);
    this.updatePresetDescription(key, null);
    this.handleFormChange();
  };

  /**
   * Read the five GFS tier inputs' current (possibly unsaved) values.
   *
   * @since 1.35.0
   *
   * @return {{last:number, daily:number, weekly:number, monthly:number, yearly:number}}
   */
  backupridgeAdmin.Settings.readRetentionGfsSpec = function() {
    function readGfsTierInput(id) {
      var el = document.getElementById(id);
      var n = el ? parseInt(el.value, 10) : NaN;
      return isNaN(n) ? 0 : n;
    }
    return {
      last: readGfsTierInput('backupridge-retention-gfs-last'),
      daily: readGfsTierInput('backupridge-retention-gfs-daily'),
      weekly: readGfsTierInput('backupridge-retention-gfs-weekly'),
      monthly: readGfsTierInput('backupridge-retention-gfs-monthly'),
      yearly: readGfsTierInput('backupridge-retention-gfs-yearly')
    };
  };


  /**
   * Show the "Keep recent backups" or "Tiered retention (GFS)" controls to match the selected
   * retention_mode radio, and refresh the live summary when GFS becomes visible (#414).
   *
   * @since 1.35.0
   *
   * @return void
   */
  backupridgeAdmin.Settings.updateRetentionModeVisibility = function() {
    var gfsRadio = document.getElementById('backupridge-retention-mode-gfs');
    var countSetting = document.getElementById('backupridge-retention-count-setting');
    var gfsSetting = document.getElementById('backupridge-retention-gfs-setting');
    var isGfs = !!(gfsRadio && gfsRadio.checked);

    if (countSetting) countSetting.style.display = isGfs ? 'none' : '';
    if (gfsSetting) gfsSetting.style.display = isGfs ? '' : 'none';

    if (isGfs) {
      backupridgeAdmin.Settings.updateRetentionGfsSummary();
    }
  };

  /**
   * Render the retention_preview AJAX response as a kept/deleted table with a reclaimed-bytes
   * footer (#414).
   *
   * @since 1.35.0
   * @since 1.40.0 Accepts an optional containerId (#1090).
   *
   * @param {Object} data Response data: { runs, kept_count, deleted_count, reclaimed_bytes }.
   * @param {string} [containerId] Element id to render into. Defaults to the Preview button's
   *   own results panel; the save-time confirmation modal (#1090) passes its own container so
   *   the two renders never clobber each other.
   * @return void
   */
  /**
   * Prefix of the distinct reason label for a transitively-retained baseline (#416) -- must
   * match RetentionPreviewBuilder::REASON_PROTECTED_BASELINE_PREFIX exactly, since these reason
   * strings are shared, untranslated identifiers between PHP and this rendering.
   *
   * @since 1.36.0
   */
  var RETENTION_PROTECTED_BASELINE_PREFIX = 'Protected baseline (required by ';

  backupridgeAdmin.Settings.renderRetentionPreview = function(data, containerId) {
    var resultsEl = document.getElementById(containerId || 'backupridge-retention-preview-results');
    if (!resultsEl) return;

    var runs = (data && Array.isArray(data.runs)) ? data.runs : [];
    if (runs.length === 0) {
      resultsEl.innerHTML = '<p>' + escapeHtmlCell(settingsTr('retentionPreviewEmpty', 'No backup history yet -- nothing to preview.')) + '</p>';
      return;
    }

    var rowsHtml = runs.map(function(run) {
      var dateStr = run.date ? new Date(run.date * 1000).toLocaleString() : '';
      var sizeStr = formatRetentionBytes(run.size);
      var isDeleted = run.status === 'delete';
      var reason = run.reason || '';
      var isProtectedBaseline = reason.indexOf(RETENTION_PROTECTED_BASELINE_PREFIX) === 0;
      var dateCell = isDeleted ? '<s>' + escapeHtmlCell(dateStr) + '</s>' : escapeHtmlCell(dateStr);
      var reasonText = escapeHtmlCell(reason);
      var reasonCell = isDeleted
        ? reasonText
        : '<span class="backupridge-badge backupridge-badge--role' + (isProtectedBaseline ? ' backupridge-badge--protected-baseline' : '') + '">' + reasonText + '</span>';
      var rowClass = 'backupridge-retention-preview-row' +
        (isDeleted ? ' backupridge-retention-preview-row--deleted' : '') +
        (isProtectedBaseline ? ' backupridge-retention-preview-row--protected-baseline' : '');
      return '<tr class="' + rowClass + '">' +
        '<td>' + dateCell + '</td>' +
        '<td>' + escapeHtmlCell(sizeStr) + '</td>' +
        '<td>' + reasonCell + '</td>' +
        '</tr>';
    }).join('');

    var footer = settingsTrFmt(
      'retentionPreviewFooter',
      '%1$d kept, %2$d would be deleted -- reclaiming about %3$s.',
      data.kept_count || 0,
      data.deleted_count || 0,
      formatRetentionBytes(data.reclaimed_bytes || 0)
    );

    // Transitively-retained baselines (#416) are called out as an addendum, with their own
    // byte total, rather than folded into "kept" -- storage from these is a consequence of a
    // differential the policy chose to keep, not something the policy itself asked for.
    var protectedBaselineCount = data.protected_baseline_count || 0;
    if (protectedBaselineCount > 0) {
      footer += ' ' + settingsTrFmt(
        'retentionPreviewProtectedBaselineFooter',
        '%1$d additional baseline(s) retained (about %2$s) because a kept differential still depends on them.',
        protectedBaselineCount,
        formatRetentionBytes(data.protected_baseline_bytes || 0)
      );
    }

    resultsEl.innerHTML =
      '<table class="backupridge-table backupridge-retention-preview-table">' +
        '<thead><tr>' +
          '<th>' + escapeHtmlCell(settingsTr('retentionPreviewDate', 'Date')) + '</th>' +
          '<th>' + escapeHtmlCell(settingsTr('retentionPreviewSize', 'Size')) + '</th>' +
          '<th>' + escapeHtmlCell(settingsTr('retentionPreviewStatus', 'Status')) + '</th>' +
        '</tr></thead>' +
        '<tbody>' + rowsHtml + '</tbody>' +
      '</table>' +
      '<p class="backupridge-retention-preview-footer">' + escapeHtmlCell(footer) + '</p>';
  };

  /**
   * Show the save-time retention confirmation modal (#1090): a settings save that would make
   * retention strictly stricter is turned back by the server with a preview of what would be
   * deleted instead of being saved (see handle_save_settings()'s requires_retention_confirmation
   * response). This renders that preview into the modal and wires the Confirm button to invoke
   * onConfirm() -- the caller's job is to re-submit the save with retention_confirmed set.
   * Cancel/close/Esc/backdrop all just close the modal (generic Modal behavior); nothing has
   * been saved yet, so no explicit "undo" is needed for those paths.
   *
   * @since 1.40.0
   *
   * @param {Object} previewData Retention preview payload from the server (same shape as the
   *   backupridge_retention_preview response).
   * @param {Function} onConfirm Called once, with no arguments, when the user clicks Confirm.
   * @return void
   */
  backupridgeAdmin.Settings.showRetentionConfirmModal = function(previewData, onConfirm) {
    backupridgeAdmin.Settings.renderRetentionPreview(previewData, 'backupridge-retention-confirm-preview');

    var confirmBtn = document.getElementById('backupridge-retention-confirm-btn');
    if (!confirmBtn) {
      return;
    }

    var handleConfirmClick = function() {
      confirmBtn.removeEventListener('click', handleConfirmClick);
      if (backupridgeAdmin.Modal && backupridgeAdmin.Modal.close) {
        backupridgeAdmin.Modal.close('backupridge-retention-confirm-modal');
      }
      onConfirm();
    };
    confirmBtn.addEventListener('click', handleConfirmClick);

    if (backupridgeAdmin.Modal && backupridgeAdmin.Modal.open) {
      backupridgeAdmin.Modal.open('backupridge-retention-confirm-modal');
    }
  };

  /**
   * Handle the Preview button: run a server-side, read-only dry run of the *unsaved* retention
   * form values against the site's real backup history (#414 -- "the single most important risk
   * control in the epic").
   *
   * @since 1.35.0
   *
   * @return void
   */
  backupridgeAdmin.Settings.handleRetentionPreview = function() {
    var resultsEl = document.getElementById('backupridge-retention-preview-results');
    if (!resultsEl || !window.backupridgeAdmin || !backupridgeAdmin.Core || typeof backupridgeAdmin.Core.ajax !== 'function') {
      return;
    }

    var btn = document.getElementById('backupridge-retention-preview-btn');
    var modeRadio = document.querySelector('input[name="retention_mode"]:checked');
    var mode = modeRadio ? modeRadio.value : 'count';
    var spec = backupridgeAdmin.Settings.readRetentionGfsSpec();
    var countEl = document.getElementById('backupridge-retention-count');
    var count = countEl ? (parseInt(countEl.value, 10) || 3) : 3;

    if (btn) btn.disabled = true;
    resultsEl.style.display = '';
    resultsEl.innerHTML = '<p>' + escapeHtmlCell(settingsTr('loading', 'Loading…')) + '</p>';

    backupridgeAdmin.Core.ajax(
      'backupridge_retention_preview',
      {
        retention_mode: mode,
        retention_count: String(count),
        'retention_gfs[last]': String(spec.last),
        'retention_gfs[daily]': String(spec.daily),
        'retention_gfs[weekly]': String(spec.weekly),
        'retention_gfs[monthly]': String(spec.monthly),
        'retention_gfs[yearly]': String(spec.yearly)
      },
      function(response) {
        if (btn) btn.disabled = false;
        if (!response || !response.success) {
          var message = (response && response.data && response.data.message) || settingsTr('retentionPreviewFailed', 'Preview failed.');
          resultsEl.innerHTML = '<p class="backupridge-form-group__help--error">' + escapeHtmlCell(message) + '</p>';
          return;
        }
        backupridgeAdmin.Settings.renderRetentionPreview(response.data);
      },
      { suppressSlowFeedback: true }
    );
  };

  /**
   * Bind mode toggle, live-summary, clamp, and Preview events for the GFS retention block (#414).
   *
   * @since 1.35.0
   *
   * @return void
   */
  backupridgeAdmin.Settings.bindRetentionGfs = function() {
    var modeRadios = document.querySelectorAll('input[name="retention_mode"]');
    modeRadios.forEach(function(radio) {
      radio.addEventListener('change', backupridgeAdmin.Settings.updateRetentionModeVisibility);
    });

    ['last', 'daily', 'weekly', 'monthly', 'yearly'].forEach(function(tierKey) {
      var input = document.getElementById('backupridge-retention-gfs-' + tierKey);
      if (!input) return;
      input.addEventListener('input', backupridgeAdmin.Settings.updateRetentionGfsSummary);
      input.addEventListener('blur', function() {
        backupridgeAdmin.Settings.clampRetentionGfsInput(input);
        backupridgeAdmin.Settings.updateRetentionGfsSummary();
      });
    });

    var previewBtn = document.getElementById('backupridge-retention-preview-btn');
    if (previewBtn) {
      previewBtn.addEventListener('click', backupridgeAdmin.Settings.handleRetentionPreview);
    }

    backupridgeAdmin.Settings.updateRetentionModeVisibility();
  };


  /**
   * Bind event listeners
   */
  backupridgeAdmin.Settings.bindEvents = function() {
    const form = document.getElementById('backupridge-settings-form');
    if (form) {
      form.addEventListener('submit', this.handleFormSubmit.bind(this));
      form.addEventListener('change', this.handleFormChange.bind(this));
      form.addEventListener('input', this.handleFormChange.bind(this));
    }

    const saveBtn = document.getElementById('backupridge-save-settings-btn');
    if (saveBtn) {
      saveBtn.addEventListener('click', this.handleSave.bind(this));
    }

    const resetBtn = document.getElementById('backupridge-reset-settings-btn');
    if (resetBtn) {
      resetBtn.addEventListener('click', function() {
        if (backupridgeAdmin.Modal && backupridgeAdmin.Modal.open) {
          backupridgeAdmin.Modal.open('backupridge-reset-modal');
        } else {
          backupridgeAdmin.Settings.handleReset();
        }
      });
    }
    const resetConfirmBtn = document.getElementById('backupridge-reset-confirm-btn');
    if (resetConfirmBtn) {
      resetConfirmBtn.addEventListener('click', function() {
        backupridgeAdmin.Settings.handleReset();
      });
    }

    const triggerCronBtn = document.getElementById('backupridge-trigger-cron-btn');
    if (triggerCronBtn) {
      triggerCronBtn.addEventListener('click', this.handleTriggerCron.bind(this));
    }

    const testCronBtn = document.getElementById('backupridge-test-cron-btn');
    if (testCronBtn) {
      testCronBtn.addEventListener('click', this.handleTestCron.bind(this));
    }

    const regenerateCronKeyBtn = document.getElementById('backupridge-regenerate-cron-key-btn');
    if (regenerateCronKeyBtn) {
      regenerateCronKeyBtn.addEventListener('click', this.handleRegenerateCronKey.bind(this));
    }
    const copyCronUrlBtn = document.getElementById('backupridge-copy-cron-url-btn');
    if (copyCronUrlBtn) {
      copyCronUrlBtn.addEventListener('click', function() {
        backupridgeAdmin.Settings.handleCopyCronText('backupridge-cron-trigger-url', settingsTr('cronUrlCopied', 'Cron URL copied.'));
      });
    }
    const copyCrontabBtn = document.getElementById('backupridge-copy-crontab-example-btn');
    if (copyCrontabBtn) {
      copyCrontabBtn.addEventListener('click', function() {
        backupridgeAdmin.Settings.handleCopyCronText('backupridge-cron-trigger-example', settingsTr('crontabExampleCopied', 'Crontab example copied.'));
      });
    }

    const presetSelect = document.getElementById('backupridge-performance-preset');
    if (presetSelect && window.backupridgeAdmin && window.backupridgeAdmin.presets) {
      presetSelect.addEventListener('change', this.handlePresetChange.bind(this));
    }

    const detectHostBtn = document.getElementById('backupridge-detect-host-btn');
    if (detectHostBtn) {
      detectHostBtn.addEventListener('click', this.handleDetectHost.bind(this));
    }

    const applyRecommendedBtn = document.getElementById('backupridge-apply-recommended-btn');
    if (applyRecommendedBtn) {
      applyRecommendedBtn.addEventListener('click', this.handleApplyRecommendedSettings.bind(this));
    }

    const resetHostProfileBtn = document.getElementById('backupridge-reset-host-profile-btn');
    if (resetHostProfileBtn) {
      resetHostProfileBtn.addEventListener('click', this.handleResetHostProfile.bind(this));
    }

    document.querySelectorAll('.backupridge-info-box__dismiss').forEach(function(btn) {
      btn.addEventListener('click', function() {
        var box = btn.closest('.backupridge-info-box--dismissable');
        if (box) {
          box.style.display = 'none';
        }
      });
    });

    // Show WP-Cron warning only when system cron is not enabled
    if (!backupridgeAdmin.settings || !backupridgeAdmin.settings.system_cron_enabled) {
      this.showCronWarning();
    }

    this.bindDangerToggleConfirmations();
    this.bindManualControlsToggle();
    this.bindSendTestEmail();
    this.bindTestWebhook();
    this.bindExclusionPresetButtons();
    this.bindSkipCompressionPresets();
    this.bindLocalBackupPathValidation();
    this.bindRetentionGfs();
  };

  /**
   * Inline AJAX validation for the local backup subfolder.
   */
  backupridgeAdmin.Settings.bindLocalBackupPathValidation = function() {
    var input = document.getElementById('backupridge-local-backup-subdirectory');
    var btn = document.getElementById('backupridge-validate-local-backup-subdirectory-btn');
    var statusEl = document.getElementById('backupridge-local-path-validation');
    var resolvedEl = document.getElementById('backupridge-current-local-path-value');
    if (!input || !btn || !statusEl) {
      return;
    }
    function clearStatus() {
      statusEl.textContent = '';
      statusEl.classList.remove('backupridge-form-group__help--success', 'backupridge-form-group__help--error');
      input.removeAttribute('aria-invalid');
    }
    function runValidate() {
      if (!backupridgeAdmin.Core || typeof backupridgeAdmin.Core.ajax !== 'function') {
        var na = (window.backupridgeAdmin && window.backupridgeAdmin.i18n && window.backupridgeAdmin.i18n.ajaxNotAvailable)
          ? window.backupridgeAdmin.i18n.ajaxNotAvailable
          : 'AJAX functionality not available.';
        statusEl.textContent = na;
        statusEl.classList.remove('backupridge-form-group__help--success');
        statusEl.classList.add('backupridge-form-group__help--error');
        return;
      }
      var subdirectory = input.value || '';
      var loadingMsg = (window.backupridgeAdmin && window.backupridgeAdmin.i18n && window.backupridgeAdmin.i18n.loading)
        ? window.backupridgeAdmin.i18n.loading
        : 'Loading...';
      btn.disabled = true;
      statusEl.classList.remove('backupridge-form-group__help--success', 'backupridge-form-group__help--error');
      statusEl.textContent = loadingMsg;
      backupridgeAdmin.Core.ajax('backupridge_validate_local_backup_subdirectory', { subdirectory: subdirectory }, function(response) {
        btn.disabled = false;
        var errFallback = (window.backupridgeAdmin && window.backupridgeAdmin.i18n && window.backupridgeAdmin.i18n.error)
          ? window.backupridgeAdmin.i18n.error
          : 'An error occurred.';
        if (response.success) {
          var okMsg = (response.data && response.data.message) ? response.data.message : '';
          statusEl.textContent = okMsg;
          if (resolvedEl && response.data && response.data.resolved) {
            resolvedEl.textContent = String(response.data.resolved);
          }
          statusEl.classList.remove('backupridge-form-group__help--error');
          statusEl.classList.add('backupridge-form-group__help--success');
          input.setAttribute('aria-invalid', 'false');
          return;
        }
        var errMsg = (response.data && response.data.message) ? response.data.message : errFallback;
        statusEl.textContent = errMsg;
        statusEl.classList.remove('backupridge-form-group__help--success');
        statusEl.classList.add('backupridge-form-group__help--error');
        input.setAttribute('aria-invalid', 'true');
      });
    }
    btn.addEventListener('click', function() {
      runValidate();
    });
    input.addEventListener('input', function() {
      clearStatus();
    });
  };

  backupridgeAdmin.Settings.bindManualControlsToggle = function() {
    var toggleBtn = document.getElementById('backupridge-toggle-manual-controls');
    var controls = document.getElementById('backupridge-manual-controls');
    if (!toggleBtn || !controls) {
      return;
    }
    toggleBtn.addEventListener('click', function() {
      var isHidden = controls.style.display === 'none';
      controls.style.display = isHidden ? '' : 'none';
      toggleBtn.textContent = isHidden ? settingsTr('resumption_hide_manual', 'Hide manual controls') : settingsTr('resumption_show_manual', 'Show manual controls');
    });
  };

  backupridgeAdmin.Settings.bindDangerToggleConfirmations = function() {
    function bindToggle(toggleId, modalId, confirmId, cancelId) {
      var toggle = document.getElementById(toggleId);
      var confirmBtn = document.getElementById(confirmId);
      var cancelBtn = document.getElementById(cancelId);
      if (!toggle || !confirmBtn || !cancelBtn) {
        return;
      }
      var pending = false;
      toggle.addEventListener('change', function() {
        if (pending || !toggle.checked) {
          return;
        }
        if (backupridgeAdmin.Modal && backupridgeAdmin.Modal.open) {
          backupridgeAdmin.Modal.open(modalId);
        }
      });
      cancelBtn.addEventListener('click', function() {
        pending = true;
        toggle.checked = false;
        pending = false;
        // Programmatic checked= assignment does not fire 'change' -- dispatch one so
        // dependents (e.g. the nested delete-remote-on-uninstall toggle) stay in sync.
        // Safe to re-enter: pending is already false and toggle.checked is false, so the
        // listener above's `!toggle.checked` guard skips reopening the modal.
        toggle.dispatchEvent(new Event('change'));
        if (backupridgeAdmin.Modal && backupridgeAdmin.Modal.close) {
          backupridgeAdmin.Modal.close(modalId);
        }
        backupridgeAdmin.Settings.handleFormChange();
      });
      confirmBtn.addEventListener('click', function() {
        if (backupridgeAdmin.Modal && backupridgeAdmin.Modal.close) {
          backupridgeAdmin.Modal.close(modalId);
        }
        backupridgeAdmin.Settings.handleFormChange();
      });
    }

    bindToggle(
      'backupridge-upload-delete-local',
      'backupridge-upload-delete-local-modal',
      'backupridge-upload-delete-local-confirm',
      'backupridge-upload-delete-local-cancel'
    );
    bindToggle(
      'backupridge-delete-on-uninstall',
      'backupridge-delete-on-uninstall-modal',
      'backupridge-delete-on-uninstall-confirm',
      'backupridge-delete-on-uninstall-cancel'
    );
  };

  backupridgeAdmin.Settings.bindSendTestEmail = function() {
    var btn = document.getElementById('backupridge-send-test-email-btn');
    if (!btn) {
      return;
    }
    btn.addEventListener('click', function() {
      if (!backupridgeAdmin.Core || typeof backupridgeAdmin.Core.ajax !== 'function') {
        return;
      }
      btn.disabled = true;
      backupridgeAdmin.Core.ajax('backupridge_send_test_email', {}, function(response) {
        btn.disabled = false;
        if (backupridgeAdmin.Toast) {
          if (response && response.success) {
            backupridgeAdmin.Toast.show('success', (response.data && response.data.message) || settingsTr('testEmailSent', 'Test email sent.'));
          } else {
            backupridgeAdmin.Toast.show('error', (response && response.data && response.data.message) || settingsTr('testEmailFailed', 'Failed to send test email.'));
          }
        }
      });
    });
  };

  /**
   * Send test POST to webhook URL field (same action shape as backup completion webhooks).
   *
   * @return {void}
   */
  backupridgeAdmin.Settings.bindTestWebhook = function() {
    var btn = document.getElementById('backupridge-test-webhook-btn');
    var input = document.getElementById('backupridge-webhook-url');
    var formatEl = document.getElementById('backupridge-webhook-format');
    if (!btn || !input || !backupridgeAdmin.Core || typeof backupridgeAdmin.Core.ajax !== 'function') {
      return;
    }
    btn.addEventListener('click', function() {
      var url = (input.value || '').trim();
      var wf = formatEl && formatEl.value ? formatEl.value : 'generic';
      btn.disabled = true;
      backupridgeAdmin.Core.ajax(
        'backupridge_test_webhook',
        { webhook_url: url, webhook_format: wf },
        function(response) {
          btn.disabled = false;
          if (backupridgeAdmin.Toast) {
            if (response && response.success) {
              backupridgeAdmin.Toast.show('success', (response.data && response.data.message) || settingsTr('testWebhookSent', 'Test webhook sent.'));
            } else {
              backupridgeAdmin.Toast.show('error', (response && response.data && response.data.message) || settingsTr('testWebhookFailed', 'Test webhook failed.'));
            }
          }
        }
      );
    });
  };

  /**
   * Click chips to append common exclusion patterns.
   *
   * @return {void}
   */
  backupridgeAdmin.Settings.bindExclusionPresetButtons = function() {
    var wrap = document.getElementById('backupridge-exclusion-presets');
    if (!wrap) {
      return;
    }
    wrap.addEventListener('click', function(ev) {
      var t = ev.target;
      var btn = t && t.closest ? t.closest('.backupridge-exclusion-preset') : null;
      if (!btn) {
        return;
      }
      var pat = btn.getAttribute('data-exclusion-pattern');
      if (pat) {
        backupridgeAdmin.Settings.appendExclusionPatternLine(pat);
      }
    });
  };

  /**
   * Append a normalized extension to the skip-compression list (comma-separated, lowercase, no duplicates).
   *
   * @param {string} ext Extension without leading dot.
   * @return {void}
   */
  backupridgeAdmin.Settings.appendSkipCompressionExt = function(ext) {
    ext = String(ext || '').replace(/^\./, '').trim().toLowerCase();
    if (!ext || !/^[a-z0-9][a-z0-9._-]*$/i.test(ext)) {
      return;
    }
    var el = document.getElementById('backupridge-skip-compression');
    if (!el) {
      return;
    }
    var parts = el.value.split(',').map(function(s) {
      return String(s || '').replace(/^\./, '').trim().toLowerCase();
    }).filter(Boolean);
    if (parts.indexOf(ext) !== -1) {
      return;
    }
    parts.push(ext);
    el.value = parts.join(',');
    try {
      el.dispatchEvent(new Event('input', { bubbles: true }));
      el.dispatchEvent(new Event('change', { bubbles: true }));
    } catch (e) { /* IE */ }
  };

  /**
   * Preset buttons for common extensions (skip compression list).
   *
   * @return {void}
   */
  backupridgeAdmin.Settings.bindSkipCompressionPresets = function() {
    var wrap = document.getElementById('backupridge-skip-compression-presets');
    if (!wrap) {
      return;
    }
    wrap.addEventListener('click', function(ev) {
      var t = ev.target;
      var btn = t && t.closest ? t.closest('.backupridge-skip-compression-preset') : null;
      if (!btn) {
        return;
      }
      var ext = btn.getAttribute('data-skip-ext');
      if (ext) {
        backupridgeAdmin.Settings.appendSkipCompressionExt(ext);
      }
    });
  };

  /**
   * Show preset vs cron panels and weekday/month fields from current form state.
   */
  backupridgeAdmin.Settings.syncScheduleTimingUI = function() {
    var presetWrap = document.getElementById('backupridge-schedule-preset-wrap');
    var cronWrap = document.getElementById('backupridge-schedule-cron-wrap');
    var checked = document.querySelector('#backupridge-settings-form input[name="schedule_timing_mode"]:checked');
    var mode = checked ? checked.value : 'preset';
    if (presetWrap && cronWrap) {
      if (mode === 'cron') {
        presetWrap.style.display = 'none';
        cronWrap.style.display = '';
      } else {
        presetWrap.style.display = '';
        cronWrap.style.display = 'none';
      }
    }
    backupridgeAdmin.Settings.syncScheduleDayFields();
  };

  /**
   * Show day-of-week or day-of-month for the selected frequency.
   */
  backupridgeAdmin.Settings.syncScheduleDayFields = function() {
    var freqEl = document.getElementById('backupridge-schedule-frequency');
    var weekWrap = document.getElementById('backupridge-schedule-weekday-wrap');
    var monthWrap = document.getElementById('backupridge-schedule-monthday-wrap');
    if (!freqEl || !weekWrap || !monthWrap) {
      return;
    }
    var v = freqEl.value;
    var showWeek = v === 'backupridge_weekly' || v === 'backupridge_fortnightly';
    var showMonth = v === 'backupridge_monthly';
    weekWrap.style.display = showWeek ? '' : 'none';
    monthWrap.style.display = showMonth ? '' : 'none';
    var extHelp = document.getElementById('backupridge-schedule-datetime-help-extended');
    if (extHelp) {
      var showExtended = showWeek || showMonth;
      if (showExtended) {
        extHelp.removeAttribute('hidden');
      } else {
        extHelp.setAttribute('hidden', 'hidden');
      }
    }
  };

  /**
   * Normalize HH:MM or H:M to a value valid for input[type=time] (24h, two-digit parts).
   *
   * @param {string} raw Value from settings API.
   * @return {string} e.g. "02:05".
   */
  backupridgeAdmin.Settings.normalizeScheduleTimeValue = function(raw) {
    var str = (raw === null || raw === undefined) ? '00:00' : String(raw);
    var parts = str.split(':');
    var h = parseInt(parts[0], 10);
    var m = parseInt(parts[1], 10);
    if (isNaN(h) || h < 0) {
      h = 0;
    }
    if (h > 23) {
      h = 23;
    }
    if (isNaN(m) || m < 0) {
      m = 0;
    }
    if (m > 59) {
      m = 59;
    }
    return (h < 10 ? '0' : '') + h + ':' + (m < 10 ? '0' : '') + m;
  };

  /**
   * Read hour/minute from 24-hour schedule widgets into normalized HH:MM.
   *
   * @return {string}
   */
  backupridgeAdmin.Settings.hhmmFrom24hScheduleWidgets = function() {
    var he = document.getElementById('backupridge-schedule-hour-24');
    var me = document.getElementById('backupridge-schedule-minute');
    var h = parseInt(he && he.value, 10);
    var m = parseInt(me && me.value, 10);
    if (isNaN(h) || h < 0) {
      h = 0;
    }
    if (h > 23) {
      h = 23;
    }
    if (isNaN(m) || m < 0) {
      m = 0;
    }
    if (m > 59) {
      m = 59;
    }
    return backupridgeAdmin.Settings.normalizeScheduleTimeValue(h + ':' + m);
  };

  /**
   * Read hour/minute/AM-PM from 12-hour schedule widgets into normalized HH:MM.
   *
   * @return {string}
   */
  backupridgeAdmin.Settings.hhmmFrom12hScheduleWidgets = function() {
    var he = document.getElementById('backupridge-schedule-hour-12');
    var me = document.getElementById('backupridge-schedule-minute');
    var ae = document.getElementById('backupridge-schedule-ampm');
    var h12 = parseInt(he && he.value, 10);
    var m = parseInt(me && me.value, 10);
    var ap = ae && ae.value ? String(ae.value).toLowerCase() : 'am';
    if (isNaN(h12) || h12 < 1) {
      h12 = 12;
    }
    if (h12 > 12) {
      h12 = 12;
    }
    if (isNaN(m) || m < 0) {
      m = 0;
    }
    if (m > 59) {
      m = 59;
    }
    var h24 = 0;
    if ('am' === ap) {
      h24 = (12 === h12) ? 0 : h12;
    } else {
      h24 = (12 === h12) ? 12 : h12 + 12;
    }
    return backupridgeAdmin.Settings.normalizeScheduleTimeValue(h24 + ':' + m);
  };

  /**
   * Push normalized HH:MM into visible hour/minute/AM-PM selects.
   *
   * @param {string} hhmm Normalized HH:MM.
   * @return {void}
   */
  backupridgeAdmin.Settings.applyHHMMToScheduleTimeWidgets = function(hhmm) {
    var n = backupridgeAdmin.Settings.normalizeScheduleTimeValue(hhmm || '00:00');
    var parts = n.split(':');
    var h = parseInt(parts[0], 10);
    var m = parseInt(parts[1], 10);
    if (isNaN(h)) {
      h = 0;
    }
    if (isNaN(m)) {
      m = 0;
    }
    var h24el = document.getElementById('backupridge-schedule-hour-24');
    var h12el = document.getElementById('backupridge-schedule-hour-12');
    var mel = document.getElementById('backupridge-schedule-minute');
    var ampm = document.getElementById('backupridge-schedule-ampm');
    var h24s = (h < 10 ? '0' : '') + h;
    var ms = (m < 10 ? '0' : '') + m;
    if (h24el) {
      h24el.value = h24s;
    }
    if (mel) {
      mel.value = ms;
    }
    var h12;
    var ap;
    if (0 === h) {
      h12 = 12;
      ap = 'am';
    } else if (h < 12) {
      h12 = h;
      ap = 'am';
    } else if (12 === h) {
      h12 = 12;
      ap = 'pm';
    } else {
      h12 = h - 12;
      ap = 'pm';
    }
    if (h12el) {
      h12el.value = String(h12);
    }
    if (ampm) {
      ampm.value = ap;
    }
  };

  /**
   * Show 24-hour or 12-hour hour selectors based on clock format radios.
   *
   * @return {void}
   */
  backupridgeAdmin.Settings.syncScheduleTimeFormatRows = function() {
    var r24 = document.getElementById('backupridge-schedule-time-format-24h');
    var w24 = document.getElementById('backupridge-schedule-hour-24-wrap');
    var w12 = document.getElementById('backupridge-schedule-hour-12-wrap');
    var wAmPm = document.getElementById('backupridge-schedule-ampm-wrap');
    if (!r24 || !w24 || !w12) {
      return;
    }
    var is24 = !!r24.checked;
    if (is24) {
      w24.style.display = '';
      w24.removeAttribute('hidden');
      w12.style.display = 'none';
      w12.setAttribute('hidden', 'hidden');
      if (wAmPm) {
        wAmPm.style.display = 'none';
        wAmPm.setAttribute('hidden', 'hidden');
      }
    } else {
      w24.style.display = 'none';
      w24.setAttribute('hidden', 'hidden');
      w12.style.display = '';
      w12.removeAttribute('hidden');
      if (wAmPm) {
        wAmPm.style.display = '';
        wAmPm.removeAttribute('hidden');
      }
    }
    var timeHelpEl = document.getElementById('backupridge-schedule-time-help');
    if (timeHelpEl) {
      timeHelpEl.style.display = is24 ? 'none' : '';
    }
  };

  /**
   * Write hidden schedule_start_time from visible clock widgets.
   *
   * @return {void}
   */
  backupridgeAdmin.Settings.writeHiddenScheduleStartTimeFromWidgets = function() {
    var hidden = document.getElementById('backupridge-schedule-start-time');
    if (!hidden) {
      return;
    }
    var r24 = document.getElementById('backupridge-schedule-time-format-24h');
    var hhmm = (r24 && r24.checked)
      ? backupridgeAdmin.Settings.hhmmFrom24hScheduleWidgets()
      : backupridgeAdmin.Settings.hhmmFrom12hScheduleWidgets();
    hidden.value = hhmm;
  };

  /**
   * Initialize schedule start time dropdowns (12h/24h) and keep hidden HH:MM in sync.
   *
   * @return {void}
   */
  backupridgeAdmin.Settings.initTimePicker = function() {
    var hidden = document.getElementById('backupridge-schedule-start-time');
    if (!hidden || hidden.getAttribute('name') !== 'schedule_start_time') {
      return;
    }

    var s = window.backupridgeAdmin && window.backupridgeAdmin.settings ? window.backupridgeAdmin.settings : {};
    if (s.schedule_start_time !== undefined && s.schedule_start_time !== null && s.schedule_start_time !== '') {
      hidden.value = backupridgeAdmin.Settings.normalizeScheduleTimeValue(s.schedule_start_time);
    } else if (!hidden.value) {
      hidden.value = '00:00';
    }

    backupridgeAdmin.Settings.applyHHMMToScheduleTimeWidgets(hidden.value);
    backupridgeAdmin.Settings.syncScheduleTimeFormatRows();

    var onWidgetChange = function(ev) {
      backupridgeAdmin.Settings.writeHiddenScheduleStartTimeFromWidgets();
      backupridgeAdmin.Settings.handleFormChange(ev);
    };

    ['backupridge-schedule-hour-24', 'backupridge-schedule-hour-12', 'backupridge-schedule-minute', 'backupridge-schedule-ampm'].forEach(function(id) {
      var el = document.getElementById(id);
      if (el) {
        el.addEventListener('change', onWidgetChange);
        el.addEventListener('input', onWidgetChange);
      }
    });

    var r24 = document.getElementById('backupridge-schedule-time-format-24h');
    var r12 = document.getElementById('backupridge-schedule-time-format-12h');
    var onFormatChange = function(ev) {
      backupridgeAdmin.Settings.applyHHMMToScheduleTimeWidgets(hidden.value);
      backupridgeAdmin.Settings.syncScheduleTimeFormatRows();
      backupridgeAdmin.Settings.handleFormChange(ev);
    };
    if (r24) {
      r24.addEventListener('change', onFormatChange);
    }
    if (r12) {
      r12.addEventListener('change', onFormatChange);
    }
  };

  /**
   * Bind schedule timing controls (preset vs cron, frequency vs day fields).
   */
  backupridgeAdmin.Settings.initScheduleTimingUI = function() {
    var form = document.getElementById('backupridge-settings-form');
    if (!form) {
      return;
    }
    var freq = document.getElementById('backupridge-schedule-frequency');
    if (freq) {
      freq.addEventListener('change', function() {
        backupridgeAdmin.Settings.syncScheduleDayFields();
      });
    }
    form.querySelectorAll('input[name="schedule_timing_mode"]').forEach(function(r) {
      r.addEventListener('change', function() {
        backupridgeAdmin.Settings.syncScheduleTimingUI();
      });
    });
    backupridgeAdmin.Settings.syncScheduleDayFields();
  };


  /**
   * Bind unsaved-changes modal: intercept in-app navigation when form is dirty and show modal instead of browser alert.
   */
  backupridgeAdmin.Settings.bindUnsavedChangesModal = function() {
    const form = document.getElementById('backupridge-settings-form');
    const modal = document.getElementById('backupridge-unsaved-changes-modal');
    if (!form || !modal) {
      return;
    }

    let pendingNavigateUrl = null;

    document.addEventListener('click', function(e) {
      const a = e.target.closest('a[href]');
      if (!a || !a.href) {
        return;
      }
      if (a.target === '_blank') {
        return;
      }
      try {
        const linkUrl = new URL(a.href);
        if (linkUrl.origin !== window.location.origin) {
          return;
        }
        if (linkUrl.pathname + linkUrl.search === window.location.pathname + window.location.search) {
          return;
        }
      } catch (err) {
        return;
      }
      if (!backupridgeAdmin.State || !backupridgeAdmin.State.settingsFormSnapshotReady) {
        return;
      }
      if (!backupridgeAdmin.Forms || !backupridgeAdmin.Forms.isFormDirty(form)) {
        return;
      }
      e.preventDefault();
      e.stopPropagation();
      pendingNavigateUrl = a.href;
      if (backupridgeAdmin.Modal && backupridgeAdmin.Modal.open) {
        backupridgeAdmin.Modal.open('backupridge-unsaved-changes-modal');
      }
    }, true);

    const stayBtn = document.getElementById('backupridge-unsaved-changes-stay');
    const discardBtn = document.getElementById('backupridge-unsaved-changes-discard');
    if (stayBtn) {
      stayBtn.addEventListener('click', function() {
        pendingNavigateUrl = null;
        if (backupridgeAdmin.Modal && backupridgeAdmin.Modal.close) {
          backupridgeAdmin.Modal.close('backupridge-unsaved-changes-modal');
        }
      });
    }
    if (discardBtn) {
      discardBtn.addEventListener('click', function() {
        const url = pendingNavigateUrl;
        pendingNavigateUrl = null;
        if (backupridgeAdmin.Modal && backupridgeAdmin.Modal.close) {
          backupridgeAdmin.Modal.close('backupridge-unsaved-changes-modal');
        }
        if (url) {
          if (backupridgeAdmin.Forms && typeof backupridgeAdmin.Forms.storeInitialValues === 'function') {
            backupridgeAdmin.Forms.storeInitialValues(form);
          }
          backupridgeAdmin.Settings.clearSettingsDirtyVisualState();
          window.location.href = url;
        }
      });
    }

    const closeBtn = modal.querySelector('.backupridge-modal__close');
    if (closeBtn) {
      closeBtn.addEventListener('click', function() {
        pendingNavigateUrl = null;
        if (backupridgeAdmin.Modal && backupridgeAdmin.Modal.close) {
          backupridgeAdmin.Modal.close('backupridge-unsaved-changes-modal');
        }
      });
    }

    const backdrop = modal.querySelector('.backupridge-modal__backdrop');
    if (backdrop) {
      backdrop.addEventListener('click', function() {
        pendingNavigateUrl = null;
        if (backupridgeAdmin.Modal && backupridgeAdmin.Modal.close) {
          backupridgeAdmin.Modal.close('backupridge-unsaved-changes-modal');
        }
      });
    }
  };

  /**
   * Initialize collapsible sections
   */
  backupridgeAdmin.Settings.initCollapsibles = function() {
    const collapsibles = document.querySelectorAll('.backupridge-collapsible');
    
    collapsibles.forEach(function(collapsible) {
      const header = collapsible.querySelector('.backupridge-collapsible__header');
      const content = collapsible.querySelector('.backupridge-collapsible__content');
      const defaultState = collapsible.getAttribute('data-default') === 'open';
      
      if (header && content) {
        var title = header.querySelector('.backupridge-collapsible__title');
        if (title && !header.querySelector('.backupridge-collapsible__badge--dirty')) {
          var dirtyBadge = document.createElement('span');
          dirtyBadge.className = 'backupridge-collapsible__badge backupridge-collapsible__badge--dirty';
          dirtyBadge.textContent = settingsTr('settingsSectionModified', 'Modified');
          dirtyBadge.style.display = 'none';
          dirtyBadge.setAttribute('aria-hidden', 'true');
          title.appendChild(dirtyBadge);
        }
        // Set initial state
        header.setAttribute('aria-expanded', defaultState ? 'true' : 'false');
        if (defaultState) {
          content.style.maxHeight = '5000px';
          content.style.opacity = '1';
          content.style.paddingTop = '';
        } else {
          content.style.maxHeight = '0';
          content.style.opacity = '0';
          content.style.paddingTop = '0';
        }

        // Toggle on click
        header.addEventListener('click', function() {
          const isExpanded = header.getAttribute('aria-expanded') === 'true';
          const newState = !isExpanded;
          
          header.setAttribute('aria-expanded', newState ? 'true' : 'false');
          
          if (newState) {
            content.style.maxHeight = '5000px';
            content.style.opacity = '1';
            content.style.paddingTop = '';
          } else {
            content.style.maxHeight = '0';
            content.style.opacity = '0';
            content.style.paddingTop = '0';
          }
        });
      }
    });
  };

  /**
   * Clear sticky save bar and section modified indicators (form matches last snapshot).
   */
  backupridgeAdmin.Settings.clearSettingsDirtyVisualState = function() {
    if (backupridgeAdmin.State) {
      backupridgeAdmin.State.settingsDirty = false;
    }
    var saveBar = document.getElementById('backupridge-settings-save-bar');
    if (saveBar) {
      saveBar.classList.remove('is-visible');
    }
    this.clearDirtySectionIndicators();
  };

  /**
   * Handle form change (for dirty tracking)
   */
  backupridgeAdmin.Settings.handleFormChange = function() {
    this.updateNextRunDisplay();
    if (!backupridgeAdmin.State || !backupridgeAdmin.State.settingsFormSnapshotReady) {
      return;
    }
    var form = document.getElementById('backupridge-settings-form');
    if (!form || !backupridgeAdmin.Forms || typeof backupridgeAdmin.Forms.isFormDirty !== 'function') {
      return;
    }
    var changedEl = arguments.length > 0 && arguments[0] && arguments[0].target ? arguments[0].target : null;
    if (backupridgeAdmin.Forms.isFormDirty(form)) {
      this.markFormDirty(changedEl);
    } else {
      this.clearSettingsDirtyVisualState();
    }
  };

  /**
   * Mark form as dirty and show save bar
   */
  backupridgeAdmin.Settings.markFormDirty = function(changedEl) {
    const saveBar = document.getElementById('backupridge-settings-save-bar');
    if (saveBar) {
      saveBar.classList.add('is-visible');
    }
    
    // Set dirty flag
    backupridgeAdmin.State.settingsDirty = true;
    this.markDirtySectionByElement(changedEl);
  };

  /**
   * Mark section as modified based on changed form element.
   *
   * @param {HTMLElement|null} changedEl Changed element.
   */
  backupridgeAdmin.Settings.markDirtySectionByElement = function(changedEl) {
    if (!changedEl || !changedEl.closest) {
      return;
    }
    var section = changedEl.closest('.backupridge-collapsible');
    if (!section) {
      return;
    }
    section.classList.add('backupridge-collapsible--dirty');
    var indicator = section.querySelector('.backupridge-collapsible__badge--dirty');
    if (indicator) {
      indicator.style.display = 'inline-block';
      indicator.setAttribute('aria-hidden', 'false');
    }
  };

  /**
   * Clear all per-section modified indicators.
   */
  backupridgeAdmin.Settings.clearDirtySectionIndicators = function() {
    document.querySelectorAll('.backupridge-collapsible--dirty').forEach(function(section) {
      section.classList.remove('backupridge-collapsible--dirty');
    });
    document.querySelectorAll('.backupridge-collapsible__badge--dirty').forEach(function(indicator) {
      indicator.style.display = 'none';
      indicator.setAttribute('aria-hidden', 'true');
    });
  };

  /**
   * Bind browser-level unsaved-changes warning.
   */
  backupridgeAdmin.Settings.bindBeforeUnloadWarning = function() {
    if (backupridgeAdmin.Settings._beforeUnloadBound) {
      return;
    }
    window.addEventListener('beforeunload', function(event) {
      if (!backupridgeAdmin.State || !backupridgeAdmin.State.settingsFormSnapshotReady) {
        return;
      }
      var form = document.getElementById('backupridge-settings-form');
      if (!form || !backupridgeAdmin.Forms || typeof backupridgeAdmin.Forms.isFormDirty !== 'function') {
        return;
      }
      if (!backupridgeAdmin.Forms.isFormDirty(form)) {
        return;
      }
      var msg = (window.backupridgeAdmin && window.backupridgeAdmin.i18n && window.backupridgeAdmin.i18n.unsavedChanges)
        ? window.backupridgeAdmin.i18n.unsavedChanges
        : 'You have unsaved changes. Are you sure you want to leave?';
      event.preventDefault();
      event.returnValue = msg;
      return msg;
    });
    backupridgeAdmin.Settings._beforeUnloadBound = true;
  };

  /**
   * Initialize settings search/filter with inline highlight.
   */
  backupridgeAdmin.Settings.initSettingsSearch = function() {
    var input = document.getElementById('backupridge-settings-search');
    if (!input) {
      return;
    }
    var self = this;
    input.addEventListener('input', function() {
      self.filterSettingsSections(input.value || '');
    });
  };

  /**
   * Filter settings sections by query and highlight matches.
   *
   * @param {string} rawQuery Search query.
   */
  backupridgeAdmin.Settings.filterSettingsSections = function(rawQuery) {
    var query = (rawQuery || '').trim().toLowerCase();
    var sections = document.querySelectorAll('#backupridge-settings-form .backupridge-collapsible');
    var totalMatches = 0;
    sections.forEach(function(section) {
      var titleEl = section.querySelector('.backupridge-collapsible__title');
      var contentEl = section.querySelector('.backupridge-collapsible__content');
      if (!titleEl || !contentEl) {
        return;
      }

      backupridgeAdmin.Settings.clearSearchHighlight(titleEl);
      contentEl.querySelectorAll('.backupridge-form-group__label, .backupridge-toggle__label, .backupridge-form-group__help, legend').forEach(function(el) {
        backupridgeAdmin.Settings.clearSearchHighlight(el);
      });

      if (!query) {
        section.style.display = '';
        return;
      }

      var sectionText = (titleEl.textContent + ' ' + contentEl.textContent).toLowerCase();
      var isMatch = sectionText.indexOf(query) !== -1;
      section.style.display = isMatch ? '' : 'none';
      if (isMatch) {
        totalMatches += 1;
        backupridgeAdmin.Settings.highlightSearchTerm(titleEl, query);
        contentEl.querySelectorAll('.backupridge-form-group__label, .backupridge-toggle__label, .backupridge-form-group__help, legend').forEach(function(el) {
          backupridgeAdmin.Settings.highlightSearchTerm(el, query);
        });
      }
    });

    var summary = document.getElementById('backupridge-settings-search-summary');
    if (summary) {
      if (!query) {
        summary.textContent = '';
      } else if (totalMatches === 0) {
        summary.textContent = settingsTr('settingsSearchNoMatch', 'No matching sections.');
      } else if (totalMatches === 1) {
        summary.textContent = settingsTr('settingsSearchOneMatch', '1 section matches.');
      } else {
        summary.textContent = settingsTrFmt('settingsSearchManyMatches', '%d sections match.', totalMatches);
      }
    }
  };

  /**
   * Highlight text inside an element.
   *
   * @param {HTMLElement} el Element to highlight.
   * @param {string} term Lowercase term.
   */
  backupridgeAdmin.Settings.highlightSearchTerm = function(el, term) {
    if (!el || !term) {
      return;
    }
    if (!el.dataset.backupridgeOriginalText) {
      el.dataset.backupridgeOriginalText = el.textContent;
    }
    var original = el.dataset.backupridgeOriginalText;
    var idx = original.toLowerCase().indexOf(term);
    if (idx === -1) {
      el.textContent = original;
      return;
    }
    var before = original.slice(0, idx);
    var match = original.slice(idx, idx + term.length);
    var after = original.slice(idx + term.length);
    el.innerHTML = '';
    if (before) {
      el.appendChild(document.createTextNode(before));
    }
    var mark = document.createElement('mark');
    mark.textContent = match;
    el.appendChild(mark);
    if (after) {
      el.appendChild(document.createTextNode(after));
    }
  };

  /**
   * Clear highlight and restore original text.
   *
   * @param {HTMLElement} el Element to reset.
   */
  backupridgeAdmin.Settings.clearSearchHighlight = function(el) {
    if (!el) {
      return;
    }
    if (el.dataset.backupridgeOriginalText) {
      el.textContent = el.dataset.backupridgeOriginalText;
    }
  };

  /**
   * Handle form submit (prevent default)
   */
  backupridgeAdmin.Settings.handleFormSubmit = function(e) {
    e.preventDefault();
    this.handleSave();
  };

  /**
   * Handle save button click
   */
  backupridgeAdmin.Settings.handleSave = function() {
    const form = document.getElementById('backupridge-settings-form');
    if (!form) {
      return;
    }

    // Validate form
    if (!this.validateForm(form)) {
      return;
    }

    const saveBtn = document.getElementById('backupridge-save-settings-btn');
    this.setButtonLoading(saveBtn, true);

    // Keep hidden schedule_start_time in sync with visible time widgets before FormData runs.
    if (typeof this.writeHiddenScheduleStartTimeFromWidgets === 'function') {
      this.writeHiddenScheduleStartTimeFromWidgets();
    }

    // Collect form data
    const formData = this.collectFormData(form);

    var scheduleEnabled = form.querySelector('#backupridge-schedule-enabled');
    if (scheduleEnabled && scheduleEnabled.checked) {
      var st = formData.schedule_storage;
      if (!st || !Array.isArray(st) || st.length === 0) {
        this.setButtonLoading(saveBtn, false);
        var msg = (window.backupridgeAdmin && window.backupridgeAdmin.i18n && window.backupridgeAdmin.i18n.scheduleStorageRequired)
          ? window.backupridgeAdmin.i18n.scheduleStorageRequired
          : 'Select at least one storage destination for scheduled backups.';
        this.showValidationErrors(form, { schedule_storage: msg });
        if (backupridgeAdmin.Toast) {
          backupridgeAdmin.Toast.show('warning', msg);
        }
        return;
      }
    }

    // One automatic retry on failure so slow/failing networks get a second chance.
    var retried = false;

    function onSaveResponse(response) {
      backupridgeAdmin.Settings.setButtonLoading(saveBtn, false);

      if (response.success && response.data && response.data.requires_retention_confirmation) {
        backupridgeAdmin.Settings.showRetentionConfirmModal(response.data.retention_preview, function() {
          backupridgeAdmin.Settings.setButtonLoading(saveBtn, true);
          backupridgeAdmin.Core.ajax(
            'backupridge_save_settings',
            { settings: formData, retention_confirmed: 1 },
            onSaveResponse
          );
        });
        return;
      }

      if (response.success) {
        backupridgeAdmin.State.settingsDirty = false;
        var saveBar = document.getElementById('backupridge-settings-save-bar');
        if (saveBar) {
          saveBar.classList.remove('is-visible');
        }
        if (form && backupridgeAdmin.Forms && typeof backupridgeAdmin.Forms.storeInitialValues === 'function') {
          backupridgeAdmin.Forms.storeInitialValues(form);
        }
        backupridgeAdmin.Settings.clearDirtySectionIndicators();
        if (response.data && response.data.settings) {
          backupridgeAdmin.settings = response.data.settings;
        }
        if (response.data && response.data.next_run) {
          backupridgeAdmin.scheduleNextRun = response.data.next_run;
          backupridgeAdmin.Settings.updateNextRunDisplay(response.data.next_run);
        }
        if (response.data && response.data.cron_trigger_url) {
          backupridgeAdmin.Settings.applyCronTriggerData(response.data);
        }
        backupridgeAdmin.Settings.clearFormErrors(form);
        if (backupridgeAdmin.Toast) {
          backupridgeAdmin.Toast.show('success', settingsTr('saved', 'Settings saved successfully.'));
        }
        return;
      }

      if (!retried) {
        retried = true;
        if (backupridgeAdmin.Toast) {
          backupridgeAdmin.Toast.show('info', settingsTr('settingsRetryingSave', 'Retrying save…'));
        }
        backupridgeAdmin.Settings.setButtonLoading(saveBtn, true);
        setTimeout(function() {
          backupridgeAdmin.Core.ajax('backupridge_save_settings', { settings: formData }, onSaveResponse);
        }, 2000);
        return;
      }

      if (response.data && response.data.errors) {
        backupridgeAdmin.Settings.showValidationErrors(form, response.data.errors);
      }
      if (backupridgeAdmin.Toast) {
        backupridgeAdmin.Toast.show('error', response.data && response.data.message || settingsTr('settingsSaveFailed', 'Failed to save settings.'));
      }
    }

    backupridgeAdmin.Core.ajax('backupridge_save_settings', { settings: formData }, onSaveResponse);
  };

  /**
   * Handle reset button click (after confirmation). Calls backupridge_reset_settings, then repopulates form from returned defaults.
   */
  backupridgeAdmin.Settings.handleReset = function() {
    var self = this;
    var form = document.getElementById('backupridge-settings-form');
    var resetConfirmBtn = document.getElementById('backupridge-reset-confirm-btn');
    if (resetConfirmBtn) {
      self.setButtonLoading(resetConfirmBtn, true);
    }
    backupridgeAdmin.Core.ajax('backupridge_reset_settings', {}, function(response) {
      if (resetConfirmBtn) {
        self.setButtonLoading(resetConfirmBtn, false);
      }
      if (backupridgeAdmin.Modal && backupridgeAdmin.Modal.close) {
        backupridgeAdmin.Modal.close('backupridge-reset-modal');
      }
      if (response.success && response.data && response.data.settings) {
        if (window.backupridgeAdmin) {
          window.backupridgeAdmin.settings = response.data.settings;
        }
        self.populateFormFromSettings();
        if (response.data.next_run) {
          if (window.backupridgeAdmin) {
            window.backupridgeAdmin.scheduleNextRun = response.data.next_run;
          }
          self.updateNextRunDisplay(response.data.next_run);
        }
        if (response.data.cron_trigger_url) {
          backupridgeAdmin.Settings.applyCronTriggerData(response.data);
        }
        backupridgeAdmin.State.settingsDirty = false;
        var saveBar = document.getElementById('backupridge-settings-save-bar');
        if (saveBar) saveBar.classList.remove('is-visible');
        if (form && backupridgeAdmin.Forms && typeof backupridgeAdmin.Forms.storeInitialValues === 'function') {
          backupridgeAdmin.Forms.storeInitialValues(form);
        }
        backupridgeAdmin.Settings.clearDirtySectionIndicators();
        if (backupridgeAdmin.Toast) {
          backupridgeAdmin.Toast.show('success', response.data.message || settingsTr('settingsResetSuccess', 'Settings reset to defaults.'));
        }
      } else {
        if (backupridgeAdmin.Toast) {
          backupridgeAdmin.Toast.show('error', response.data && response.data.message ? response.data.message : settingsTr('settingsResetFailed', 'Failed to reset settings.'));
        }
      }
    });
  };

  /**
   * Collect form data.
   * Normalizes checkbox array keys (e.g. schedule_storage[] -> schedule_storage) so the backend receives expected keys.
   */
  backupridgeAdmin.Settings.collectFormData = function(form) {
    const formData = new FormData(form);
    const data = {};

    for (const [key, value] of formData.entries()) {
      const isArrayField = key.length > 2 && key.slice(-2) === '[]';
      const baseKey = isArrayField ? key.slice(0, -2) : key;

      if (isArrayField) {
        if (!data[baseKey]) {
          data[baseKey] = [];
        }
        data[baseKey].push(value);
      } else if (data[baseKey] !== undefined) {
        if (Array.isArray(data[baseKey])) {
          data[baseKey].push(value);
        } else {
          data[baseKey] = [data[baseKey], value];
        }
      } else {
        data[baseKey] = value;
      }
    }

    // Schedule storage: unchecked boxes omit schedule_storage[] — build explicit array for the server.
    const scheduleStorageInputs = form.querySelectorAll('input[name="schedule_storage[]"]');
    if (scheduleStorageInputs.length) {
      const scheduleStorage = [];
      form.querySelectorAll('input[name="schedule_storage[]"]:checked').forEach(function(inp) {
        scheduleStorage.push(inp.value);
      });
      data.schedule_storage = scheduleStorage;
    }

    // Boolean toggles: unchecked checkboxes are omitted from FormData — send explicit empty string so the backend saves false.
    form.querySelectorAll('.backupridge-toggle__input').forEach(function(inp) {
      if (inp.name && !Object.prototype.hasOwnProperty.call(data, inp.name)) {
        data[inp.name] = '';
      }
    });

    return data;
  };

  /**
   * Validate form
   */
  backupridgeAdmin.Settings.validateForm = function(form) {
    // Validation will be handled by backupridge-forms.js
    if (backupridgeAdmin.Forms && backupridgeAdmin.Forms.validateForm) {
      return backupridgeAdmin.Forms.validateForm(form);
    }
    return true;
  };

  /**
   * Show validation errors
   */
  backupridgeAdmin.Settings.showValidationErrors = function(form, errors) {
    // Clear existing errors first
    this.clearFormErrors(form);

    // Display each error next to its field
    Object.keys(errors).forEach(function(fieldName) {
      var field = form.querySelector('[name="' + fieldName + '"]');
      if (!field && fieldName === 'schedule_storage') {
        field = form.querySelector('.backupridge-form-group--schedule-storage');
      }
      if (field) {
        field.classList.add('backupridge-field-error');

        var errorEl = document.createElement('div');
        errorEl.className = 'backupridge-field-error-message';
        errorEl.textContent = errors[fieldName];

        if (field.classList.contains('backupridge-form-group')) {
          field.appendChild(errorEl);
        } else {
          field.parentNode.insertBefore(errorEl, field.nextSibling);
        }
      }
    });
  };

  /**
   * Clear form validation errors
   */
  backupridgeAdmin.Settings.clearFormErrors = function(form) {
    // Remove error classes
    form.querySelectorAll('.backupridge-field-error').forEach(function(field) {
      field.classList.remove('backupridge-field-error');
    });

    // Remove error messages
    form.querySelectorAll('.backupridge-field-error-message').forEach(function(msg) {
      msg.remove();
    });
  };

  /**
   * Handle "Run scheduled backup now" button click (trigger WP-Cron).
   */
  backupridgeAdmin.Settings.handleTriggerCron = function() {
    const btn = document.getElementById('backupridge-trigger-cron-btn');
    const resultsEl = document.getElementById('backupridge-cron-test-results');
    const outputEl = document.getElementById('backupridge-cron-test-output');
    if (!btn || !outputEl) return;

    btn.disabled = true;
    if (resultsEl) resultsEl.style.display = 'block';
    outputEl.innerHTML = '<p>' + escapeHtmlCell(settingsTr('cronTriggerWaitMessage', 'Triggering WP-Cron… This may take up to 30 seconds.')) + '</p>';

    fetchWithTimeout(backupridgeAdmin.ajaxUrl, {
      method: 'POST',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
      body: new URLSearchParams({
        action: 'backupridge_trigger_cron',
        security: backupridgeAdmin.nonce,
      }),
    }, BACKUPRIDGE_SETTINGS_FETCH_TIMEOUT_MS)
      .then(function(response) { return response.json(); })
      .then(function(data) {
        btn.disabled = false;
        if (data.success && data.data && data.data.message) {
          outputEl.innerHTML = '<div class="backupridge-test-success"><strong>✓ ' + escapeHtmlCell(data.data.message) + '</strong></div>';
        } else {
          var failMsg = typeof data.data === 'string' ? data.data : settingsTr('cronTriggerFailedGeneric', 'Could not trigger cron.');
          outputEl.innerHTML = '<div class="backupridge-test-error"><strong>' + escapeHtmlCell(settingsTr('inlineErrorPrefix', 'Error:')) + '</strong> ' + escapeHtmlCell(failMsg) + '</div>';
        }
      })
      .catch(function(err) {
        btn.disabled = false;
        outputEl.innerHTML = '<div class="backupridge-test-error"><strong>' + escapeHtmlCell(settingsTr('inlineErrorPrefix', 'Error:')) + '</strong> ' + escapeHtmlCell(err.message) + '</div>';
      });
  };

  /**
   * Handle test cron button click
   */
  backupridgeAdmin.Settings.handleTestCron = function() {
    const btn = document.getElementById('backupridge-test-cron-btn');
    const resultsEl = document.getElementById('backupridge-cron-test-results');
    const outputEl = document.getElementById('backupridge-cron-test-output');

    if (!btn || !resultsEl || !outputEl) return;

    btn.disabled = true;
    btn.querySelector('span:last-child').textContent = settingsTr('cronTestButtonTesting', 'Testing…');
    outputEl.innerHTML = '<p>' + escapeHtmlCell(settingsTr('cronTestRunningMessage', 'Testing WP-Cron functionality…')) + '</p>';
    resultsEl.style.display = 'block';

    fetchWithTimeout(backupridgeAdmin.ajaxUrl, {
      method: 'POST',
      headers: {
        'Content-Type': 'application/x-www-form-urlencoded',
      },
      body: new URLSearchParams({
        action: 'backupridge_test_cron',
        security: backupridgeAdmin.nonce,
      }),
    }, BACKUPRIDGE_SETTINGS_FETCH_TIMEOUT_MS)
    .then(function(response) { return response.json(); })
    .then(function(data) {
      btn.disabled = false;
      btn.querySelector('span:last-child').textContent = settingsTr('cronTestButtonLabel', 'Test WP-Cron');

      if (data.success) {
        var html = '<div class="backupridge-test-results">';

        if (data.data.wp_cron_disabled) {
          html += '<div class="backupridge-test-error"><strong>' + escapeHtmlCell(settingsTr('cronTestWpCronDisabledTitle', '❌ WP-Cron is disabled')) + '</strong><p>' + escapeHtmlCell(settingsTr('cronTestWpCronDisabledHelp', 'You must use system cron for scheduled backups.')) + '</p></div>';
        } else {
          html += '<div class="backupridge-test-success"><strong>' + escapeHtmlCell(settingsTr('cronTestWpCronAccessibleTitle', '✅ WP-Cron is accessible')) + '</strong></div>';
        }

        html += '<div class="backupridge-test-events"><h5>' + escapeHtmlCell(settingsTr('cronTestEventStatusHeading', 'Event status:')) + '</h5><ul>';
        Object.keys(data.data.events || {}).forEach(function(event) {
          var info = data.data.events[event];
          var status = info.scheduled ? settingsTr('cronTestStatusScheduledFull', '✅ Scheduled') : settingsTr('cronTestStatusNotScheduledFull', '❌ Not scheduled');
          html += '<li><strong>' + escapeHtmlCell(event) + ':</strong> ' + escapeHtmlCell(status);
          if (info.next_run) {
            var nextStr = (info.next_run_display && String(info.next_run_display).trim() !== '')
              ? String(info.next_run_display)
              : (new Date(info.next_run * 1000)).toLocaleString();
            html += ' ' + escapeHtmlCell(settingsTrFmt('cronTestNextRunInParens', '(Next: %s)', nextStr));
          }
          html += '</li>';
        });
        html += '</ul></div>';

        if (data.data.next_run && data.data.next_run.utc) {
          var nextMain = (data.data.next_run.local_display && String(data.data.next_run.local_display).trim() !== '')
            ? String(data.data.next_run.local_display)
            : (data.data.next_run.local ? String(data.data.next_run.local) : (new Date(data.data.next_run.utc * 1000)).toLocaleString());
          html += '<div class="backupridge-test-next-run"><strong>' + escapeHtmlCell(settingsTr('cronTestNextBackupLabel', 'Next backup:')) + '</strong> ' + escapeHtmlCell(nextMain) + '</div>';
        }

        if (data.data.warnings && data.data.warnings.length > 0) {
          html += '<div class="backupridge-test-warnings"><h5>' + escapeHtmlCell(settingsTr('cronTestWarningsHeading', '⚠️ Warnings:')) + '</h5><ul>';
          data.data.warnings.forEach(function(warning) {
            html += '<li>' + escapeHtmlCell(warning) + '</li>';
          });
          html += '</ul></div>';
        }

        html += '</div>';
        outputEl.innerHTML = html;
      } else {
        var unk = settingsTr('cronTestUnknownError', 'Unknown error');
        var errStr = typeof data.data === 'string' ? data.data : (data.data && data.data.message ? String(data.data.message) : unk);
        outputEl.innerHTML = '<div class="backupridge-test-error"><strong>' + escapeHtmlCell(settingsTr('inlineErrorPrefix', 'Error:')) + '</strong> ' + escapeHtmlCell(errStr) + '</div>';
      }
    })
    .catch(function(error) {
      btn.disabled = false;
      btn.querySelector('span:last-child').textContent = settingsTr('cronTestButtonLabel', 'Test WP-Cron');
      outputEl.innerHTML = '<div class="backupridge-test-error"><strong>' + escapeHtmlCell(settingsTr('inlineErrorPrefix', 'Error:')) + '</strong> ' + escapeHtmlCell(error.message) + '</div>';
    });
  };

  /**
   * Handle "Regenerate API key" button click for the cron trigger URL.
   * Updates the displayed URL and crontab example on success.
   */
  backupridgeAdmin.Settings.handleRegenerateCronKey = function() {
    const btn = document.getElementById('backupridge-regenerate-cron-key-btn');
    const urlEl = document.getElementById('backupridge-cron-trigger-url');
    if (!btn || !urlEl) return;

    btn.disabled = true;
    const labelSpan = btn.querySelector('span:last-child');
    const originalLabel = labelSpan ? labelSpan.textContent : '';
    if (labelSpan) labelSpan.textContent = settingsTr('cronRegeneratingLabel', 'Regenerating…');

    fetchWithTimeout(backupridgeAdmin.ajaxUrl, {
      method: 'POST',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
      body: new URLSearchParams({
        action: 'backupridge_regenerate_cron_api_key',
        security: backupridgeAdmin.nonce,
      }),
    }, BACKUPRIDGE_SETTINGS_FETCH_TIMEOUT_MS)
      .then(function(res) { return res.json(); })
      .then(function(data) {
        btn.disabled = false;
        if (labelSpan) labelSpan.textContent = originalLabel;
        if (data.success && data.data && data.data.cron_trigger_url) {
          backupridgeAdmin.Settings.applyCronTriggerData(data.data);
          if (backupridgeAdmin.Toast) {
            backupridgeAdmin.Toast.show('success', data.data.message || settingsTr('cronApiKeyRegenerated', 'Cron API key regenerated. Update your crontab with the new key.'));
          }
        } else {
          if (backupridgeAdmin.Toast) {
            backupridgeAdmin.Toast.show('error', (data.data && data.data.message) || settingsTr('cronApiKeyRegenerateFailed', 'Failed to regenerate API key.'));
          }
        }
      })
      .catch(function() {
        btn.disabled = false;
        if (labelSpan) labelSpan.textContent = originalLabel;
        if (backupridgeAdmin.Toast) {
          backupridgeAdmin.Toast.show('error', settingsTr('cronApiKeyRegenerateFailed', 'Failed to regenerate API key.'));
        }
      });
  };

  /**
   * Copy cron URL/example text to clipboard with fallback.
   *
   * @param {string} sourceId DOM id of source element.
   * @param {string} successMessage Toast message on success.
   */
  // Update the system-cron URL, key, and header-based crontab example from an AJAX payload (M-3).
  backupridgeAdmin.Settings.applyCronTriggerData = function(data) {
    if (!data || !data.cron_trigger_url) {
      return;
    }
    var url = data.cron_trigger_url;
    var key = data.cron_trigger_key || '';
    var header = data.cron_trigger_header || 'X-BackupRidge-Cron-Key';
    var urlEl = document.getElementById('backupridge-cron-trigger-url');
    var keyEl = document.getElementById('backupridge-cron-trigger-key');
    var exampleEl = document.getElementById('backupridge-cron-trigger-example');
    if (urlEl) urlEl.textContent = url;
    if (keyEl) keyEl.textContent = key;
    if (exampleEl) {
      exampleEl.textContent = "* * * * * curl -s --max-time 300 -H '" + header + ": " + key + "' '" + url + "' >/dev/null 2>&1";
    }
  };

  backupridgeAdmin.Settings.handleCopyCronText = function(sourceId, successMessage) {
    var source = document.getElementById(sourceId);
    if (!source) {
      return;
    }
    var text = (source.textContent || '').trim();
    if (!text) {
      return;
    }
    var onSuccess = function() {
      if (backupridgeAdmin.Toast && backupridgeAdmin.Toast.show) {
        backupridgeAdmin.Toast.show('success', successMessage || settingsTr('copied', 'Copied!'));
      }
    };
    var onFailure = function() {
      if (backupridgeAdmin.Toast && backupridgeAdmin.Toast.show) {
        backupridgeAdmin.Toast.show('error', settingsTr('clipboardCopyFailed', 'Failed to copy. Please copy manually.'));
      }
    };

    if (navigator.clipboard && typeof navigator.clipboard.writeText === 'function') {
      navigator.clipboard.writeText(text).then(onSuccess).catch(onFailure);
      return;
    }

    try {
      var temp = document.createElement('textarea');
      temp.value = text;
      temp.setAttribute('readonly', 'readonly');
      temp.style.position = 'fixed';
      temp.style.opacity = '0';
      document.body.appendChild(temp);
      temp.select();
      var copied = document.execCommand('copy');
      document.body.removeChild(temp);
      if (copied) {
        onSuccess();
      } else {
        onFailure();
      }
    } catch (err) {
      onFailure();
    }
  };

  /**
   * Build the "Detected Host Capabilities" table markup shared by the review-first
   * (Auto-detect) and one-click (Apply recommended settings) flows (#521).
   *
   * @param {Object} caps Capabilities object from detect_host / apply_recommended_settings.
   * @return {string} Table HTML.
   */
  backupridgeAdmin.Settings.renderHostCapsTable = function(caps) {
    let html = '<table class="backupridge-host-caps-table"><tbody>';
    html += this.capRow(settingsTr('hostCapPhpVersion', 'PHP version'), caps.php_version);
    html += this.capRow(settingsTr('hostCapMaxExecutionTime', 'max_execution_time'), caps.max_execution_time_display ?? (caps.max_execution_time + 's'));
    html += this.capRow(settingsTr('hostCapSetTimeLimitWorks', 'set_time_limit works'), caps.set_time_limit_works ? settingsTr('hostCapAffirmative', '✅ Yes') : settingsTr('hostCapNegative', '❌ No'));
    html += this.capRow(settingsTr('hostCapEffectiveWindow', 'Effective execution window'), caps.effective_execution_window + 's');
    html += this.capRow(settingsTr('hostCapMemoryLimit', 'Memory limit'), caps.memory_limit);
    html += this.capRow(settingsTr('hostCapSapi', 'SAPI'), caps.sapi);
    html += this.capRow(
      settingsTr('hostCapLoopback', 'Loopback (self-call)'),
      caps.loopback_status === 'ok'
        ? settingsTr('hostCapOkShort', '✅ OK')
        : caps.loopback_status === 'reachable'
          ? settingsTr('hostCapLoopbackReachableDetail', '⚠️ Reachable (non-blocking dispatch may fail)')
          : settingsTr('hostCapLoopbackFailedShort', '❌ Failed')
    );
    html += this.capRow(settingsTr('hostCapWpCronDisabledRow', 'WP-Cron disabled'), caps.wp_cron_disabled ? settingsTr('hostCapWpCronDisabledCell', '⚠️ Yes (DISABLE_WP_CRON)') : settingsTr('hostCapWpCronEnabledCell', 'No'));
    html += this.capRow(settingsTr('hostCapMysqldump', 'mysqldump'), caps.mysqldump_available ? settingsTr('hostCapMysqldumpYes', '✅ Available') : settingsTr('hostCapMysqldumpNo', '❌ Not available'));
    if (caps.disk_free_bytes !== null && caps.disk_free_bytes !== undefined) {
      html += this.capRow(settingsTr('hostCapFreeDisk', 'Free disk space'), this.formatBytes(caps.disk_free_bytes));
    }
    if (caps.backups_dir_bytes !== null && caps.backups_dir_bytes !== undefined) {
      html += this.capRow(settingsTr('hostCapBackupsDirSize', 'Local backups folder size'), this.formatBytes(caps.backups_dir_bytes));
    }
    const exts = caps.php_extensions || {};
    const extList = Object.keys(exts).map(function(e) { return (exts[e] ? '✅' : '❌') + ' ' + e; }).join(', ');
    html += this.capRow(settingsTr('hostCapPhpExtensions', 'PHP extensions'), extList);
    html += '</tbody></table>';
    return html;
  };

  /**
   * Render the "explain this recommendation" bullet list (#521): the measurements
   * or probes (e.g. measured kill window, measured archiving rate) that drove the
   * suggested settings, so the one-click action isn't a black box.
   *
   * @param {Array<string>} explanation Explanation lines from the backend.
   * @return {string} HTML, or '' when there is nothing to explain.
   */
  backupridgeAdmin.Settings.renderExplanationList = function(explanation) {
    if (!Array.isArray(explanation) || explanation.length === 0) {
      return '';
    }
    let html = '<p class="backupridge-host-detection-explanation__title"><strong>' + escapeHtmlCell(settingsTr('hostDetectionExplanationTitle', 'Why these settings:')) + '</strong></p>';
    html += '<ul class="backupridge-host-detection-explanation__list">';
    explanation.forEach(function(line) {
      html += '<li>' + escapeHtmlCell(line) + '</li>';
    });
    html += '</ul>';
    return html;
  };

  /**
   * Handle "Auto-detect host capabilities" button click.
   */
  backupridgeAdmin.Settings.handleDetectHost = function() {
    const btn = document.getElementById('backupridge-detect-host-btn');
    const resultsEl = document.getElementById('backupridge-host-detection-results');
    const outputEl = document.getElementById('backupridge-host-detection-output');
    const explanationEl = document.getElementById('backupridge-host-detection-explanation');
    if (!btn || !outputEl) return;

    btn.disabled = true;
    btn.querySelector('span:last-child').textContent = settingsTr('hostDetectButtonWorking', 'Detecting…');
    if (resultsEl) resultsEl.style.display = 'none';

    const formData = new FormData();
    formData.append('action', 'backupridge_detect_host');
    formData.append('security', backupridgeAdmin.nonce);

    fetchWithTimeout(backupridgeAdmin.ajaxUrl, { method: 'POST', body: formData }, BACKUPRIDGE_SETTINGS_FETCH_TIMEOUT_MS)
      .then(res => res.json())
      .then(data => {
        btn.disabled = false;
        btn.querySelector('span:last-child').textContent = settingsTr('hostDetectButtonLabel', 'Auto-detect host capabilities');

        if (data.success && data.data) {
          const caps = data.data.capabilities || {};
          const suggestions = data.data.suggestions || {};
          const recommendedPreset = data.data.recommended_preset || null;
          const explanation = data.data.explanation || [];

          let html = this.renderHostCapsTable(caps);

          if (Object.keys(suggestions).length > 0) {
            html += '<p style="margin-top:0.75em"><strong>' + escapeHtmlCell(settingsTr('hostCapSuggestedApplied', 'Suggested settings applied to form below.')) + '</strong></p>';
            this.applySuggestions(suggestions);
            const presetSelect = document.getElementById('backupridge-performance-preset');
            if (presetSelect) {
              presetSelect.value = 'auto_detect';
            }
            this.setPerformancePresetValue('auto_detect');
            this.updatePresetDescription('auto_detect', recommendedPreset);
          }

          outputEl.innerHTML = html;
          if (explanationEl) explanationEl.innerHTML = this.renderExplanationList(explanation);
          if (resultsEl) resultsEl.style.display = 'block';
        } else {
          const msg = (data.data && data.data.message) ? data.data.message : settingsTr('hostDetectionFailed', 'Detection failed.');
          outputEl.innerHTML = '<div class="backupridge-test-error"><strong>' + escapeHtmlCell(settingsTr('inlineErrorPrefix', 'Error:')) + '</strong> ' + escapeHtmlCell(msg) + '</div>';
          if (explanationEl) explanationEl.innerHTML = '';
          if (resultsEl) resultsEl.style.display = 'block';
        }
      })
      .catch(function(error) {
        btn.disabled = false;
        btn.querySelector('span:last-child').textContent = settingsTr('hostDetectButtonLabel', 'Auto-detect host capabilities');
        outputEl.innerHTML = '<div class="backupridge-test-error"><strong>' + escapeHtmlCell(settingsTr('inlineErrorPrefix', 'Error:')) + '</strong> ' + escapeHtmlCell(error.message) + '</div>';
        if (explanationEl) explanationEl.innerHTML = '';
        if (resultsEl) resultsEl.style.display = 'block';
      });
  };

  /**
   * Handle "Apply recommended settings" button click (#521): one-click version of
   * detect -> review -> save. Runs the same detection as Auto-detect, but the
   * result is saved immediately instead of only filling the form for manual review.
   */
  backupridgeAdmin.Settings.handleApplyRecommendedSettings = function() {
    const self = this;
    const btn = document.getElementById('backupridge-apply-recommended-btn');
    const resultsEl = document.getElementById('backupridge-host-detection-results');
    const outputEl = document.getElementById('backupridge-host-detection-output');
    const explanationEl = document.getElementById('backupridge-host-detection-explanation');
    if (!btn) return;

    this.setButtonLoading(btn, true);
    var workingLabel = btn.querySelector('span:last-child');
    if (workingLabel) workingLabel.textContent = settingsTr('applyRecommendedButtonWorking', 'Applying…');

    backupridgeAdmin.Core.ajax('backupridge_apply_recommended_settings', {}, function(response) {
      self.setButtonLoading(btn, false);
      if (workingLabel) workingLabel.textContent = settingsTr('applyRecommendedButtonLabel', 'Apply recommended settings');

      if (response.success && response.data) {
        const caps = response.data.capabilities || {};
        const recommendedPreset = response.data.recommended_preset || null;
        const explanation = response.data.explanation || [];

        if (response.data.settings) {
          window.backupridgeAdmin.settings = response.data.settings;
          self.populateFormFromSettings();
        }
        self.setPerformancePresetValue('auto_detect');
        self.updatePresetDescription('auto_detect', recommendedPreset);
        if (response.data.next_run) {
          window.backupridgeAdmin.scheduleNextRun = response.data.next_run;
          self.updateNextRunDisplay(response.data.next_run);
        }
        if (response.data.cron_trigger_url) {
          self.applyCronTriggerData(response.data);
        }
        backupridgeAdmin.State.settingsDirty = false;
        var saveBar = document.getElementById('backupridge-settings-save-bar');
        if (saveBar) saveBar.classList.remove('is-visible');
        var form = document.getElementById('backupridge-settings-form');
        if (form && backupridgeAdmin.Forms && typeof backupridgeAdmin.Forms.storeInitialValues === 'function') {
          backupridgeAdmin.Forms.storeInitialValues(form);
        }
        if (typeof self.clearDirtySectionIndicators === 'function') {
          self.clearDirtySectionIndicators();
        }

        if (outputEl) {
          let html = '<p style="margin-top:0"><strong>' + escapeHtmlCell(settingsTr('applyRecommendedApplied', 'Recommended settings applied and saved.')) + '</strong></p>';
          html += self.renderHostCapsTable(caps);
          outputEl.innerHTML = html;
        }
        if (explanationEl) explanationEl.innerHTML = self.renderExplanationList(explanation);
        if (resultsEl) resultsEl.style.display = 'block';

        if (backupridgeAdmin.Toast) {
          backupridgeAdmin.Toast.show('success', response.data.message || settingsTr('applyRecommendedSuccess', 'Recommended settings applied.'));
        }
      } else {
        const msg = (response.data && response.data.message) ? response.data.message : settingsTr('applyRecommendedFailed', 'Could not apply recommended settings.');
        if (backupridgeAdmin.Toast) {
          backupridgeAdmin.Toast.show('error', msg);
        }
        if (outputEl) {
          outputEl.innerHTML = '<div class="backupridge-test-error"><strong>' + escapeHtmlCell(settingsTr('inlineErrorPrefix', 'Error:')) + '</strong> ' + escapeHtmlCell(msg) + '</div>';
        }
        if (explanationEl) explanationEl.innerHTML = '';
        if (resultsEl) resultsEl.style.display = 'block';
      }
    });
  };

  /**
   * "Reset measured host profile" button (#1027): clears every
   * HostPerformanceProfile learned measurement so the next backups re-learn
   * this host from scratch -- the recovery affordance for an operator who
   * suspects the profile was pinned to a misleading value by an anomalous
   * episode. Confirms first (mirrors the delete-schedule/delete-webhook
   * confirm pattern) since this discards real measurement history; reloads
   * on success so the host-profile table and the archive-max-size disclosure
   * (both server-rendered) reflect the cleared state.
   */
  backupridgeAdmin.Settings.handleResetHostProfile = function() {
    if (!window.confirm(settingsTr('resetHostProfileConfirm', 'Reset the measured host profile? The next backups will re-learn this host from scratch.'))) {
      return;
    }
    const btn = document.getElementById('backupridge-reset-host-profile-btn');
    if (!btn) return;

    btn.disabled = true;
    const originalText = btn.textContent;
    btn.textContent = settingsTr('resetHostProfileWorking', 'Resetting…');

    backupridgeAdmin.Core.ajax('backupridge_reset_host_profile', {}, function(response) {
      if (response.success) {
        if (backupridgeAdmin.Toast) {
          backupridgeAdmin.Toast.show('success', (response.data && response.data.message) || settingsTr('resetHostProfileSuccess', 'Measured host profile reset.'));
        }
        window.location.reload();
        return;
      }
      btn.disabled = false;
      btn.textContent = originalText;
      const msg = (response.data && response.data.message) ? response.data.message : settingsTr('resetHostProfileFailed', 'Could not reset the measured host profile.');
      if (backupridgeAdmin.Toast) {
        backupridgeAdmin.Toast.show('error', msg);
      }
    });
  };

  /**
   * Helper: render a capability table row.
   */
  backupridgeAdmin.Settings.capRow = function(label, value) {
    var em = settingsTr('hostCapValueEmDash', '—');
    var v = value !== undefined && value !== null ? value : em;
    return '<tr><td><strong>' + escapeHtmlCell(label) + '</strong></td><td>' + escapeHtmlCell(v) + '</td></tr>';
  };

  /**
   * Helper: format bytes to human-readable.
   */
  backupridgeAdmin.Settings.formatBytes = function(bytes) {
    if (bytes === 0) {
      return '0 ' + settingsTr('byteUnitB', 'B');
    }
    var k = 1024;
    var sizes = [
      settingsTr('byteUnitB', 'B'),
      settingsTr('byteUnitKb', 'KB'),
      settingsTr('byteUnitMb', 'MB'),
      settingsTr('byteUnitGb', 'GB'),
      settingsTr('byteUnitTb', 'TB'),
    ];
    var i = Math.floor(Math.log(bytes) / Math.log(k));
    return parseFloat((bytes / Math.pow(k, i)).toFixed(2)) + ' ' + sizes[i];
  };

  /**
   * Apply detected suggestions to the settings form fields.
   */
  backupridgeAdmin.Settings.applySuggestions = function(suggestions) {
    const fieldMap = {
      resume_interval_initial: 'backupridge-resume-interval-initial',
      resume_interval_min: 'backupridge-resume-interval-min',
      resume_interval_max: 'backupridge-resume-interval-max',
      resumption_slice_seconds: 'backupridge-resumption-slice-seconds',
      file_batch_size: 'backupridge-file-batch-size',
      backup_intensity: 'backupridge-backup-intensity',
      resume_max_attempts: 'backupridge-resume-max-attempts',
      db_chunk_size: 'backupridge-db-chunk-size',
      db_insert_buffer_kb: 'backupridge-db-insert-buffer',
      compression_level: 'backupridge-compression-level',
      upload_chunk_size_mb: 'backupridge-upload-chunk-size',
      archive_max_size_mb: 'backupridge-archive-max-size',
    };
    for (const [key, elementId] of Object.entries(fieldMap)) {
      if (suggestions[key] !== undefined) {
        const el = document.getElementById(elementId);
        if (el) {
          el.value = suggestions[key];
          el.dispatchEvent(new Event('input', { bubbles: true }));
        }
      }
    }
  };

  /**
   * Show WP-Cron warning
   */
  backupridgeAdmin.Settings.showCronWarning = function() {
    const warningEl = document.getElementById('backupridge-cron-warning');
    if (warningEl) {
      warningEl.style.display = 'block';
    }
  };

  /**
   * Update next run display from backupridgeAdmin.scheduleNextRun (or passed data after save).
   */
  backupridgeAdmin.Settings.updateNextRunDisplay = function(nextRunData) {
    const displayEl = document.getElementById('backupridge-next-run-display');
    if (!displayEl) return;

    const data = nextRunData || (typeof backupridgeAdmin !== 'undefined' ? backupridgeAdmin.scheduleNextRun : null);
    const settings = typeof backupridgeAdmin !== 'undefined' ? backupridgeAdmin.settings : {};
    const i18n = (typeof backupridgeAdmin !== 'undefined' && backupridgeAdmin.i18n) ? backupridgeAdmin.i18n : {};

    function tr(key, fallback) {
      return i18n[key] || fallback;
    }

    const schedToggle = document.getElementById('backupridge-schedule-enabled');
    const scheduleOn = schedToggle ? schedToggle.checked : !!settings.schedule_enabled;

    if (!scheduleOn) {
      displayEl.textContent = tr('schedule_next_run_disabled', 'Disabled');
      displayEl.classList.add('is-disabled');
      return;
    }

    displayEl.classList.remove('is-disabled');

    const timingCronEl = document.getElementById('backupridge-schedule-timing-cron');
    const timingPresetEl = document.getElementById('backupridge-schedule-timing-preset');
    var timingMode = settings.schedule_timing_mode || 'preset';
    if (timingCronEl && timingCronEl.checked) {
      timingMode = 'cron';
    } else if (timingPresetEl && timingPresetEl.checked) {
      timingMode = 'preset';
    }

    if (timingMode === 'preset') {
      const freqEl = document.getElementById('backupridge-schedule-frequency');
      const freq = freqEl ? (freqEl.value || '').toString().trim() : (settings.schedule_frequency || '');
      if (!freq) {
        displayEl.textContent = tr('schedule_not_scheduled', 'Not scheduled');
        return;
      }
    }
    if (timingMode === 'cron') {
      const cronEl = document.getElementById('backupridge-schedule-cron-expression');
      const cronExpr = cronEl ? (cronEl.value || '').toString().trim() : (settings.schedule_cron_expression || '').toString().trim();
      if (!cronExpr) {
        displayEl.textContent = tr('schedule_not_scheduled', 'Not scheduled');
        return;
      }
    }

    if (data && data.local_display != null && String(data.local_display).trim() !== '') {
      displayEl.textContent = String(data.local_display);
      return;
    }
    if (data && data.local != null && String(data.local).trim() !== '') {
      displayEl.textContent = String(data.local);
      return;
    }
    if (data && data.utc != null) {
      const nextRunDate = new Date(data.utc * 1000);
      if (!isNaN(nextRunDate.getTime())) {
        displayEl.textContent = nextRunDate.toLocaleString(undefined, {
          dateStyle: 'medium',
          timeStyle: 'short'
        });
        return;
      }
    }

    displayEl.textContent = tr('schedule_pending', '(pending schedule)');
  };

  /**
   * Set button loading state
   */
  backupridgeAdmin.Settings.setButtonLoading = function(button, loading) {
    if (loading) {
      button.disabled = true;
      button.classList.add('is-loading');
      const text = button.querySelector('.backupridge-btn__text');
      if (text) {
        text.textContent = settingsTr('savingSettingsEllipsis', 'Saving…');
      }
    } else {
      button.disabled = false;
      button.classList.remove('is-loading');
      const text = button.querySelector('.backupridge-btn__text');
      if (text) {
        text.textContent = settingsTr('saveSettingsButton', 'Save Settings');
      }
    }
  };

  /**
   * Per-feature i18n key + English fallback for the "Upgrade required" copy shown
   * when a license is valid but the plan tier doesn't include the feature (#902).
   */
  var TIER_GATED_PROMPT_COPY = {
    advanced_scheduling: {
      key: 'advancedSchedulingTierGated',
      fallback: 'Advanced schedules require the Business or Agency plan. Your license is on the %s plan.'
    },
    advanced_retention: {
      key: 'advancedRetentionTierGated',
      fallback: 'Tiered retention (GFS) requires the Business or Agency plan. Your license is on the %s plan.'
    }
  };

  /**
   * Display label for a normalized plan slug ('personal'/'business'/'agency').
   *
   * @param {string} tier Plan slug from backupridgeAdmin.commerce.tier.
   * @return {string}
   */
  function planTierLabel(tier) {
    if (tier === 'personal') return settingsTr('planTierPersonal', 'Personal');
    if (tier === 'business') return settingsTr('planTierBusiness', 'Business');
    if (tier === 'agency') return settingsTr('planTierAgency', 'Agency');
    return tier || '';
  }

  /**
   * Swap a feature's license prompt from "License inactive / reactivate" to
   * "Upgrade required" copy when commerce.tierUpgradeUrl[feature] is set -- the
   * server only populates that URL for a currently-valid license on a plan that
   * doesn't include the feature, so its mere presence is the signal (avoids the
   * JS needing to inspect license validity itself; see PHP AdminPage::localize
   * for the valid+personal condition). Absent/null keeps the default reactivate
   * copy, which is correct for a genuinely inactive/invalid license (#902).
   *
   * @param {string} promptId Base id of the prompt box (title/text/cta ids are derived).
   * @param {string} feature  Feature key, must have an entry in TIER_GATED_PROMPT_COPY.
   * @return {void}
   */
  function applyTierGatedPromptCopy(promptId, feature) {
    var commerce = window.backupridgeAdmin && window.backupridgeAdmin.commerce;
    var url = commerce && commerce.tierUpgradeUrl && commerce.tierUpgradeUrl[feature];
    if (!url) return;
    var copy = TIER_GATED_PROMPT_COPY[feature];
    if (!copy) return;
    var title = document.getElementById(promptId + '-title');
    var text = document.getElementById(promptId + '-text');
    var cta = document.getElementById(promptId + '-cta');
    if (title) title.textContent = settingsTr('planUpgradeRequiredTitle', 'Upgrade required');
    if (text) text.textContent = settingsTrFmt(copy.key, copy.fallback, planTierLabel(commerce.tier));
    if (cta) {
      cta.href = url;
      cta.textContent = settingsTr('planUpgradeButton', 'Upgrade plan');
    }
  }

  /**
   * License-gated Pro toggles (incremental, encryption, tiered/GFS retention): on a
   * Pro build without an active license, hide the interactive control(s) and show a
   * license-inactive prompt instead, so the settings form cannot report success
   * while silently discarding the value server-side (issue #848).
   */
  backupridgeAdmin.Settings.initLicenseGatedToggles = function() {
    var groups = [
      {
        feature: 'incremental',
        contentIds: ['backupridge-incremental-setting', 'backupridge-incremental-max-generations-setting'],
        promptId: 'backupridge-incremental-license-prompt'
      },
      {
        feature: 'encryption',
        contentIds: ['backupridge-encrypt-archive-setting', 'backupridge-encryption-key-setting'],
        promptId: 'backupridge-encryption-license-prompt'
      },
      {
        feature: 'advanced_retention',
        contentIds: ['backupridge-retention-mode-group'],
        promptId: 'backupridge-retention-gfs-license-prompt'
      },
      {
        feature: 'reporting',
        contentIds: ['backupridge-webhooks-content'],
        promptId: 'backupridge-webhooks-license-prompt'
      },
      {
        feature: 'mysqldump_export',
        contentIds: ['backupridge-db-method-setting'],
        promptId: 'backupridge-db-method-license-prompt'
      }
    ];
    groups.forEach(function(group) {
      var prompt = document.getElementById(group.promptId);
      // This markup only exists in the Pro build branch, so its presence means the
      // feature is off for a reason other than "not on Pro" (see #500, #848).
      if (!prompt) return;
      var hasFeature = window.backupridgeAdmin && window.backupridgeAdmin.commerce && window.backupridgeAdmin.commerce.features && window.backupridgeAdmin.commerce.features[group.feature];
      group.contentIds.forEach(function(id) {
        var el = document.getElementById(id);
        if (el) el.style.display = hasFeature ? '' : 'none';
      });
      if (!hasFeature) applyTierGatedPromptCopy(group.promptId, group.feature);
      prompt.style.display = hasFeature ? 'none' : '';
      if (!hasFeature && group.feature === 'mysqldump_export') {
        // Unlike the checkbox-based gates above (naturally omitted from FormData when
        // unchecked), the hidden <select> here would otherwise keep submitting a stale
        // mysqldump/auto value restored from before a license lapse (#1000). The server
        // coerces this too, but resetting it here keeps the DOM state honest.
        var dbMethodEl = document.getElementById('backupridge-db-method');
        if (dbMethodEl) dbMethodEl.value = 'php';
      }
    });
  };

  /**
   */
  backupridgeAdmin.Settings.initAdvancedSchedules = function() {
    var wrap = document.getElementById('backupridge-advanced-schedules-wrap');
    var upgrade = document.getElementById('backupridge-schedules-offer-prompt');
    var content = document.getElementById('backupridge-schedules-content');
    var licensePrompt = document.getElementById('backupridge-schedules-license-prompt');
    if (!wrap) return;
    var hasFeature = window.backupridgeAdmin && window.backupridgeAdmin.commerce && window.backupridgeAdmin.commerce.features && window.backupridgeAdmin.commerce.features.advanced_scheduling;
    if (hasFeature) {
      if (upgrade) upgrade.style.display = 'none';
      if (licensePrompt) licensePrompt.style.display = 'none';
      if (content) content.style.display = 'block';
      this.loadSchedules();
      this.bindScheduleEvents();
    } else if (licensePrompt) {
      // This markup only exists in the Pro build branch, so its presence means the feature
      // is off for a reason other than "not on Pro" (see #500).
      if (content) content.style.display = 'none';
      applyTierGatedPromptCopy('backupridge-schedules-license-prompt', 'advanced_scheduling');
      licensePrompt.style.display = '';
    } else {
      if (upgrade) upgrade.style.display = '';
      if (content) content.style.display = 'none';
    }
  };

  backupridgeAdmin.Settings.loadSchedules = function() {
    if (!window.backupridgeAdmin || !window.backupridgeAdmin.ajaxUrl || !window.backupridgeAdmin.nonce) return;
    var tbody = document.getElementById('backupridge-schedules-tbody');
    var summary = document.getElementById('backupridge-schedules-summary');
    if (tbody) {
      var loadingText = (window.backupridgeAdmin.i18n && window.backupridgeAdmin.i18n.loading)
        ? window.backupridgeAdmin.i18n.loading
        : settingsTr('loading', 'Loading…');
      tbody.innerHTML = '<tr><td colspan="6">' + escapeHtmlCell(loadingText) + '</td></tr>';
    }
    fetchWithTimeout(window.backupridgeAdmin.ajaxUrl, {
      method: 'POST',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
      body: new URLSearchParams({ action: 'backupridge_list_schedules', security: window.backupridgeAdmin.nonce }),
    }, BACKUPRIDGE_SETTINGS_FETCH_TIMEOUT_MS)
      .then(function(r) { return r.json(); })
      .then(function(data) {
        var list = (data.success && data.data && data.data.schedules) ? data.data.schedules : {};
        backupridgeAdmin.Settings._schedulesCache = list;
        backupridgeAdmin.Settings.updateIncrementalScheduleWarning();
        if (!tbody) return;
        backupridgeAdmin.Settings.renderSchedulesTable(list);
        if (summary) {
          var ids = Object.keys(list);
          var active = ids.filter(function(id) { return list[id] && list[id].enabled; }).length;
          summary.textContent = settingsTrFmt('schedulesSummary', '%1$d active, %2$d total', active, ids.length);
        }
      })
      .catch(function() {
        if (tbody) tbody.innerHTML = '<tr><td colspan="6">' + escapeHtmlCell(settingsTr('schedulesLoadFailed', 'Failed to load schedules.')) + '</td></tr>';
      });
  };

  backupridgeAdmin.Settings.renderSchedulesTable = function(schedules) {
    var tbody = document.getElementById('backupridge-schedules-tbody');
    if (!tbody) return;
    var ids = Object.keys(schedules);
    if (ids.length === 0) {
      tbody.innerHTML = '<tr><td colspan="6">' + escapeHtmlCell(settingsTr('schedulesEmpty', 'No schedules. Click "Add Schedule" to create one.')) + '</td></tr>';
      return;
    }
    var html = '';
    ids.forEach(function(id) {
      var s = schedules[id];
      var name = (s && s.name) ? s.name : id;
      var hasOverride = s && s.settings_override && typeof s.settings_override === 'object' && Object.keys(s.settings_override).length > 0;
      var nameCell = (name.replace(/</g, '&lt;'));
      if (hasOverride) nameCell += ' <span class="backupridge-pill backupridge-pill--info">' + escapeHtmlCell(settingsTr('schedulePillCustomized', 'Customized')) + '</span>';
      var emDash = settingsTr('hostCapValueEmDash', '—');
      var freq = (s && s.frequency) ? s.frequency : emDash;
      var nextRun = (s && s.next_run_utc) ? new Date(s.next_run_utc * 1000).toLocaleString() : emDash;
      var lastRun = (s && s.last_run_at) ? new Date(s.last_run_at * 1000).toLocaleString() : emDash;
      var status = (s && s.enabled) ? settingsTr('scheduleStatusEnabled', 'Enabled') : settingsTr('scheduleStatusDisabled', 'Disabled');
      html += '<tr data-schedule-id="' + id.replace(/"/g, '&quot;') + '">';
      html += '<td>' + nameCell + '</td>';
      html += '<td>' + (freq.replace(/</g, '&lt;')) + '</td>';
      html += '<td>' + nextRun + '</td>';
      html += '<td>' + lastRun + '</td>';
      html += '<td>' + status + '</td>';
      html += '<td><button type="button" class="backupridge-btn backupridge-btn--small backupridge-schedule-edit" data-id="' + id.replace(/"/g, '&quot;') + '">' + escapeHtmlCell(settingsTr('scheduleActionEdit', 'Edit')) + '</button> ';
      html += '<button type="button" class="backupridge-btn backupridge-btn--small backupridge-schedule-toggle" data-id="' + id.replace(/"/g, '&quot;') + '">' + escapeHtmlCell(s && s.enabled ? settingsTr('scheduleActionDisable', 'Disable') : settingsTr('scheduleActionEnable', 'Enable')) + '</button> ';
      html += '<button type="button" class="backupridge-btn backupridge-btn--small backupridge-schedule-run" data-id="' + id.replace(/"/g, '&quot;') + '">' + escapeHtmlCell(settingsTr('scheduleActionRunNow', 'Run now')) + '</button> ';
      html += '<button type="button" class="backupridge-btn backupridge-btn--small backupridge-schedule-delete" data-id="' + id.replace(/"/g, '&quot;') + '">' + escapeHtmlCell(settingsTr('scheduleActionDelete', 'Delete')) + '</button></td>';
      html += '</tr>';
    });
    tbody.innerHTML = html;
  };

  backupridgeAdmin.Settings.bindScheduleEvents = function() {
    var self = this;
    var addBtn = document.getElementById('backupridge-add-schedule-btn');
    if (addBtn) addBtn.addEventListener('click', function() { self.openScheduleForm(null); });

    var content = document.getElementById('backupridge-schedules-content');
    if (content) content.addEventListener('click', function(e) {
      var id = e.target.getAttribute && e.target.getAttribute('data-id');
      if (!id) return;
      if (e.target.classList.contains('backupridge-schedule-edit')) {
        self.openScheduleForm(id);
      } else if (e.target.classList.contains('backupridge-schedule-toggle')) {
        self.toggleSchedule(id);
      } else if (e.target.classList.contains('backupridge-schedule-run')) {
        self.runScheduleNow(id);
      } else if (e.target.classList.contains('backupridge-schedule-delete')) {
        if (confirm(settingsTr('scheduleDeleteConfirm', 'Delete this schedule?'))) self.deleteSchedule(id);
      }
    });
  };

  backupridgeAdmin.Settings.openScheduleForm = function(scheduleId) {
    if (scheduleId) {
      fetchWithTimeout(window.backupridgeAdmin.ajaxUrl, {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: new URLSearchParams({ action: 'backupridge_get_schedule', security: window.backupridgeAdmin.nonce, schedule_id: scheduleId }),
      }, BACKUPRIDGE_SETTINGS_FETCH_TIMEOUT_MS)
        .then(function(r) { return r.json(); })
        .then(function(data) {
          if (data.success && data.data) {
            backupridgeAdmin.Settings.showScheduleForm(data.data.schedule, data.data.global_settings || {});
          }
        })
        .catch(function() {
          var msg = settingsTr('connectionProblemShort', 'Connection problem. Please try again.');
          if (backupridgeAdmin.Toast && backupridgeAdmin.Toast.show) {
            backupridgeAdmin.Toast.show('error', msg);
          } else {
            alert(msg);
          }
        });
    } else {
      var globalSettings = (window.backupridgeAdmin && window.backupridgeAdmin.globalSettings) ? window.backupridgeAdmin.globalSettings : {};
      backupridgeAdmin.Settings.showScheduleForm(null, globalSettings);
    }
  };

  backupridgeAdmin.Settings.showScheduleForm = function(schedule, globalSettings) {
    globalSettings = globalSettings || (window.backupridgeAdmin && window.backupridgeAdmin.globalSettings) || {};
    var modal = document.getElementById('backupridge-schedule-modal');
    if (!modal) return;
    var name = schedule ? (schedule.name || '') : '';
    var frequency = schedule ? (schedule.frequency || 'backupridge_daily') : 'backupridge_daily';
    var cronExpr = schedule && schedule.cron_expression ? schedule.cron_expression : '';
    var backupType = schedule ? (schedule.backup_type || 'files+db') : 'files+db';
    var storage = schedule && schedule.storage_destinations && schedule.storage_destinations.length ? schedule.storage_destinations : ['local'];
    var componentDefaults = { database: true, themes: true, plugins: true, mu_plugins: true, uploads: true, wp_content_other: true, wp_core: true };
    var rawScheduleComponents = schedule && schedule.backup_components && typeof schedule.backup_components === 'object' ? schedule.backup_components : {};
    var components = Object.assign({}, componentDefaults);
    Object.keys(rawScheduleComponents).forEach(function(k) {
      var nk = k === 'other' ? 'wp_content_other' : (k === 'core' ? 'wp_core' : k);
      if (Object.prototype.hasOwnProperty.call(components, nk)) {
        components[nk] = !!rawScheduleComponents[k];
      }
    });
    var retention = schedule ? (schedule.retention_count || 3) : 3;
    var id = schedule ? schedule.id : null;
    var settingsOverride = (schedule && schedule.settings_override && typeof schedule.settings_override === 'object') ? schedule.settings_override : {};
    // retention_mode defaults to 'inherit' (#415), matching AdvancedScheduler::resolve_schedule_retention_spec()'s
    // fallback for a schedule that has never set an explicit override.
    var retentionMode = (schedule && schedule.retention_mode) ? schedule.retention_mode : 'inherit';
    var retentionGfs = (schedule && schedule.retention_gfs && typeof schedule.retention_gfs === 'object') ? schedule.retention_gfs : {};

    modal.setAttribute('data-schedule-id', id || '');
    document.getElementById('backupridge-schedule-form-name').value = name;
    document.getElementById('backupridge-schedule-form-frequency').value = frequency === 'custom' || (schedule && schedule.frequency === 'custom') ? 'custom' : frequency;
    var cronWrap = document.querySelector('.backupridge-schedule-form-cron-wrap');
    if (cronWrap) {
      cronWrap.style.display = (frequency === 'custom' || (schedule && schedule.frequency === 'custom')) ? 'block' : 'none';
    }
    var cronInput = document.getElementById('backupridge-schedule-form-cron');
    if (cronInput) cronInput.value = cronExpr;
    document.getElementById('backupridge-schedule-form-backup-type').value = backupType;
    document.getElementById('backupridge-schedule-form-retention').value = String(Math.max(1, Math.min(100, retention)));

    var retentionModeInput = document.getElementById('backupridge-schedule-form-retention-mode-' + (['inherit', 'count', 'gfs'].indexOf(retentionMode) !== -1 ? retentionMode : 'inherit'));
    if (retentionModeInput) retentionModeInput.checked = true;
    var retentionGfsDefaults = { last: 1, daily: 7, weekly: 4, monthly: 6, yearly: 0 };
    ['last', 'daily', 'weekly', 'monthly', 'yearly'].forEach(function(tierKey) {
      var tierInput = document.getElementById('backupridge-schedule-form-retention-gfs-' + tierKey);
      if (!tierInput) return;
      var value = retentionGfs[tierKey] !== undefined ? retentionGfs[tierKey] : retentionGfsDefaults[tierKey];
      tierInput.value = String(value);
    });
    var previewResultsEl = document.getElementById('backupridge-schedule-form-retention-preview-results');
    if (previewResultsEl) {
      previewResultsEl.style.display = 'none';
      previewResultsEl.innerHTML = '';
    }
    backupridgeAdmin.Settings.updateScheduleRetentionModeVisibility();

    var compWrap = document.getElementById('backupridge-schedule-form-components');
    if (compWrap) {
      var compOrder = ['database', 'themes', 'plugins', 'mu_plugins', 'uploads', 'wp_content_other', 'wp_core'];
      var compLabels = {
        database: settingsTr('backupComponentDatabase', 'Database'),
        themes: settingsTr('backupComponentThemes', 'Themes'),
        plugins: settingsTr('backupComponentPlugins', 'Plugins'),
        mu_plugins: settingsTr('backupComponentMuPlugins', 'Must-Use Plugins'),
        uploads: settingsTr('backupComponentUploads', 'Uploads'),
        wp_content_other: settingsTr('backupComponentWpContentOther', 'Other wp-content'),
        wp_core: settingsTr('backupComponentWpCore', 'WordPress core'),
      };
      compWrap.innerHTML = '';
      compOrder.forEach(function(k) {
        var checked = components[k] ? ' checked' : '';
        compWrap.innerHTML += '<label class="backupridge-checkbox"><input type="checkbox" name="schedule_components[]" value="' + k + '"' + checked + '><span>' + escapeHtmlCell(compLabels[k]) + '</span></label>';
      });
    }
    var storageWrap = document.getElementById('backupridge-schedule-form-storage');
    if (storageWrap) {
      storageWrap.innerHTML = '<label class="backupridge-checkbox"><input type="checkbox" name="schedule_storage[]" value="local"' + (storage.indexOf('local') !== -1 ? ' checked' : '') + '><span>' + escapeHtmlCell(settingsTr('storage_type_local', 'Local')) + '</span></label>';
    }

    backupridgeAdmin.Settings.renderScheduleOverrides(globalSettings, settingsOverride);
    backupridgeAdmin.Settings.openScheduleModal();
  };

  backupridgeAdmin.Settings.renderScheduleOverrides = function(globalSettings, settingsOverride) {
    var container = document.getElementById('backupridge-schedule-overrides');
    if (!container) return;
    var overrides = [
      { key: 'incremental_enabled', lk: 'scheduleOverrideIncremental', fb: 'Incremental backups', type: 'checkbox', globalKey: 'incremental_enabled' },
      { key: 'encrypt_archive', lk: 'scheduleOverrideEncrypt', fb: 'Encrypt archive', type: 'checkbox', globalKey: 'encrypt_archive' },
      { key: 'archive_max_size_mb', lk: 'scheduleOverrideArchiveMaxMb', fb: 'Max archive size (MB)', type: 'number', min: 25, globalKey: 'archive_max_size_mb' },
      { key: 'exclude_files_larger_than_mb', lk: 'scheduleOverrideExcludeLargeMb', fb: 'Exclude files larger than (MB)', type: 'number', min: 0, globalKey: 'exclude_files_larger_than_mb' },
      { key: 'db_table_exclusions', lk: 'scheduleOverrideDbTableExclusions', fb: 'DB table exclusions (comma-separated)', type: 'text', globalKey: 'db_table_exclusions' },
      { key: 'custom_exclusion_patterns', lk: 'scheduleOverrideCustomExclusions', fb: 'Custom exclusion patterns (one per line)', type: 'textarea', globalKey: 'custom_exclusion_patterns' },
    ];
    var html = '';
    overrides.forEach(function(o) {
      var label = settingsTr(o.lk, o.fb);
      var globalVal = globalSettings[o.globalKey];
      var disp = globalVal === undefined || globalVal === '' ? settingsTr('hostCapValueEmDash', '—') : (typeof globalVal === 'object' ? JSON.stringify(globalVal) : String(globalVal));
      var isOn = o.key in settingsOverride;
      var val = isOn ? settingsOverride[o.key] : (globalVal !== undefined ? globalVal : '');
      var control = '';
      if (o.type === 'checkbox') {
        control = '<input type="checkbox" class="backupridge-schedule-override__control" data-key="' + o.key + '"' + (val ? ' checked' : '') + '>';
      } else if (o.type === 'select') {
        control = '<select class="backupridge-input backupridge-schedule-override__control" data-key="' + o.key + '">';
        (o.options || []).forEach(function(opt) {
          control += '<option value="' + opt + '"' + (val === opt ? ' selected' : '') + '>' + opt + '</option>';
        });
        control += '</select>';
      } else if (o.type === 'number') {
        control = '<input type="number" class="backupridge-input backupridge-schedule-override__control" data-key="' + o.key + '" value="' + (val !== undefined && val !== '' ? val : '') + '" min="' + (o.min !== undefined ? o.min : 0) + '">';
      } else if (o.type === 'textarea') {
        var textVal = Array.isArray(val) ? val.join('\n') : (val || '');
        control = '<textarea class="backupridge-input backupridge-schedule-override__control" data-key="' + o.key + '" rows="2">' + textVal.replace(/</g, '&lt;') + '</textarea>';
      } else {
        control = '<input type="text" class="backupridge-input backupridge-schedule-override__control" data-key="' + o.key + '" value="' + (val !== undefined && val !== '' ? String(val).replace(/"/g, '&quot;').replace(/</g, '&lt;') : '') + '">';
      }
      html += '<div class="backupridge-schedule-override" data-key="' + o.key + '">';
      html += '<label class="backupridge-schedule-override__toggle"><input type="checkbox" class="backupridge-schedule-override-toggle"' + (isOn ? ' checked' : '') + ' aria-label="' + escapeHtmlCell(settingsTrFmt('scheduleOverrideAria', 'Override %s', label)) + '"></label>';
      html += '<span class="backupridge-schedule-override__label">' + escapeHtmlCell(label) + '</span>';
      html += '<span class="backupridge-schedule-override__global">' + escapeHtmlCell(settingsTrFmt('scheduleOverrideGlobal', '(Global: %s)', disp)) + '</span>';
      html += '<div class="backupridge-schedule-override__control-wrap" style="' + (isOn ? '' : 'display:none;') + '">' + control + '</div>';
      html += '</div>';
    });
    container.innerHTML = html;
    container.querySelectorAll('.backupridge-schedule-override-toggle').forEach(function(tog) {
      tog.addEventListener('change', function() {
        var row = tog.closest('.backupridge-schedule-override');
        var wrap = row && row.querySelector('.backupridge-schedule-override__control-wrap');
        if (wrap) wrap.style.display = tog.checked ? '' : 'none';
      });
    });
  };

  backupridgeAdmin.Settings.openScheduleModal = function() {
    var modal = document.getElementById('backupridge-schedule-modal');
    if (modal) {
      modal.classList.add('is-open');
      modal.setAttribute('aria-hidden', 'false');
    }
  };

  backupridgeAdmin.Settings.closeScheduleModal = function() {
    var modal = document.getElementById('backupridge-schedule-modal');
    if (modal) {
      modal.classList.remove('is-open');
      modal.setAttribute('aria-hidden', 'true');
    }
  };

  backupridgeAdmin.Settings.collectScheduleFormData = function() {
    var nameEl = document.getElementById('backupridge-schedule-form-name');
    var name = nameEl && nameEl.value ? nameEl.value.trim() : '';
    var freqEl = document.getElementById('backupridge-schedule-form-frequency');
    var frequency = freqEl ? freqEl.value : 'backupridge_daily';
    var cronEl = document.getElementById('backupridge-schedule-form-cron');
    var cronExpression = (frequency === 'custom' && cronEl && cronEl.value) ? cronEl.value.trim() : '';
    var backupEl = document.getElementById('backupridge-schedule-form-backup-type');
    var retEl = document.getElementById('backupridge-schedule-form-retention');
    var retention = retEl ? Math.max(1, Math.min(100, parseInt(retEl.value, 10) || 3)) : 3;
    var retentionModeRadio = document.querySelector('input[name="schedule_retention_mode"]:checked');
    var retentionMode = retentionModeRadio ? retentionModeRadio.value : 'inherit';
    var retentionGfs = backupridgeAdmin.Settings.readScheduleRetentionGfsSpec ? backupridgeAdmin.Settings.readScheduleRetentionGfsSpec() : null;
    var components = {};
    document.querySelectorAll('#backupridge-schedule-form-components input[name="schedule_components[]"]:checked').forEach(function(c) {
      components[c.value] = true;
    });
    var storage = [];
    document.querySelectorAll('#backupridge-schedule-form-storage input[name="schedule_storage[]"]:checked').forEach(function(s) {
      storage.push(s.value);
    });
    if (storage.length === 0) storage = ['local'];

    var settingsOverride = {};
    document.querySelectorAll('#backupridge-schedule-overrides .backupridge-schedule-override').forEach(function(row) {
      var toggle = row.querySelector('.backupridge-schedule-override-toggle');
      if (!toggle || !toggle.checked) return;
      var key = row.getAttribute('data-key');
      var control = row.querySelector('.backupridge-schedule-override__control');
      if (!key || !control) return;
      var val = control.type === 'checkbox' ? control.checked : control.value;
      if (control.tagName === 'TEXTAREA') {
        val = val ? val.split('\n').map(function(s) { return s.trim(); }).filter(Boolean) : [];
      }
      if (key === 'archive_max_size_mb' || key === 'exclude_files_larger_than_mb') val = parseInt(val, 10);
      if (key === 'db_table_exclusions' && typeof val === 'string') val = val ? val.split(',').map(function(s) { return s.trim(); }).filter(Boolean) : [];
      settingsOverride[key] = val;
    });

    return {
      name: name,
      frequency: frequency,
      cron_expression: cronExpression,
      backup_type: backupEl ? backupEl.value : 'files+db',
      backup_components: components,
      storage_destinations: storage,
      retention_count: retention,
      retention_mode: retentionMode,
      retention_gfs: retentionGfs,
      enabled: true,
      settings_override: settingsOverride,
    };
  };

  backupridgeAdmin.Settings.submitScheduleForm = function(existingId) {
    var data = backupridgeAdmin.Settings.collectScheduleFormData();
    if (!data.name) { alert(settingsTr('scheduleNameRequired', 'Name is required.')); return; }
    var action = existingId ? 'backupridge_update_schedule' : 'backupridge_create_schedule';
    var body = new URLSearchParams({
      action: action,
      security: window.backupridgeAdmin.nonce,
      'schedule[name]': data.name,
      'schedule[frequency]': data.frequency,
      'schedule[backup_type]': data.backup_type,
      'schedule[retention_count]': String(data.retention_count),
      'schedule[retention_mode]': data.retention_mode || 'inherit',
      'schedule[enabled]': '1',
      settings_override: JSON.stringify(data.settings_override),
    });
    if (data.cron_expression) body.append('schedule[cron_expression]', data.cron_expression);
    if (data.retention_gfs) {
      ['last', 'daily', 'weekly', 'monthly', 'yearly'].forEach(function(tierKey) {
        body.append('schedule[retention_gfs][' + tierKey + ']', String(data.retention_gfs[tierKey]));
      });
    }
    (data.storage_destinations || []).forEach(function(s) {
      body.append('schedule[storage_destinations][]', s);
    });
    Object.keys(data.backup_components || {}).forEach(function(k) {
      body.append('schedule[backup_components][' + k + ']', data.backup_components[k] ? '1' : '0');
    });
    if (existingId) body.append('schedule_id', existingId);
    fetchWithTimeout(window.backupridgeAdmin.ajaxUrl, { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: body }, BACKUPRIDGE_SETTINGS_FETCH_TIMEOUT_MS)
      .then(function(r) { return r.json(); })
      .then(function(resp) {
        backupridgeAdmin.Settings.closeScheduleModal();
        if (resp.success) backupridgeAdmin.Settings.loadSchedules();
        else {
          var errMsg = resp.data && (resp.data.message || resp.data) || settingsTr('scheduleSaveFailedGeneric', 'Could not save schedule.');
          if (backupridgeAdmin.Toast && backupridgeAdmin.Toast.show) {
            backupridgeAdmin.Toast.show('error', typeof errMsg === 'string' ? errMsg : settingsTr('scheduleSaveFailedGeneric', 'Could not save schedule.'));
          } else {
            alert(typeof errMsg === 'string' ? errMsg : settingsTr('scheduleSaveFailedGeneric', 'Could not save schedule.'));
          }
        }
      })
      .catch(function() {
        var msg = settingsTr('networkRequestFailed', 'Request failed. Connection problem. Please try again.');
        if (backupridgeAdmin.Toast && backupridgeAdmin.Toast.show) {
          backupridgeAdmin.Toast.show('error', msg);
        } else {
          alert(msg);
        }
        backupridgeAdmin.Settings.closeScheduleModal();
      });
  };

  (function bindScheduleModalEvents() {
    var modal = document.getElementById('backupridge-schedule-modal');
    if (!modal) return;
    var backdrop = modal.querySelector('.backupridge-schedule-modal__backdrop');
    var closeBtn = modal.querySelector('.backupridge-schedule-modal__close');
    var cancelBtn = modal.querySelector('.backupridge-schedule-modal-cancel');
    var submitBtn = modal.querySelector('.backupridge-schedule-form-submit');
    function close() { backupridgeAdmin.Settings.closeScheduleModal(); }
    if (backdrop) backdrop.addEventListener('click', close);
    if (closeBtn) closeBtn.addEventListener('click', close);
    if (cancelBtn) cancelBtn.addEventListener('click', close);
    if (submitBtn) {
      submitBtn.addEventListener('click', function() {
        var id = modal.getAttribute('data-schedule-id') || null;
        if (id === '') id = null;
        backupridgeAdmin.Settings.submitScheduleForm(id);
      });
    }
    var freqEl = document.getElementById('backupridge-schedule-form-frequency');
    if (freqEl) {
      freqEl.addEventListener('change', function() {
        var cronWrap = document.querySelector('.backupridge-schedule-form-cron-wrap');
        if (cronWrap) cronWrap.style.display = this.value === 'custom' ? 'block' : 'none';
      });
    }
  })();

  backupridgeAdmin.Settings.toggleSchedule = function(id) {
    var body = new URLSearchParams({ action: 'backupridge_toggle_schedule', security: window.backupridgeAdmin.nonce, schedule_id: id });
    fetchWithTimeout(window.backupridgeAdmin.ajaxUrl, { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: body }, BACKUPRIDGE_SETTINGS_FETCH_TIMEOUT_MS)
      .then(function(r) { return r.json(); })
      .then(function(data) { if (data.success) backupridgeAdmin.Settings.loadSchedules(); })
      .catch(function() {
        var msg = settingsTr('connectionProblemShort', 'Connection problem. Please try again.');
        if (backupridgeAdmin.Toast && backupridgeAdmin.Toast.show) {
          backupridgeAdmin.Toast.show('error', msg);
        } else {
          alert(msg);
        }
        backupridgeAdmin.Settings.loadSchedules();
      });
  };

  backupridgeAdmin.Settings.runScheduleNow = function(id) {
    var body = new URLSearchParams({ action: 'backupridge_run_schedule_now', security: window.backupridgeAdmin.nonce, schedule_id: id });
    fetchWithTimeout(window.backupridgeAdmin.ajaxUrl, { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: body }, BACKUPRIDGE_SETTINGS_FETCH_TIMEOUT_MS)
      .then(function(r) { return r.json(); })
      .then(function(data) {
        if (data.success) {
          backupridgeAdmin.Settings.loadSchedules();
          var okMsg = settingsTr('scheduleBackupStartedToast', 'Backup started.');
          if (backupridgeAdmin.Toast && backupridgeAdmin.Toast.show) {
            backupridgeAdmin.Toast.show('success', okMsg);
          } else {
            alert(okMsg);
          }
        } else {
          var failMsg = typeof data.data === 'string' ? data.data : settingsTr('scheduleBackupStartFailed', 'Failed to start backup.');
          if (backupridgeAdmin.Toast && backupridgeAdmin.Toast.show) {
            backupridgeAdmin.Toast.show('error', failMsg);
          } else {
            alert(failMsg);
          }
        }
      })
      .catch(function() {
        var msg = settingsTr('connectionProblemShort', 'Connection problem. Please try again.');
        if (backupridgeAdmin.Toast && backupridgeAdmin.Toast.show) {
          backupridgeAdmin.Toast.show('error', msg);
        } else {
          alert(msg);
        }
        backupridgeAdmin.Settings.loadSchedules();
      });
  };

  backupridgeAdmin.Settings.deleteSchedule = function(id) {
    var body = new URLSearchParams({ action: 'backupridge_delete_schedule', security: window.backupridgeAdmin.nonce, schedule_id: id });
    fetchWithTimeout(window.backupridgeAdmin.ajaxUrl, { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: body }, BACKUPRIDGE_SETTINGS_FETCH_TIMEOUT_MS)
      .then(function(r) { return r.json(); })
      .then(function(data) { if (data.success) backupridgeAdmin.Settings.loadSchedules(); })
      .catch(function() {
        var msg = settingsTr('connectionProblemShort', 'Connection problem. Please try again.');
        if (backupridgeAdmin.Toast && backupridgeAdmin.Toast.show) {
          backupridgeAdmin.Toast.show('error', msg);
        } else {
          alert(msg);
        }
        backupridgeAdmin.Settings.loadSchedules();
      });
  };

  /**
   *
   * Initial data comes from window.backupridgeAdmin.globalSettings.webhooks
   * (already present in the page's localized settings dump, same as every
   * other saved setting -- see AdminPage::localize) rather than a separate
   * AJAX list call; save/delete responses update the in-memory cache and
   * re-render locally instead of re-fetching the whole list.
   */
  backupridgeAdmin.Settings.initWebhooksUI = function() {
    var wrap = document.getElementById('backupridge-webhooks-wrap');
    if (!wrap) {
      return;
    }
    var globalSettings = (window.backupridgeAdmin && window.backupridgeAdmin.globalSettings) || {};
    backupridgeAdmin.Settings._webhooksCache = Array.isArray(globalSettings.webhooks) ? globalSettings.webhooks.slice() : [];
    backupridgeAdmin.Settings.renderWebhooksTable(backupridgeAdmin.Settings._webhooksCache);
    backupridgeAdmin.Settings.initWebhookChips();

    var addBtn = document.getElementById('backupridge-webhook-add-btn');
    if (addBtn) {
      addBtn.addEventListener('click', function() {
        backupridgeAdmin.Settings.openWebhookForm(null);
      });
    }

    var cancelBtn = document.getElementById('backupridge-webhook-entry-cancel-btn');
    if (cancelBtn) {
      cancelBtn.addEventListener('click', function() {
        backupridgeAdmin.Settings.closeWebhookForm();
      });
    }

    var saveBtn = document.getElementById('backupridge-webhook-entry-save-btn');
    if (saveBtn) {
      saveBtn.addEventListener('click', function() {
        backupridgeAdmin.Settings.saveWebhookEntry();
      });
    }

    var testBtn = document.getElementById('backupridge-webhook-entry-test-btn');
    if (testBtn) {
      testBtn.addEventListener('click', function() {
        backupridgeAdmin.Settings.testWebhookEntry();
      });
    }

    var addHeaderBtn = document.getElementById('backupridge-webhook-entry-add-header-btn');
    if (addHeaderBtn) {
      addHeaderBtn.addEventListener('click', function() {
        backupridgeAdmin.Settings.addWebhookHeaderRow('', '');
      });
    }

    var tbody = document.getElementById('backupridge-webhooks-tbody');
    if (tbody) {
      tbody.addEventListener('click', function(e) {
        var editBtn = e.target.closest('.backupridge-webhook-edit');
        if (editBtn) {
          var id = editBtn.getAttribute('data-id');
          var entry = backupridgeAdmin.Settings._webhooksCache.filter(function(w) { return w && w.id === id; })[0];
          if (entry) backupridgeAdmin.Settings.openWebhookForm(entry);
          return;
        }
        var deleteBtn = e.target.closest('.backupridge-webhook-delete');
        if (deleteBtn) {
          backupridgeAdmin.Settings.deleteWebhookEntry(deleteBtn.getAttribute('data-id'));
        }
      });
    }
  };

  /**
   * Render the webhooks list table from an in-memory array of entries.
   *
   * @param {Array} webhooks Webhook entries (id, name, url, events, enabled, has_secret).
   * @return {void}
   */
  backupridgeAdmin.Settings.renderWebhooksTable = function(webhooks) {
    var tbody = document.getElementById('backupridge-webhooks-tbody');
    if (!tbody) {
      return;
    }
    if (!webhooks || webhooks.length === 0) {
      tbody.innerHTML = '<tr><td colspan="5">' + escapeHtmlCell(settingsTr('webhooksEmpty', 'No webhooks configured.')) + '</td></tr>';
      return;
    }
    var html = '';
    webhooks.forEach(function(w) {
      var id = w && w.id ? String(w.id) : '';
      var name = w && w.name ? String(w.name) : '';
      var url = w && w.url ? String(w.url) : '';
      var truncatedUrl = url.length > 40 ? url.slice(0, 37) + '...' : url;
      var events = (w && Array.isArray(w.events)) ? w.events.join(', ') : '';
      var enabled = !!(w && w.enabled);
      html += '<tr data-webhook-id="' + escapeHtmlCell(id) + '">';
      html += '<td>' + escapeHtmlCell(name) + '</td>';
      html += '<td title="' + escapeHtmlCell(url) + '">' + escapeHtmlCell(truncatedUrl) + '</td>';
      html += '<td>' + escapeHtmlCell(events) + '</td>';
      html += '<td>' + escapeHtmlCell(enabled ? settingsTr('webhookEnabledYes', 'Yes') : settingsTr('webhookEnabledNo', 'No')) + '</td>';
      html += '<td>';
      html += '<button type="button" class="backupridge-btn backupridge-btn--small backupridge-webhook-edit" data-id="' + escapeHtmlCell(id) + '">' + escapeHtmlCell(settingsTr('webhookActionEdit', 'Edit')) + '</button> ';
      html += '<button type="button" class="backupridge-btn backupridge-btn--small backupridge-webhook-delete" data-id="' + escapeHtmlCell(id) + '">' + escapeHtmlCell(settingsTr('webhookActionDelete', 'Delete')) + '</button>';
      html += '</td>';
      html += '</tr>';
    });
    tbody.innerHTML = html;
  };

  /**
   * Open the add/edit form panel. Passing null clears it for a new entry;
   * passing an entry populates every field for editing (secret field is
   * always left blank -- it never round-trips to the browser, see #913).
   *
   * @param {?Object} entry Webhook entry to edit, or null to add.
   * @return {void}
   */
  backupridgeAdmin.Settings.openWebhookForm = function(entry) {
    var panel = document.getElementById('backupridge-webhook-entry-form-panel');
    var title = document.getElementById('backupridge-webhook-entry-form-title');
    var idField = document.getElementById('backupridge-webhook-entry-id');
    var nameField = document.getElementById('backupridge-webhook-entry-name');
    var urlField = document.getElementById('backupridge-webhook-entry-url');
    var enabledField = document.getElementById('backupridge-webhook-entry-enabled');
    var templateField = document.getElementById('backupridge-webhook-entry-template');
    var secretField = document.getElementById('backupridge-webhook-entry-secret');
    var secretHelp = document.getElementById('backupridge-webhook-entry-secret-help');
    var resultEl = document.getElementById('backupridge-webhook-entry-test-result');
    if (!panel) return;

    idField.value = entry && entry.id ? entry.id : '';
    nameField.value = entry && entry.name ? entry.name : '';
    urlField.value = entry && entry.url ? entry.url : '';
    enabledField.checked = entry ? !!entry.enabled : true;
    templateField.value = (entry && entry.template) ? entry.template : '';
    secretField.value = '';
    if (secretHelp) secretHelp.style.display = (entry && entry.has_secret) ? '' : 'none';
    if (resultEl) { resultEl.textContent = ''; resultEl.className = ''; }

    var events = (entry && Array.isArray(entry.events)) ? entry.events : [];
    document.querySelectorAll('.backupridge-webhook-entry-event').forEach(function(cb) {
      cb.checked = events.indexOf(cb.value) !== -1;
    });

    backupridgeAdmin.Settings.renderWebhookHeaderRows((entry && entry.headers) ? entry.headers : {});

    if (title) {
      title.textContent = entry ? settingsTr('webhookEditTitle', 'Edit Webhook') : settingsTr('webhookAddTitle', 'Add Webhook');
    }
    panel.style.display = '';
    nameField.focus();
  };

  /**
   * Hide and reset the add/edit form panel.
   *
   * @return {void}
   */
  backupridgeAdmin.Settings.closeWebhookForm = function() {
    var panel = document.getElementById('backupridge-webhook-entry-form-panel');
    if (panel) panel.style.display = 'none';
  };

  /**
   * Render the custom-headers key/value repeater rows.
   *
   * @param {Object} headers Map of header name to value.
   * @return {void}
   */
  backupridgeAdmin.Settings.renderWebhookHeaderRows = function(headers) {
    var rows = document.getElementById('backupridge-webhook-entry-headers-rows');
    if (!rows) return;
    rows.innerHTML = '';
    Object.keys(headers || {}).forEach(function(name) {
      backupridgeAdmin.Settings.addWebhookHeaderRow(name, headers[name]);
    });
  };

  /**
   * Append one header name/value row with a remove button.
   *
   * @param {string} name  Header name.
   * @param {string} value Header value.
   * @return {void}
   */
  backupridgeAdmin.Settings.addWebhookHeaderRow = function(name, value) {
    var rows = document.getElementById('backupridge-webhook-entry-headers-rows');
    if (!rows) return;
    var row = document.createElement('div');
    row.className = 'backupridge-webhook-header-row backupridge-mt-sm';
    var nameInput = document.createElement('input');
    nameInput.type = 'text';
    nameInput.className = 'backupridge-input backupridge-webhook-header-name';
    nameInput.placeholder = settingsTr('webhookHeaderNamePlaceholder', 'Header name');
    nameInput.value = name || '';
    var valueInput = document.createElement('input');
    valueInput.type = 'text';
    valueInput.className = 'backupridge-input backupridge-webhook-header-value';
    valueInput.placeholder = settingsTr('webhookHeaderValuePlaceholder', 'Header value');
    valueInput.value = value || '';
    var removeBtn = document.createElement('button');
    removeBtn.type = 'button';
    removeBtn.className = 'backupridge-btn backupridge-btn--small';
    removeBtn.textContent = settingsTr('webhookHeaderRemove', 'Remove');
    removeBtn.addEventListener('click', function() {
      row.remove();
    });
    row.appendChild(nameInput);
    row.appendChild(valueInput);
    row.appendChild(removeBtn);
    rows.appendChild(row);
  };

  /**
   * Read the header repeater rows back into a plain object.
   *
   * @return {Object}
   */
  backupridgeAdmin.Settings.collectWebhookHeaders = function() {
    var headers = {};
    document.querySelectorAll('#backupridge-webhook-entry-headers-rows .backupridge-webhook-header-row').forEach(function(row) {
      var nameEl = row.querySelector('.backupridge-webhook-header-name');
      var valueEl = row.querySelector('.backupridge-webhook-header-value');
      var name = nameEl ? nameEl.value.trim() : '';
      if (name) {
        headers[name] = valueEl ? valueEl.value : '';
      }
    });
    return headers;
  };

  /**
   * Insert-at-cursor variable chips for the custom payload template textarea,
   * reusing the exact click/selectionStart/selectionEnd interaction built for
   * the Pro filename template chips (initFilenameTemplateUI, #913).
   *
   * @return {void}
   */
  backupridgeAdmin.Settings.initWebhookChips = function() {
    var chipsEl = document.getElementById('backupridge-webhook-entry-chips');
    var input = document.getElementById('backupridge-webhook-entry-template');
    if (!chipsEl || !input || !window.backupridgeAdmin) return;
    var variables = Array.isArray(backupridgeAdmin.webhookTemplateVariables) ? backupridgeAdmin.webhookTemplateVariables : [];
    variables.forEach(function(name) {
      var chip = document.createElement('button');
      chip.type = 'button';
      chip.className = 'backupridge-filename-chip';
      chip.textContent = '{' + name + '}';
      chip.dataset.placeholder = name;
      chip.addEventListener('click', function() {
        var token = '{' + name + '}';
        var start = input.selectionStart;
        var end = input.selectionEnd;
        var val = input.value;
        input.value = val.slice(0, start) + token + val.slice(end);
        input.selectionStart = input.selectionEnd = start + token.length;
        input.focus();
      });
      chipsEl.appendChild(chip);
    });
  };

  /**
   * Collect the current form field values into a plain object for save/test requests.
   *
   * @return {Object}
   */
  backupridgeAdmin.Settings.collectWebhookFormData = function() {
    var events = [];
    document.querySelectorAll('.backupridge-webhook-entry-event:checked').forEach(function(cb) {
      events.push(cb.value);
    });
    return {
      id: document.getElementById('backupridge-webhook-entry-id').value,
      name: document.getElementById('backupridge-webhook-entry-name').value.trim(),
      url: document.getElementById('backupridge-webhook-entry-url').value.trim(),
      events: events,
      enabled: document.getElementById('backupridge-webhook-entry-enabled').checked,
      template: document.getElementById('backupridge-webhook-entry-template').value,
      secret: document.getElementById('backupridge-webhook-entry-secret').value,
      headers: backupridgeAdmin.Settings.collectWebhookHeaders()
    };
  };

  /**
   * Save (add or edit) the entry currently in the form.
   *
   * @return {void}
   */
  backupridgeAdmin.Settings.saveWebhookEntry = function() {
    if (!window.backupridgeAdmin || !window.backupridgeAdmin.ajaxUrl || !window.backupridgeAdmin.nonce) return;
    var data = backupridgeAdmin.Settings.collectWebhookFormData();
    if (!data.name || !data.url) {
      if (backupridgeAdmin.Toast) {
        backupridgeAdmin.Toast.show('error', settingsTr('webhookNameUrlRequired', 'Name and a valid HTTPS URL are required.'));
      }
      return;
    }
    var saveBtn = document.getElementById('backupridge-webhook-entry-save-btn');
    if (saveBtn) saveBtn.disabled = true;

    var body = new URLSearchParams({
      action: 'backupridge_save_webhook',
      security: window.backupridgeAdmin.nonce,
      id: data.id,
      name: data.name,
      url: data.url,
      enabled: data.enabled ? '1' : '',
      template: data.template,
      secret: data.secret,
      headers: JSON.stringify(data.headers)
    });
    data.events.forEach(function(ev) { body.append('events[]', ev); });

    fetchWithTimeout(window.backupridgeAdmin.ajaxUrl, { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: body }, BACKUPRIDGE_SETTINGS_FETCH_TIMEOUT_MS)
      .then(function(r) { return r.json(); })
      .then(function(response) {
        if (saveBtn) saveBtn.disabled = false;
        if (response && response.success && response.data && response.data.webhook) {
          var cache = backupridgeAdmin.Settings._webhooksCache;
          var idx = -1;
          for (var i = 0; i < cache.length; i++) {
            if (cache[i] && cache[i].id === response.data.webhook.id) { idx = i; break; }
          }
          if (idx === -1) {
            cache.push(response.data.webhook);
          } else {
            cache[idx] = response.data.webhook;
          }
          backupridgeAdmin.Settings.renderWebhooksTable(cache);
          backupridgeAdmin.Settings.closeWebhookForm();
          if (backupridgeAdmin.Toast) {
            backupridgeAdmin.Toast.show('success', response.data.message || settingsTr('webhookSaved', 'Webhook saved.'));
          }
        } else if (backupridgeAdmin.Toast) {
          backupridgeAdmin.Toast.show('error', (response && response.data && response.data.message) || settingsTr('webhookSaveFailed', 'Failed to save webhook.'));
        }
      })
      .catch(function() {
        if (saveBtn) saveBtn.disabled = false;
        if (backupridgeAdmin.Toast) {
          backupridgeAdmin.Toast.show('error', settingsTr('connectionProblemShort', 'Connection problem. Please try again.'));
        }
      });
  };

  /**
   * Delete a webhook entry by id, after a confirmation prompt.
   *
   * @param {string} id Webhook id.
   * @return {void}
   */
  backupridgeAdmin.Settings.deleteWebhookEntry = function(id) {
    if (!id || !window.backupridgeAdmin || !window.backupridgeAdmin.ajaxUrl || !window.backupridgeAdmin.nonce) return;
    if (!window.confirm(settingsTr('webhookDeleteConfirm', 'Delete this webhook?'))) return;

    var body = new URLSearchParams({ action: 'backupridge_delete_webhook', security: window.backupridgeAdmin.nonce, id: id });
    fetchWithTimeout(window.backupridgeAdmin.ajaxUrl, { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: body }, BACKUPRIDGE_SETTINGS_FETCH_TIMEOUT_MS)
      .then(function(r) { return r.json(); })
      .then(function(response) {
        if (response && response.success) {
          backupridgeAdmin.Settings._webhooksCache = backupridgeAdmin.Settings._webhooksCache.filter(function(w) { return w && w.id !== id; });
          backupridgeAdmin.Settings.renderWebhooksTable(backupridgeAdmin.Settings._webhooksCache);
          if (backupridgeAdmin.Toast) {
            backupridgeAdmin.Toast.show('success', response.data && response.data.message || settingsTr('webhookDeleted', 'Webhook deleted.'));
          }
        } else if (backupridgeAdmin.Toast) {
          backupridgeAdmin.Toast.show('error', (response && response.data && response.data.message) || settingsTr('webhookDeleteFailed', 'Failed to delete webhook.'));
        }
      })
      .catch(function() {
        if (backupridgeAdmin.Toast) {
          backupridgeAdmin.Toast.show('error', settingsTr('connectionProblemShort', 'Connection problem. Please try again.'));
        }
      });
  };

  /**
   * Send a synchronous test POST using the form's current (unsaved) values,
   * showing success/failure inline next to the button (#913 spec).
   *
   * @return {void}
   */
  backupridgeAdmin.Settings.testWebhookEntry = function() {
    if (!window.backupridgeAdmin || !window.backupridgeAdmin.ajaxUrl || !window.backupridgeAdmin.nonce) return;
    var data = backupridgeAdmin.Settings.collectWebhookFormData();
    var resultEl = document.getElementById('backupridge-webhook-entry-test-result');
    var testBtn = document.getElementById('backupridge-webhook-entry-test-btn');
    if (!data.url) {
      if (resultEl) {
        resultEl.textContent = settingsTr('webhookUrlRequired', 'Enter a URL first.');
        resultEl.className = 'backupridge-form-group__help backupridge-form-group__help--error';
      }
      return;
    }
    if (testBtn) testBtn.disabled = true;
    if (resultEl) { resultEl.textContent = settingsTr('testingEllipsis', 'Testing…'); resultEl.className = 'backupridge-form-group__help'; }

    var body = new URLSearchParams({
      action: 'backupridge_test_webhook_advanced',
      security: window.backupridgeAdmin.nonce,
      id: data.id,
      url: data.url,
      template: data.template,
      secret: data.secret,
      headers: JSON.stringify(data.headers)
    });

    fetchWithTimeout(window.backupridgeAdmin.ajaxUrl, { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: body }, BACKUPRIDGE_SETTINGS_FETCH_TIMEOUT_MS)
      .then(function(r) { return r.json(); })
      .then(function(response) {
        if (testBtn) testBtn.disabled = false;
        if (!resultEl) return;
        if (response && response.success) {
          resultEl.textContent = (response.data && response.data.message) || settingsTr('testWebhookSent', 'Test webhook sent.');
          resultEl.className = 'backupridge-form-group__help';
        } else {
          resultEl.textContent = (response && response.data && response.data.message) || settingsTr('testWebhookFailed', 'Test webhook failed.');
          resultEl.className = 'backupridge-form-group__help backupridge-form-group__help--error';
        }
      })
      .catch(function() {
        if (testBtn) testBtn.disabled = false;
        if (resultEl) {
          resultEl.textContent = settingsTr('connectionProblemShort', 'Connection problem. Please try again.');
          resultEl.className = 'backupridge-form-group__help backupridge-form-group__help--error';
        }
      });
  };

  // Initialize on DOM ready
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', function() {
      backupridgeAdmin.Settings.init();
    });
  } else {
    backupridgeAdmin.Settings.init();
  }

})();

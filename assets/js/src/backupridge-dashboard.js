/**
 * BackupRidge - Dashboard JavaScript
 * Version: 1.0.0
 */

(function() {
  'use strict';

  window.backupridgeAdmin = window.backupridgeAdmin || {};
  backupridgeAdmin.State = backupridgeAdmin.State || (window.BackupridgeAdmin && window.BackupridgeAdmin.State) || {};
  backupridgeAdmin.Core = backupridgeAdmin.Core || (window.BackupridgeAdmin && window.BackupridgeAdmin.Core) || {};
  backupridgeAdmin.Dashboard = backupridgeAdmin.Dashboard || {};

  /** @type {Object} */
  var BackupridgeAdmin = window.BackupridgeAdmin || {};
  window.BackupridgeAdmin = BackupridgeAdmin;
  // Mirror localized backupridgeAdmin onto BackupridgeAdmin when core did not run first (e.g. unit tests).
  BackupridgeAdmin.Core = backupridgeAdmin.Core;
  BackupridgeAdmin.State = backupridgeAdmin.State;
  if (backupridgeAdmin.Toast) {
    BackupridgeAdmin.Toast = backupridgeAdmin.Toast;
  }

  /**
   * XSS-safe HTML / attribute escaping (delegates to core when loaded).
   *
   * @param {*} s Raw string.
   * @return {string}
   */
  function domEscapeHtml(s) {
    if (BackupridgeAdmin.escapeHtml) {
      return BackupridgeAdmin.escapeHtml(s);
    }
    return String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#39;');
  }

  /**
   * @param {*} s Raw string.
   * @return {string}
   */
  function domEscapeAttr(s) {
    if (BackupridgeAdmin.escapeAttr) {
      return BackupridgeAdmin.escapeAttr(s);
    }
    return String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/"/g, '&quot;').replace(/'/g, '&#039;');
  }

  /**
   * @param {*} level Log level from API.
   * @return {string} Safe CSS token.
   */
  function domSanitizeLogLevel(level) {
    if (BackupridgeAdmin.sanitizeLogLevelForClass) {
      return BackupridgeAdmin.sanitizeLogLevelForClass(level);
    }
    var k = String(level || 'info').toLowerCase();
    var map = {
      info: 'info', warn: 'warn', warning: 'warn', error: 'error',
      debug: 'debug', trace: 'trace', notice: 'notice', fatal: 'fatal', verbose: 'verbose'
    };
    return map[k] ? map[k] : 'info';
  }

  /**
   * @param {*} status File row status from API.
   * @return {string} Safe status token for CSS.
   */
  function domSanitizeDownloadFileStatus(status) {
    var s = String(status || 'local').toLowerCase();
    if ('remote_only' === s || 'missing' === s || 'local' === s) {
      return s;
    }
    return 'local';
  }

  /**
   * Initialize dashboard (only when dashboard elements exist)
   */
  backupridgeAdmin.Dashboard.init = function() {
    const form = document.getElementById('backupridge-backup-form');
    if (!form) return;

    // Initialize filter panel state
    const filterPanel = document.getElementById('backupridge-filter-panel');
    const filterButton = document.getElementById('backupridge-filter-backups-btn');
    if (filterPanel && filterButton) {
      filterPanel.setAttribute('aria-hidden', 'true');
      filterButton.setAttribute('aria-expanded', 'false');
      filterPanel.style.maxHeight = '0';
      filterPanel.style.opacity = '0';
      filterPanel.style.overflow = 'hidden';
    }

    this.bindEvents();
    this.bindWelcomeDismiss();
    this.bindWelcomeOpenSetup();
    this.initOnboardingStepper();
    this.bindComponentQuickSelect();
    this.injectDestinationCheckboxes();
    this.injectFilterStorageOptions();
    this.restoreFormPreferences();
    this.restoreListPreferences();
    this.updateFilterButtonState();
    this.checkActiveBackup();
    this.bindSetupChecklistStrip();
    this.bindOffsiteCardDismiss();
    this.initUrlSearchReplaceCollapsible();
    this.loadDashboardData();
    this.maybeShowOnboardingWizard();
    this.updateSetupChecklistStrip();
  };

  /**
   * URL Search & Replace lives in a closed-by-default collapsible next to Restore
   * points (#838): it's a rare, irreversible fix-up tool, not an everyday action,
   * so it shouldn't carry the same visual weight as Manual Backup / Backup History.
   * Self-contained here rather than reusing backupridge-settings.js's
   * initCollapsibles() -- that function is settings-page-only (never loaded on
   * Dashboard) and carries dirty-badge tracking this card has no use for. Only the
   * toggle-on-click behavior is duplicated; the closed CSS state is already the
   * .backupridge-collapsible__content default, so no inline styles are needed here
   * for initial load.
   */
  backupridgeAdmin.Dashboard.initUrlSearchReplaceCollapsible = function() {
    var header = document.querySelector('#backupridge-url-search-replace-card .backupridge-collapsible__header');
    if (!header) {
      return;
    }
    header.addEventListener('click', function() {
      var expanded = header.getAttribute('aria-expanded') === 'true';
      backupridgeAdmin.Dashboard.setUrlSearchReplaceExpanded(!expanded);
    });
  };

  /**
   * @param {boolean} expanded
   * @return {void}
   */
  backupridgeAdmin.Dashboard.setUrlSearchReplaceExpanded = function(expanded) {
    var header = document.querySelector('#backupridge-url-search-replace-card .backupridge-collapsible__header');
    var content = document.getElementById('backupridge-url-search-replace-content');
    if (!header || !content) {
      return;
    }
    header.setAttribute('aria-expanded', expanded ? 'true' : 'false');
    if (expanded) {
      content.style.maxHeight = '5000px';
      content.style.opacity = '1';
      content.style.paddingTop = '';
    } else {
      content.style.maxHeight = '0';
      content.style.opacity = '0';
      content.style.paddingTop = '0';
    }
  };

  function t(key, fallback) {
    return (typeof backupridgeAdmin !== 'undefined' && backupridgeAdmin.i18n && backupridgeAdmin.i18n[key])
      ? backupridgeAdmin.i18n[key] : fallback;
  }

  function formatWithInt(template, value) {
    // Supports a single %d placeholder (WP i18n make-pot expects printf-style templates).
    return String(template).replace('%d', String(value));
  }

  function formatWithTwoInts(template, a, b) {
    return String(template).replace('%1$d', String(a)).replace('%2$d', String(b));
  }

  function formatWithThreeInts(template, a, b, c) {
    return String(template).replace('%1$d', String(a)).replace('%2$d', String(b)).replace('%3$d', String(c));
  }

  function formatWithString(template, value) {
    return String(template).replace('%s', String(value));
  }

  function formatWithTwoStrings(template, a, b) {
    return String(template).replace('%1$s', String(a)).replace('%2$s', String(b));
  }

  /**
   * wp_localize_script() casts every scalar value to a string, so
   * backupridgeAdmin.onboardingResumeStep arrives as e.g. "2", not the number 2.
   * Centralize the coercion here instead of repeating a strict typeof guard
   * (which a string can never satisfy) at every call site.
   *
   * @return {number} Clamped step index (0-3), defaulting to 0 when unset/invalid.
   */
  function getOnboardingResumeStep() {
    var n = parseInt(backupridgeAdmin.onboardingResumeStep, 10);
    if (isNaN(n)) {
      return 0;
    }
    return Math.max(0, Math.min(3, n));
  }

  /**
   * True when the Dashboard was reached from a "← Back to setup guide" link on a
   * handed-off page (#708), i.e. ?bur_setup=resume. Core owns the reader; the
   * inline fallback keeps this working if core.js has not attached yet.
   *
   * @return {boolean}
   */
  function isSetupGuideResumeRequest() {
    if (backupridgeAdmin.Core && typeof backupridgeAdmin.Core.getSetupGuideParam === 'function') {
      return 'resume' === backupridgeAdmin.Core.getSetupGuideParam();
    }
    return /[?&]bur_setup=resume(&|$)/.test(String(window.location.search || ''));
  }

  /**
   * Localized booleans also arrive as strings ("1" / "") from wp_localize_script,
   * but in-memory writes made by this file itself (e.g. after a dismiss action)
   * use real booleans. Accept both instead of relying on incidental truthiness.
   *
   * @param {*} value
   * @return {boolean}
   */
  function toBool(value) {
    return true === value || '1' === value || 1 === value;
  }

  /**
   * Enable Start Restore only once the user has typed RESTORE, and — when the selected
   * backup is a standalone incremental job — also acknowledged the incomplete-restore warning.
   */
  function updateRestoreStartBtnState() {
    var btn = document.getElementById('backupridge-restore-start-btn');
    var input = document.getElementById('backupridge-restore-confirm-input');
    var warn = document.getElementById('backupridge-restore-incremental-warning');
    var ack = document.getElementById('backupridge-restore-incremental-ack');
    var match = !!input && input.value === 'RESTORE';
    var warnVisible = !!warn && warn.style.display !== 'none';
    var ackOk = !warnVisible || (!!ack && ack.checked);
    if (btn) {
      btn.disabled = !(match && ackOk);
    }
    if (input) {
      if (input.value.length > 0 && !match) {
        input.classList.add('backupridge-input--error');
      } else {
        input.classList.remove('backupridge-input--error');
      }
    }
  }

  function toastQueuedMessage(pos) {
    if (pos) {
      return formatWithInt(t('backup_queued_position', 'Backup queued (position %d).'), pos);
    }
    return t('backup_queued', 'Backup queued.');
  }

  /**
   * Restore saved list preferences (filters, sort, per_page) from backupridgeAdmin.dashboardListPreferences.
   */
  backupridgeAdmin.Dashboard.restoreListPreferences = function() {
    if (typeof backupridgeAdmin === 'undefined' || !backupridgeAdmin.dashboardListPreferences) return;

    const prefs = backupridgeAdmin.dashboardListPreferences;

    if (prefs.per_page) {
      this.pagination.perPage = prefs.per_page;
    }
    if (prefs.filters && typeof prefs.filters === 'object') {
      this.filters.status = Array.isArray(prefs.filters.status) ? prefs.filters.status : [];
      this.filters.date_from = typeof prefs.filters.date_from === 'string' ? prefs.filters.date_from : '';
      this.filters.date_to = typeof prefs.filters.date_to === 'string' ? prefs.filters.date_to : '';
      this.filters.components = Array.isArray(prefs.filters.components) ? prefs.filters.components : [];
      this.filters.storage = typeof prefs.filters.storage === 'string' ? prefs.filters.storage : '';
      this.filters.show_fileless = !!prefs.filters.show_fileless;
    }
    if (prefs.sort && typeof prefs.sort === 'object') {
      this.sort.column = prefs.sort.column || 'date';
      this.sort.direction = prefs.sort.direction || 'desc';
    }

    // Sync filter UI
    const statusCheckboxes = document.querySelectorAll('input[name="filter_status[]"]');
    const statusValues = this.filters.status;
    if (statusCheckboxes.length) {
      if (statusValues.length === 0) {
        statusCheckboxes.forEach(function(cb) { cb.checked = true; });
      } else {
        statusCheckboxes.forEach(function(cb) {
          cb.checked = statusValues.indexOf(cb.value) !== -1;
        });
      }
    }
    const dateFrom = document.getElementById('backupridge-filter-date-from');
    const dateTo = document.getElementById('backupridge-filter-date-to');
    if (dateFrom) dateFrom.value = this.filters.date_from;
    if (dateTo) dateTo.value = this.filters.date_to;
    document.querySelectorAll('input[name="filter_components[]"]').forEach(function(cb) {
      cb.checked = this.filters.components.indexOf(cb.value) !== -1;
    }.bind(this));
    const storageSelect = document.getElementById('backupridge-filter-storage');
    if (storageSelect) storageSelect.value = this.filters.storage || '';
    const showFileless = document.getElementById('backupridge-filter-show-fileless');
    if (showFileless) showFileless.checked = this.filters.show_fileless;

    const perPageSelect = document.getElementById('backupridge-pagination-per-page');
    if (perPageSelect) perPageSelect.value = this.pagination.perPage.toString();
  };

  /**
   * Save current list preferences (filters, sort, per_page) via AJAX.
   */
  backupridgeAdmin.Dashboard.saveListPreferences = function() {
    if (typeof backupridgeAdmin === 'undefined') return;
    backupridgeAdmin.Core.ajax('backupridge_save_dashboard_list_preferences', {
      status: this.filters.status,
      date_from: this.filters.date_from,
      date_to: this.filters.date_to,
      components: this.filters.components,
      storage: this.filters.storage,
      show_fileless: this.filters.show_fileless,
      sort_column: this.sort.column,
      sort_direction: this.sort.direction,
      per_page: this.pagination.perPage
    }, function() {});
  };

  /**
   * Restore saved form preferences (components, destinations, note) from backupridgeAdmin.dashboardFormPreferences.
   */
  backupridgeAdmin.Dashboard.restoreFormPreferences = function() {
    const form = document.getElementById('backupridge-backup-form');
    if (!form || typeof backupridgeAdmin === 'undefined' || !backupridgeAdmin.dashboardFormPreferences) return;

    const prefs = backupridgeAdmin.dashboardFormPreferences;

    if (prefs.components && typeof prefs.components === 'object') {
      Object.keys(prefs.components).forEach(function(name) {
        const checkbox = form.querySelector('input[name="components[]"][value="' + name + '"]');
        if (checkbox) {
          checkbox.checked = !!prefs.components[name];
        }
      });
    }

    if (Array.isArray(prefs.destinations)) {
      form.querySelectorAll('input[name="destinations[]"]').forEach(function(checkbox) {
        checkbox.checked = prefs.destinations.indexOf(checkbox.value) !== -1;
      });
    }

    if (typeof prefs.note === 'string') {
      const noteInput = form.querySelector('#backupridge-backup-note');
      if (noteInput) {
        noteInput.value = prefs.note;
      }
    }
  };

  /**
   * Save current form preferences via AJAX (called after successful backup start).
   *
   * @param {Object} formData - Result of collectFormData().
   */
  backupridgeAdmin.Dashboard.saveFormPreferences = function(formData) {
    if (!formData || typeof backupridgeAdmin === 'undefined') return;
    backupridgeAdmin.Core.ajax('backupridge_save_dashboard_preferences', {
      components: formData.components,
      destinations: formData.destinations,
      note: formData.note || ''
    }, function() {});
  };

  /**
   * Inject checkboxes for configured storage providers into "Where to store" (so user can select local + remote).
   */
  backupridgeAdmin.Dashboard.injectDestinationCheckboxes = function() {
    const form = document.getElementById('backupridge-backup-form');
    if (!form || typeof backupridgeAdmin === 'undefined' || !backupridgeAdmin.settings || !backupridgeAdmin.settings.storage_providers) return;

    const container = form.querySelector('.backupridge-form-group input[name="destinations[]"][value="local"]');
    if (!container || !container.closest('.backupridge-checkbox-group')) return;

    const group = container.closest('.backupridge-checkbox-group');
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
      input.name = 'destinations[]';
      input.value = providerId;
      if (isUnavailable) {
        input.disabled = true;
        input.title = provStatus === 'key_mismatch'
          ? t('providerKeyMismatchHint', 'Encryption key mismatch — re-enter credentials to re-enable')
          : t('providerUnavailableHint', 'Unavailable — test connection to re-enable');
      }
      var span = document.createElement('span');
      span.textContent = name;
      if (isUnavailable) {
        var badge = document.createElement('span');
        badge.className = 'backupridge-badge backupridge-badge--error backupridge-badge--inline';
        badge.textContent = provStatus === 'key_mismatch'
          ? t('providerKeyMismatchBadge', 'Key mismatch')
          : t('providerUnavailableBadge', 'Unavailable');
        span.appendChild(document.createTextNode(' '));
        span.appendChild(badge);
      }
      label.appendChild(input);
      label.appendChild(span);
      group.appendChild(label);
    });
  };

  /**
   * Inject storage provider options into the history filter Storage select.
   */
  backupridgeAdmin.Dashboard.injectFilterStorageOptions = function() {
    const select = document.getElementById('backupridge-filter-storage');
    if (!select || typeof backupridgeAdmin === 'undefined' || !backupridgeAdmin.settings || !backupridgeAdmin.settings.storage_providers) return;

    var typeLabels = {
      local: t('storage_type_local', 'Local'),
      ftp: t('storage_type_ftp', 'FTP'),
      sftp: t('storage_type_sftp', 'SFTP'),
      s3: t('storage_type_s3', 'Amazon S3'),
      r2: t('storage_type_r2', 'Cloudflare R2'),
      gdrive: t('storage_type_gdrive', 'Google Drive'),
      dropbox: t('storage_type_dropbox', 'Dropbox'),
      onedrive: t('storage_type_onedrive', 'OneDrive'),
      b2: t('storage_type_b2', 'Backblaze B2')
    };
    // Keep first two options (All Storage, Local); add options for each configured provider after Local.
    while (select.options.length > 2) {
      select.remove(2);
    }
    Object.keys(backupridgeAdmin.settings.storage_providers).forEach(function(providerId) {
      if (providerId === 'local') return;
      var provider = backupridgeAdmin.settings.storage_providers[providerId];
      var name = (provider && provider.name) ? provider.name : (typeLabels[providerId] || providerId);
      var opt = document.createElement('option');
      opt.value = providerId;
      opt.textContent = name;
      select.appendChild(opt);
    });
  };

  /**
   * Current backup list pagination state
   */
  backupridgeAdmin.Dashboard.pagination = {
    page: 1,
    perPage: 10,
    total: 0
  };

  /**
   * Filter state
   */
  backupridgeAdmin.Dashboard.filters = {
    status: [],
    date_from: '',
    date_to: '',
    components: [],
    storage: '',
    show_fileless: false
  };

  /**
   * Sort state
   */
  backupridgeAdmin.Dashboard.sort = {
    column: 'date',
    direction: 'desc'
  };

  /**
   * Whether the backup list has been successfully loaded at least once.
   * Used to show loading/error only on initial load; subsequent refreshes update dynamically without replacing the table.
   */
  backupridgeAdmin.Dashboard.backupListLoadedOnce = false;

  /**
   * Current log modal job ID
   */
  backupridgeAdmin.Dashboard.currentLogJobId = null;

  /**
   * Debounce timer for saving form preferences on change.
   */
  backupridgeAdmin.Dashboard.formPreferencesSaveTimer = null;

  /**
   * Schedule saving form preferences (debounced). Call when user changes components, destinations, or note.
   */
  backupridgeAdmin.Dashboard.scheduleSaveFormPreferences = function() {
    const self = this;
    if (self.formPreferencesSaveTimer) {
      clearTimeout(self.formPreferencesSaveTimer);
    }
    self.formPreferencesSaveTimer = setTimeout(function() {
      self.formPreferencesSaveTimer = null;
      const form = document.getElementById('backupridge-backup-form');
      if (form) {
        const formData = self.collectFormData(form);
        self.saveFormPreferences(formData);
      }
    }, 400);
  };

  /**
   * Open the upload modal and initialize Plupload. Shared by the toolbar's Import
   * Backup button, the Backup History empty-state recovery buttons (#716/#732),
   * and the onboarding wizard's restore branch (#774) — every entry point does
   * exactly one thing.
   *
   * @return {void}
   */
  function handleImportBackupTrigger() {
    if (backupridgeAdmin.Modal) backupridgeAdmin.Modal.open('backupridge-upload-modal');
    if (backupridgeAdmin.Upload && backupridgeAdmin.Upload.resetModalState) backupridgeAdmin.Upload.resetModalState();
    if (backupridgeAdmin.Upload && backupridgeAdmin.Upload.init) backupridgeAdmin.Upload.init('backupridge-upload-modal');
  }

  /**
   * Render the read-only preview returned by backupridge_preview_local_backups (#464): one row
   * per unregistered local dataset, with a per-row action that registers just that one — the
   * dashboard counterpart of backupridge-storage.js's renderOrphanResults(). A foreign-classified
   * dataset gets the warning-styled "Adopt from another site…" action instead of the primary
   * "Add to Backup History" one; both route through the same click handler, since the server
   * (not this render) decides whether a confirmation step is required.
   *
   * @param {HTMLElement} panel Container for the results table.
   * @param {Array} items Preview items from the AJAX response.
   * @return {void}
   */
  function renderLocalScanResults(panel, items) {
    if (!panel) return;
    if (!items || items.length === 0) {
      panel.innerHTML = '<p class="backupridge-text-secondary">' + domEscapeHtml(t('local_scan_none_found', 'No backups found here that are not already in your history.')) + '</p>';
      panel.style.display = '';
      return;
    }
    var rows = items.map(function(item) {
      var modified = item.modified ? new Date(item.modified * 1000).toLocaleString() : '';
      var size = (backupridgeAdmin.Dashboard && backupridgeAdmin.Dashboard.formatSize) ? backupridgeAdmin.Dashboard.formatSize(item.total_size) : String(item.total_size);
      var foreignBadge = item.foreign ? ' <span class="backupridge-badge backupridge-badge--warning">' + domEscapeHtml(t('local_scan_badge_foreign', 'Different site')) + '</span>' : '';
      var btnClass = item.foreign ? 'backupridge-btn--warning' : 'backupridge-btn--primary';
      var btnLabel = item.foreign ? t('local_scan_register_foreign', 'Adopt from another site…') : t('local_scan_register', 'Add to Backup History');
      return '<tr data-local-scan-stem="' + domEscapeAttr(item.stem) + '">' +
        '<td>' + domEscapeHtml(item.display_name) + foreignBadge + '</td>' +
        '<td>' + domEscapeHtml(modified) + '</td>' +
        '<td>' + domEscapeHtml(String(item.part_count)) + '</td>' +
        '<td>' + domEscapeHtml(size) + '</td>' +
        '<td><button type="button" class="backupridge-btn ' + btnClass + ' backupridge-btn--sm backupridge-local-scan-register" data-stem="' + domEscapeAttr(item.stem) + '">' + domEscapeHtml(btnLabel) + '</button></td>' +
        '</tr>';
    }).join('');
    panel.innerHTML = '<div class="backupridge-table-container"><table class="backupridge-table backupridge-table--local-scan">' +
      '<thead><tr>' +
      '<th>' + domEscapeHtml(t('local_scan_col_backup', 'Backup')) + '</th>' +
      '<th>' + domEscapeHtml(t('local_scan_col_modified', 'Modified')) + '</th>' +
      '<th>' + domEscapeHtml(t('local_scan_col_parts', 'Parts')) + '</th>' +
      '<th>' + domEscapeHtml(t('local_scan_col_size', 'Size')) + '</th>' +
      '<th></th>' +
      '</tr></thead><tbody>' + rows + '</tbody></table></div>';
    panel.style.display = '';
    panel.querySelectorAll('.backupridge-local-scan-register').forEach(function(btn) {
      btn.addEventListener('click', handleRegisterLocalBackupClick);
    });
  }

  /**
   * Handle a per-row "Add to Backup History" / "Adopt from another site…" click from the local
   * Discover preview (#464). Always sends unconfirmed first; the server answers
   * `requires_confirmation` only for a foreign-classified dataset (mirroring
   * backupridge-storage.js's handleAdoptForeignOrphanClick() -- a foreign match is always a guess
   * the user must confirm, never a threshold to cross), and this retries with `confirmed` once
   * the user accepts the server's message via window.confirm.
   *
   * @param {Event} e Click event from a `.backupridge-local-scan-register` button.
   * @return {void}
   */
  function handleRegisterLocalBackupClick(e) {
    var btn = e.currentTarget;
    var stem = btn.getAttribute('data-stem');
    if (!stem) return;

    var send = function(confirmed) {
      btn.disabled = true;
      var originalText = btn.textContent;
      btn.textContent = t('local_scan_registering', 'Adding…');
      var payload = { stem: stem };
      if (confirmed) payload.confirmed = '1';
      backupridgeAdmin.Core.ajax('backupridge_register_local_backup', payload, function(res) {
        btn.disabled = false;
        btn.textContent = originalText;
        if (!res || !res.success) {
          var msg = (res && res.data && res.data.message) ? res.data.message : t('local_scan_register_failed', 'Could not add this backup.');
          if (backupridgeAdmin.Toast) backupridgeAdmin.Toast.show('error', msg);
          return;
        }
        if (res.data && res.data.requires_confirmation) {
          if (window.confirm(res.data.message || t('local_scan_register_confirm', 'This backup does not match this site\'s name. Adopt it anyway?'))) {
            send(true);
          }
          return;
        }
        if (backupridgeAdmin.Toast) {
          backupridgeAdmin.Toast.show('success', (res.data && res.data.message) || t('local_scan_registered', 'Backup added to Backup History.'));
        }
        var row = btn.closest('tr');
        if (row && row.parentNode) row.parentNode.removeChild(row);
        if (backupridgeAdmin.Dashboard && backupridgeAdmin.Dashboard.loadBackupList) {
          backupridgeAdmin.Dashboard.loadBackupList(1);
        }
      });
    };

    send(false);
  }

  /**
   * Scan the server for unregistered backup datasets and render a read-only, classified preview
   * (#464) -- registering any one of them is a separate, explicitly-confirmed click via
   * handleRegisterLocalBackupClick(), the same preview-then-act model the remote orphan panel
   * uses. Shared by the same entry points as handleImportBackupTrigger() above.
   *
   * @param {HTMLElement} scanBackupsBtn The clicked trigger, disabled for the duration of the scan.
   * @return {void}
   */
  function handleScanBackupsTrigger(scanBackupsBtn) {
    scanBackupsBtn.disabled = true;
    if (backupridgeAdmin.Toast) backupridgeAdmin.Toast.show('info', t('scanning_backups', 'Searching…'));
    var panel = document.getElementById('backupridge-local-scan-results');
    backupridgeAdmin.Core.ajax('backupridge_preview_local_backups', {}, function(res) {
      scanBackupsBtn.disabled = false;
      if (res && res.success) {
        const items = (res.data && res.data.items) || [];
        if (panel) renderLocalScanResults(panel, items);
        if (backupridgeAdmin.Toast) {
          if (items.length > 0) {
            backupridgeAdmin.Toast.show('info', formatWithInt(t('local_scan_found', 'Found %d backup(s) not in your history.'), items.length));
          } else {
            backupridgeAdmin.Toast.show('success', t('local_scan_none_found', 'No backups found here that are not already in your history.'));
          }
        }
      } else {
        const msg = (res && res.data && res.data.message) ? res.data.message : t('scan_failed', 'Scan failed.');
        if (backupridgeAdmin.Toast) backupridgeAdmin.Toast.show('error', msg);
      }
    });
  }

  /**
   * Bind event listeners
   */
  backupridgeAdmin.Dashboard.bindEvents = function() {
    const form = document.getElementById('backupridge-backup-form');
    if (form) {
      form.addEventListener('submit', this.handleFormSubmit.bind(this));
      form.addEventListener('keydown', function(e) {
        if (!((e.ctrlKey || e.metaKey) && e.key === 'Enter')) {
          return;
        }
        const overlay = document.getElementById('backupridge-form-overlay');
        if (overlay && overlay.style.display === 'block') {
          return;
        }
        const submitBtn = form.querySelector('button[type="submit"]');
        if (submitBtn && !submitBtn.disabled) {
          e.preventDefault();
          form.requestSubmit();
        }
      });
      // Persist "What to back up" and "Where to store" when user changes them (so they restore on return).
      form.addEventListener('change', function(e) {
        if (e.target.matches('input[name="components[]"], input[name="destinations[]"]')) {
          backupridgeAdmin.Dashboard.scheduleSaveFormPreferences();
        }
      });
      const noteInput = form.querySelector('#backupridge-backup-note');
      if (noteInput) {
        noteInput.addEventListener('input', function() {
          backupridgeAdmin.Dashboard.scheduleSaveFormPreferences();
        });
      }
    }

    const stopBtn = document.getElementById('backupridge-stop-backup-btn');
    if (stopBtn) {
      stopBtn.addEventListener('click', this.handleStopBackup.bind(this));
    }

    var bulkSelectAllBtn = document.getElementById('backupridge-history-bulk-select-all');
    var bulkSelectNoneBtn = document.getElementById('backupridge-history-bulk-select-none');
    var bulkDeleteBtn = document.getElementById('backupridge-history-bulk-delete');
    var headerSelectAll = document.getElementById('backupridge-history-select-all');
    if (bulkSelectAllBtn) {
      bulkSelectAllBtn.addEventListener('click', function() {
        backupridgeAdmin.Dashboard.setAllHistoryCheckboxes(true);
      });
    }
    if (bulkSelectNoneBtn) {
      bulkSelectNoneBtn.addEventListener('click', function() {
        backupridgeAdmin.Dashboard.setAllHistoryCheckboxes(false);
      });
    }
    if (bulkDeleteBtn) {
      bulkDeleteBtn.addEventListener('click', this.handleBulkDelete.bind(this));
    }
    if (headerSelectAll) {
      headerSelectAll.addEventListener('change', function() {
        backupridgeAdmin.Dashboard.setAllHistoryCheckboxes(!!headerSelectAll.checked);
      });
    }

    const prevBtn = document.getElementById('backupridge-pagination-prev');
    const nextBtn = document.getElementById('backupridge-pagination-next');
    if (prevBtn) {
      prevBtn.addEventListener('click', this.handlePaginationPrev.bind(this));
    }
    if (nextBtn) {
      nextBtn.addEventListener('click', this.handlePaginationNext.bind(this));
    }

    // Per-page selector
    const perPageSelect = document.getElementById('backupridge-pagination-per-page');
    if (perPageSelect) {
      perPageSelect.addEventListener('change', this.handlePerPageChange.bind(this));
      // Set default value
      perPageSelect.value = this.pagination.perPage.toString();
    }

    // Filter button
    const filterBtn = document.getElementById('backupridge-filter-backups-btn');
    if (filterBtn) {
      filterBtn.addEventListener('click', this.toggleFilterPanel.bind(this));
    }

    // Filter actions
    const filterApply = document.getElementById('backupridge-filter-apply');
    const filterClear = document.getElementById('backupridge-filter-clear');
    if (filterApply) {
      filterApply.addEventListener('click', this.applyFilters.bind(this));
    }
    if (filterClear) {
      filterClear.addEventListener('click', this.clearFilters.bind(this));
    }
    var filterPanel = document.getElementById('backupridge-filter-panel');
    if (filterPanel) {
      filterPanel.addEventListener('change', this.updateFilterButtonState.bind(this));
      filterPanel.addEventListener('input', this.updateFilterButtonState.bind(this));
    }

    // Empty state clear filters button
    const emptyStateClearFilters = document.getElementById('backupridge-empty-state-clear-filters');
    if (emptyStateClearFilters) {
      emptyStateClearFilters.addEventListener('click', this.clearFilters.bind(this));
    }

    // Sortable table headers
    const sortableHeaders = document.querySelectorAll('.backupridge-table--history th.backupridge-sortable');
    sortableHeaders.forEach(function(header) {
      header.addEventListener('click', function() {
        backupridgeAdmin.Dashboard.handleSortClick(header);
      });
    });

    // Log modal handlers
    const logModalCopy = document.getElementById('backupridge-log-modal-copy');
    if (logModalCopy) {
      logModalCopy.addEventListener('click', this.handleLogModalCopy.bind(this));
    }
    const logModalDownload = document.getElementById('backupridge-log-modal-download');
    if (logModalDownload) {
      logModalDownload.addEventListener('click', this.handleLogDownload.bind(this));
    }
    const logModalLevelFilter = document.getElementById('backupridge-log-modal-level-filter');
    const logModalSearch = document.getElementById('backupridge-log-modal-search');
    if (logModalLevelFilter) {
      logModalLevelFilter.addEventListener('change', this.filterLogEntries.bind(this));
    }
    if (logModalSearch) {
      logModalSearch.addEventListener('input', this.filterLogEntries.bind(this));
    }

    // Log view mode toggle (Simple / Technical) for active backup log (F10)
    const viewModeGroup = document.querySelector('.backupridge-log-view-mode');
    if (viewModeGroup) {
      viewModeGroup.addEventListener('click', function(e) {
        const btn = e.target.closest('.backupridge-log-view-mode__btn');
        if (!btn) {
          return;
        }
        const mode = btn.getAttribute('data-mode');
        backupridgeAdmin.State.logViewMode = mode;
        const logViewer = document.getElementById('backupridge-active-backup-log');
        if (logViewer) {
          logViewer.classList.remove('backupridge-log-viewer--simple', 'backupridge-log-viewer--technical');
          logViewer.classList.add('backupridge-log-viewer--' + mode);
          logViewer.setAttribute('data-view-mode', mode);
        }
        viewModeGroup.querySelectorAll('.backupridge-log-view-mode__btn').forEach(function(b) {
          var isActive = b.getAttribute('data-mode') === mode;
          b.classList.toggle('is-active', isActive);
          b.setAttribute('aria-pressed', isActive ? 'true' : 'false');
        });
      });
    }

    const overlayScrollProgress = document.getElementById('backupridge-form-overlay-scroll-progress');
    if (overlayScrollProgress) {
      overlayScrollProgress.addEventListener('click', function() {
        const panel = document.getElementById('backupridge-active-backup-panel');
        if (!panel) {
          return;
        }
        panel.scrollIntoView({ behavior: 'smooth', block: 'start' });
        try {
          panel.focus({ preventScroll: true });
        } catch (err) {
          panel.focus();
        }
      });
    }

    // Delete modal handlers
    const deleteModalCancel = document.getElementById('backupridge-delete-modal-cancel');
    const deleteModalConfirm = document.getElementById('backupridge-delete-modal-confirm');
    if (deleteModalCancel) {
      deleteModalCancel.addEventListener('click', function() {
        if (backupridgeAdmin.Modal) {
          backupridgeAdmin.Modal.close('backupridge-delete-modal');
        }
      });
    }
    if (deleteModalConfirm) {
      deleteModalConfirm.addEventListener('click', this.handleDeleteConfirm.bind(this));
    }

    // Delete modal select all / none
    var selectAllBtn = document.getElementById('backupridge-delete-select-all');
    var selectNoneBtn = document.getElementById('backupridge-delete-select-none');
    if (selectAllBtn) {
      selectAllBtn.addEventListener('click', function() {
        backupridgeAdmin.Dashboard.setAllDeleteCheckboxes(true);
      });
    }
    if (selectNoneBtn) {
      selectNoneBtn.addEventListener('click', function() {
        backupridgeAdmin.Dashboard.setAllDeleteCheckboxes(false);
      });
    }

    // Stop backup modal handlers
    const stopModalCancel = document.getElementById('backupridge-stop-modal-cancel');
    const stopModalConfirm = document.getElementById('backupridge-stop-modal-confirm');
    const statusRunningStopBtn = document.getElementById('backupridge-status-running-stop-btn');
    if (stopModalCancel) {
      stopModalCancel.addEventListener('click', function() {
        if (backupridgeAdmin.Modal) {
          backupridgeAdmin.Modal.close('backupridge-stop-modal');
        }
      });
    }
    if (stopModalConfirm) {
      stopModalConfirm.addEventListener('click', this.handleStopConfirm.bind(this));
    }
    if (statusRunningStopBtn) {
      statusRunningStopBtn.addEventListener('click', function() {
        if (backupridgeAdmin.Modal) {
          backupridgeAdmin.Modal.open('backupridge-stop-modal');
        }
      });
    }

    // Download file list modal (F-2)
    const downloadModalClose = document.getElementById('backupridge-download-modal-close');
    const downloadModal = document.getElementById('backupridge-download-modal');
    if (downloadModalClose) {
      downloadModalClose.addEventListener('click', function() {
        if (backupridgeAdmin.Modal) {
          backupridgeAdmin.Modal.close('backupridge-download-modal');
        } else if (downloadModal) {
          downloadModal.classList.remove('is-open');
        }
      });
    }
    if (downloadModal) {
      var downloadModalCloseBtn = downloadModal.querySelector('.backupridge-modal__close');
      if (downloadModalCloseBtn) {
        downloadModalCloseBtn.addEventListener('click', function() {
          if (backupridgeAdmin.Modal) {
            backupridgeAdmin.Modal.close('backupridge-download-modal');
          } else {
            downloadModal.classList.remove('is-open');
          }
        });
      }
    }

    // Restore modal handlers
    const restoreModalCancel = document.getElementById('backupridge-restore-modal-cancel');
    const restoreConfirmInput = document.getElementById('backupridge-restore-confirm-input');
    const restoreStartBtn = document.getElementById('backupridge-restore-start-btn');
    if (restoreModalCancel) {
      restoreModalCancel.addEventListener('click', function() {
        var st = document.getElementById('backupridge-restore-start-btn');
        if (st && st.style.display === 'none') {
          backupridgeAdmin.Dashboard.resetRestoreModalLayout();
        }
        if (backupridgeAdmin.Modal) {
          backupridgeAdmin.Modal.close('backupridge-restore-modal');
        }
      });
    }
    var restoreOpenSite = document.getElementById('backupridge-restore-open-site');
    var restoreGoDash = document.getElementById('backupridge-restore-go-dashboard');
    var restoreViewLog = document.getElementById('backupridge-restore-view-log');
    if (restoreOpenSite) {
      restoreOpenSite.addEventListener('click', function() {
        var u = (typeof backupridgeAdmin !== 'undefined' && backupridgeAdmin.homeUrl) ? backupridgeAdmin.homeUrl : '/';
        window.open(u, '_blank', 'noopener,noreferrer');
      });
    }
    if (restoreGoDash) {
      restoreGoDash.addEventListener('click', function() {
        window.location.reload();
      });
    }
    if (restoreViewLog) {
      restoreViewLog.addEventListener('click', function() {
        var jid = backupridgeAdmin.Dashboard.currentRestoreCompletionJobId || backupridgeAdmin.Dashboard.currentRestoreJobId;
        if (jid && backupridgeAdmin.Dashboard.handleViewLog) {
          backupridgeAdmin.Dashboard.handleViewLog(jid);
        }
      });
    }
    // #718: post-restore "unreliable URL detection" notice -- prefills and focuses the
    // ad-hoc URL Search & Replace card below instead of firing the AJAX call itself,
    // since the old/new URLs shown here are only a best-effort guess.
    var urlMismatchCheckBtn = document.getElementById('backupridge-restore-url-mismatch-check');
    if (urlMismatchCheckBtn) {
      urlMismatchCheckBtn.addEventListener('click', function() {
        var mismatchEl = document.getElementById('backupridge-restore-url-mismatch');
        var oldInput = document.getElementById('backupridge-url-search-replace-old');
        var newInput = document.getElementById('backupridge-url-search-replace-new');
        if (mismatchEl && oldInput) {
          oldInput.value = mismatchEl.dataset.oldSiteUrl || '';
        }
        if (mismatchEl && newInput) {
          newInput.value = mismatchEl.dataset.newSiteUrl || '';
        }
        if (typeof backupridgeAdmin.Dashboard.updateUrlSearchReplaceRunBtnState === 'function') {
          backupridgeAdmin.Dashboard.updateUrlSearchReplaceRunBtnState();
        }
        // Card lives in a closed-by-default collapsible (#838) -- expand it before
        // scrolling, or the "Check URLs now" jump would land on a collapsed section.
        if (typeof backupridgeAdmin.Dashboard.setUrlSearchReplaceExpanded === 'function') {
          backupridgeAdmin.Dashboard.setUrlSearchReplaceExpanded(true);
        }
        var card = document.getElementById('backupridge-url-search-replace-card');
        if (card && typeof card.scrollIntoView === 'function') {
          card.scrollIntoView({ behavior: 'smooth', block: 'center' });
        }
        if (oldInput) {
          oldInput.focus();
        }
      });
    }

    // #718: ad-hoc URL Search & Replace card -- Run button enabled only once both URL
    // fields are non-empty and the acknowledgment checkbox is checked (mirrors
    // updateRestoreStartBtnState's enable-on-acknowledge pattern above).
    var urlSrOld = document.getElementById('backupridge-url-search-replace-old');
    var urlSrNew = document.getElementById('backupridge-url-search-replace-new');
    var urlSrAck = document.getElementById('backupridge-url-search-replace-ack');
    var urlSrRunBtn = document.getElementById('backupridge-url-search-replace-run');
    backupridgeAdmin.Dashboard.updateUrlSearchReplaceRunBtnState = function() {
      if (!urlSrRunBtn) {
        return;
      }
      var hasOld = !!urlSrOld && urlSrOld.value.trim().length > 0;
      var hasNew = !!urlSrNew && urlSrNew.value.trim().length > 0;
      var acked = !!urlSrAck && urlSrAck.checked;
      urlSrRunBtn.disabled = !(hasOld && hasNew && acked);
    };
    [urlSrOld, urlSrNew].forEach(function(inputEl) {
      if (inputEl) {
        inputEl.addEventListener('input', backupridgeAdmin.Dashboard.updateUrlSearchReplaceRunBtnState);
      }
    });
    if (urlSrAck) {
      urlSrAck.addEventListener('change', backupridgeAdmin.Dashboard.updateUrlSearchReplaceRunBtnState);
    }
    if (urlSrRunBtn) {
      urlSrRunBtn.addEventListener('click', function() {
        var oldUrl = urlSrOld.value.trim();
        var newUrl = urlSrNew.value.trim();
        urlSrRunBtn.disabled = true;
        backupridgeAdmin.Dashboard.runSearchReplacePair(oldUrl, newUrl, function(res) {
          var resultEl = document.getElementById('backupridge-url-search-replace-result');
          if (res && res.success) {
            var n = (res.data && res.data.replacements) || 0;
            if (resultEl) {
              resultEl.textContent = formatWithInt(t('search_replace_done_count', '%d replacements made.'), n);
            }
            if (backupridgeAdmin.Toast) {
              backupridgeAdmin.Toast.show('success', t('search_replace_success', 'URLs replaced.'));
            }
          } else {
            if (backupridgeAdmin.Toast) {
              backupridgeAdmin.Toast.show('error', (res && res.data && res.data.message) || t('search_replace_failed', 'Search & replace failed.'));
            }
          }
          backupridgeAdmin.Dashboard.updateUrlSearchReplaceRunBtnState();
        });
      });
    }
    if (restoreConfirmInput) {
      restoreConfirmInput.addEventListener('input', updateRestoreStartBtnState);
    }
    var restoreIncrementalAck = document.getElementById('backupridge-restore-incremental-ack');
    if (restoreIncrementalAck) {
      restoreIncrementalAck.addEventListener('change', updateRestoreStartBtnState);
    }
    if (restoreStartBtn) {
      restoreStartBtn.addEventListener('click', this.handleRestoreStart.bind(this));
    }
    var restoreCompWrap = document.getElementById('backupridge-restore-components');
    if (restoreCompWrap && backupridgeAdmin.Dashboard.syncRestoreDbLoginHint) {
      restoreCompWrap.addEventListener('change', function() {
        backupridgeAdmin.Dashboard.syncRestoreDbLoginHint();
      });
    }

    // Import Backup: open upload modal and init Plupload.
    // Bound by class, not id: the history empty state offers the same action as a recovery route
    // for a rebuilt site (#716), and both entry points must do exactly one thing.
    document.querySelectorAll('.backupridge-import-backup-trigger').forEach(function(importBackupBtn) {
      importBackupBtn.addEventListener('click', handleImportBackupTrigger);
    });
    // Scan for backups: register any datasets already on disk. Bound by class for the same
    // reason as the import trigger above.
    document.querySelectorAll('.backupridge-scan-backups-trigger').forEach(function(scanBackupsBtn) {
      scanBackupsBtn.addEventListener('click', function() {
        handleScanBackupsTrigger(scanBackupsBtn);
      });
    });
    const uploadModal = document.getElementById('backupridge-upload-modal');
    if (uploadModal) {
      const uploadClose = uploadModal.querySelector('.backupridge-modal__close');
      if (uploadClose) {
        uploadClose.addEventListener('click', function() {
          if (backupridgeAdmin.Modal) backupridgeAdmin.Modal.close('backupridge-upload-modal');
        });
      }
    }
    const uploadStartBtn = document.getElementById('backupridge-upload-start');
    const uploadCancelBtn = document.getElementById('backupridge-upload-cancel');
    const uploadCloseBtn = document.getElementById('backupridge-upload-close');
    const uploadRestoreBtn = document.getElementById('backupridge-upload-restore');
    const uploadAnotherBtn = document.getElementById('backupridge-upload-another');
    if (uploadStartBtn) {
      uploadStartBtn.addEventListener('click', function() {
        if (backupridgeAdmin.Upload && backupridgeAdmin.Upload.start) backupridgeAdmin.Upload.start();
      });
    }
    if (uploadCancelBtn) {
      uploadCancelBtn.addEventListener('click', function() {
        if (backupridgeAdmin.Upload && backupridgeAdmin.Upload.cancel) backupridgeAdmin.Upload.cancel();
      });
    }
    if (uploadCloseBtn) {
      uploadCloseBtn.addEventListener('click', function() {
        if (backupridgeAdmin.Modal) backupridgeAdmin.Modal.close('backupridge-upload-modal');
      });
    }
    if (uploadRestoreBtn) {
      uploadRestoreBtn.addEventListener('click', function() {
        if (backupridgeAdmin.Upload && backupridgeAdmin.Upload.restoreLatestUploaded) {
          backupridgeAdmin.Upload.restoreLatestUploaded();
        }
      });
    }
    if (uploadAnotherBtn) {
      uploadAnotherBtn.addEventListener('click', function() {
        if (backupridgeAdmin.Upload && backupridgeAdmin.Upload.resetModalState) {
          backupridgeAdmin.Upload.resetModalState();
        }
      });
    }

    // Quick Restore: open modal with backup dropdown
    const quickRestoreBtn = document.getElementById('backupridge-quick-restore-btn');
    if (quickRestoreBtn) {
      quickRestoreBtn.addEventListener('click', this.showQuickRestoreModal.bind(this));
    }
    const quickRestoreSelect = document.getElementById('backupridge-restore-quick-select');
    if (quickRestoreSelect) {
      quickRestoreSelect.addEventListener('change', this.handleQuickRestoreSelect.bind(this));
    }

    // Failed backup alert buttons
    const continueBtn = document.getElementById('backupridge-continue-backup-btn');
    const retryBtn = document.getElementById('backupridge-retry-backup-btn');
    const viewLogFromFailedBtn = document.getElementById('backupridge-view-log-from-failed-btn');
    if (continueBtn) {
      continueBtn.addEventListener('click', this.handleContinueBackup.bind(this));
    }
    if (retryBtn) {
      retryBtn.addEventListener('click', this.handleRetryBackup.bind(this));
    }
    if (viewLogFromFailedBtn) {
      viewLogFromFailedBtn.addEventListener('click', this.handleViewLogFromFailed.bind(this));
    }

    // Close dropdowns on outside click
    document.addEventListener('click', function(e) {
      if (!e.target.closest('.backupridge-dropdown')) {
        document.querySelectorAll('.backupridge-dropdown.is-open').forEach(function(dropdown) {
          backupridgeAdmin.Dashboard.clearHistoryDropdownPosition(dropdown);
          dropdown.classList.remove('is-open');
        });
      }
    });
  };

  backupridgeAdmin.Dashboard.bindComponentQuickSelect = function() {
    var self = this;
    var form = document.getElementById('backupridge-backup-form');
    if (!form) {
      return;
    }
    var selectAllBtn = document.getElementById('backupridge-components-select-all');
    var dbOnlyBtn = document.getElementById('backupridge-components-database-only');
    var filesOnlyBtn = document.getElementById('backupridge-components-files-only');
    var setComponents = function(values) {
      var selected = {};
      values.forEach(function(v) { selected[v] = true; });
      form.querySelectorAll('input[name="components[]"]').forEach(function(cb) {
        cb.checked = !!selected[cb.value];
      });
      var data = self.collectFormData(form);
      self.saveFormPreferences(data);
    };
    if (selectAllBtn) {
      selectAllBtn.addEventListener('click', function() {
        var values = [];
        form.querySelectorAll('input[name="components[]"]').forEach(function(cb) {
          values.push(cb.value);
        });
        setComponents(values);
      });
    }
    if (dbOnlyBtn) {
      dbOnlyBtn.addEventListener('click', function() {
        setComponents(['database']);
      });
    }
    if (filesOnlyBtn) {
      filesOnlyBtn.addEventListener('click', function() {
        setComponents(['themes', 'plugins', 'mu_plugins', 'uploads', 'wp_content_other', 'wp_core']);
      });
    }
  };

  backupridgeAdmin.Dashboard.setAllHistoryCheckboxes = function(checked) {
    document.querySelectorAll('.backupridge-history-row-select').forEach(function(cb) {
      cb.checked = checked;
    });
    var headerSelectAll = document.getElementById('backupridge-history-select-all');
    if (headerSelectAll) {
      headerSelectAll.checked = checked;
    }
    this.updateBulkActionsVisibility();
  };

  backupridgeAdmin.Dashboard.updateBulkActionsVisibility = function() {
    var toolbar = document.getElementById('backupridge-history-bulk-actions');
    var checks = document.querySelectorAll('.backupridge-history-row-select');
    var selected = document.querySelectorAll('.backupridge-history-row-select:checked');
    if (toolbar) {
      toolbar.style.display = selected.length > 0 ? '' : 'none';
    }
    var headerSelectAll = document.getElementById('backupridge-history-select-all');
    if (headerSelectAll && checks.length > 0) {
      headerSelectAll.checked = checks.length === selected.length;
    }
  };

  backupridgeAdmin.Dashboard.handleBulkDelete = function() {
    var selectedRows = Array.from(document.querySelectorAll('.backupridge-history-row-select:checked'));
    if (selectedRows.length === 0) {
      return;
    }
    if (!window.confirm(t('bulk_delete_confirm', 'Delete selected backups?'))) {
      return;
    }
    var ids = selectedRows.map(function(cb) { return cb.getAttribute('data-job-id'); }).filter(Boolean);
    var remaining = ids.length;
    var hadError = false;
    ids.forEach(function(jobId) {
      backupridgeAdmin.Core.ajax('backupridge_delete_backup', {
        job_id: jobId,
        delete_local: true,
        delete_remote: true
      }, function(res) {
        if (!res || !res.success) {
          hadError = true;
        }
        remaining -= 1;
        if (remaining === 0) {
          backupridgeAdmin.Dashboard.loadBackupList(backupridgeAdmin.Dashboard.pagination.page);
          backupridgeAdmin.Dashboard.updateStatusBar();
          backupridgeAdmin.Dashboard.updateBulkActionsVisibility();
          if (backupridgeAdmin.Toast) {
            backupridgeAdmin.Toast.show(
              hadError ? 'warning' : 'success',
              hadError ? t('bulk_delete_partial', 'Some selected backups could not be deleted.') : t('bulk_delete_success', 'Selected backups deleted.')
            );
          }
        }
      });
    });
  };

  /**
   * Reveal dashboard content and hide loading skeleton. Call after first backup list load (success or error).
   */
  backupridgeAdmin.Dashboard.revealDashboard = function() {
    const loadingEl = document.getElementById('backupridge-dashboard-loading');
    const contentEl = document.getElementById('backupridge-dashboard-content');
    if (loadingEl) loadingEl.style.display = 'none';
    if (contentEl) {
      contentEl.style.display = '';
      contentEl.setAttribute('aria-busy', 'false');
    }
    this.updateStatusBar();
    this.updateSetupChecklistStrip();
    // Dashboard data can land after the stepper was initialised, so re-render
    // the per-step done states from the fresh checklist state (#709).
    if (typeof this.syncOnboardingStepperUI === 'function') {
      this.syncOnboardingStepperUI();
    }
  };

  /**
   * Load dashboard data: status bar and backup list
   */
  backupridgeAdmin.Dashboard.loadDashboardData = function() {
    this.loadBackupList(1);
  };

  /**
   * Hide all status bar children, then show the one matching the given id.
   */
  backupridgeAdmin.Dashboard.showStatusState = function(visibleId) {
    var container = document.getElementById('backupridge-dashboard-status');
    if (!container) return;
    var children = container.children;
    for (var i = 0; i < children.length; i++) {
      children[i].style.display = (children[i].id === visibleId) ? '' : 'none';
    }
  };

  /**
   * Update Quick Status Bar from backupridgeAdmin.dashboard or first job.
   * Chooses the appropriate state: welcome → empty → last-backup.
   * The running state is managed separately by showRunningStatus / hideRunningStatus.
   */
  backupridgeAdmin.Dashboard.updateStatusBar = function() {
    var barEl = document.getElementById('backupridge-status-bar');
    var emptyEl = document.getElementById('backupridge-status-bar-empty');
    if (!barEl || !emptyEl) return;

    if (this._runningStatusActive) return;

    var data = typeof backupridgeAdmin !== 'undefined' && backupridgeAdmin.dashboard ? backupridgeAdmin.dashboard : null;
    var lastBackup = data && data.last_backup ? data.last_backup : null;

    if (lastBackup) {
      this.showStatusState('backupridge-status-bar');
      this.populateLastBackup(lastBackup, data);
    } else {
      var welcomeDismissed = false;
      try { welcomeDismissed = localStorage.getItem('backupridge_welcome_dismissed') === '1'; } catch (e) { /* ignore */ }
      if (!welcomeDismissed) {
        this.showStatusState('backupridge-status-welcome');
      } else {
        this.showStatusState('backupridge-status-bar-empty');
      }
    }
  };

  /**
   * Populate the last-backup status bar fields.
   */
  backupridgeAdmin.Dashboard.populateLastBackup = function(lastBackup, data) {
    var dateEl = document.getElementById('backupridge-status-last-date');
    var agoEl = document.getElementById('backupridge-status-last-ago');
    var sizeEl = document.getElementById('backupridge-status-size');
    var archivesEl = document.getElementById('backupridge-status-archives');
    var nextEl = document.getElementById('backupridge-status-next');
    var nextEtaEl = document.getElementById('backupridge-status-next-eta');

    if (dateEl) {
      var d = new Date(lastBackup.date * 1000);
      dateEl.textContent = d.toLocaleDateString(undefined, { year: 'numeric', month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit' });
    }
    if (agoEl) {
      agoEl.textContent = this.formatTimeAgo(lastBackup.date);
    }
    if (sizeEl) {
      sizeEl.textContent = this.formatSize(lastBackup.size_bytes);
    }
    if (archivesEl) {
      archivesEl.textContent = lastBackup.archive_count === 1
        ? t('archive_count_one', '1 archive')
        : formatWithInt(t('archive_count_many', '%d archives'), lastBackup.archive_count);
    }
    var iconEl = document.getElementById('backupridge-status-last-icon');
    if (iconEl) {
      var hasWarnings = lastBackup.status === 'complete_with_warnings';
      iconEl.classList.toggle('dashicons-warning', hasWarnings);
      iconEl.classList.toggle('dashicons-yes-alt', !hasWarnings);
    }
    var statusEl = document.getElementById('backupridge-status-last-status');
    if (statusEl) {
      statusEl.textContent = lastBackup.status === 'complete'
        ? t('last_backup_status_successful', 'Successful')
        : lastBackup.status === 'complete_with_warnings'
          ? t('last_backup_status_complete_with_warnings', 'Complete with warnings')
          : (lastBackup.status ? lastBackup.status.charAt(0).toUpperCase() + lastBackup.status.slice(1) : '');
    }
    if (nextEl && nextEtaEl && data && data.schedule) {
      if (data.schedule.enabled) {
        if (data.schedule.next_run && data.schedule.next_run.utc !== null && data.schedule.next_run.utc !== undefined) {
          var nextRunDate = new Date(data.schedule.next_run.utc * 1000);
          if (isNaN(nextRunDate.getTime())) {
            var freqLabel = this.formatFrequencyLabel(data.schedule.frequency);
            nextEl.textContent = freqLabel;
            nextEtaEl.textContent = t('schedule_invalid_time', '(invalid time)');
          } else {
            var now = Date.now();
            var diffMs = nextRunDate.getTime() - now;
            var diffSec = Math.floor(diffMs / 1000);
            var nr = data.schedule.next_run;
            var formattedDate = (nr && nr.local_display && String(nr.local_display).trim() !== '')
              ? String(nr.local_display)
              : nextRunDate.toLocaleDateString(undefined, {
                year: 'numeric',
                month: 'short',
                day: 'numeric',
                hour: '2-digit',
                minute: '2-digit'
              });
            var relativeTime = '';
            if (diffSec < 0) {
              var overdueHours = Math.abs(Math.floor(diffSec / 3600));
              relativeTime = overdueHours > 1
                ? formatWithInt(t('schedule_next_overdue_by_hours', '(overdue by %dh)'), overdueHours)
                : t('schedule_next_overdue', '(overdue)');
              this.showOverdueWarning(overdueHours);
            } else if (diffSec < 60) {
              relativeTime = t('schedule_next_in_under_one_min', '(in <1m)');
            } else if (diffSec < 3600) {
              relativeTime = formatWithInt(t('schedule_next_in_minutes', '(in %dm)'), Math.floor(diffSec / 60));
            } else if (diffSec < 86400) {
              relativeTime = formatWithInt(t('schedule_next_in_hours', '(in %dh)'), Math.floor(diffSec / 3600));
            } else {
              relativeTime = formatWithInt(t('schedule_next_in_days', '(in %dd)'), Math.floor(diffSec / 86400));
            }
            nextEl.textContent = formattedDate;
            nextEtaEl.textContent = relativeTime;
          }
        } else {
          var freqLbl = this.formatFrequencyLabel(data.schedule.frequency);
          nextEl.textContent = freqLbl;
          nextEtaEl.textContent = t('schedule_pending', '(pending schedule)');
        }
      } else {
        nextEl.textContent = t('schedule_not_scheduled', 'Not scheduled');
        nextEtaEl.textContent = '';
      }
    }
  };

  /**
   * Show the full backup status panel in place of the status bar (single section when running).
   */
  backupridgeAdmin.Dashboard.showRunningStatus = function(_phase, _pct) {
    this._runningStatusActive = true;
    var statusContainer = document.getElementById('backupridge-dashboard-status');
    var panel = document.getElementById('backupridge-active-backup-panel');
    if (statusContainer) statusContainer.style.display = 'none';
    if (panel) {
      panel.style.display = 'block';
      panel.style.opacity = '1';
      panel.style.transform = 'none';
    }
  };

  /**
   * Hide the full backup panel and show the status bar again.
   */
  backupridgeAdmin.Dashboard.hideRunningStatus = function() {
    this._runningStatusActive = false;
    var statusContainer = document.getElementById('backupridge-dashboard-status');
    var panel = document.getElementById('backupridge-active-backup-panel');
    if (panel) panel.style.display = 'none';
    if (statusContainer) statusContainer.style.display = '';
    this.updateStatusBar();
  };

  /**
   * Bind the welcome-banner dismiss button.
   *
   * Dismissing the bar only quiets the guide (soft dismissal): it must not
   * permanently decline onboarding or delete saved wizard progress, which is
   * what the previous dismissOnboardingWizard() call did (#710).
   */
  backupridgeAdmin.Dashboard.bindWelcomeDismiss = function() {
    var btn = document.getElementById('backupridge-dismiss-welcome');
    var self = this;
    if (btn) {
      btn.addEventListener('click', function() {
        try { localStorage.setItem('backupridge_welcome_dismissed', '1'); } catch (e) { /* ignore */ }
        self.snoozeOnboardingWizard();
        self.showStatusState('backupridge-status-bar-empty');
      });
    }
  };

  /**
   * Show/hide the wizard modal through the Modal component when it is loaded,
   * falling back to the aria attributes it would have set (unit tests, and any
   * page where modal.js has not attached yet).
   *
   * @param {boolean} open True to open, false to close.
   * @return {void}
   */
  function toggleOnboardingWizardModal(open) {
    var id = 'backupridge-onboarding-wizard-modal';
    var method = open ? 'open' : 'close';
    // Every open() path re-enters on the Welcome step's default view (#774): a
    // restore-branch choice left showing from a previous visit should not be
    // what greets a user who reopens the guide for fresh setup instead.
    if (open && typeof backupridgeAdmin.Dashboard.resetOnboardingRestoreBranch === 'function') {
      backupridgeAdmin.Dashboard.resetOnboardingRestoreBranch();
    }
    if (window.backupridgeAdmin && backupridgeAdmin.Modal && typeof backupridgeAdmin.Modal[method] === 'function') {
      backupridgeAdmin.Modal[method](id);
      return;
    }
    if (window.BackupridgeAdmin && BackupridgeAdmin.Modal && typeof BackupridgeAdmin.Modal[method] === 'function') {
      BackupridgeAdmin.Modal[method](id);
      return;
    }
    var modal = document.getElementById(id);
    if (modal) {
      modal.setAttribute('aria-hidden', open ? 'false' : 'true');
      modal.setAttribute('aria-modal', open ? 'true' : 'false');
    }
  }

  /**
   * Open the onboarding modal (e.g. welcome bar "Open setup guide").
   */
  backupridgeAdmin.Dashboard.openOnboardingWizardModal = function() {
    if (typeof backupridgeAdmin.Dashboard.goToOnboardingStep === 'function') {
      backupridgeAdmin.Dashboard.goToOnboardingStep(backupridgeAdmin.Dashboard.getOnboardingOpenStep(), true);
    }
    toggleOnboardingWizardModal(true);
  };

  /**
   * Welcome bar CTA opens the setup wizard instead of only scrolling to the form.
   */
  backupridgeAdmin.Dashboard.bindWelcomeOpenSetup = function() {
    var btn = document.getElementById('backupridge-welcome-open-setup');
    var self = this;
    if (btn) {
      btn.addEventListener('click', function() {
        self.openOnboardingWizardModal();
      });
    }
  };

  backupridgeAdmin.Dashboard.shouldShowOnboardingWizard = function() {
    var hasLastBackup = !!(backupridgeAdmin.dashboard && backupridgeAdmin.dashboard.last_backup);
    if (hasLastBackup) {
      return false;
    }
    if (toBool(backupridgeAdmin.onboardingDismissed)) {
      return false;
    }
    // Closing with X / Esc / backdrop is "not now", not "never": it stops the
    // auto-open nag (#710) but keeps saved progress and the re-entry points.
    if (toBool(backupridgeAdmin.onboardingSnoozed)) {
      return false;
    }
    var welcomeDismissed = false;
    try { welcomeDismissed = localStorage.getItem('backupridge_welcome_dismissed') === '1'; } catch (e) { /* ignore */ }
    return !welcomeDismissed;
  };

  backupridgeAdmin.Dashboard.maybeShowOnboardingWizard = function() {
    // Coming back from a hand-off page via "← Back to setup guide" is an explicit
    // request for the guide (#708), so honour it even when the auto-open rules
    // would normally stay quiet (e.g. the welcome bar was dismissed earlier).
    if (!isSetupGuideResumeRequest() && !this.shouldShowOnboardingWizard()) {
      return;
    }
    if (typeof backupridgeAdmin.Dashboard.goToOnboardingStep === 'function') {
      backupridgeAdmin.Dashboard.goToOnboardingStep(backupridgeAdmin.Dashboard.getOnboardingOpenStep(), true);
    }
    toggleOnboardingWizardModal(true);
  };

  /**
   * Permanent dismissal (Skip / Finish): the guide stops auto-opening for good,
   * but the saved step is kept so re-entering from the checklist strip resumes
   * where the user left off (#710).
   */
  backupridgeAdmin.Dashboard.dismissOnboardingWizard = function() {
    backupridgeAdmin.onboardingDismissed = true;
    backupridgeAdmin.Core.ajax('backupridge_dismiss_onboarding', {}, function() {});
    if (typeof backupridgeAdmin.Dashboard.updateSetupChecklistStrip === 'function') {
      backupridgeAdmin.Dashboard.updateSetupChecklistStrip();
    }
    toggleOnboardingWizardModal(false);
  };

  /**
   * Soft dismissal ("not now"): suppress the auto-open on later Dashboard loads
   * without marking onboarding as declined and without touching saved progress.
   */
  backupridgeAdmin.Dashboard.snoozeOnboardingWizard = function() {
    if (toBool(backupridgeAdmin.onboardingSnoozed)) {
      return;
    }
    backupridgeAdmin.onboardingSnoozed = true;
    if (backupridgeAdmin.Core && typeof backupridgeAdmin.Core.ajax === 'function') {
      backupridgeAdmin.Core.ajax('backupridge_snooze_onboarding', {}, function() {});
    }
    if (typeof backupridgeAdmin.Dashboard.updateSetupChecklistStrip === 'function') {
      backupridgeAdmin.Dashboard.updateSetupChecklistStrip();
    }
  };

  /**
   * The generic Modal close paths (header X, Esc, backdrop) only hide the dialog.
   * Treat them as a soft dismissal so the wizard does not reopen on every
   * Dashboard visit (#710). Skip/Finish already persisted the permanent flag.
   */
  backupridgeAdmin.Dashboard.bindOnboardingSoftClose = function() {
    var modal = document.getElementById('backupridge-onboarding-wizard-modal');
    if (!modal || modal.getAttribute('data-onboarding-softclose-bound') === '1') {
      return;
    }
    modal.setAttribute('data-onboarding-softclose-bound', '1');
    var self = this;
    var softClose = function() {
      if (toBool(backupridgeAdmin.onboardingDismissed)) {
        return;
      }
      self.snoozeOnboardingWizard();
    };
    var closeBtn = modal.querySelector('.backupridge-modal__close');
    if (closeBtn) {
      closeBtn.addEventListener('click', softClose);
    }
    var backdrop = modal.querySelector('.backupridge-modal__backdrop');
    if (backdrop) {
      backdrop.addEventListener('click', softClose);
    }
    // Registered before Modal.trapFocus binds its own handler, so aria-hidden is
    // still "false" here — i.e. this only fires for an Esc that actually closes.
    modal.addEventListener('keydown', function(e) {
      if ('Escape' === e.key && 'true' !== modal.getAttribute('aria-hidden')) {
        softClose();
      }
    });
  };

  /**
   * True when a non-local, enabled storage provider exists in settings.
   *
   * @return {boolean}
   */
  backupridgeAdmin.Dashboard.hasRemoteStorageProvider = function() {
    var providers = (backupridgeAdmin.settings && backupridgeAdmin.settings.storage_providers) || {};
    var id;
    for (id in providers) {
      if (!Object.prototype.hasOwnProperty.call(providers, id)) {
        continue;
      }
      var p = providers[id];
      if (!p || typeof p !== 'object') {
        continue;
      }
      if (p.enabled === false) {
        continue;
      }
      var typ = String(p.type || '').toLowerCase();
      if ('' !== typ && 'local' !== typ) {
        return true;
      }
    }
    return false;
  };

  /**
   * @return {{scheduleOk: boolean, storageOk: boolean, backupOk: boolean, done: number, total: number}}
   */
  backupridgeAdmin.Dashboard.getSetupChecklistState = function() {
    var scheduleOk = !!(backupridgeAdmin.dashboard && backupridgeAdmin.dashboard.schedule && backupridgeAdmin.dashboard.schedule.enabled);
    var storageOk = backupridgeAdmin.Dashboard.hasRemoteStorageProvider();
    var backupOk = !!(backupridgeAdmin.dashboard && backupridgeAdmin.dashboard.last_backup);
    var done = (scheduleOk ? 1 : 0) + (storageOk ? 1 : 0) + (backupOk ? 1 : 0);
    return { scheduleOk: scheduleOk, storageOk: storageOk, backupOk: backupOk, done: done, total: 3 };
  };

  /**
   * @return {boolean}
   */
  backupridgeAdmin.Dashboard.shouldShowSetupChecklistStrip = function() {
    if (toBool(backupridgeAdmin.setupStripDismissed)) {
      return false;
    }
    var st = backupridgeAdmin.Dashboard.getSetupChecklistState();
    if (st.done >= st.total) {
      return false;
    }
    if (toBool(backupridgeAdmin.onboardingDismissed)) {
      return true;
    }
    if (typeof backupridgeAdmin.Dashboard.shouldShowOnboardingWizard === 'function' &&
        !backupridgeAdmin.Dashboard.shouldShowOnboardingWizard()) {
      return true;
    }
    return false;
  };

  backupridgeAdmin.Dashboard.updateSetupChecklistStrip = function() {
    var strip = document.getElementById('backupridge-setup-checklist-strip');
    if (!strip) {
      return;
    }
    if (!backupridgeAdmin.Dashboard.shouldShowSetupChecklistStrip()) {
      strip.style.display = 'none';
      strip.setAttribute('hidden', 'hidden');
      return;
    }
    strip.style.display = '';
    strip.removeAttribute('hidden');
    var st = backupridgeAdmin.Dashboard.getSetupChecklistState();
    var countEl = document.getElementById('backupridge-setup-strip-progress');
    if (countEl) {
      countEl.textContent = formatWithTwoInts(t('setup_checklist_progress', '%1$d of %2$d tasks complete'), st.done, st.total);
    }
    var names = ['schedule', 'storage', 'backup'];
    var ni;
    for (ni = 0; ni < names.length; ni++) {
      var name = names[ni];
      var ok = name === 'schedule' ? st.scheduleOk : (name === 'storage' ? st.storageOk : st.backupOk);
      var row = document.querySelector('[data-setup-task="' + name + '"]');
      if (row) {
        row.classList.toggle('is-complete', !!ok);
      }
    }
  };

  backupridgeAdmin.Dashboard.bindSetupChecklistStrip = function() {
    // The strip is the visible re-entry point to the guide after any dismissal
    // (#710) — without it, Ctrl+K's command palette is the only way back.
    var openBtn = document.getElementById('backupridge-setup-strip-open-guide');
    if (openBtn && openBtn.getAttribute('data-setup-bound') !== '1') {
      openBtn.setAttribute('data-setup-bound', '1');
      openBtn.addEventListener('click', function() {
        backupridgeAdmin.Dashboard.openOnboardingWizardModal();
      });
    }
    var btn = document.getElementById('backupridge-setup-strip-dismiss');
    if (!btn || btn.getAttribute('data-setup-bound') === '1') {
      return;
    }
    btn.setAttribute('data-setup-bound', '1');
    btn.addEventListener('click', function() {
      backupridgeAdmin.setupStripDismissed = true;
      backupridgeAdmin.Dashboard.updateSetupChecklistStrip();
      if (backupridgeAdmin.Core && typeof backupridgeAdmin.Core.ajax === 'function') {
        backupridgeAdmin.Core.ajax('backupridge_dismiss_setup_strip', {}, function() {});
      }
    });
  };

  /**
   * Bind the one-time offsite-protection card's dismiss button (#311). PHP
   * already decides whether to render the card at all, so this only needs to
   * persist the dismissal and remove it from view.
   */
  backupridgeAdmin.Dashboard.bindOffsiteCardDismiss = function() {
    var card = document.getElementById('backupridge-offsite-card');
    var btn = document.getElementById('backupridge-offsite-card-dismiss');
    if (!card || !btn) {
      return;
    }
    btn.addEventListener('click', function() {
      card.parentNode.removeChild(card);
      if (backupridgeAdmin.Core && typeof backupridgeAdmin.Core.ajax === 'function') {
        backupridgeAdmin.Core.ajax('backupridge_dismiss_offsite_card', {}, function() {});
      }
    });
  };

  /**
   * Onboarding stepper: multi-step welcome flow (4 steps).
   */
  backupridgeAdmin.Dashboard.ONBOARDING_STEP_LAST_INDEX = 3;

  /**
   * Setup task each wizard step stands for. Step 0 (Welcome) has no task, so it
   * is never rendered as complete.
   *
   * @type {Array<?string>}
   */
  backupridgeAdmin.Dashboard.ONBOARDING_STEP_TASKS = [null, 'schedule', 'storage', 'backup'];

  /**
   * Completion flags per step index, reusing the same state the "Finish setup"
   * checklist strip is driven from (#709).
   *
   * @return {Array<boolean>}
   */
  backupridgeAdmin.Dashboard.getOnboardingStepCompletion = function() {
    var st = backupridgeAdmin.Dashboard.getSetupChecklistState();
    var byTask = { schedule: st.scheduleOk, storage: st.storageOk, backup: st.backupOk };
    var tasks = backupridgeAdmin.Dashboard.ONBOARDING_STEP_TASKS;
    var out = [];
    var i;
    for (i = 0; i < tasks.length; i++) {
      out.push(tasks[i] ? !!byTask[tasks[i]] : false);
    }
    return out;
  };

  /**
   * First step whose task is still outstanding, or the last step when the user
   * has already finished all three.
   *
   * @return {number}
   */
  backupridgeAdmin.Dashboard.getFirstIncompleteOnboardingStep = function() {
    var done = backupridgeAdmin.Dashboard.getOnboardingStepCompletion();
    var lastIdx = backupridgeAdmin.Dashboard.ONBOARDING_STEP_LAST_INDEX;
    var i;
    for (i = 1; i <= lastIdx; i++) {
      if (!done[i]) {
        return i;
      }
    }
    return lastIdx;
  };

  /**
   * Step the wizard should open at: the first outstanding task, with the saved
   * step winning when the user had already advanced past it (#709). A user who
   * never left Welcome still gets Welcome.
   *
   * @return {number}
   */
  backupridgeAdmin.Dashboard.getOnboardingOpenStep = function() {
    var saved = getOnboardingResumeStep();
    if (saved <= 0) {
      return 0;
    }
    return Math.max(saved, backupridgeAdmin.Dashboard.getFirstIncompleteOnboardingStep());
  };

  /**
   * @param {HTMLElement} el     Element to show or hide.
   * @param {boolean}     hidden True to hide.
   * @return {void}
   */
  function toggleHidden(el, hidden) {
    if (hidden) {
      el.setAttribute('hidden', 'hidden');
    } else {
      el.removeAttribute('hidden');
    }
  }

  /**
   * Render a step panel as done or outstanding: reveal the "already done" note
   * and demote its hand-off CTA to a review action, so a user returning from
   * Settings sees that the task landed instead of the identical panel (#709).
   *
   * @param {HTMLElement} panel    Step panel element.
   * @param {boolean}     complete Whether this step's task is done.
   * @return {void}
   */
  function applyOnboardingStepCompletion(panel, complete) {
    panel.classList.toggle('is-complete', complete);
    var note = panel.querySelector('[data-onboarding-step-done]');
    if (note) {
      toggleHidden(note, !complete);
    }
    var cta = panel.querySelector('[data-onboarding-step-cta]');
    if (!cta) {
      return;
    }
    var label = cta.getAttribute(complete ? 'data-label-review' : 'data-label-default');
    if (label) {
      cta.textContent = label;
    }
    cta.classList.toggle('backupridge-btn--secondary', !complete);
    cta.classList.toggle('backupridge-btn--ghost', complete);
  }

  backupridgeAdmin.Dashboard.resetOnboardingStepper = function() {
    backupridgeAdmin.Dashboard._onboardingCurrentStep = 0;
    if (typeof backupridgeAdmin.Dashboard.syncOnboardingStepperUI === 'function') {
      backupridgeAdmin.Dashboard.syncOnboardingStepperUI();
    }
  };

  backupridgeAdmin.Dashboard.syncOnboardingStepperUI = function() {
    var step = typeof backupridgeAdmin.Dashboard._onboardingCurrentStep === 'number'
      ? backupridgeAdmin.Dashboard._onboardingCurrentStep
      : 0;
    var lastIdx = backupridgeAdmin.Dashboard.ONBOARDING_STEP_LAST_INDEX;
    if (step < 0) {
      step = 0;
    }
    if (step > lastIdx) {
      step = lastIdx;
    }
    backupridgeAdmin.Dashboard._onboardingCurrentStep = step;
    var panels = document.querySelectorAll('[data-onboarding-step-panel]');
    var dots = document.querySelectorAll('[data-onboarding-step-dot]');
    var backBtn = document.getElementById('backupridge-onboarding-back-btn');
    var nextBtn = document.getElementById('backupridge-onboarding-next-btn');
    var completion = backupridgeAdmin.Dashboard.getOnboardingStepCompletion();
    var pi;
    for (pi = 0; pi < panels.length; pi++) {
      var p = panels[pi];
      var pidx = parseInt(p.getAttribute('data-onboarding-step-panel'), 10);
      if (pidx === step) {
        p.removeAttribute('hidden');
        p.setAttribute('aria-current', 'step');
      } else {
        p.setAttribute('hidden', 'hidden');
        p.removeAttribute('aria-current');
      }
      applyOnboardingStepCompletion(p, !!completion[pidx]);
    }
    var di;
    for (di = 0; di < dots.length; di++) {
      var d = dots[di];
      var didx = parseInt(d.getAttribute('data-onboarding-step-dot'), 10);
      var active = didx === step;
      var dotDone = !!completion[didx];
      d.classList.toggle('is-active', active);
      d.classList.toggle('is-complete', dotDone);
      d.setAttribute('aria-selected', active ? 'true' : 'false');
      d.setAttribute('tabindex', active ? '0' : '-1');
      var dotDoneLabel = d.querySelector('[data-onboarding-dot-done]');
      if (dotDoneLabel) {
        toggleHidden(dotDoneLabel, !dotDone);
      }
    }
    if (backBtn) {
      if (step > 0) {
        backBtn.style.display = '';
      } else {
        backBtn.style.display = 'none';
      }
    }
    if (nextBtn) {
      var nextLabel = nextBtn.getAttribute('data-label-next');
      var finishLabel = nextBtn.getAttribute('data-label-finish');
      if (!nextLabel) {
        nextLabel = t('onboarding_next', 'Next');
      }
      if (!finishLabel) {
        finishLabel = t('onboarding_finish', 'Finish');
      }
      nextBtn.textContent = step >= lastIdx ? finishLabel : nextLabel;
    }
  };

  backupridgeAdmin.Dashboard.goToOnboardingStep = function(n, silent) {
    var lastIdx = backupridgeAdmin.Dashboard.ONBOARDING_STEP_LAST_INDEX;
    if (n < 0 || n > lastIdx) {
      return;
    }
    backupridgeAdmin.Dashboard._onboardingCurrentStep = n;
    backupridgeAdmin.Dashboard.syncOnboardingStepperUI();
    if (true === silent) {
      return;
    }
    if (backupridgeAdmin.Core && typeof backupridgeAdmin.Core.ajax === 'function') {
      backupridgeAdmin.Core.ajax('backupridge_save_onboarding_step', { step: n }, function() {});
    }
  };

  /**
   * The dots are announced as tabs and carry a roving tabindex, so they have to
   * actually activate their step — before this they were dead UI (#710).
   *
   * @return {void}
   */
  backupridgeAdmin.Dashboard.bindOnboardingStepDots = function() {
    var self = this;
    var dots = document.querySelectorAll('[data-onboarding-step-dot]');
    var lastIdx = backupridgeAdmin.Dashboard.ONBOARDING_STEP_LAST_INDEX;
    var focusDot = function(idx) {
      var target = document.querySelector('[data-onboarding-step-dot="' + idx + '"]');
      if (target && typeof target.focus === 'function') {
        target.focus();
      }
    };
    var di;
    for (di = 0; di < dots.length; di++) {
      var dot = dots[di];
      if (dot.getAttribute('data-onboarding-dot-bound') === '1') {
        continue;
      }
      dot.setAttribute('data-onboarding-dot-bound', '1');
      dot.addEventListener('click', function() {
        var idx = parseInt(this.getAttribute('data-onboarding-step-dot'), 10);
        if (!isNaN(idx)) {
          self.goToOnboardingStep(idx);
        }
      });
      dot.addEventListener('keydown', function(e) {
        var idx = parseInt(this.getAttribute('data-onboarding-step-dot'), 10);
        if (isNaN(idx)) {
          return;
        }
        var target = null;
        if ('ArrowRight' === e.key || 'ArrowDown' === e.key) {
          target = idx < lastIdx ? idx + 1 : 0;
        } else if ('ArrowLeft' === e.key || 'ArrowUp' === e.key) {
          target = idx > 0 ? idx - 1 : lastIdx;
        } else if ('Home' === e.key) {
          target = 0;
        } else if ('End' === e.key) {
          target = lastIdx;
        }
        if (null === target) {
          return;
        }
        e.preventDefault();
        self.goToOnboardingStep(target);
        focusDot(target);
      });
    }
  };

  /**
   * Reset the Welcome step (#774) to its default view, hiding the restore-branch
   * panel. Called whenever the wizard (re)opens, and by the panel's own "Back"
   * link.
   *
   * @return {void}
   */
  backupridgeAdmin.Dashboard.resetOnboardingRestoreBranch = function() {
    var defaultView = document.querySelector('[data-onboarding-welcome-default]');
    var restoreView = document.querySelector('[data-onboarding-welcome-restore]');
    if (defaultView) defaultView.hidden = false;
    if (restoreView) restoreView.hidden = true;
  };

  /**
   * Welcome step restore/move branch (#774, remaining scope of #716's ask 2).
   * A user who already has BackupRidge backups elsewhere should not be pushed
   * through the fresh-setup schedule/storage/first-backup steps. Toggling
   * reveals the same three recovery actions as the Backup History empty state
   * (#716/#732); the two in-page actions (Import, Scan) close this modal first
   * so the two dialogs never stack.
   *
   * @return {void}
   */
  backupridgeAdmin.Dashboard.bindOnboardingRestoreBranch = function() {
    var toggleBtn = document.querySelector('[data-onboarding-restore-toggle]');
    var backBtn = document.querySelector('[data-onboarding-restore-back]');
    var importBtn = document.getElementById('backupridge-onboarding-restore-import-btn');
    var scanBtn = document.getElementById('backupridge-onboarding-restore-scan-btn');
    var self = this;

    if (toggleBtn && toggleBtn.getAttribute('data-onboarding-restore-bound') !== '1') {
      toggleBtn.setAttribute('data-onboarding-restore-bound', '1');
      toggleBtn.addEventListener('click', function() {
        var defaultView = document.querySelector('[data-onboarding-welcome-default]');
        var restoreView = document.querySelector('[data-onboarding-welcome-restore]');
        if (defaultView) defaultView.hidden = true;
        if (restoreView) restoreView.hidden = false;
      });
    }
    if (backBtn && backBtn.getAttribute('data-onboarding-restore-bound') !== '1') {
      backBtn.setAttribute('data-onboarding-restore-bound', '1');
      backBtn.addEventListener('click', function() {
        self.resetOnboardingRestoreBranch();
      });
    }
    // These two buttons deliberately do not carry the shared
    // .backupridge-import-backup-trigger / .backupridge-scan-backups-trigger
    // classes: closing this modal must run before the shared handler opens the
    // upload modal, and Modal.close() unconditionally clears the module's
    // active-modal/focus-trap state, which would clobber a modal opened first.
    if (importBtn && importBtn.getAttribute('data-onboarding-restore-bound') !== '1') {
      importBtn.setAttribute('data-onboarding-restore-bound', '1');
      importBtn.addEventListener('click', function() {
        toggleOnboardingWizardModal(false);
        handleImportBackupTrigger();
      });
    }
    if (scanBtn && scanBtn.getAttribute('data-onboarding-restore-bound') !== '1') {
      scanBtn.setAttribute('data-onboarding-restore-bound', '1');
      scanBtn.addEventListener('click', function() {
        toggleOnboardingWizardModal(false);
        handleScanBackupsTrigger(scanBtn);
      });
    }
  };

  backupridgeAdmin.Dashboard.initOnboardingStepper = function() {
    var self = this;
    var root = document.querySelector('[data-onboarding-stepper]');
    if (!root) {
      return;
    }
    this._onboardingCurrentStep = this.getOnboardingOpenStep();
    this.syncOnboardingStepperUI();
    this.bindOnboardingStepDots();
    this.bindOnboardingSoftClose();
    this.bindOnboardingRestoreBranch();
    var backBtn = document.getElementById('backupridge-onboarding-back-btn');
    var nextBtn = document.getElementById('backupridge-onboarding-next-btn');
    var skipBtn = document.getElementById('backupridge-onboarding-skip-btn');
    if (backBtn) {
      backBtn.addEventListener('click', function() {
        if (self._onboardingCurrentStep > 0) {
          self.goToOnboardingStep(self._onboardingCurrentStep - 1);
        }
      });
    }
    if (nextBtn) {
      nextBtn.addEventListener('click', function() {
        var lastIdx = self.ONBOARDING_STEP_LAST_INDEX;
        if (self._onboardingCurrentStep < lastIdx) {
          self.goToOnboardingStep(self._onboardingCurrentStep + 1);
        } else {
          self.dismissOnboardingWizard();
          var target = document.getElementById('backupridge-backup-now-form');
          if (target && typeof target.scrollIntoView === 'function') {
            target.scrollIntoView({ behavior: 'smooth', block: 'start' });
          }
        }
      });
    }
    if (skipBtn) {
      skipBtn.addEventListener('click', function() {
        self.dismissOnboardingWizard();
      });
    }
  };

  /**
   * Format seconds as relative time (e.g. "2 hours ago")
   */
  backupridgeAdmin.Dashboard.formatTimeAgo = function(timestamp) {
    const sec = Math.floor(Date.now() / 1000 - timestamp);
    if (sec < 60) return t('time_ago_just_now', '(just now)');
    if (sec < 3600) return formatWithInt(t('time_ago_minutes', '(%dm ago)'), Math.floor(sec / 60));
    if (sec < 86400) return formatWithInt(t('time_ago_hours', '(%dh ago)'), Math.floor(sec / 3600));
    if (sec < 604800) return formatWithInt(t('time_ago_days', '(%dd ago)'), Math.floor(sec / 86400));
    return '';
  };

  /**
   * Show overdue warning notification
   */
  backupridgeAdmin.Dashboard.showOverdueWarning = function(hours) {
    // Check if warning already shown
    let warningEl = document.getElementById('backupridge-overdue-warning');
    
    if (!warningEl) {
      // Create warning element
      warningEl = document.createElement('div');
      warningEl.id = 'backupridge-overdue-warning';
      warningEl.className = 'backupridge-notice backupridge-notice--warning';
      warningEl.setAttribute('role', 'alert');
      
      const noticesContainer = document.querySelector('.backupridge-notices');
      if (noticesContainer) {
        noticesContainer.appendChild(warningEl);
      } else {
        // Fallback: prepend to dashboard content
        const dashboardContent = document.querySelector('.backupridge-page-content');
        if (dashboardContent) {
          dashboardContent.insertBefore(warningEl, dashboardContent.firstChild);
        }
      }
    }

    var message = hours > 24
      ? formatWithInt(
        t(
          'overdue_by_days',
          'Scheduled backup is overdue by %d days. WP-Cron requires site traffic to run. Consider setting up system cron for reliable backups.'
        ),
        Math.floor(hours / 24)
      )
      : formatWithInt(
        t(
          'overdue_by_hours',
          'Scheduled backup is overdue by %d hours. WP-Cron requires site traffic to run. Consider setting up system cron for reliable backups.'
        ),
        hours
      );

    var settingsUrl = (typeof backupridgeAdmin !== 'undefined' && backupridgeAdmin.settingsUrl) ? backupridgeAdmin.settingsUrl : '#';
    var safeCronLink = domEscapeAttr(settingsUrl);
    warningEl.innerHTML =
      '<span class="dashicons dashicons-warning" aria-hidden="true"></span>' +
      '<div>' +
      '<strong>' + t('backup_overdue_heading', 'Backup Overdue') + '</strong>' +
      '<p>' + message + '</p>' +
      '<p><a href="' + safeCronLink + '" class="backupridge-link">' +
      t('view_wp_cron_instructions', 'View WP-Cron setup instructions') +
      '</a></p>' +
      '</div>';
    
    warningEl.style.display = 'block';
  };

  /**
   * Format frequency label (e.g., "backupridge_hourly" -> "Hourly")
   */
  backupridgeAdmin.Dashboard.formatFrequencyLabel = function(frequency) {
    const keys = {
      'backupridge_hourly': 'schedule_frequency_hourly',
      'backupridge_2hours': 'schedule_frequency_2hours',
      'backupridge_4hours': 'schedule_frequency_4hours',
      'backupridge_6hours': 'schedule_frequency_6hours',
      'backupridge_8hours': 'schedule_frequency_8hours',
      'backupridge_12hours': 'schedule_frequency_12hours',
      'backupridge_daily': 'schedule_frequency_daily',
      'backupridge_weekly': 'schedule_frequency_weekly',
      'backupridge_fortnightly': 'schedule_frequency_fortnightly',
      'backupridge_monthly': 'schedule_frequency_monthly'
    };
    const fallbacks = {
      'backupridge_hourly': 'Hourly',
      'backupridge_2hours': 'Every 2 hours',
      'backupridge_4hours': 'Every 4 hours',
      'backupridge_6hours': 'Every 6 hours',
      'backupridge_8hours': 'Every 8 hours',
      'backupridge_12hours': 'Every 12 hours',
      'backupridge_daily': 'Daily',
      'backupridge_weekly': 'Weekly',
      'backupridge_fortnightly': 'Fortnightly',
      'backupridge_monthly': 'Monthly'
    };
    const k = keys[frequency];
    if (k) {
      return t(k, fallbacks[frequency] || frequency);
    }
    return frequency;
  };

  /**
   * Format bytes as human-readable size
   */
  backupridgeAdmin.Dashboard.formatSize = function(bytes) {
    var dash = t('hostCapValueEmDash', '—');
    if (!bytes || bytes === 0) {
      return dash;
    }
    if (bytes < 1024) {
      return formatWithInt(t('dashboard_size_bytes', '%d B'), bytes);
    }
    if (bytes < 1024 * 1024) {
      return formatWithString(t('dashboard_size_kb', '%s KB'), (bytes / 1024).toFixed(1));
    }
    return formatWithString(t('dashboard_size_mb', '%s MB'), (bytes / (1024 * 1024)).toFixed(1));
  };

  /**
   * Format seconds as duration (e.g. "8m 42s")
   */
  backupridgeAdmin.Dashboard.formatDuration = function(seconds) {
    var i18n = (typeof backupridgeAdmin !== 'undefined' && backupridgeAdmin.i18n) ? backupridgeAdmin.i18n : {};
    // Handle null/undefined/negative
    if (seconds === null || seconds === undefined || seconds < 0) {
      return i18n.hostCapValueEmDash || t('hostCapValueEmDash', '—');
    }
    // For 0 seconds (backup completed in <1s), show translated "<1 s"
    if (seconds === 0) {
      return i18n.duration_less_than_one_second || '<1s';
    }
    var m = Math.floor(seconds / 60);
    var s = Math.floor(seconds % 60);
    var fmtSec = i18n.duration_format_seconds || '%ds';
    var fmtMinSec = i18n.duration_format_min_sec || '%1$dm %2$ds';
    if (m === 0) {
      return fmtSec.replace('%d', String(s)).replace('%s', String(s));
    }
    return fmtMinSec
      .replace('%1$d', String(m))
      .replace('%2$d', String(s))
      .replace('%1$s', String(m))
      .replace('%2$s', String(s));
  };

  /**
   * Load backup list and render table.
   * Loading and error states are shown only on the initial load. After that, refreshes update the table
   * on success and leave it unchanged on failure (no flipping to error message).
   */
  backupridgeAdmin.Dashboard.loadBackupList = function(page, onLoaded) {
    const p = this.pagination;
    page = page || p.page;
    const isInitialLoad = !this.backupListLoadedOnce;
    const tbody = document.getElementById('backupridge-backup-history-tbody');
    const card = document.querySelector('.backupridge-card--history');
    const tableContainer = document.querySelector('.backupridge-table-container');

    // Only show loading state on initial load; subsequent refreshes leave the table as-is until success.
    // When the server already rendered rows (no-JS fallback / first paint), keep them until AJAX succeeds.
    var skipInitialLoadingRow = false;
    if (isInitialLoad && tbody && tbody.getAttribute('data-ssr') === '1' && tbody.querySelector('tr[data-ssr-row="1"]')) {
      skipInitialLoadingRow = true;
    }
    if (isInitialLoad && tbody && card && tableContainer && !skipInitialLoadingRow) {
      card.style.display = '';
      tableContainer.style.display = '';
      var loadingText = t('loadingBackups', 'Loading backups...');
      var spinnerSvg = '<svg viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg"><circle cx="12" cy="12" r="10" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-dasharray="31.42 31.42" /></svg>';
      tbody.innerHTML = '<tr><td colspan="8" class="backupridge-table-loading"><span class="backupridge-spinner backupridge-spinner--sm" aria-hidden="true">' + spinnerSvg + '</span> ' + loadingText + '</td></tr>';
    }

    // Build request data with filters, sort, and pagination
    const requestData = {
      page: page,
      per_page: p.perPage
    };

    // Add filters
    if (this.filters.status.length > 0) {
      requestData.status = this.filters.status;
    }
    if (this.filters.date_from) {
      requestData.date_from = this.filters.date_from;
    }
    if (this.filters.date_to) {
      requestData.date_to = this.filters.date_to;
    }
    if (this.filters.components.length > 0) {
      requestData.components = this.filters.components;
    }
    if (this.filters.storage) {
      requestData.storage = this.filters.storage;
    }
    if (this.filters.show_fileless) {
      requestData.show_fileless = true;
    }

    // Add sort
    requestData.sort_column = this.sort.column;
    requestData.sort_direction = this.sort.direction;

    var self = this;
    backupridgeAdmin.Core.ajax('backupridge_get_backup_list', requestData, function(response) {
      if (response.success && response.data) {
        self.backupListLoadedOnce = true;
        if (isInitialLoad) {
          backupridgeAdmin.Dashboard.revealDashboard();
        }
        const jobs = response.data.jobs || [];
        const total = response.data.total || 0;
        p.page = response.data.page || page;
        p.total = total;
        p.perPage = response.data.per_page || p.perPage;

        // Only surface Full/Differential pills once incremental has ever been used (#340).
        backupridgeAdmin.Dashboard.historyHasDifferential = !!response.data.has_differential;

        backupridgeAdmin.Dashboard.renderBackupTable(jobs);
        backupridgeAdmin.Dashboard.updatePagination();
        backupridgeAdmin.Dashboard.updateSortIndicators();

        // Refresh the status bar from the server's newest-complete-job value (same selector as the
        // first render). Never derive it from `jobs`: those rows follow the History table's current
        // sort, filter and page (#1349).
        // A null value means the server has no finished backup (e.g. the last one was deleted),
        // so it replaces the bar too; only an absent key leaves the bar alone.
        if ('last_backup' in response.data) {
          backupridgeAdmin.dashboard = backupridgeAdmin.dashboard || {};
          backupridgeAdmin.dashboard.last_backup = response.data.last_backup;
          backupridgeAdmin.Dashboard.updateStatusBar();
        }

        // If no job is currently tracked but a backup is running (e.g. started in another tab or by cron), show status and progress.
        // Do not call setStartingState so the first poll fills phase/progress/log.
        if (!backupridgeAdmin.State.currentJobId) {
          const runningJob = jobs.find(function(j) { return j.status === 'running'; });
          if (runningJob) {
            backupridgeAdmin.State.currentJobId = runningJob.id;
            backupridgeAdmin.Dashboard.hideBackupForm();
            backupridgeAdmin.Dashboard.showActiveBackupPanel();
            backupridgeAdmin.Dashboard.startPolling();
          }
        }
        backupridgeAdmin.Dashboard.updateSetupChecklistStrip();
        if (typeof onLoaded === 'function') {
          onLoaded(response, jobs);
        }
        return;
      }

      // Error: show error state only on initial load; on refresh leave the table unchanged.
      if (!self.backupListLoadedOnce && tbody && card && tableContainer) {
        if (isInitialLoad) {
          backupridgeAdmin.Dashboard.revealDashboard();
        }
        var errText = t('failedToLoadBackupHistory', 'Failed to load backup history.');
        if (response.data && response.data.message) {
          errText = response.data.message;
        }
        card.style.display = '';
        tableContainer.style.display = '';
        var tr = document.createElement('tr');
        var td = document.createElement('td');
        td.colSpan = 8;
        td.className = 'backupridge-table-error';
        td.textContent = errText;
        tr.appendChild(td);
        tbody.innerHTML = '';
        tbody.appendChild(tr);
      }
    });
  };

  /**
   * Render backup history table rows
   */
  backupridgeAdmin.Dashboard.renderBackupTable = function(jobs) {
    const tbody = document.getElementById('backupridge-backup-history-tbody');
    if (tbody) {
      tbody.setAttribute('data-ssr', '0');
    }
    const card = document.querySelector('.backupridge-card--history');
    const emptyStateNoBackups = document.getElementById('backupridge-empty-state-no-backups');
    const emptyStateNoMatches = document.getElementById('backupridge-empty-state-no-matches');
    const historyEmptyInline = document.getElementById('backupridge-history-empty-inline');
    const tableContainer = document.querySelector('.backupridge-table-container');
    const paginationEl = document.getElementById('backupridge-backup-pagination');
    if (!tbody) return;

    tbody.innerHTML = '';

    if (jobs.length === 0) {
      // Check if filters are active
      const hasActiveFilters = this.hasActiveFilters();

      if (hasActiveFilters) {
        // Show "no matches" empty state when filters are active; keep card visible
        if (card) card.style.display = '';
        if (emptyStateNoBackups) emptyStateNoBackups.style.display = 'none';
        if (emptyStateNoMatches) emptyStateNoMatches.style.display = '';
        if (historyEmptyInline) historyEmptyInline.style.display = 'none';
        if (tableContainer) tableContainer.style.display = 'none';
        if (paginationEl) paginationEl.style.display = 'none';
      } else {
        // No backups and no filters: show inline empty state inside the History card (card stays visible)
        if (card) card.style.display = '';
        if (emptyStateNoBackups) emptyStateNoBackups.style.display = 'none';
        if (emptyStateNoMatches) emptyStateNoMatches.style.display = 'none';
        if (historyEmptyInline) historyEmptyInline.style.display = 'flex';
        if (tableContainer) tableContainer.style.display = 'none';
        if (paginationEl) paginationEl.style.display = 'none';
      }
      return;
    }

    // Show table and hide all empty states
    if (card) card.style.display = '';
    if (emptyStateNoBackups) emptyStateNoBackups.style.display = 'none';
    if (emptyStateNoMatches) emptyStateNoMatches.style.display = 'none';
    if (historyEmptyInline) historyEmptyInline.style.display = 'none';
    if (tableContainer) tableContainer.style.display = '';
    if (paginationEl) paginationEl.style.display = '';

    const dashicons = {
      success: '<span class="dashicons dashicons-yes-alt" aria-hidden="true"></span>',
      error: '<span class="dashicons dashicons-dismiss" aria-hidden="true"></span>',
      home: '<span class="dashicons dashicons-admin-home" aria-hidden="true"></span>',
      cloud: '<span class="dashicons dashicons-cloud" aria-hidden="true"></span>'
    };

    jobs.forEach(function(job) {
      const d = new Date((job.created_at || 0) * 1000);
      const dateStr = d.toLocaleDateString(undefined, { year: 'numeric', month: 'short', day: 'numeric' });
      const timeStr = d.toLocaleTimeString(undefined, { hour: '2-digit', minute: '2-digit', hour12: false });
      const durationStr = backupridgeAdmin.Dashboard.formatDuration(job.duration_seconds);
      let sizeStr = t('hostCapValueEmDash', '—');
      if (job.status === 'complete' || job.status === 'complete_with_warnings') {
        if (job.archive_count === 0 && job.storage_status === 'remote_only') {
          // #1199: local copy gone but remote copies remain -- show the known size, not "No files".
          sizeStr = '<span title="' + domEscapeAttr(t('download_file_status_remote_only', 'Remote only')) + '">' + backupridgeAdmin.Dashboard.formatSize(job.size_bytes) + '</span>';
        } else if (job.archive_count === 0) {
          sizeStr = '<span class="backupridge-text-secondary" title="' + t('noFilesFoundInComponents', 'No files found in selected components') + '">' + t('noFiles', 'No files') + '</span>';
        } else {
          sizeStr = backupridgeAdmin.Dashboard.formatSize(job.size_bytes);
        }
      }
      const ptsTitle = job.archive_count > 1 ? formatWithInt(t('archive_parts_parens', '(%d pts)'), job.archive_count) : '';
      var storageList = Array.isArray(job.storage) ? job.storage : (Array.isArray(job.remote_destinations) ? job.remote_destinations : ['local']);
      var storageLabelText = function(s) {
        if (s === 'local') {
          return t('storage_type_local', 'Local');
        }
        var lbl = s;
        if (typeof backupridgeAdmin !== 'undefined' && backupridgeAdmin.settings && backupridgeAdmin.settings.storage_providers && backupridgeAdmin.settings.storage_providers[s] && backupridgeAdmin.settings.storage_providers[s].name) {
          lbl = backupridgeAdmin.settings.storage_providers[s].name;
        }
        return lbl;
      };
      var storageLabelList = storageList.map(storageLabelText);
      var storageFullTitle = storageLabelList.join(', ');
      var storageItems = t('hostCapValueEmDash', '—');
      if (job.status === 'complete' || job.status === 'complete_with_warnings' || job.status === 'running') {
        if (storageList.length === 0) {
          storageItems = t('hostCapValueEmDash', '—');
        } else if (storageList.length <= 2) {
          storageItems = storageList.map(function(s) {
            if (s === 'local') {
              return dashicons.home + ' ' + t('storage_type_local', 'Local');
            }
            return dashicons.cloud + ' ' + storageLabelText(s);
          }).join(' ');
        } else {
          var sFirst = storageList[0];
          var firstStorageHtml = sFirst === 'local' ? (dashicons.home + ' ' + t('storage_type_local', 'Local')) : (dashicons.cloud + ' ' + storageLabelText(sFirst));
          var moreStorage = storageList.length - 1;
          var moreStorageLabel = formatWithInt(t('history_storage_more', '+%d more'), moreStorage);
          storageItems = '<span class="backupridge-storage-summary" title="' + domEscapeAttr(storageFullTitle) + '">' + firstStorageHtml + ' <span class="backupridge-text-secondary">' + moreStorageLabel + '</span></span>';
        }
      }

      let statusBadge = '';
      if (job.status === 'complete') {
        statusBadge = '<span class="backupridge-badge backupridge-badge--success" title="' + domEscapeAttr(t('phase_complete', 'Complete')) + '">' + dashicons.success + '</span>';
      } else if (job.status === 'complete_with_warnings') {
        statusBadge = '<span class="backupridge-badge backupridge-badge--warning" title="' + domEscapeAttr(t('history_status_complete_with_warnings', 'Complete with warnings')) + '">&#9888;</span>';
      } else if (job.status === 'failed' || job.status === 'aborted') {
        var failTitle = job.status === 'aborted' ? t('history_status_stopped', 'Stopped') : t('history_status_failed', 'Failed');
        statusBadge = '<span class="backupridge-badge backupridge-badge--error" title="' + domEscapeAttr(failTitle) + '">' + dashicons.error + '</span>';
      } else if (job.status === 'queued') {
        var pos = job.queue_position ? ' ' + formatWithInt(t('history_queued_position', '(#%d)'), job.queue_position) : '';
        statusBadge = '<span class="backupridge-badge backupridge-badge--info" title="' + domEscapeAttr(t('history_status_queued', 'Queued') + pos) + '">&#128336;</span>';
      } else if (job.status === 'pending') {
        statusBadge = '<span class="backupridge-badge backupridge-badge--warning" title="' + domEscapeAttr(t('history_status_pending', 'Pending')) + '">&#9679;</span>';
      } else {
        statusBadge = '<span class="backupridge-badge backupridge-badge--warning" title="' + domEscapeAttr(t('history_status_running', 'Running')) + '">&#9679;</span>';
      }

      const nameRaw = job.backup_name || job.display_name || job.id || t('backup_default_display_name', 'backup');
      const name = domEscapeHtml(nameRaw);
      const titleEsc = domEscapeAttr(nameRaw);
      const note = job.note ? '<div class="backupridge-backup-note">' + domEscapeHtml(job.note) + '</div>' : '';
      var failureNote = '';
      var hasUploadFailures = !!(job.upload_failures && typeof job.upload_failures === 'object' && Object.keys(job.upload_failures).length > 0);
      if (hasUploadFailures) {
        var failLines = Object.keys(job.upload_failures).map(function(pid) {
          return domEscapeHtml(pid) + ': ' + domEscapeHtml(job.upload_failures[pid]);
        });
        failureNote = '<div class="backupridge-backup-note backupridge-backup-note--warning">' + domEscapeHtml(t('upload_partial_failure', 'Upload failures:')) + ' ' + failLines.join('; ') + '</div>';
      }
      // The retry pushes the parts that are already on disk, so it is only offered while they
      // are still there and the job is in a state the server will accept (#600).
      var canRetryOffsite = hasUploadFailures &&
        job.archive_count > 0 &&
        (job.status === 'complete_with_warnings' || job.status === 'failed');

      const compLabels = {
        database: t('backupComponentDatabase', 'Database'),
        themes: t('backupComponentThemes', 'Themes'),
        plugins: t('backupComponentPlugins', 'Plugins'),
        mu_plugins: t('backupComponentMuPlugins', 'Must-Use Plugins'),
        uploads: t('backupComponentUploads', 'Uploads'),
        wp_content_other: t('backupComponentWpContentOther', 'Other wp-content'),
        wp_core: t('backupComponentWpCore', 'WordPress core')
      };
      const comps = job.backup_components || {};
      const compList = Object.keys(compLabels).filter(function(k) { return comps[k]; }).map(function(k) { return compLabels[k]; });
      var totalCompSlots = Object.keys(compLabels).length;
      var fullComponentsPlain = compList.join(', ');
      var componentsStr = t('hostCapValueEmDash', '—');
      if (compList.length > 0) {
        if (compList.length === totalCompSlots) {
          componentsStr = '<span class="backupridge-components-summary" title="' + domEscapeAttr(fullComponentsPlain) + '">' + t('backup_components_full_site', 'Full site') + '</span>';
        } else if (compList.length <= 2) {
          componentsStr = '<span class="backupridge-components-summary" title="' + domEscapeAttr(fullComponentsPlain) + '">' + compList.map(function(x) { return domEscapeHtml(x); }).join(', ') + '</span>';
        } else {
          var compMoreInner = domEscapeHtml(compList[0]) + ', ' + domEscapeHtml(compList[1]) + ' +' + formatWithInt(t('history_components_n_more', '%d more'), compList.length - 2);
          componentsStr = '<span class="backupridge-components-summary" title="' + domEscapeAttr(fullComponentsPlain) + '">' + compMoreInner + '</span>';
        }
      }

      const row = document.createElement('tr');
      // Add status classes for styling
      if (job.status === 'running') {
        row.classList.add('is-running');
      } else if (job.status === 'queued' || job.status === 'pending') {
        row.classList.add('is-queued');
      } else if (job.status === 'failed' || job.status === 'aborted') {
        row.classList.add('is-failed');
      }

      // Build actions HTML
      // Desktop: individual buttons, Mobile: dropdown
      let actionsHtml = '<div class="backupridge-table-actions">';
      
      // Mobile dropdown (hidden on desktop)
      actionsHtml += '<div class="backupridge-table-actions__mobile">';
      actionsHtml += backupridgeAdmin.Dashboard.renderActionsDropdown(job);
      actionsHtml += '</div>';
      
      // Desktop buttons (hidden on mobile)
      actionsHtml += '<div class="backupridge-table-actions__desktop">';
      // View Log button (always available)
      actionsHtml += '<button type="button" class="backupridge-btn backupridge-btn--icon backupridge-action-view-log" data-action="view-log" aria-label="' + t('viewLog', 'View Log') + '" title="' + t('viewLog', 'View Log') + '"><span class="dashicons dashicons-visibility"></span></button>';
      
      // Download button (single or multi-part) - only show if archives exist
      if ((job.status === 'complete' || job.status === 'complete_with_warnings') && job.archive_count > 0) {
        if (job.archive_count > 1) {
          // Multi-part: render dropdown
          actionsHtml += backupridgeAdmin.Dashboard.renderDownloadDropdown(job.id, job.archive_count, job.size_bytes || 0);
        } else {
          // Single-part: direct download button
          actionsHtml += '<button type="button" class="backupridge-btn backupridge-btn--icon backupridge-action-download" data-action="download" aria-label="' + t('download', 'Download') + '" title="' + t('download', 'Download') + '"><span class="dashicons dashicons-download"></span></button>';
        }
        // Restore button (complete backups with archives only)
        actionsHtml += '<button type="button" class="backupridge-btn backupridge-btn--icon backupridge-action-restore" data-action="restore" aria-label="' + t('restore', 'Restore') + '" title="' + t('restore', 'Restore') + '"><span class="dashicons dashicons-update"></span></button>';
        if (backupridgeAdmin.commerce && backupridgeAdmin.commerce.features && backupridgeAdmin.commerce.features.verification) {
          actionsHtml += '<button type="button" class="backupridge-btn backupridge-btn--icon backupridge-action-verify" data-action="verify" aria-label="' + t('verifyBackup', 'Verify backup') + '" title="' + t('verifyBackup', 'Verify backup') + '"><span class="dashicons dashicons-shield"></span></button>';
        }
      }

      // Retry (failed/aborted). Continue resumes the same job from its checkpoint, which only a
      // failed job still has: stopping a backup is terminal and clears its working files (#637).
      if (job.status === 'failed') {
        actionsHtml += '<button type="button" class="backupridge-btn backupridge-btn--icon backupridge-action-continue" data-action="continue" aria-label="' + t('continue', 'Continue') + '" title="' + t('continueCheckpoint', 'Continue from checkpoint') + '"><span class="dashicons dashicons-controls-play"></span></button>';
      }
      if (job.status === 'failed' || job.status === 'aborted') {
        actionsHtml += '<button type="button" class="backupridge-btn backupridge-btn--icon backupridge-action-retry" data-action="retry" aria-label="' + t('retry', 'Retry') + '" title="' + t('retryNewBackup', 'Retry (new backup)') + '"><span class="dashicons dashicons-update"></span></button>';
      }

      // Retry offsite upload (#600): the parts are still on disk and only the transfer failed,
      // so offer a second attempt at the destination rather than a whole new backup.
      if (canRetryOffsite) {
        actionsHtml += '<button type="button" class="backupridge-btn backupridge-btn--icon backupridge-action-retry-upload" data-action="retry-upload" aria-label="' + t('retryOffsiteUpload', 'Retry offsite upload') + '" title="' + t('retryOffsiteUpload', 'Retry offsite upload') + '"><span class="dashicons dashicons-cloud-upload"></span></button>';
      }

      // Stop (running) or Cancel (queued) button
      if (job.status === 'running') {
        actionsHtml += '<button type="button" class="backupridge-btn backupridge-btn--icon backupridge-action-stop" data-action="stop" aria-label="' + t('cancel', 'Cancel') + '" title="' + t('cancel', 'Cancel') + '"><span class="dashicons dashicons-no"></span></button>';
      } else if (job.status === 'queued') {
        actionsHtml += '<button type="button" class="backupridge-btn backupridge-btn--icon backupridge-action-stop" data-action="stop" aria-label="' + t('cancel', 'Cancel') + '" title="' + t('cancel', 'Cancel') + '"><span class="dashicons dashicons-no"></span></button>';
      }
      
      // Pin/unpin toggle (#421) - always available.
      var pinAction = job.pinned ? 'unpin' : 'pin';
      var pinLabel = job.pinned ? t('unpin', 'Unpin') : t('pin', 'Pin (keep forever)');
      actionsHtml += '<button type="button" class="backupridge-btn backupridge-btn--icon backupridge-action-pin' + (job.pinned ? ' is-pinned' : '') + '" data-action="' + pinAction + '" aria-label="' + pinLabel + '" aria-pressed="' + (job.pinned ? 'true' : 'false') + '" title="' + pinLabel + '"><span class="dashicons dashicons-sticky"></span></button>';

      // Delete button
      actionsHtml += '<button type="button" class="backupridge-btn backupridge-btn--icon backupridge-action-delete" data-action="delete" aria-label="' + t('delete', 'Delete') + '" title="' + t('delete', 'Delete') + '"><span class="dashicons dashicons-trash"></span></button>';
      actionsHtml += '</div>';
      actionsHtml += '</div>';

      const typeStr = (job.type === 'scheduled') ? t('backup_type_scheduled', 'Scheduled') : t('backup_type_manual', 'Manual');
      // Full vs Differential pill (#340). Shown only when incremental has ever been used, so
      // full-only users see no noise. A differential is annotated with its baseline date.
      var rolePill = '';
      if (backupridgeAdmin.Dashboard.historyHasDifferential) {
        var isDiff = job.incremental_role === 'differential';
        var roleLabel = isDiff ? t('backup_role_differential', 'Differential') : t('backup_role_full', 'Full');
        var roleTitle = '';
        if (isDiff && job.baseline_date) {
          roleTitle = ' title="' + domEscapeAttr(t('backup_role_based_on', 'Based on baseline') + ' ' + job.baseline_date) + '"';
        }
        rolePill = '<span class="backupridge-badge backupridge-badge--role backupridge-badge--role-' + (isDiff ? 'differential' : 'full') + '"' + roleTitle + '>' + domEscapeHtml(roleLabel) + '</span>';
      }
      // Pinned badge (#421): visual indicator that this backup is excluded from all
      // automatic retention/pruning paths.
      var pinnedBadge = job.pinned
        ? '<span class="backupridge-badge backupridge-badge--pinned" title="' + domEscapeAttr(t('pin', 'Pin (keep forever)')) + '"><span class="dashicons dashicons-sticky"></span> ' + domEscapeHtml(t('pinned_badge', 'Pinned')) + '</span>'
        : '';
      var encryptedBadge = job.encrypted
        ? '<span class="backupridge-badge backupridge-badge--encrypted" title="' + domEscapeAttr(job.encrypted_restore_blocked ? t('encrypted_badge_blocked_title', 'Encrypted backup. Restoring it requires BackupRidge Pro.') : t('encrypted_badge_title', 'Backup archives are encrypted.')) + '"><span class="dashicons dashicons-lock"></span> ' + domEscapeHtml(t('encrypted_badge', 'Encrypted')) + '</span>'
        : '';
      // GFS retention tier badge (#414): legible after the fact, not just at configuration
      // time. Absent (null) outside GFS mode and for runs kept only via keep-last/no-policy.
      var retentionTierLabels = {
        daily: t('retention_tier_daily', 'Daily'),
        weekly: t('retention_tier_weekly', 'Weekly'),
        monthly: t('retention_tier_monthly', 'Monthly'),
        yearly: t('retention_tier_yearly', 'Yearly'),
        protected_baseline: t('retention_tier_protected_baseline', 'Protected baseline')
      };
      // A transitively-retained baseline (#416) carries the specific "(required by <date>
      // differential)" detail in job.retention_reason -- surfaced as a tooltip so the compact
      // badge label stays consistent with the other GFS tier badges.
      var retentionTierTitle = job.retention_reason ? ' title="' + domEscapeAttr(job.retention_reason) + '"' : '';
      var retentionTierBadge = (job.retention_tier && retentionTierLabels[job.retention_tier])
        ? '<span class="backupridge-badge backupridge-badge--retention-tier backupridge-badge--retention-tier-' + job.retention_tier.replace(/_/g, '-') + '"' + retentionTierTitle + '>' + domEscapeHtml(retentionTierLabels[job.retention_tier]) + '</span>'
        : '';
      // Retention delete marker (#1091, split into two states by #1198): the current effective
      // policy -- count or GFS -- has this run outside its keep set. When it also falls inside
      // the 50% deletion cap (#1055) it is genuinely up next; a backlogged row outside the
      // policy but behind the cap is only queued, not next. Muted styling distinguishes both
      // from the keep badges above; never set on a pinned, protected-baseline, or newest-full
      // row (see BackupListAjaxHandler::format_job_for_display()).
      var retentionDeleteBadge = '';
      if (job.retention_next_pass) {
        retentionDeleteBadge = '<span class="backupridge-badge backupridge-badge--retention-delete backupridge-badge--retention-delete-next" title="' + domEscapeAttr(t('retention_will_delete_title', 'The current retention policy will remove this backup on its next cleanup pass')) + '">' + domEscapeHtml(t('retention_will_delete', 'Will be pruned next')) + '</span>';
      } else if (job.retention_will_delete) {
        retentionDeleteBadge = '<span class="backupridge-badge backupridge-badge--retention-delete backupridge-badge--retention-delete-queued" title="' + domEscapeAttr(t('retention_queued_title', 'Outside the current retention policy -- will be removed by an upcoming cleanup pass once the deletion cap allows it')) + '">' + domEscapeHtml(t('retention_queued', 'Queued for deletion')) + '</span>';
      }
      var sizeTitleAttr = ptsTitle ? ' title="' + domEscapeAttr(ptsTitle) + '"' : '';
      row.innerHTML =
        '<td><input type="checkbox" class="backupridge-history-row-select" data-job-id="' + job.id + '" aria-label="' + t('select_backup_row', 'Select') + '"></td>' +
        '<td><div class="backupridge-backup-name" title="' + titleEsc + '">' + name + '</div>' + note + failureNote + '<div class="backupridge-backup-meta">' + domEscapeHtml(dateStr) + ' · ' + domEscapeHtml(timeStr) + ' · ' + domEscapeHtml(typeStr) + (rolePill ? ' ' + rolePill : '') + (pinnedBadge ? ' ' + pinnedBadge : '') + (encryptedBadge ? ' ' + encryptedBadge : '') + (retentionTierBadge ? ' ' + retentionTierBadge : '') + (retentionDeleteBadge ? ' ' + retentionDeleteBadge : '') + '</div></td>' +
        '<td>' + componentsStr + '</td>' +
        '<td class="backupridge-cell-duration">' + durationStr + '</td>' +
        '<td class="backupridge-cell-size"' + sizeTitleAttr + '>' + sizeStr + '</td>' +
        '<td>' + storageItems + '</td>' +
        '<td>' + statusBadge + '</td>' +
        '<td>' + actionsHtml + '</td>';
      row.dataset.jobId = job.id;
      row.dataset.backupDisplayName = nameRaw;
      row.dataset.storage = JSON.stringify(storageList);
      var compsInBackup = Object.keys(comps).filter(function(k) { return comps[k]; });
      row.dataset.backupComponents = JSON.stringify(compsInBackup);
      tbody.appendChild(row);
    });

    tbody.removeEventListener('click', backupridgeAdmin.Dashboard.handleBackupAction);
    tbody.addEventListener('click', backupridgeAdmin.Dashboard.handleBackupAction);
    tbody.querySelectorAll('.backupridge-history-row-select').forEach(function(cb) {
      cb.addEventListener('change', function() {
        backupridgeAdmin.Dashboard.updateBulkActionsVisibility();
      });
    });
    this.updateBulkActionsVisibility();
  };

  /**
   * Render actions dropdown for mobile view
   */
  backupridgeAdmin.Dashboard.renderActionsDropdown = function(job) {
    let html = '<div class="backupridge-dropdown">';
    html += '<button type="button" class="backupridge-btn backupridge-btn--icon backupridge-dropdown__trigger" aria-label="' + t('actions', 'Actions') + '" title="' + t('actions', 'Actions') + '"><span class="dashicons dashicons-ellipsis"></span></button>';
    html += '<div class="backupridge-dropdown__menu">';
    
    // View Log (always available)
    html += '<button type="button" class="backupridge-dropdown__item backupridge-action-view-log" data-action="view-log" aria-label="' + t('viewLog', 'View Log') + '"><span class="dashicons dashicons-visibility"></span> ' + t('viewLog', 'View Log') + '</button>';
    
    // Download (if complete and archives exist)
    if ((job.status === 'complete' || job.status === 'complete_with_warnings') && job.archive_count > 0) {
      if (job.archive_count > 1) {
        var downloadAllText = formatWithInt( t('downloadAllParts', 'Download All (%d parts)'), job.archive_count );
        html += '<button type="button" class="backupridge-dropdown__item backupridge-action-download-all" data-action="download-all" data-job-id="' + job.id + '" data-archive-count="' + job.archive_count + '" aria-label="' + downloadAllText + '"><strong>' + downloadAllText + '</strong></button>';
        html += '<div class="backupridge-dropdown__separator"></div>';
        for (let i = 0; i < job.archive_count; i++) {
          const partNum = i + 1;
          var downloadPartText = formatWithInt( t('downloadPartN', 'Download Part %d'), partNum );
          html += '<button type="button" class="backupridge-dropdown__item backupridge-action-download-part" data-action="download-part" data-part="' + i + '" aria-label="' + downloadPartText + '">' + t('part', 'Part') + ' ' + partNum + '</button>';
        }
      } else {
        html += '<button type="button" class="backupridge-dropdown__item backupridge-action-download" data-action="download" aria-label="' + t('download', 'Download') + '"><span class="dashicons dashicons-download"></span> ' + t('download', 'Download') + '</button>';
      }
      html += '<button type="button" class="backupridge-dropdown__item backupridge-action-restore" data-action="restore" aria-label="' + t('restore', 'Restore') + '"><span class="dashicons dashicons-update"></span> ' + t('restore', 'Restore') + '</button>';
      if (backupridgeAdmin.commerce && backupridgeAdmin.commerce.features && backupridgeAdmin.commerce.features.verification) {
        html += '<button type="button" class="backupridge-dropdown__item backupridge-action-verify" data-action="verify" aria-label="' + t('verifyBackup', 'Verify backup') + '"><span class="dashicons dashicons-shield"></span> ' + t('verify', 'Verify') + '</button>';
      }
    }

    // Retry (if failed/aborted); Continue only for failed, on the same reasoning as the
    // desktop buttons (#637).
    if (job.status === 'failed') {
      html += '<button type="button" class="backupridge-dropdown__item backupridge-action-continue" data-action="continue" aria-label="' + t('continue', 'Continue') + '"><span class="dashicons dashicons-controls-play"></span> ' + t('continue', 'Continue') + '</button>';
    }
    if (job.status === 'failed' || job.status === 'aborted') {
      html += '<button type="button" class="backupridge-dropdown__item backupridge-action-retry" data-action="retry" aria-label="' + t('retry', 'Retry') + '"><span class="dashicons dashicons-update"></span> ' + t('retryNewBackup', 'Retry (new backup)') + '</button>';
    }

    // Retry offsite upload (#600), on the same conditions as the desktop button.
    if (job.upload_failures && typeof job.upload_failures === 'object' && Object.keys(job.upload_failures).length > 0 &&
        job.archive_count > 0 && (job.status === 'complete_with_warnings' || job.status === 'failed')) {
      html += '<button type="button" class="backupridge-dropdown__item backupridge-action-retry-upload" data-action="retry-upload" aria-label="' + t('retryOffsiteUpload', 'Retry offsite upload') + '"><span class="dashicons dashicons-cloud-upload"></span> ' + t('retryOffsiteUpload', 'Retry offsite upload') + '</button>';
    }

    // Stop (if running) or Cancel (if queued)
    if (job.status === 'running') {
      html += '<button type="button" class="backupridge-dropdown__item backupridge-action-stop" data-action="stop" aria-label="' + t('stop', 'Stop') + '"><span class="dashicons dashicons-controls-pause"></span> ' + t('stop', 'Stop') + '</button>';
    } else if (job.status === 'queued') {
      html += '<button type="button" class="backupridge-dropdown__item backupridge-action-stop" data-action="stop" aria-label="' + t('cancel', 'Cancel') + '"><span class="dashicons dashicons-no"></span> ' + t('cancel', 'Cancel') + '</button>';
    }

    html += '<div class="backupridge-dropdown__separator"></div>';
    // Pin/unpin (#421, always available).
    var pinActionMobile = job.pinned ? 'unpin' : 'pin';
    var pinLabelMobile = job.pinned ? t('unpin', 'Unpin') : t('pin', 'Pin (keep forever)');
    html += '<button type="button" class="backupridge-dropdown__item backupridge-action-pin' + (job.pinned ? ' is-pinned' : '') + '" data-action="' + pinActionMobile + '" aria-label="' + pinLabelMobile + '" aria-pressed="' + (job.pinned ? 'true' : 'false') + '"><span class="dashicons dashicons-sticky"></span> ' + pinLabelMobile + '</button>';
    // Delete (always available)
    html += '<button type="button" class="backupridge-dropdown__item backupridge-action-delete" data-action="delete" aria-label="' + t('delete', 'Delete') + '"><span class="dashicons dashicons-trash"></span> ' + t('delete', 'Delete') + '</button>';

    html += '</div></div>';
    return html;
  };

  /**
   * Render download dropdown for multi-part archives.
   * "Download All" opens the file list modal with per-part and Download All actions.
   *
   * @param {string} jobId - Job id.
   * @param {number} archiveCount - Number of archive parts.
   * @param {number} [sizeBytes=0] - Total size in bytes (unused; kept for API compatibility).
   */
  backupridgeAdmin.Dashboard.renderDownloadDropdown = function(jobId, archiveCount, _sizeBytes) {
    let html = '<div class="backupridge-dropdown">';
    html += '<button type="button" class="backupridge-btn backupridge-btn--icon backupridge-dropdown__trigger" aria-label="' + t('download', 'Download') + '" title="' + t('download', 'Download') + '"><span class="dashicons dashicons-download"></span></button>';
    html += '<div class="backupridge-dropdown__menu">';
    var downloadAllText = formatWithInt( t('downloadAllParts', 'Download All (%d parts)'), archiveCount );
    html += '<button type="button" class="backupridge-dropdown__item backupridge-action-download-all" data-action="download-all" data-job-id="' + jobId + '" data-archive-count="' + archiveCount + '" aria-label="' + downloadAllText + '"><strong>' + downloadAllText + '</strong></button>';
    html += '<div class="backupridge-dropdown__separator"></div>';
    // Individual parts
    for (let i = 0; i < archiveCount; i++) {
      const partNum = i + 1;
      var downloadPartText = formatWithInt( t('downloadPartN', 'Download Part %d'), partNum );
      html += '<button type="button" class="backupridge-dropdown__item backupridge-action-download-part" data-action="download-part" data-part="' + i + '" aria-label="' + downloadPartText + '">' + t('part', 'Part') + ' ' + partNum + '</button>';
    }
    html += '</div></div>';
    return html;
  };

  /**
   * Position dropdown menu with fixed coordinates when inside the history table
   * so it is not clipped by the table container's overflow.
   *
   * @param {Element} dropdown - The .backupridge-dropdown element.
   */
  backupridgeAdmin.Dashboard.positionHistoryDropdownMenu = function(dropdown) {
    const trigger = dropdown && dropdown.querySelector('.backupridge-dropdown__trigger');
    const menu = dropdown && dropdown.querySelector('.backupridge-dropdown__menu');
    if (!trigger || !menu) return;
    function place() {
      const gap = 4;
      const rect = trigger.getBoundingClientRect();
      const menuWidth = menu.offsetWidth || 240;
      const menuHeight = menu.offsetHeight;
      const viewportHeight = window.innerHeight;
      let top = rect.bottom + gap;
      let left = rect.right - menuWidth;
      if (left < 8) left = 8;
      if (left + menuWidth > window.innerWidth - 8) left = window.innerWidth - menuWidth - 8;
      if (top + menuHeight > viewportHeight - 8) top = Math.max(8, viewportHeight - menuHeight - 8);
      if (top < 8) top = 8;
      menu.style.position = 'fixed';
      menu.style.top = top + 'px';
      menu.style.left = left + 'px';
      menu.style.right = 'auto';
    }
    place();
    requestAnimationFrame(place);
  };

  /**
   * Clear fixed positioning from a dropdown menu (e.g. when closing).
   *
   * @param {Element} dropdown - The .backupridge-dropdown element.
   */
  backupridgeAdmin.Dashboard.clearHistoryDropdownPosition = function(dropdown) {
    const menu = dropdown && dropdown.querySelector('.backupridge-dropdown__menu');
    if (!menu) return;
    menu.style.position = '';
    menu.style.top = '';
    menu.style.left = '';
    menu.style.right = '';
  };

  /**
   * Handle backup row action button clicks (event delegation)
   */
  backupridgeAdmin.Dashboard.handleBackupAction = function(e) {
    // Check if clicked on dropdown item first (before checking for regular buttons)
    const dropdownItem = e.target.closest('.backupridge-dropdown__item');
    if (dropdownItem) {
      const action = dropdownItem.dataset.action;
      const row = dropdownItem.closest('tr');
      
      if (action === 'download-all' && row && row.dataset.jobId) {
        const jobId = row.dataset.jobId || dropdownItem.dataset.jobId;
        const archiveCount = parseInt(dropdownItem.dataset.archiveCount || '0', 10);
        if (archiveCount > 1) {
          backupridgeAdmin.Dashboard.showDownloadModal(jobId, row.dataset.backupDisplayName || '');
        } else {
          backupridgeAdmin.Dashboard.downloadAllIndividually(jobId, archiveCount);
        }
        // Close dropdown
        const dropdown = dropdownItem.closest('.backupridge-dropdown');
        if (dropdown) {
          backupridgeAdmin.Dashboard.clearHistoryDropdownPosition(dropdown);
          dropdown.classList.remove('is-open');
        }
        return;
      } else if (action === 'restore' && row && row.dataset.jobId) {
        backupridgeAdmin.Dashboard.showRestoreModal(row.dataset.jobId, row);
        const dropdown = dropdownItem.closest('.backupridge-dropdown');
        if (dropdown) {
          backupridgeAdmin.Dashboard.clearHistoryDropdownPosition(dropdown);
          dropdown.classList.remove('is-open');
        }
        return;
      } else if (action === 'retry-upload' && row && row.dataset.jobId) {
        backupridgeAdmin.Dashboard.handleRetryOffsiteUpload(row.dataset.jobId, dropdownItem);
        const dropdown = dropdownItem.closest('.backupridge-dropdown');
        if (dropdown) {
          backupridgeAdmin.Dashboard.clearHistoryDropdownPosition(dropdown);
          dropdown.classList.remove('is-open');
        }
        return;
      } else if (action === 'download-part' && row && row.dataset.jobId) {
        const jobId = row.dataset.jobId;
        const part = parseInt(dropdownItem.dataset.part || '0', 10);
        backupridgeAdmin.Dashboard.downloadBackupPart(jobId, part);
        // Close dropdown
        const dropdown = dropdownItem.closest('.backupridge-dropdown');
        if (dropdown) {
          backupridgeAdmin.Dashboard.clearHistoryDropdownPosition(dropdown);
          dropdown.classList.remove('is-open');
        }
        return;
      }

      // Any other dropdown item (view-log, continue, retry, stop, pin/unpin, delete)
      // has no special-case handling here: close the dropdown and fall through to
      // the shared button[data-action] dispatch below instead of a second table.
      const dropdown = dropdownItem.closest('.backupridge-dropdown');
      if (dropdown) {
        backupridgeAdmin.Dashboard.clearHistoryDropdownPosition(dropdown);
        dropdown.classList.remove('is-open');
      }
    }

    // Check if clicked on dropdown trigger (handle clicks on button or icon inside)
    const clickedDropdown = !dropdownItem && e.target.closest('.backupridge-dropdown');
    if (clickedDropdown) {
      const dropdownTrigger = e.target.closest('.backupridge-dropdown__trigger');
      const dropdownMenu = e.target.closest('.backupridge-dropdown__menu');

      // If clicking the trigger button, toggle dropdown
      if (dropdownTrigger) {
        const isOpening = !clickedDropdown.classList.contains('is-open');
        clickedDropdown.classList.toggle('is-open');
        if (isOpening && clickedDropdown.closest('.backupridge-table--history')) {
          backupridgeAdmin.Dashboard.positionHistoryDropdownMenu(clickedDropdown);
        } else if (!clickedDropdown.classList.contains('is-open')) {
          backupridgeAdmin.Dashboard.clearHistoryDropdownPosition(clickedDropdown);
        }
        return;
      }

      // If clicking inside the menu but not on an item, do nothing (let menu stay open)
      if (dropdownMenu) {
        return;
      }
    }

    // Check for regular action buttons (also handles dropdown items falling through above)
    const btn = dropdownItem || e.target.closest('button[data-action]');
    if (!btn) {
      return;
    }

    const row = btn.closest('tr');
    if (!row || !row.dataset.jobId) return;

    const jobId = row.dataset.jobId;
    const action = btn.dataset.action;

    if (action === 'delete') {
      backupridgeAdmin.Dashboard.showDeleteModal(jobId, row);
    } else if (action === 'pin' || action === 'unpin') {
      backupridgeAdmin.Dashboard.handleTogglePin(jobId, action === 'pin', btn);
    } else if (action === 'restore') {
      backupridgeAdmin.Dashboard.showRestoreModal(jobId, row);
    } else if (action === 'view-log') {
      backupridgeAdmin.Dashboard.handleViewLog(jobId);
    } else if (action === 'continue') {
      btn.disabled = true;
      backupridgeAdmin.Core.ajax('backupridge_continue_backup', { job_id: jobId }, function(res) {
        if (res.success && res.data && res.data.job_id) {
          backupridgeAdmin.State.currentJobId = res.data.job_id;
          if (res.data.status === 'queued') {
            backupridgeAdmin.Dashboard.loadBackupList(backupridgeAdmin.Dashboard.pagination.page);
            if (backupridgeAdmin.Toast) backupridgeAdmin.Toast.show('info', toastQueuedMessage(res.data.queue_position));
          } else {
            backupridgeAdmin.Dashboard.hideBackupForm();
            backupridgeAdmin.Dashboard.showActiveBackupPanel();
            backupridgeAdmin.Dashboard.setStartingState();
            backupridgeAdmin.Dashboard.startPolling();
            if (backupridgeAdmin.Toast) backupridgeAdmin.Toast.show('info', t('continue_started', 'Continue started'));
          }
        } else {
          btn.disabled = false;
          if (backupridgeAdmin.Toast) backupridgeAdmin.Toast.show('error', res.data && res.data.message || t('continue_failed', 'Continue failed'));
        }
      }, { timeout: 120000 });
    } else if (action === 'retry') {
      btn.disabled = true;
      backupridgeAdmin.Core.ajax('backupridge_retry_backup', { job_id: jobId }, function(res) {
        if (res.success && res.data && res.data.job_id) {
          backupridgeAdmin.State.currentJobId = res.data.job_id;
          if (res.data.status === 'queued') {
            backupridgeAdmin.Dashboard.loadBackupList(backupridgeAdmin.Dashboard.pagination.page);
            if (backupridgeAdmin.Toast) backupridgeAdmin.Toast.show('info', toastQueuedMessage(res.data.queue_position));
          } else {
            backupridgeAdmin.Dashboard.hideBackupForm();
            backupridgeAdmin.Dashboard.showActiveBackupPanel();
            backupridgeAdmin.Dashboard.setStartingState();
            backupridgeAdmin.Dashboard.startPolling();
            if (backupridgeAdmin.Toast) backupridgeAdmin.Toast.show('info', t('retry_started', 'Retry started'));
          }
        } else {
          btn.disabled = false;
          if (backupridgeAdmin.Toast) backupridgeAdmin.Toast.show('error', res.data && res.data.message || t('retry_failed', 'Retry failed'));
        }
      }, { timeout: 120000 });
    } else if (action === 'retry-upload') {
      backupridgeAdmin.Dashboard.handleRetryOffsiteUpload(jobId, btn);
    } else if (action === 'stop') {
      btn.disabled = true;
      backupridgeAdmin.Core.ajax('backupridge_stop_backup', { job_id: jobId }, function(res) {
        if (res.success) {
          if (backupridgeAdmin.Toast) backupridgeAdmin.Toast.show('success', res.data && res.data.message || t('stop_requested', 'Stop requested'));
          backupridgeAdmin.Dashboard.loadBackupList(backupridgeAdmin.Dashboard.pagination.page);
        } else {
          btn.disabled = false;
          if (backupridgeAdmin.Toast) backupridgeAdmin.Toast.show('error', res.data && res.data.message || t('stop_failed', 'Stop failed'));
        }
      });
    } else if (action === 'download') {
      backupridgeAdmin.Dashboard.downloadBackupPart(jobId, 0);
    } else if (action === 'verify') {
      backupridgeAdmin.Dashboard.handleVerifyBackup(jobId, btn);
    }
  };

  /**
   * Push an existing backup to the destinations whose upload failed (#600).
   *
   * The server re-enters the job's upload phase rather than transferring inline, so this
   * returns as soon as the job is running again and the normal progress panel takes over.
   *
   * @param {string} jobId Job ID.
   * @param {Element} [btn] Triggering button (disabled while the request is in flight).
   */
  backupridgeAdmin.Dashboard.handleRetryOffsiteUpload = function(jobId, btn) {
    if (btn) { btn.disabled = true; }
    backupridgeAdmin.Core.ajax('backupridge_retry_offsite_upload', { job_id: jobId }, function(res) {
      if (res.success && res.data && res.data.job_id) {
        backupridgeAdmin.State.currentJobId = res.data.job_id;
        if (res.data.status === 'queued') {
          backupridgeAdmin.Dashboard.loadBackupList(backupridgeAdmin.Dashboard.pagination.page);
          if (backupridgeAdmin.Toast) backupridgeAdmin.Toast.show('info', toastQueuedMessage(res.data.queue_position));
        } else {
          backupridgeAdmin.Dashboard.hideBackupForm();
          backupridgeAdmin.Dashboard.showActiveBackupPanel();
          backupridgeAdmin.Dashboard.setStartingState();
          backupridgeAdmin.Dashboard.startPolling();
          if (backupridgeAdmin.Toast) {
            backupridgeAdmin.Toast.show('info', (res.data && res.data.message) || t('retryOffsiteUploadStarted', 'Offsite upload restarted'));
          }
        }
      } else {
        if (btn) { btn.disabled = false; }
        if (backupridgeAdmin.Toast) {
          backupridgeAdmin.Toast.show('error', (res.data && res.data.message) || t('retryOffsiteUploadFailed', 'Could not restart the offsite upload.'));
        }
      }
    }, { timeout: 120000 });
  };

  /**
   * Verify a completed backup's archive checksums against the checksums stored at finalize time
   * timeout than most row actions.
   *
   * A partial result (some archive parts covered, some not) is reported the same way as a
   * mismatch -- as a failure, not a pass -- so `res.data.ok` is the only thing that decides the
   * toast type; `complete` and `unverified` are surfaced for detail but never override it (#624,
   * #647).
   *
   * @param {string} jobId Job ID.
   * @param {Element} [btn] Triggering button (disabled while the request is in flight).
   */
  backupridgeAdmin.Dashboard.handleVerifyBackup = function(jobId, btn) {
    if (btn) { btn.disabled = true; }
    if (backupridgeAdmin.Toast) {
      backupridgeAdmin.Toast.show('info', t('verifying', 'Verifying…'), 3000);
    }
    backupridgeAdmin.Core.ajax('backupridge_verify_backup', { job_id: jobId }, function(res) {
      if (btn) { btn.disabled = false; }
      if (res.success && res.data) {
        if (res.data.ok) {
          if (backupridgeAdmin.Toast) {
            backupridgeAdmin.Toast.show('success', t('verifySuccess', 'Backup verified: archive parts intact.'));
          }
        } else {
          var errors = Array.isArray(res.data.errors) ? res.data.errors : [];
          var detail = errors.length > 0 ? errors.join(' | ') : t('verifyRequestFailed', 'Could not verify this backup.');
          if (backupridgeAdmin.Toast) {
            backupridgeAdmin.Toast.show('error', detail, 0);
          }
        }
      } else if (backupridgeAdmin.Toast) {
        backupridgeAdmin.Toast.show('error', (res.data && res.data.message) || t('verifyRequestFailed', 'Could not verify this backup.'));
      }
    }, { timeout: 120000 });
  };

  /**
   * Pin or unpin a backup so it is excluded from every automatic retention/pruning path (#421).
   *
   * @param {string} jobId Job ID.
   * @param {boolean} pin True to pin, false to unpin.
   * @param {Element} [btn] Triggering button (disabled while the request is in flight).
   */
  backupridgeAdmin.Dashboard.handleTogglePin = function(jobId, pin, btn) {
    if (btn) { btn.disabled = true; }
    backupridgeAdmin.Core.ajax('backupridge_pin_backup', { job_id: jobId, pinned: pin ? '1' : '0' }, function(res) {
      if (btn) { btn.disabled = false; }
      if (res.success) {
        var successMsg = (res.data && res.data.message) || (pin ? t('pin', 'Pin (keep forever)') : t('unpin', 'Unpin'));
        if (backupridgeAdmin.Toast) backupridgeAdmin.Toast.show('success', successMsg);
        backupridgeAdmin.Dashboard.loadBackupList(backupridgeAdmin.Dashboard.pagination.page);
      } else {
        var errorMsg = (res.data && res.data.message) || t('pin_failed_toast', 'Could not update pin state.');
        if (backupridgeAdmin.Toast) backupridgeAdmin.Toast.show('error', errorMsg);
      }
    });
  };

  /**
   * Trigger a file download in a hidden iframe (same tab, no new window).
   *
   * @param {string} url Full admin-ajax GET URL.
   */
  backupridgeAdmin.Dashboard.triggerDownloadInHiddenIframe = function(url, opts) {
    opts = opts || {};
    var cleanupMs = (opts.cleanupMs != null && opts.cleanupMs > 0) ? opts.cleanupMs : 900000;
    var iframe = document.createElement('iframe');
    iframe.style.display = 'none';
    iframe.setAttribute('aria-hidden', 'true');
    iframe.src = url;
    document.body.appendChild(iframe);
    setTimeout(function() {
      try {
        if (iframe.parentNode) {
          iframe.parentNode.removeChild(iframe);
        }
      } catch (e) {
        // Ignore cleanup errors.
      }
    }, cleanupMs);
  };

  /**
   * Derive a suggested filename from a direct-download URL (path or download.php?f=).
   *
   * @param {string} url Download URL.
   * @returns {string} Basename for the download attribute.
   */
  backupridgeAdmin.Dashboard._directDownloadFilenameFromUrl = function(url) {
    try {
      var abs = url.indexOf('//') === 0 ? window.location.origin + url : url;
      var u = new URL(abs, window.location.href);
      var fParam = u.searchParams.get('f');
      if (fParam) {
        var baseF = fParam.split('/').pop() || '';
        if (!baseF) {
          return 'download';
        }
        try {
          return decodeURIComponent(baseF);
        } catch (decF) {
          return baseF;
        }
      }
      var seg = u.pathname.split('/').pop() || '';
      if (!seg) {
        return 'download';
      }
      try {
        return decodeURIComponent(seg);
      } catch (decSeg) {
        return seg;
      }
    } catch (parseErr) {
      var fIdx = url.indexOf('?f=');
      if (fIdx >= 0) {
        var rawF = url.substring(fIdx + 3).split('&')[0];
        try {
          return decodeURIComponent(rawF) || 'download';
        } catch (decErr) {
          return rawF || 'download';
        }
      }
      var last = url.split('/').pop() || 'download';
      return last.split('?')[0] || 'download';
    }
  };

  /**
   * Start a file download from a same-origin URL without opening a new tab or
   * showing a blank window. Uses a one-pixel off-screen anchor with the HTML5
   * download attribute; falls back to a hidden iframe if the click throws.
   *
   * @param {string} url Full URL to the file (prepare_direct_downloads URL).
   * @param {Object} [opts] Options. cleanupMs passed to iframe fallback. filename overrides basename.
   */
  backupridgeAdmin.Dashboard.triggerDirectDownload = function(url, opts) {
    opts = opts || {};
    var filename = opts.filename || backupridgeAdmin.Dashboard._directDownloadFilenameFromUrl(url);
    var a = document.createElement('a');
    a.setAttribute('href', url);
    a.setAttribute('download', filename);
    a.setAttribute('rel', 'noopener noreferrer');
    a.setAttribute('aria-hidden', 'true');
    a.style.cssText = 'position:fixed;width:1px;height:1px;padding:0;margin:-1px;overflow:hidden;clip:rect(0,0,0,0);white-space:nowrap;border:0;';
    document.body.appendChild(a);
    try {
      a.click();
    } catch (clickErr) {
      backupridgeAdmin.Dashboard.triggerDownloadInHiddenIframe(url, opts);
      try {
        if (a.parentNode) {
          a.parentNode.removeChild(a);
        }
      } catch (removeErr) {
        // Ignore.
      }
      return;
    }
    var removeMs = (opts.removeAnchorMs != null && opts.removeAnchorMs > 0) ? opts.removeAnchorMs : 2000;
    setTimeout(function() {
      try {
        if (a.parentNode) {
          a.parentNode.removeChild(a);
        }
      } catch (removeErr2) {
        // Ignore.
      }
    }, removeMs);
  };

  /**
   * Read a cookie value by name from document.cookie.
   *
   * @param {string} name Cookie name.
   * @returns {string|null} Cookie value or null.
   */
  backupridgeAdmin.Dashboard._getCookie = function(name) {
    var match = document.cookie.match(new RegExp('(?:^|;\\s*)' + name.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + '=([^;]*)'));
    return match ? decodeURIComponent(match[1]) : null;
  };

  /**
   * Delete a cookie by setting it expired.
   *
   * @param {string} name Cookie name.
   */
  backupridgeAdmin.Dashboard._clearCookie = function(name) {
    document.cookie = name + '=; expires=Thu, 01 Jan 1970 00:00:00 GMT; path=/';
  };

  /**
   * Run download with status toast and indeterminate progress (same-page iframe).
   * Uses a server-set cookie to detect when the download response has arrived, then dismisses the toast.
   *
   * @param {string} url Download URL.
   * @param {Object} [opts] Options.
   * @param {boolean} [opts.quiet] If true, only trigger iframe (no toast).
   */
  backupridgeAdmin.Dashboard.runDownloadWithUi = function(url, opts) {
    opts = opts || {};
    var quiet = opts.quiet === true;
    var progress = null;
    var dismissed = false;
    var pollTimer = null;
    var fallbackTimer = null;
    var fallbackMs = (opts.fallbackMs != null && opts.fallbackMs > 0) ? opts.fallbackMs : 30000;
    var pollIntervalMs = 350;

    var token = 'dl_' + Date.now() + '_' + Math.random().toString(36).substring(2, 8);
    var downloadUrl = url + (url.indexOf('?') >= 0 ? '&' : '?') + 'download_token=' + encodeURIComponent(token);

    function dismiss() {
      if (dismissed) {
        return;
      }
      dismissed = true;
      if (pollTimer) {
        clearInterval(pollTimer);
        pollTimer = null;
      }
      if (fallbackTimer) {
        clearTimeout(fallbackTimer);
        fallbackTimer = null;
      }
      backupridgeAdmin.Dashboard._clearCookie('backupridge_download');
      if (progress && typeof progress.dismiss === 'function') {
        progress.dismiss();
      }
      if (typeof opts.onDismiss === 'function') {
        opts.onDismiss();
      }
    }

    function pollForCookie() {
      var val = backupridgeAdmin.Dashboard._getCookie('backupridge_download');
      if (val === token) {
        dismiss();
      }
    }

    if (!quiet) {
      if (backupridgeAdmin.Toast && typeof backupridgeAdmin.Toast.showProgressToast === 'function') {
        progress = backupridgeAdmin.Toast.showProgressToast(t('downloadPreparing', 'Preparing download…'));
      } else if (typeof window.BackupridgeAdmin !== 'undefined' && BackupridgeAdmin.Toast && typeof BackupridgeAdmin.Toast.showProgressToast === 'function') {
        progress = BackupridgeAdmin.Toast.showProgressToast(t('downloadPreparing', 'Preparing download…'));
      } else if (backupridgeAdmin.Toast) {
        backupridgeAdmin.Toast.show('info', t('downloadPreparing', 'Preparing download…'), 4000);
      }
    }

    var cleanupMs = (opts.cleanupMs != null && opts.cleanupMs > 0) ? opts.cleanupMs : Math.max(fallbackMs + 300000, 900000);
    backupridgeAdmin.Dashboard.triggerDownloadInHiddenIframe(downloadUrl, { cleanupMs: cleanupMs });

    if (!quiet && progress) {
      pollTimer = setInterval(pollForCookie, pollIntervalMs);
      fallbackTimer = setTimeout(function() {
        dismiss();
        if (backupridgeAdmin.Toast && typeof backupridgeAdmin.Toast.show === 'function') {
          backupridgeAdmin.Toast.show('warning', t('downloadPreparingSlow', 'Download is taking longer than usual. If nothing starts, try "Download All Individually".'), 8000);
        }
      }, fallbackMs);
    }
  };

  /**
   * Build admin-ajax URL to stream a backup part through WordPress (reliable on hosts
   * that block PHP in uploads or symlink/hardlink direct serving).
   *
   * @param {string} jobId - Job id.
   * @param {number} part  - 0-based part index.
   * @returns {string} Download URL.
   */
  backupridgeAdmin.Dashboard._buildAdminStreamDownloadUrl = function(jobId, part) {
    var url = backupridgeAdmin.ajaxUrl + '?action=backupridge_download_backup';
    url += '&job_id=' + encodeURIComponent(jobId);
    url += '&part=' + encodeURIComponent(String(part));
    if (backupridgeAdmin && backupridgeAdmin.nonce) {
      url += '&security=' + encodeURIComponent(backupridgeAdmin.nonce);
    }
    return url;
  };

  /**
   * Stream one archive part via admin-ajax (cookie-dismiss UI).
   *
   * @param {string} jobId - Job id.
   * @param {number} part  - 0-based part index.
   * @param {Object} [opts] - Passed to runDownloadWithUi.
   */
  backupridgeAdmin.Dashboard._downloadViaAdminStream = function(jobId, part, opts) {
    backupridgeAdmin.Dashboard.runDownloadWithUi(
      backupridgeAdmin.Dashboard._buildAdminStreamDownloadUrl(jobId, part),
      opts || {}
    );
  };

  /**
   * Queue sequential admin-ajax downloads for each part (proxy / blocked-direct hosts).
   *
   * @param {string} jobId - Job id.
   * @param {number} partCount - Number of parts.
   */
  backupridgeAdmin.Dashboard._downloadAdminStreamSequential = function(jobId, partCount, opts) {
    opts = opts || {};
    if (partCount <= 0) {
      return;
    }
    var index = 0;
    var progress = null;
    var delayAfterDismissMs = 1500;

    function startPart() {
      if (index >= partCount) {
        if (progress && typeof progress.dismiss === 'function') {
          progress.dismiss();
        }
        if (backupridgeAdmin.Toast && typeof backupridgeAdmin.Toast.show === 'function') {
          backupridgeAdmin.Toast.show('success', t('downloadAllStarted', 'All downloads started.'), 4000);
        }
        return;
      }

      var current = index;
      ++index;

      if (!opts.quiet && current === 0) {
        if (backupridgeAdmin.Toast && typeof backupridgeAdmin.Toast.showProgressToast === 'function') {
          progress = backupridgeAdmin.Toast.showProgressToast(
            t('downloadQueue', 'Downloading file {current} of {total}…').replace('{current}', String(current + 1)).replace('{total}', String(partCount))
          );
        } else if (typeof window.BackupridgeAdmin !== 'undefined' && BackupridgeAdmin.Toast && typeof BackupridgeAdmin.Toast.showProgressToast === 'function') {
          progress = BackupridgeAdmin.Toast.showProgressToast(
            t('downloadQueue', 'Downloading file {current} of {total}…').replace('{current}', String(current + 1)).replace('{total}', String(partCount))
          );
        }
      }

      if (progress && typeof progress.setMessage === 'function') {
        progress.setMessage(
          t('downloadQueue', 'Downloading file {current} of {total}…').replace('{current}', String(current + 1)).replace('{total}', String(partCount))
        );
      }

      var partOpts = {
        quiet: opts.quiet === true,
        onDismiss: function() {
          setTimeout(startPart, delayAfterDismissMs);
        }
      };

      backupridgeAdmin.Dashboard.runDownloadWithUi(
        backupridgeAdmin.Dashboard._buildAdminStreamDownloadUrl(jobId, current),
        partOpts
      );
    }

    startPart();
  };

  /**
   * Download a single backup archive part via direct URL (no PHP streaming).
   * Calls the prepare endpoint to get a web-server-served URL, then opens it.
   *
   * @param {string} jobId - Job id.
   * @param {number} part  - 0-based part index (unused by prepare, kept for API compat).
   * @param {Object} [opts] - Options for _prepareAndDownload (e.g. quiet).
   */
  backupridgeAdmin.Dashboard.downloadBackupPart = function(jobId, part, opts) {
    backupridgeAdmin.Dashboard._prepareAndDownload(jobId, part, opts);
  };

  /**
   * Request direct download URLs from the server, then start downloads
   * sequentially. The web server serves the files directly (no PHP streaming),
   * which is the only reliable approach on memory/time-constrained hosts.
   *
   * @param {string}      jobId      - Job id.
   * @param {number|null} singlePart - If non-null, download only this part index.
   * @param {Object}      [opts]     - Options.
   */
  backupridgeAdmin.Dashboard._prepareAndDownload = function(jobId, singlePart, opts) {
    opts = opts || {};
    var progress = null;
    var prepareMsg = t('downloadPreparing', 'Preparing download…');

    if (!opts.quiet) {
      if (backupridgeAdmin.Toast && typeof backupridgeAdmin.Toast.showProgressToast === 'function') {
        progress = backupridgeAdmin.Toast.showProgressToast(prepareMsg);
      } else if (typeof window.BackupridgeAdmin !== 'undefined' && BackupridgeAdmin.Toast && typeof BackupridgeAdmin.Toast.showProgressToast === 'function') {
        progress = BackupridgeAdmin.Toast.showProgressToast(prepareMsg);
      } else if (backupridgeAdmin.Toast) {
        backupridgeAdmin.Toast.show('info', prepareMsg, 4000);
      }
    }

    var formData = new FormData();
    formData.append('action', 'backupridge_prepare_direct_downloads');
    formData.append('job_id', jobId);
    if (backupridgeAdmin && backupridgeAdmin.nonce) {
      formData.append('security', backupridgeAdmin.nonce);
    }

    var timeoutMs = 30000;
    var controller = new AbortController();
    var timeoutId = setTimeout(function() { controller.abort(); }, timeoutMs);

    fetch(backupridgeAdmin.ajaxUrl, {
      method: 'POST',
      body: formData,
      credentials: 'same-origin',
      signal: controller.signal
    })
      .then(function(res) { return res.json(); })
      .then(function(json) {
        clearTimeout(timeoutId);
        if (progress && typeof progress.dismiss === 'function') { progress.dismiss(); }

        if (!json.success || !json.data || !json.data.urls) {
          var msg = (json.data && json.data.message) ? json.data.message : t('downloadPrepareFailed', 'Could not prepare downloads.');
          if (backupridgeAdmin.Toast) {
            backupridgeAdmin.Toast.show('error', msg, 10000);
          }
          return;
        }

        var urlMap = json.data.urls;
        var names = Object.keys(urlMap);
        var method = json.data.method || '';
        if (names.length === 0) {
          if (backupridgeAdmin.Toast) {
            backupridgeAdmin.Toast.show('error', t('downloadNoFiles', 'No files available to download.'), 8000);
          }
          return;
        }

        if ('proxy' === method) {
          if (singlePart != null && singlePart >= 0 && singlePart < names.length) {
            backupridgeAdmin.Dashboard.triggerDownloadInHiddenIframe(urlMap[names[singlePart]], {
              cleanupMs: 900000
            });
            return;
          }
          var proxyUrls = [];
          for (var pi = 0; pi < names.length; pi++) {
            proxyUrls.push(urlMap[names[pi]]);
          }
          backupridgeAdmin.Dashboard._downloadDirectSequential(proxyUrls, names);
          return;
        }

        if (singlePart != null && singlePart >= 0 && singlePart < names.length) {
          var singleUrl = urlMap[names[singlePart]];
          backupridgeAdmin.Dashboard.triggerDirectDownload(singleUrl, {
            filename: names[singlePart],
            cleanupMs: 900000
          });
          return;
        }

        var urls = [];
        for (var i = 0; i < names.length; i++) {
          urls.push(urlMap[names[i]]);
        }

        backupridgeAdmin.Dashboard._downloadDirectSequential(urls, names);
      })
      .catch(function(err) {
        clearTimeout(timeoutId);
        if (progress && typeof progress.dismiss === 'function') { progress.dismiss(); }

        var errorMsg = (err && err.name === 'AbortError')
          ? t('downloadPrepareTimeout', 'Timed out preparing downloads. Please try again.')
          : t('downloadPrepareFailed', 'Could not prepare downloads.');
        if (backupridgeAdmin.Toast) {
          backupridgeAdmin.Toast.show('error', errorMsg, 10000);
        }
      });
  };

  /**
   * Download a list of direct URLs sequentially using hidden anchors (no new tab).
   * These are web-server-served URLs (no PHP streaming), so no cookie
   * polling is needed — just a fixed delay between downloads to avoid
   * overwhelming the browser.
   *
   * @param {string[]} urls - Direct download URLs (same order as names).
   * @param {string[]} [names] - Archive basenames matching urls (for download= filename).
   */
  backupridgeAdmin.Dashboard._downloadDirectSequential = function(urls, names) {
    names = names || [];
    if (!urls || urls.length === 0) return;
    var index = 0;
    var progress = null;
    var delayMs = 3000;

    function startNext() {
      if (index >= urls.length) {
        if (progress && typeof progress.dismiss === 'function') {
          progress.dismiss();
        }
        if (backupridgeAdmin.Toast && typeof backupridgeAdmin.Toast.show === 'function') {
          backupridgeAdmin.Toast.show('success', t('downloadAllStarted', 'All downloads started.'), 4000);
        }
        return;
      }

      var current = index;
      ++index;

      if (current === 0) {
        if (backupridgeAdmin.Toast && typeof backupridgeAdmin.Toast.showProgressToast === 'function') {
          progress = backupridgeAdmin.Toast.showProgressToast(
            t('downloadQueue', 'Downloading file {current} of {total}…').replace('{current}', String(current + 1)).replace('{total}', String(urls.length))
          );
        } else if (typeof window.BackupridgeAdmin !== 'undefined' && BackupridgeAdmin.Toast && typeof BackupridgeAdmin.Toast.showProgressToast === 'function') {
          progress = BackupridgeAdmin.Toast.showProgressToast(
            t('downloadQueue', 'Downloading file {current} of {total}…').replace('{current}', String(current + 1)).replace('{total}', String(urls.length))
          );
        }
      }

      if (progress && typeof progress.setMessage === 'function') {
        progress.setMessage(
          t('downloadQueue', 'Downloading file {current} of {total}…').replace('{current}', String(current + 1)).replace('{total}', String(urls.length))
        );
      }

      var dlOpts = { cleanupMs: 900000 };
      if (names[current]) {
        dlOpts.filename = names[current];
      }
      backupridgeAdmin.Dashboard.triggerDirectDownload(urls[current], dlOpts);

      setTimeout(startNext, delayMs);
    }

    startNext();
  };

  /**
   * Download all archive parts individually via direct web-server URLs.
   *
   * @param {string} jobId - Job id.
   * @param {number} archiveCount - Number of archive parts (used for validation only).
   */
  backupridgeAdmin.Dashboard.downloadAllIndividually = function(jobId, archiveCount) {
    if (archiveCount <= 0) return;
    backupridgeAdmin.Dashboard._prepareAndDownload(jobId, null);
  };

  /**
   * Close the download file list modal (e.g. before starting sequential downloads so progress toasts show on the dashboard).
   */
  backupridgeAdmin.Dashboard.closeDownloadModal = function() {
    if (backupridgeAdmin.Modal) {
      backupridgeAdmin.Modal.close('backupridge-download-modal');
    } else {
      var modal = document.getElementById('backupridge-download-modal');
      if (modal) {
        modal.classList.remove('is-open');
      }
    }
  };

  /**
   * Show download file list modal (F-2). Fetches file list and renders rows; per-part and Download All.
   *
   * @param {string} jobId - Backup job id.
   * @param {string} [displayTitle] - Label for the modal title (backup stem); falls back to jobId.
   */
  backupridgeAdmin.Dashboard.showDownloadModal = function(jobId, displayTitle) {
    var modal = document.getElementById('backupridge-download-modal');
    var fileListEl = document.getElementById('backupridge-download-file-list');
    var downloadAllBtn = document.getElementById('backupridge-download-all-btn');
    var totalEl = document.getElementById('backupridge-download-total');
    var titleEl = document.getElementById('backupridge-download-modal-title');

    if (!modal || !fileListEl) return;

    if (titleEl) {
      var titleLabel = (displayTitle && String(displayTitle).trim()) ? String(displayTitle).trim() : (jobId || '');
      titleEl.textContent = t('download_title_prefix', 'Download:') + ' ' + titleLabel;
    }
    fileListEl.innerHTML = '<p class="backupridge-download-loading">' + t('loading_download_file_list', 'Loading file list…') + '</p>';
    if (downloadAllBtn) {
      downloadAllBtn.style.display = 'none';
    }
    if (totalEl) {
      totalEl.textContent = '';
    }

    if (backupridgeAdmin.Modal) {
      backupridgeAdmin.Modal.open('backupridge-download-modal');
    } else {
      modal.classList.add('is-open');
    }

    var formData = new FormData();
    formData.append('action', 'backupridge_get_download_file_list');
    formData.append('job_id', jobId);
    if (backupridgeAdmin && backupridgeAdmin.nonce) {
      formData.append('security', backupridgeAdmin.nonce);
    }

    fetch(backupridgeAdmin.ajaxUrl, {
      method: 'POST',
      body: formData,
      credentials: 'same-origin'
    })
      .then(function(res) {
        return res.text().then(function(text) {
          return { text: text, status: res.status, ok: res.ok };
        });
      })
      .then(function(payload) {
        var text = payload.text;
        var status = payload.status;
        var ok = payload.ok;
        var json;
        try {
          json = text ? JSON.parse(text) : {};
        } catch (e) {
          var msg;
          if (status === 502 || status === 504 || status === 408) {
            msg = t('download_file_list_timeout', 'The request took too long or the server is busy. Try again, or download parts individually.');
          } else if (text === '0' || text === '-1' || text.trim() === '') {
            msg = t('download_file_list_session_expired', 'Your session may have expired. Refresh the page and try again.');
          } else {
            msg = t('download_file_list_invalid_json', 'Could not load file list. The server returned an invalid response.');
          }
          fileListEl.innerHTML = '<p class="backupridge-download-error">' + msg + '</p>';
          if (typeof console !== 'undefined' && console.warn) {
            console.warn('backupridge_get_download_file_list: invalid JSON', text.substring(0, 200));
          }
          return;
        }
        if (text === '0' || text === '-1' || json === 0 || json === -1) {
          fileListEl.innerHTML = '<p class="backupridge-download-error">' + t('download_file_list_session_expired', 'Your session may have expired. Refresh the page and try again.') + '</p>';
          return;
        }
        if (!ok && (status === 502 || status === 504 || status === 408)) {
          fileListEl.innerHTML = '<p class="backupridge-download-error">' + t('download_file_list_timeout', 'The request took too long or the server is busy. Try again, or download parts individually.') + '</p>';
          return;
        }
        if (!json.success || !json.data) {
          var failMsg = json.data && json.data.message ? json.data.message : t('download_file_list_failed', 'Failed to load file list.');
          fileListEl.innerHTML = '<p class="backupridge-download-error">' + domEscapeHtml(failMsg) + '</p>';
          return;
        }
        var data = json.data;
        var files = data.files || [];
        var html = '';
        files.forEach(function(f) {
          var stTok = domSanitizeDownloadFileStatus(f.status);
          var statusClass = 'backupridge-download-file-status backupridge-download-file-status--' + stTok;
          var statusLabel = ('remote_only' === stTok ? t('download_file_status_remote_only', 'Remote only') : ('missing' === stTok ? t('download_file_status_missing', 'Missing') : t('download_file_status_local', 'Local')));
          var partNum = f.part_number || 0;
          html += '<div class="backupridge-download-file-row">';
          html += '<span class="backupridge-download-file-part">' + formatWithInt(t('download_file_part_label', 'Part %d'), partNum) + '</span>';
          html += '<span class="backupridge-download-file-name">' + domEscapeHtml(f.filename || '') + '</span>';
          html += '<span class="backupridge-download-file-size">' + domEscapeHtml(f.size_formatted || '') + '</span>';
          html += '<span class="' + statusClass + '">' + statusLabel + '</span>';
          if (f.status === 'local') {
            var partForAria = f.part_number || 1;
            var dlAria = formatWithInt(t('downloadPartN', 'Download Part %d'), partForAria);
            html += '<button type="button" class="backupridge-btn backupridge-btn--sm backupridge-download-part-btn" data-job-id="' + jobId + '" data-part="' + ((f.part_number || 1) - 1) + '" aria-label="' + dlAria + '">' + t('download', 'Download') + '</button>';
          }
          html += '</div>';
        });
        fileListEl.innerHTML = html || ('<p>' + t('download_no_files_in_list', 'No files.') + '</p>');

        if (downloadAllBtn) {
          downloadAllBtn.style.display = (files.length > 1) ? '' : 'none';
          downloadAllBtn.onclick = function() {
            backupridgeAdmin.Dashboard.closeDownloadModal();
            backupridgeAdmin.Dashboard.downloadAllIndividually(jobId, files.length);
          };
        }
        if (totalEl) {
          totalEl.textContent = t('total_label', 'Total:') + ' ' + (data.total_size_formatted || '');
        }

        fileListEl.querySelectorAll('.backupridge-download-part-btn').forEach(function(btn) {
          btn.addEventListener('click', function() {
            var jid = btn.getAttribute('data-job-id');
            var part = parseInt(btn.getAttribute('data-part') || '0', 10);
            backupridgeAdmin.Dashboard.downloadBackupPart(jid, part);
          });
        });
      })
      .catch(function(err) {
        var msg = (err && err.message) ? t('download_file_list_failed_network', 'Failed to load file list. Check your connection and try again.') : t('download_file_list_failed_refresh', 'Failed to load file list. Refresh the page and try again.');
        fileListEl.innerHTML = '<p class="backupridge-download-error">' + msg + '</p>';
      });
  };

  /**
   * Update pagination controls
   */
  backupridgeAdmin.Dashboard.updatePagination = function() {
    const p = this.pagination;
    const info = document.getElementById('backupridge-pagination-info');
    const prevBtn = document.getElementById('backupridge-pagination-prev');
    const nextBtn = document.getElementById('backupridge-pagination-next');
    if (!info || !prevBtn || !nextBtn) return;

    if (p.total === 0) {
      info.textContent = '';
    } else {
      const start = (p.page - 1) * p.perPage + 1;
      const end = Math.min(p.page * p.perPage, p.total);
      info.textContent = formatWithThreeInts(
        t('pagination_showing', 'Showing %1$d–%2$d of %3$d backups'),
        start,
        end,
        p.total
      );
    }

    prevBtn.disabled = p.page <= 1;
    nextBtn.disabled = p.page * p.perPage >= p.total;

    this.renderPaginationPages();
  };

  /**
   * Render numbered page buttons between Previous and Next (UX 1.5.6).
   */
  backupridgeAdmin.Dashboard.renderPaginationPages = function() {
    const wrap = document.getElementById('backupridge-pagination-pages');
    if (!wrap) {
      return;
    }
    wrap.innerHTML = '';
    const p = this.pagination;
    if (!p.total || p.total <= p.perPage) {
      return;
    }

    const totalPages = Math.ceil(p.total / p.perPage);
    const cur = p.page;
    const labels = [];

    if (totalPages <= 9) {
      for (let i = 1; i <= totalPages; i++) {
        labels.push(i);
      }
    } else {
      const set = new Set([1, totalPages, cur, cur - 1, cur + 1]);
      if (cur === 1) {
        set.add(2);
      }
      if (cur === totalPages) {
        set.add(totalPages - 1);
      }
      const sorted = Array.from(set)
        .filter(function(n) {
          return n >= 1 && n <= totalPages;
        })
        .sort(function(a, b) {
          return a - b;
        });
      for (let i = 0; i < sorted.length; i++) {
        if (i > 0 && sorted[i] - sorted[i - 1] > 1) {
          labels.push('…');
        }
        labels.push(sorted[i]);
      }
    }

    const self = this;
    labels.forEach(function(item) {
      if (item === '…') {
        const ell = document.createElement('span');
        ell.className = 'backupridge-table-pagination__ellipsis';
        ell.textContent = '…';
        ell.setAttribute('aria-hidden', 'true');
        wrap.appendChild(ell);
        return;
      }
      const num = item;
      const btn = document.createElement('button');
      btn.type = 'button';
      btn.className = 'backupridge-btn backupridge-btn--secondary backupridge-btn--sm backupridge-table-pagination__page-btn';
      btn.textContent = String(num);
      if (num === cur) {
        btn.classList.add('is-current');
        btn.setAttribute('aria-current', 'page');
      }
      btn.addEventListener('click', function() {
        if (num !== self.pagination.page) {
          self.loadBackupList(num);
        }
      });
      wrap.appendChild(btn);
    });
  };

  backupridgeAdmin.Dashboard.handlePaginationPrev = function() {
    if (this.pagination.page > 1) {
      this.loadBackupList(this.pagination.page - 1);
    }
  };

  backupridgeAdmin.Dashboard.handlePaginationNext = function() {
    if (this.pagination.page * this.pagination.perPage < this.pagination.total) {
      this.loadBackupList(this.pagination.page + 1);
    }
  };

  /**
   * Check if there's an active backup on page load (e.g. started in another tab or by scheduler).
   */
  backupridgeAdmin.Dashboard.checkActiveBackup = function() {
    if (backupridgeAdmin.State.currentJobId) {
      this.showActiveBackupPanel();
      this.startPolling();
      return;
    }
    // Server may send running_job_id so status panel shows when a scheduled backup is running.
    const runningId = (backupridgeAdmin.dashboard && backupridgeAdmin.dashboard.running_job_id) || null;
    if (runningId) {
      backupridgeAdmin.State.currentJobId = runningId;
      backupridgeAdmin.Dashboard.hideBackupForm();
      backupridgeAdmin.Dashboard.showActiveBackupPanel();
      backupridgeAdmin.Dashboard.startPolling();
    }
  };

  /**
   * Handle backup form submission
   */
  backupridgeAdmin.Dashboard.handleFormSubmit = function(e) {
    e.preventDefault();

    const form = e.target;
    const submitBtn = form.querySelector('button[type="submit"]');
    const formData = this.collectFormData(form);

    // Validate form
    if (!this.validateForm(formData)) {
      return;
    }

    // Set button to loading state
    this.setButtonLoading(submitBtn, true);
    this.clearFormNotice(form);

    // Immediate feedback: show panel with "Starting..." before response arrives.
    // This prevents the UI from appearing to hang when the server is slow to respond.
    backupridgeAdmin.Dashboard.hideBackupForm();
    backupridgeAdmin.Dashboard.showActiveBackupPanel();
    backupridgeAdmin.Dashboard.setStartingState();

    backupridgeAdmin.Core.ajax('backupridge_start_backup', formData, function(response) {
      backupridgeAdmin.Dashboard.setButtonLoading(submitBtn, false);
      backupridgeAdmin.Dashboard.setFormOverlayMessage(null);

      if (response.success && response.data && response.data.job_id) {
        backupridgeAdmin.State.currentJobId = response.data.job_id;

        // backup still runs to the usable destinations; tell the user which were dropped.
        if (Array.isArray(response.data.warnings) && response.data.warnings.length && backupridgeAdmin.Toast) {
          backupridgeAdmin.Toast.show('warning', t('backupWarningsPrefix', 'Backup started, with a warning:') + ' ' + response.data.warnings.join(' '));
        }

        if (response.data.status === 'queued') {
          backupridgeAdmin.Dashboard.hideActiveBackupPanel();
          backupridgeAdmin.Dashboard.showBackupForm();
          if (backupridgeAdmin.Dashboard.loadBackupList) {
            backupridgeAdmin.Dashboard.loadBackupList(1);
            setTimeout(function() { backupridgeAdmin.Dashboard.loadBackupList(1); }, 1500);
          }
          backupridgeAdmin.Dashboard.saveFormPreferences(formData);
          // A queued start is not a started backup: say so durably in the form card, with the
          // next action, rather than only in a toast that is gone before it can be read (#1377).
          backupridgeAdmin.Dashboard.showFormNotice(
            form,
            'info',
            toastQueuedMessage(response.data.queue_position) + ' ' + t('backup_queued_next_step', 'It starts automatically when the backup ahead of it finishes. If that backup looks stuck, stop it in Backup History below.')
          );
        } else {
          backupridgeAdmin.Dashboard.startPolling();
          if (backupridgeAdmin.Dashboard.loadBackupList) {
            backupridgeAdmin.Dashboard.loadBackupList(1);
            setTimeout(function() { backupridgeAdmin.Dashboard.loadBackupList(1); }, 1500);
          }
          backupridgeAdmin.Dashboard.saveFormPreferences(formData);
          if (backupridgeAdmin.Toast) backupridgeAdmin.Toast.show('info', t('backup_started_toast', 'Backup started'));
        }
      } else {
        backupridgeAdmin.State.currentJobId = null;
        backupridgeAdmin.Dashboard.hideActiveBackupPanel();
        backupridgeAdmin.Dashboard.showBackupForm();
        var code = response.data && response.data.code;
        var msg = response.data && response.data.message || t('failed_to_start_backup', 'Failed to start backup.');
        if (code === 'duplicate_backup') {
          msg = response.data.message || t('duplicate_backup_running', 'An identical backup is already running or queued.');
          if (response.data.existing_job_id && backupridgeAdmin.Dashboard.loadBackupList) {
            backupridgeAdmin.Dashboard.loadBackupList(1);
          }
        }
        backupridgeAdmin.Dashboard.showFormError(form, msg);
      }
    }, { timeout: 120000 });
  };

  /**
   * Collect form data
   */
  backupridgeAdmin.Dashboard.collectFormData = function(form) {
    const components = {};
    const destinations = [];

    // Get checked components (backend expects object with component names as keys)
    const componentNames = ['database', 'themes', 'plugins', 'mu_plugins', 'uploads', 'wp_content_other', 'wp_core'];
    componentNames.forEach(function(name) {
      const checkbox = form.querySelector('input[name="components[]"][value="' + name + '"]');
      components[name] = checkbox ? checkbox.checked : false;
    });

    // Get checked destinations
    // Skip disabled (unavailable) destinations — a disabled-but-checked box must not be submitted (#1389).
    form.querySelectorAll('input[name="destinations[]"]:checked:not(:disabled)').forEach(function(checkbox) {
      destinations.push(checkbox.value);
    });

    // Get note
    const noteInput = form.querySelector('#backupridge-backup-note');
    const note = noteInput ? noteInput.value.trim() : '';

    return {
      components: components,
      destinations: destinations,
      note: note
    };
  };

  /**
   * Validate form data
   */
  backupridgeAdmin.Dashboard.validateForm = function(formData) {
    // Check if at least one component is selected
    if (!formData.components || typeof formData.components !== 'object') {
      if (backupridgeAdmin.Toast) backupridgeAdmin.Toast.show('error', t('invalid_form_data', 'Invalid form data.'));
      return false;
    }

    const hasComponent = Object.values(formData.components).some(function(val) {
      return val === true;
    });

    if (!hasComponent) {
      if (backupridgeAdmin.Toast) backupridgeAdmin.Toast.show('error', t('select_one_component', 'Please select at least one component to back up.'));
      return false;
    }

    // Destinations are optional (local is default)
    return true;
  };

  /**
   * Set button loading state
   */
  backupridgeAdmin.Dashboard.setButtonLoading = function(button, loading) {
    if (loading) {
      button.disabled = true;
      button.classList.add('is-loading');
      const text = button.querySelector('.backupridge-btn__text');
      if (text) {
        text.textContent = t('starting_ellipsis', 'Starting...');
      }
      // Add spinner if not present
      if (!button.querySelector('.backupridge-spinner')) {
        const spinner = document.createElement('span');
        spinner.className = 'backupridge-spinner backupridge-spinner--sm';
        spinner.innerHTML = '<svg viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg"><circle cx="12" cy="12" r="10" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-dasharray="31.42 31.42" /></svg>';
        button.insertBefore(spinner, button.firstChild);
      }
    } else {
      button.disabled = false;
      button.classList.remove('is-loading');
      const text = button.querySelector('.backupridge-btn__text');
      if (text) {
        text.textContent = t('start_backup', 'Start Backup');
      }
      const spinner = button.querySelector('.backupridge-spinner');
      if (spinner) {
        spinner.remove();
      }
    }
  };

  var FORM_NOTICE_ICONS = { error: 'dismiss', warning: 'warning', info: 'info', success: 'yes-alt' };

  /**
   * Show a persistent notice at the top of the backup form (replaces any previous one).
   *
   * Carries `is-visible` itself so it can never render transparent, which hid every Backup Now
   * start error before #1377.
   *
   * @param {HTMLElement} form    Backup form.
   * @param {string}      type    error | warning | info | success.
   * @param {string}      message Plain-text message.
   */
  backupridgeAdmin.Dashboard.showFormNotice = function(form, type, message) {
    this.clearFormNotice(form);

    var noticeType = FORM_NOTICE_ICONS[type] ? type : 'info';
    const notice = document.createElement('div');
    notice.className = 'backupridge-form-error backupridge-notice backupridge-notice--' + noticeType + ' is-visible';
    notice.setAttribute('role', 'error' === noticeType ? 'alert' : 'status');
    notice.innerHTML = '<span class="dashicons dashicons-' + FORM_NOTICE_ICONS[noticeType] + '" aria-hidden="true"></span><p>' + domEscapeHtml(message) + '</p>';
    form.insertBefore(notice, form.firstChild);
  };

  /**
   * Remove the backup form's notice, if any.
   *
   * @param {HTMLElement} form Backup form.
   */
  backupridgeAdmin.Dashboard.clearFormNotice = function(form) {
    const existing = form.querySelector('.backupridge-form-error');
    if (existing) {
      existing.remove();
    }
  };

  /**
   * Show form error
   */
  backupridgeAdmin.Dashboard.showFormError = function(form, message) {
    this.showFormNotice(form, 'error', message);
  };

  /**
   * Set the form overlay's message; null restores the template's default ("a backup is in
   * progress") text.
   *
   * @param {string|null} message Message, or null for the default.
   */
  backupridgeAdmin.Dashboard.setFormOverlayMessage = function(message) {
    const el = document.querySelector('#backupridge-form-overlay .backupridge-form-overlay__message');
    if (!el) {
      return;
    }
    if (undefined === el.dataset.defaultMessage) {
      el.dataset.defaultMessage = el.textContent;
    }
    el.textContent = null === message ? el.dataset.defaultMessage : message;
  };

  /**
   * Hide backup form with animation
   */
  backupridgeAdmin.Dashboard.hideBackupForm = function() {
    const formCard = document.querySelector('.backupridge-card--backup-now');
    if (formCard) {
      formCard.style.transition = 'opacity 0.3s ease, transform 0.3s ease, max-height 0.3s ease';
      formCard.style.opacity = '0';
      formCard.style.transform = 'translateY(-20px)';
      // Show overlay
      const overlay = document.getElementById('backupridge-form-overlay');
      if (overlay) {
        overlay.style.display = 'block';
        overlay.setAttribute('aria-hidden', 'false');
      }
      formCard.style.maxHeight = formCard.offsetHeight + 'px';
      
      setTimeout(function() {
        formCard.style.maxHeight = '0';
        formCard.style.overflow = 'hidden';
        formCard.style.marginBottom = '0';
      }, 300);
    }
  };

  /**
   * Show active backup panel with animation; hide the status bar so only one section is visible.
   */
  backupridgeAdmin.Dashboard.showActiveBackupPanel = function() {
    const statusContainer = document.getElementById('backupridge-dashboard-status');
    const panel = document.getElementById('backupridge-active-backup-panel');
    if (statusContainer) statusContainer.style.display = 'none';
    if (panel) {
      panel.style.display = 'block';
      panel.style.opacity = '0';
      panel.style.transform = 'translateY(20px)';

      // Force reflow
      panel.offsetHeight;

      panel.style.transition = 'opacity 0.3s ease, transform 0.3s ease';
      panel.style.opacity = '1';
      panel.style.transform = 'translateY(0)';
    }
  };

  /**
   * Hide active backup panel and show the status bar again (used when start fails).
   */
  backupridgeAdmin.Dashboard.hideActiveBackupPanel = function() {
    const statusContainer = document.getElementById('backupridge-dashboard-status');
    const panel = document.getElementById('backupridge-active-backup-panel');
    if (panel) panel.style.display = 'none';
    if (statusContainer) statusContainer.style.display = '';
    this._runningStatusActive = false;
    this.updateStatusBar();
  };

  /**
   * Show backup form again (used when start fails)
   */
  backupridgeAdmin.Dashboard.showBackupForm = function() {
    const formCard = document.querySelector('.backupridge-card--backup-now');
    if (formCard) {
      formCard.style.display = 'block';
      formCard.style.opacity = '1';
      formCard.style.transform = 'none';
      formCard.style.maxHeight = 'none';
      formCard.style.overflow = 'visible';
      formCard.style.marginBottom = '';
      // Hide overlay
      const overlay = document.getElementById('backupridge-form-overlay');
      if (overlay) {
        overlay.style.display = 'none';
        overlay.setAttribute('aria-hidden', 'true');
      }
    }
  };

  /**
   * Set "Starting..." state before job_id is received
   */
  backupridgeAdmin.Dashboard.setStartingState = function() {
    // Reset all visual progress state to clear leftover state from previous backups
    if (backupridgeAdmin.Progress && backupridgeAdmin.Progress.resetVisualState) {
      backupridgeAdmin.Progress.resetVisualState();
    }
    
    const phaseEl = document.getElementById('backupridge-status-phase');
    if (phaseEl) {
      phaseEl.textContent = t('starting_backup_ellipsis', 'Starting backup...');
    }
    // Nothing is in progress yet; the overlay's default copy would claim otherwise (#1377).
    backupridgeAdmin.Dashboard.setFormOverlayMessage(t('starting_backup_ellipsis', 'Starting backup...'));
    const progressFill = document.querySelector('.backupridge-progress__fill');
    const progressLabel = document.querySelector('.backupridge-progress__label');
    if (progressFill) {
      progressFill.style.width = '0%';
      progressFill.parentElement.classList.remove('backupridge-progress--complete', 'backupridge-progress--error');
    }
    if (progressLabel) {
      progressLabel.textContent = '0%';
    }
    // Reset card title and hide any previous completion notice
    const card = document.querySelector('.backupridge-card--active-backup');
    const cardTitle = card ? card.querySelector('.backupridge-card__title') : null;
    if (cardTitle) {
      cardTitle.textContent = t('backup_in_progress_title', 'Backup in Progress');
      cardTitle.classList.remove('backupridge-card__title--error');
    }
    const noticeContainer = document.getElementById('backupridge-completion-notice');
    if (noticeContainer) {
      noticeContainer.style.display = 'none';
      noticeContainer.innerHTML = '';
    }
    const completionSummaryBox = document.getElementById('backupridge-completion-summary');
    if (completionSummaryBox) {
      completionSummaryBox.style.display = 'none';
    }
    const compressionRowStart = document.getElementById('backupridge-summary-compression-row');
    if (compressionRowStart) {
      compressionRowStart.style.display = 'none';
    }
    // Reset Stop/Dismiss button for new backup
    const stopBtn = document.getElementById('backupridge-stop-backup-btn');
    if (stopBtn) {
      stopBtn.dataset.dismissMode = '';
      stopBtn.disabled = false;
      const textSpan = stopBtn.querySelector('.backupridge-btn__text');
      if (textSpan) {
        textSpan.textContent = t('stop_backup', 'Stop Backup');
      }
    }
    
    // Clear log feed
    const logViewer = document.getElementById('backupridge-active-backup-log');
    if (logViewer) {
      logViewer.innerHTML = '';
    }
    
    // Hide failed alert if it exists
    const failedAlert = document.getElementById('backupridge-failed-alert');
    if (failedAlert) {
      failedAlert.style.display = 'none';
    }
    
    // Hide action buttons (they'll be shown again on completion)
    const actionButtons = document.querySelector('.backupridge-active-backup__actions');
    if (actionButtons) {
      actionButtons.style.display = 'none';
    }
    
    // Clear auto-dismiss timer if it exists
    if (backupridgeAdmin.State.autoDismissTimer) {
      clearTimeout(backupridgeAdmin.State.autoDismissTimer);
      backupridgeAdmin.State.autoDismissTimer = null;
    }
    
    // Clear status state
    backupridgeAdmin.State.status = null;
    backupridgeAdmin.State.backupHandled = false;
  };

  /**
   * Start status polling
   */
  backupridgeAdmin.Dashboard.startPolling = function() {
    // Note: resetVisualState() is called in setStartingState() before startPolling()
    // No need to reset again here
    backupridgeAdmin.State.lastLogEntries = [];
    // A job now exists, so the overlay's "a backup is in progress" copy is true again.
    backupridgeAdmin.Dashboard.setFormOverlayMessage(null);
    // Clear existing interval
    if (backupridgeAdmin.State.pollingInterval) {
      clearInterval(backupridgeAdmin.State.pollingInterval);
    }
    if (backupridgeAdmin.State.pollingFallbackTimer) {
      clearTimeout(backupridgeAdmin.State.pollingFallbackTimer);
    }
    if (backupridgeAdmin.State.listRefreshInterval) {
      clearInterval(backupridgeAdmin.State.listRefreshInterval);
    }

    // Poll immediately
    this.pollStatus();

    // Set up interval: 800ms for running (responsive log/ETA), 5s for queued, 10s when tab hidden
    backupridgeAdmin.State.desiredPollInterval = document.hidden ? 10000 : 800;
    backupridgeAdmin.State.pollingInterval = setInterval(function() {
      backupridgeAdmin.Dashboard.pollStatus();
    }, backupridgeAdmin.State.desiredPollInterval);

    backupridgeAdmin.State.isPolling = true;

    // Periodically refresh backup history table so the running job appears with correct status
    backupridgeAdmin.State.listRefreshInterval = setInterval(function() {
      if (backupridgeAdmin.State.isPolling) {
        backupridgeAdmin.Dashboard.loadBackupList(backupridgeAdmin.Dashboard.pagination.page);
      }
    }, 5000);

    // Fallback: if no completion after 8s, check backup list (handles buffered response / failed polls)
    backupridgeAdmin.State.pollingFallbackTimer = setTimeout(function() {
      if (backupridgeAdmin.State.isPolling && backupridgeAdmin.State.currentJobId) {
        backupridgeAdmin.Dashboard.checkBackupListForCompletion();
      }
      backupridgeAdmin.State.pollingFallbackTimer = null;
    }, 8000);

    // Adjust interval when tab visibility changes
    if (!backupridgeAdmin.State._visibilityHandlerBound) {
      backupridgeAdmin.State._visibilityHandlerBound = true;
      document.addEventListener('visibilitychange', function() {
        if (backupridgeAdmin.State.isPolling) {
          clearInterval(backupridgeAdmin.State.pollingInterval);
          backupridgeAdmin.State.desiredPollInterval = document.hidden ? 10000 : (backupridgeAdmin.State.status && backupridgeAdmin.State.status.status === 'queued' ? 5000 : 800);
          backupridgeAdmin.State.pollingInterval = setInterval(function() {
            backupridgeAdmin.Dashboard.pollStatus();
          }, backupridgeAdmin.State.desiredPollInterval);
        }
      });
    }
  };

  /**
   * Stop polling.
   *
   * @param {boolean} [skipHideStatus] If true, do not call hideRunningStatus (caller will show completion UI then replace status after a delay).
   */
  backupridgeAdmin.Dashboard.stopPolling = function(skipHideStatus) {
    if (backupridgeAdmin.State.pollingInterval) {
      clearInterval(backupridgeAdmin.State.pollingInterval);
      backupridgeAdmin.State.pollingInterval = null;
    }
    if (backupridgeAdmin.State.pollingFallbackTimer) {
      clearTimeout(backupridgeAdmin.State.pollingFallbackTimer);
      backupridgeAdmin.State.pollingFallbackTimer = null;
    }
    if (backupridgeAdmin.State.listRefreshInterval) {
      clearInterval(backupridgeAdmin.State.listRefreshInterval);
      backupridgeAdmin.State.listRefreshInterval = null;
    }
    backupridgeAdmin.State.isPolling = false;
    if (!skipHideStatus) {
      this.hideRunningStatus();
    }
  };

  /**
   * Poll for status updates
   */
  backupridgeAdmin.Dashboard.pollStatus = function() {
    if (!backupridgeAdmin.State.currentJobId) {
      this.stopPolling();
      return;
    }

    if (backupridgeAdmin.State.statusPollInFlight) {
      return;
    }
    backupridgeAdmin.State.statusPollInFlight = true;

    backupridgeAdmin.Core.ajax('backupridge_get_status', {
      job_id: backupridgeAdmin.State.currentJobId
    }, function(response) {
      backupridgeAdmin.State.statusPollInFlight = false;
      if (response.success && response.data) {
        backupridgeAdmin.State.pollFailureCount = 0;
        backupridgeAdmin.State.status = response.data;

        // Use 5s poll interval for queued jobs, 800ms for running (when tab visible)
        if (!document.hidden && backupridgeAdmin.State.isPolling) {
          var want = response.data.status === 'queued' ? 5000 : 800;
          if (backupridgeAdmin.State.desiredPollInterval !== want) {
            backupridgeAdmin.State.desiredPollInterval = want;
            if (backupridgeAdmin.State.pollingInterval) {
              clearInterval(backupridgeAdmin.State.pollingInterval);
              backupridgeAdmin.State.pollingInterval = setInterval(function() {
                backupridgeAdmin.Dashboard.pollStatus();
              }, want);
            }
          }
        }

        // Update progress bar
        if (backupridgeAdmin.Progress) {
          backupridgeAdmin.Progress.update(response.data);
        }

        // Update log feed
        backupridgeAdmin.Dashboard.updateLogFeed(response.data.log || []);

        // Keep history table row Duration and Size in sync with status section
        if (response.data.status === 'running') {
          backupridgeAdmin.Dashboard.updateRunningJobRowFromStatus(response.data);
        }

        // Check if backup is complete or failed
        if (response.data.status === 'complete' || response.data.status === 'complete_with_warnings' || response.data.status === 'failed' || response.data.status === 'aborted') {
          backupridgeAdmin.Dashboard.handleBackupComplete(response.data);
        }
      } else {
        backupridgeAdmin.State.pollFailureCount = (backupridgeAdmin.State.pollFailureCount || 0) + 1;
        var statusCode = response && response.data && response.data.status ? Number(response.data.status) : 0;
        if (statusCode === 403) {
          if (backupridgeAdmin.Toast && backupridgeAdmin.Toast.show) {
            backupridgeAdmin.Toast.show('error', t('session_expired_login', 'Session expired. Please log in again.'), 6000);
          }
          return;
        }
        // Connection problem or server error: show short-lived toast and back off poll interval.
        if (backupridgeAdmin.State.pollFailureCount >= 2 && backupridgeAdmin.Toast && backupridgeAdmin.Toast.show) {
          backupridgeAdmin.Toast.show('warning', t('connection_lost_retrying', 'Connection lost. Retrying…'), 6000);
        } else if (backupridgeAdmin.Toast && backupridgeAdmin.Toast.show) {
          backupridgeAdmin.Toast.show('info', t('connection_problem_retrying', 'Connection problem. Retrying…'), 4000);
        }
        var current = backupridgeAdmin.State.desiredPollInterval || 800;
        var capped = 30000;
        var next = Math.min(current * 2, capped);
        if (next > current && backupridgeAdmin.State.pollingInterval) {
          backupridgeAdmin.State.desiredPollInterval = next;
          clearInterval(backupridgeAdmin.State.pollingInterval);
          backupridgeAdmin.State.pollingInterval = setInterval(function() {
            backupridgeAdmin.Dashboard.pollStatus();
          }, next);
        }
      }
    }, { suppressSlowFeedback: true });
  };

  /**
   * Update the running job row in the backup history table with current duration from status.
   * Size is not shown until the backup is completed (table re-renders with final size).
   */
  backupridgeAdmin.Dashboard.updateRunningJobRowFromStatus = function(statusData) {
    if (!backupridgeAdmin.State.currentJobId) return;
    const tbody = document.getElementById('backupridge-backup-history-tbody');
    if (!tbody) return;
    const row = tbody.querySelector('tr[data-job-id="' + backupridgeAdmin.State.currentJobId + '"]');
    if (!row) return;

    const durationCell = row.querySelector('.backupridge-cell-duration');
    if (durationCell && statusData.elapsed_time !== undefined) {
      durationCell.textContent = backupridgeAdmin.Dashboard.formatDuration(statusData.elapsed_time);
    }
  };

  /**
   * Fallback: check if backup completed when status polling fails.
   * Called when start succeeds but we get no status updates (e.g. response buffered).
   */
  backupridgeAdmin.Dashboard.checkBackupListForCompletion = function() {
    if (!backupridgeAdmin.State.currentJobId) {
      return;
    }
    backupridgeAdmin.Core.ajax('backupridge_get_backup_list', { page: 1, per_page: 5 }, function(response) {
      if (response.success && response.data && response.data.jobs) {
        const job = response.data.jobs.find(function(j) {
          return j.id === backupridgeAdmin.State.currentJobId;
        });
        if (job && (job.status === 'complete' || job.status === 'complete_with_warnings' || job.status === 'failed' || job.status === 'aborted')) {
          backupridgeAdmin.Dashboard.handleBackupComplete({
            status: job.status,
            error_message: job.error_message || null
          });
        }
      }
    });
  };

  /**
   * Whether a log message is technical (F10: hide in Simple mode).
   *
   * @param {string} message - Log message.
   * @return {boolean} True if technical.
   */
  function isTechnicalLogMessage(message) {
    if (!message || typeof message !== 'string') {
      return false;
    }
    return (/Archive handler:|\\|checkpoint/i).test(message);
  }

  /**
   * Whether a log entry is technical (F10: hide in Simple mode) -- entries logged server-side
   * at 'debug' (e.g. the in-part upload heartbeat, #1086) are always technical regardless of
   * message text, on top of the message-pattern check above.
   *
   * @param {Object} entry - Log entry with `message` and `level`.
   * @return {boolean} True if technical.
   */
  function isTechnicalLogEntry(entry) {
    var level = entry && entry.level;
    if (level && String(level).toUpperCase() === 'DEBUG') {
      return true;
    }
    return isTechnicalLogMessage(entry && entry.message);
  }

  /**
   * Update log feed.
   * Backend sends last 50 lines each poll. We append only new lines when they overlap with
   * what we already have, so the log grows smoothly and feels connected to real progress.
   * F7: Last appended entry gets backupridge-log-entry--new for highlight. F10: Technical entries get class for Simple/Technical filter.
   */
  backupridgeAdmin.Dashboard.updateLogFeed = function(logEntries) {
    const logViewer = document.getElementById('backupridge-active-backup-log');
    if (!logViewer) {
      return;
    }

    backupridgeAdmin.State.logViewMode = backupridgeAdmin.State.logViewMode || 'simple';

    const isAtBottom = logViewer.scrollHeight - logViewer.scrollTop <= logViewer.clientHeight + 50;
    const lastDisplayed = backupridgeAdmin.State.lastLogEntries || [];

    function sameEntry(a, b) {
      return (a.timestamp || '') === (b.timestamp || '') && (a.message || '') === (b.message || '');
    }

    // F7: Remove highlight from previous "new" entry before appending.
    const previousNew = logViewer.querySelector('.backupridge-log-entry--new');
    if (previousNew) {
      previousNew.classList.remove('backupridge-log-entry--new');
    }

    // Find overlap: longest suffix of lastDisplayed that matches a prefix of logEntries.
    var overlap = 0;
    var maxOverlap = Math.min(lastDisplayed.length, logEntries.length);
    for (var k = maxOverlap; k > 0; k--) {
      var match = true;
      for (var i = 0; i < k; i++) {
        if (!sameEntry(lastDisplayed[lastDisplayed.length - k + i], logEntries[i])) {
          match = false;
          break;
        }
      }
      if (match) {
        overlap = k;
        break;
      }
    }

    var toAppend = overlap > 0 ? logEntries.slice(overlap) : logEntries;

    if (toAppend.length === 0 && overlap === 0 && logEntries.length === 0) {
      logViewer.innerHTML = '';
      backupridgeAdmin.State.lastLogEntries = [];
      return;
    }

    if (overlap === 0) {
      logViewer.innerHTML = '';
      backupridgeAdmin.State.lastLogEntries = [];
    }

    toAppend.forEach(function(entry) {
      const logEntry = document.createElement('div');
      var message = entry.message || '';
      logEntry.className = 'backupridge-log-entry' + (isTechnicalLogEntry(entry) ? ' backupridge-log-entry--technical' : '');
      const time = entry.timestamp ? new Date(entry.timestamp).toLocaleTimeString() : '';
      const level = entry.level || 'INFO';
      const levelClass = domSanitizeLogLevel(level);
      logEntry.innerHTML =
        '<span class="backupridge-log-entry__time">[' + domEscapeHtml(time) + ']</span> ' +
        '<span class="backupridge-log-entry__level backupridge-log-entry__level--' + levelClass + '">[' + domEscapeHtml(level) + ']</span> ' +
        '<span class="backupridge-log-entry__message">' + domEscapeHtml(message) + '</span>';
      logViewer.appendChild(logEntry);
    });

    // F7: Highlight the last appended entry.
    var children = logViewer.querySelectorAll('.backupridge-log-entry');
    if (children.length > 0) {
      children[children.length - 1].classList.add('backupridge-log-entry--new');
    }

    backupridgeAdmin.State.lastLogEntries = (overlap > 0 ? lastDisplayed.concat(toAppend) : logEntries).slice(-50);

    if (isAtBottom) {
      logViewer.scrollTop = logViewer.scrollHeight;
    }
  };

  /**
   * Build the completion message for a backup that finished with upload failures (#597),
   * naming the destinations that did not receive the archive.
   *
   * @param {Object|undefined} uploadFailures Map of provider id => error message.
   * @return {string}
   */
  backupridgeAdmin.Dashboard.formatUploadFailureNotice = function(uploadFailures) {
    var base = t('backup_complete_warnings_notice', 'Backup completed, but not every destination received it. Check the job log before relying on this backup.');
    if (!uploadFailures || typeof uploadFailures !== 'object') {
      return base;
    }
    var names = Object.keys(uploadFailures);
    if (names.length === 0) {
      return base;
    }
    // Keys are already destination labels resolved server-side, not raw provider ids.
    var failedLabel = t('backup_complete_warnings_failed_prefix', 'Failed destinations:');
    return base + ' ' + failedLabel + ' ' + names.join(', ') + '.';
  };

  /**
   * Handle backup completion
   */
  backupridgeAdmin.Dashboard.handleBackupComplete = function(status) {
    // Prevent double-handling
    if (backupridgeAdmin.State.backupHandled) {
      return;
    }

    const isSuccess = status.status === 'complete' || status.status === 'complete_with_warnings';
    const isPersistError = !isSuccess && status.error_message &&
      (status.error_message.indexOf('Failed to persist option') !== -1) &&
      (status.error_message.indexOf('backupridge_job_') !== -1);

    // If status says failed but error is only "Failed to persist option backupridge_job_...", the backup may
    // still be running (backend could not save state). Verify with backup list before showing failed.
    if (isPersistError) {
      var self = this;
      this.loadBackupList(1, function(response, jobs) {
        if (!jobs || !backupridgeAdmin.State.currentJobId) {
          backupridgeAdmin.State.backupHandled = true;
          self.stopPolling(true);
          self._applyBackupCompleteUI(status, false);
          return;
        }
        var listJob = jobs.find(function(j) { return j.id === backupridgeAdmin.State.currentJobId; });
        if (listJob && listJob.status === 'running') {
          backupridgeAdmin.State.backupHandled = false;
          if (backupridgeAdmin.Toast) {
            backupridgeAdmin.Toast.show('info', t('progress_could_not_save', 'Progress could not be saved; backup is still running. Status will update shortly.'), 8000);
          }
          self.startPolling();
          return;
        }
        backupridgeAdmin.State.backupHandled = true;
        self.stopPolling(true);
        self._applyBackupCompleteUI(status, false);
      });
      return;
    }

    backupridgeAdmin.State.backupHandled = true;
    this.stopPolling(true);
    this._applyBackupCompleteUI(status, isSuccess);
  };

  /**
   * Apply completion/failure UI (card title, progress, alert, toast, history refresh).
   * Caller must set backupHandled and stopPolling before calling.
   */
  backupridgeAdmin.Dashboard._applyBackupCompleteUI = function(status, isSuccess) {
    const card = document.querySelector('.backupridge-card--active-backup');
    const cardTitle = card ? card.querySelector('.backupridge-card__title') : null;

    // Update progress bar to final state
    const progressFill = document.querySelector('.backupridge-progress__fill');
    const progressLabel = document.querySelector('.backupridge-progress__label');
    if (progressFill) {
      progressFill.style.width = '100%';
      progressFill.parentElement.classList.remove('backupridge-progress--error');
      progressFill.parentElement.classList.add(isSuccess ? 'backupridge-progress--complete' : 'backupridge-progress--error');
      // Stop stripe animation on completion
      if (isSuccess) {
        progressFill.style.setProperty('--backupridge-progress-stripe', 'transparent');
      }
    }
    if (progressLabel) {
      progressLabel.textContent = '100%';
    }

    // Mark all phases as completed on success
    if (isSuccess) {
      const phases = ['init', 'db', 'files', 'archive', 'upload', 'finalize'];
      phases.forEach(function(phase) {
        const segment = document.querySelector('.backupridge-phase-timeline__segment[data-phase="' + phase + '"]');
        const label = document.querySelector('.backupridge-phase-label[data-phase="' + phase + '"]');
        if (segment) {
          segment.classList.remove('is-current');
          segment.classList.add('is-completed');
          const fill = segment.querySelector('.backupridge-phase-timeline__fill');
          if (fill) {
            fill.style.width = '100%';
          }
        }
        if (label) {
          label.classList.remove('is-current');
          label.classList.add('is-completed');
        }
      });
    }

    // A job whose upload failed for at least one destination is still a success (the
    // archive exists), but must not be reported as a clean one — the copy the user
    // relies on may never have left the server (#597).
    const hasWarnings = isSuccess && status.status === 'complete_with_warnings';

    // Update card title for prominent confirmation (not just toast)
    if (cardTitle) {
      if (!isSuccess) {
        cardTitle.textContent = t('backup_failed_title', 'Backup Failed');
      } else if (hasWarnings) {
        cardTitle.textContent = t('backup_complete_warnings_title', 'Backup Complete with Warnings');
      } else {
        cardTitle.textContent = t('backup_complete_title', 'Backup Complete');
      }
      cardTitle.classList.remove('backupridge-card__title--error');
      if (!isSuccess) {
        cardTitle.classList.add('backupridge-card__title--error');
      }
    }

    // Show completion notice inside panel (persistent, hard to miss)
    const noticeContainer = document.getElementById('backupridge-completion-notice');
    if (noticeContainer) {
      if (isSuccess) {
        noticeContainer.className = hasWarnings
          ? 'backupridge-notice backupridge-notice--warning is-visible'
          : 'backupridge-notice backupridge-notice--success is-visible';
        noticeContainer.setAttribute('role', 'alert');
        const msg = hasWarnings
          ? backupridgeAdmin.Dashboard.formatUploadFailureNotice(status.upload_failures)
          : 'Backup completed successfully. You can dismiss this panel or check Backup History below.';
        const icon = hasWarnings ? 'dashicons-warning' : 'dashicons-yes-alt';
        noticeContainer.innerHTML = '<span class="backupridge-notice__icon dashicons ' + icon + '" aria-hidden="true"></span><p class="backupridge-notice__message"></p>';
        noticeContainer.querySelector('.backupridge-notice__message').textContent = msg;
        noticeContainer.style.display = 'flex';
      } else {
        // Hide success notice on failure (we show failed alert instead)
        noticeContainer.style.display = 'none';
      }
    }

    // Show failed alert for failed backups
    const failedAlert = document.getElementById('backupridge-failed-alert');
    const failedMessage = document.getElementById('backupridge-failed-message');
    if (!isSuccess) {
      if (failedAlert) {
        failedAlert.style.display = 'block';
      }
      // A stopped backup lands here too, but it cannot be continued — the server refuses the
      // resume and its working files are already gone, so only Retry applies (#637).
      const alertContinueBtn = document.getElementById('backupridge-continue-backup-btn');
      if (alertContinueBtn) {
        alertContinueBtn.style.display = status.status === 'aborted' ? 'none' : '';
      }
      if (failedMessage) {
        failedMessage.textContent = status.error_message || 'Unknown error occurred during backup.';
      }
      // Hide action buttons on failure
      const actionButtons = document.querySelector('.backupridge-active-backup__actions');
      if (actionButtons) {
        actionButtons.style.display = 'none';
      }
    } else {
      // Hide failed alert on success
      if (failedAlert) {
        failedAlert.style.display = 'none';
      }
      // Show action buttons on success
      const actionButtons = document.querySelector('.backupridge-active-backup__actions');
      if (actionButtons) {
        actionButtons.style.display = 'flex';
      }
    }

    // Show completion summary for successful backups
    if (isSuccess) {
      const summaryContainer = document.getElementById('backupridge-completion-summary');
      if (summaryContainer) {
        // Populate summary stats from status
        const sizeOnDiskEl = document.getElementById('backupridge-summary-size-on-disk');
        const sizeEl = document.getElementById('backupridge-summary-size');
        const filesEl = document.getElementById('backupridge-summary-files');
        const durationEl = document.getElementById('backupridge-summary-duration');
        const partsEl = document.getElementById('backupridge-summary-parts');

        // Size on disk: uncompressed source total (bytes_processed)
        if (sizeOnDiskEl) {
          const bytes = status.bytes_processed !== undefined ? status.bytes_processed : status.bytes_total;
          if (bytes !== undefined) {
            sizeOnDiskEl.textContent = backupridgeAdmin.Progress ? backupridgeAdmin.Progress.formatBytes(bytes) : (bytes + ' B');
          }
        }
        // Compressed (archive): actual archive size (size_bytes)
        if (sizeEl) {
          const sizeBytes = status.size_bytes !== undefined ? status.size_bytes : status.bytes_total;
          if (sizeBytes !== undefined) {
            sizeEl.textContent = backupridgeAdmin.Progress ? backupridgeAdmin.Progress.formatBytes(sizeBytes) : (sizeBytes + ' B');
          }
        }
        if (filesEl && status.items_total !== undefined) {
          filesEl.textContent = backupridgeAdmin.Progress ? backupridgeAdmin.Progress.formatNumber(status.items_total) : status.items_total;
        }
        if (durationEl && status.elapsed_time !== undefined) {
          durationEl.textContent = backupridgeAdmin.Progress ? backupridgeAdmin.Progress.formatDuration(status.elapsed_time) : (status.elapsed_time + 's');
        }
        if (partsEl) {
          partsEl.textContent = status.archive_count !== undefined ? String(status.archive_count) : '1';
        }

        const compressionRow = document.getElementById('backupridge-summary-compression-row');
        const compressionEl = document.getElementById('backupridge-summary-compression');
        if (compressionRow && compressionEl) {
          const origBytes = status.bytes_processed !== undefined
            ? Number(status.bytes_processed)
            : (status.bytes_total !== undefined ? Number(status.bytes_total) : 0);
          const archBytes = status.size_bytes !== undefined ? Number(status.size_bytes) : 0;
          if (origBytes > 0 && archBytes > 0 && archBytes < origBytes) {
            const pct = Math.max(1, Math.min(99, Math.round((archBytes / origBytes) * 100)));
            var pctTmpl = t('completion_summary_archive_pct_original', 'Archive is %d%% of original size');
            compressionEl.textContent = String(pctTmpl).replace('%d', String(pct)).split('%%').join('%');
            compressionRow.style.display = '';
          } else {
            compressionRow.style.display = 'none';
            compressionEl.textContent = '—';
          }
        }

        summaryContainer.style.display = 'block';
      }
    } else {
      // Hide summary on failure
      const summaryContainer = document.getElementById('backupridge-completion-summary');
      if (summaryContainer) {
        summaryContainer.style.display = 'none';
      }
    }

    // Show toast as well (longer duration for completion)
    if (backupridgeAdmin.Toast) {
      let message;
      let tone;
      if (!isSuccess) {
        message = 'Backup failed: ' + (status.error_message || 'Unknown error');
        tone = 'error';
      } else if (hasWarnings) {
        message = backupridgeAdmin.Dashboard.formatUploadFailureNotice(status.upload_failures);
        tone = 'warning';
      } else {
        message = 'Backup completed successfully';
        tone = 'success';
      }
      backupridgeAdmin.Toast.show(tone, message, 10000);
    }

    // Refresh backup history table so the row shows completed/failed status without manual refresh.
    // Retry after 2s to handle any race with the backend finalizing the job status.
    this.loadBackupList(1);
    setTimeout(function() {
      backupridgeAdmin.Dashboard.loadBackupList(1);
    }, 2000);
    this.updateStatusBar();

    // After delay, change Stop button to Dismiss (data attr tells handleStopBackup to dismiss instead)
    setTimeout(function() {
      const stopBtn = document.getElementById('backupridge-stop-backup-btn');
      if (stopBtn) {
        const textSpan = stopBtn.querySelector('.backupridge-btn__text');
        if (textSpan) {
          textSpan.textContent = t('dismissToast', 'Dismiss');
        }
        stopBtn.dataset.dismissMode = 'true';
        stopBtn.disabled = false;
      }
    }, 2000);

    // Replace full status panel with status bar after a delay so completion summary is visible (5 seconds).
    var completionStatusDelayMs = 5000;
    if (backupridgeAdmin.State.completionStatusBarTimer) {
      clearTimeout(backupridgeAdmin.State.completionStatusBarTimer);
      backupridgeAdmin.State.completionStatusBarTimer = null;
    }
    backupridgeAdmin.State.completionStatusBarTimer = setTimeout(function() {
      backupridgeAdmin.State.completionStatusBarTimer = null;
      backupridgeAdmin.Dashboard.hideRunningStatus();
      backupridgeAdmin.Dashboard.showBackupForm();
    }, completionStatusDelayMs);

    // Auto-dismiss panel after a longer delay so the summary can be read (15 seconds)
    if (backupridgeAdmin.State.autoDismissTimer) {
      clearTimeout(backupridgeAdmin.State.autoDismissTimer);
    }
    backupridgeAdmin.State.autoDismissTimer = setTimeout(function() {
      backupridgeAdmin.State.autoDismissTimer = null;
      backupridgeAdmin.Dashboard.dismissActiveBackupPanel();
    }, 15000);
  };

  /**
   * Handle stop backup button click (or Dismiss when backup is complete)
   */
  backupridgeAdmin.Dashboard.handleStopBackup = function() {
    const stopBtn = document.getElementById('backupridge-stop-backup-btn');
    if (stopBtn && stopBtn.dataset.dismissMode === 'true') {
      backupridgeAdmin.Dashboard.dismissActiveBackupPanel();
      return;
    }

    if (backupridgeAdmin.Modal) {
      backupridgeAdmin.Modal.open('backupridge-stop-modal');
    }
  };

  /**
   * Handle stop backup confirmation (from modal)
   * On success, show failed/stopped state and refresh history without manual page refresh.
   */
  backupridgeAdmin.Dashboard.handleStopConfirm = function() {
    if (backupridgeAdmin.Modal) {
      backupridgeAdmin.Modal.close('backupridge-stop-modal');
    }

    const stopBtn = document.getElementById('backupridge-stop-backup-btn');
    if (stopBtn) {
      stopBtn.disabled = true;
      const textSpan = stopBtn.querySelector('.backupridge-btn__text');
      if (textSpan) {
        textSpan.textContent = t('stopping_ellipsis', 'Stopping...');
      }
    }

    backupridgeAdmin.Core.ajax('backupridge_stop_backup', {
      job_id: backupridgeAdmin.State.currentJobId
    }, function(response) {
      if (response.success) {
        backupridgeAdmin.Dashboard.stopPolling();

        if (response.data && response.data.status === 'aborted') {
          backupridgeAdmin.Dashboard.handleBackupComplete({
            status: 'aborted',
            error_message: response.data.error_message || 'Stopped by user.'
          });
        } else {
          if (backupridgeAdmin.Toast) {
            var i18nStop = (typeof backupridgeAdmin !== 'undefined' && backupridgeAdmin.i18n) ? backupridgeAdmin.i18n : {};
            var stopMsg = i18nStop.backupStoppedGuidance
              ? i18nStop.backupStoppedGuidance
              : 'Backup stopped. When you are ready, start a new backup or review Backup History below.';
            backupridgeAdmin.Toast.show('warning', stopMsg, 8000);
          }
          setTimeout(function() {
            backupridgeAdmin.Dashboard.dismissActiveBackupPanel();
          }, 2000);
        }
        backupridgeAdmin.State.currentJobId = null;
      }
    });
  };

  /**
   * Handle continue backup from failed alert (same job, from checkpoint).
   */
  backupridgeAdmin.Dashboard.handleContinueBackup = function() {
    if (!backupridgeAdmin.State.currentJobId) {
      return;
    }
    const continueBtn = document.getElementById('backupridge-continue-backup-btn');
    const retryBtn = document.getElementById('backupridge-retry-backup-btn');
    if (continueBtn) {
      continueBtn.disabled = true;
    }
    if (retryBtn) {
      retryBtn.disabled = true;
    }
    backupridgeAdmin.Core.ajax('backupridge_continue_backup', { job_id: backupridgeAdmin.State.currentJobId }, function(res) {
      if (res.success && res.data && res.data.job_id) {
        backupridgeAdmin.State.currentJobId = res.data.job_id;
        backupridgeAdmin.State.backupHandled = false;
        if (res.data.status === 'queued') {
          backupridgeAdmin.Dashboard.hideActiveBackupPanel();
          backupridgeAdmin.Dashboard.showBackupForm();
          backupridgeAdmin.Dashboard.loadBackupList(1);
          if (backupridgeAdmin.Toast) backupridgeAdmin.Toast.show('info', toastQueuedMessage(res.data.queue_position));
        } else {
          const failedAlert = document.getElementById('backupridge-failed-alert');
          if (failedAlert) {
            failedAlert.style.display = 'none';
          }
          const actionButtons = document.querySelector('.backupridge-active-backup__actions');
          if (actionButtons) {
            actionButtons.style.display = 'flex';
          }
          const cardTitle = document.querySelector('.backupridge-card--active-backup .backupridge-card__title');
          if (cardTitle) {
            cardTitle.textContent = t('backup_in_progress_title', 'Backup in Progress');
            cardTitle.classList.remove('backupridge-card__title--error');
          }
          const progressFill = document.querySelector('.backupridge-progress__fill');
          if (progressFill) {
            progressFill.parentElement.classList.remove('backupridge-progress--complete', 'backupridge-progress--error');
            progressFill.style.width = '0%';
          }
          const progressLabel = document.querySelector('.backupridge-progress__label');
          if (progressLabel) {
            progressLabel.textContent = '0%';
          }
          const phases = ['init', 'db', 'files', 'archive', 'upload', 'finalize'];
          phases.forEach(function(phase) {
            const segment = document.querySelector('.backupridge-phase-timeline__segment[data-phase="' + phase + '"]');
            const label = document.querySelector('.backupridge-phase-label[data-phase="' + phase + '"]');
            if (segment) {
              segment.classList.remove('is-completed', 'is-current');
              const fill = segment.querySelector('.backupridge-phase-timeline__fill');
              if (fill) {
                fill.style.width = '0%';
              }
            }
            if (label) {
              label.classList.remove('is-completed', 'is-current');
            }
          });
          backupridgeAdmin.Dashboard.setStartingState();
          backupridgeAdmin.Dashboard.startPolling();
          if (backupridgeAdmin.Toast) {
            backupridgeAdmin.Toast.show('info', t('continue_started', 'Continue started'));
          }
        }
      } else {
        if (continueBtn) {
          continueBtn.disabled = false;
        }
        if (retryBtn) {
          retryBtn.disabled = false;
        }
        if (backupridgeAdmin.Toast) {
          backupridgeAdmin.Toast.show('error', res.data && res.data.message || t('continue_failed', 'Continue failed'));
        }
      }
    }, { timeout: 120000 });
  };

  /**
   * Handle retry backup from failed alert (new job).
   */
  backupridgeAdmin.Dashboard.handleRetryBackup = function() {
    if (!backupridgeAdmin.State.currentJobId) {
      return;
    }
    const retryBtn = document.getElementById('backupridge-retry-backup-btn');
    if (retryBtn) {
      retryBtn.disabled = true;
    }
    const continueBtn = document.getElementById('backupridge-continue-backup-btn');
    if (continueBtn) {
      continueBtn.disabled = true;
    }
    backupridgeAdmin.Core.ajax('backupridge_retry_backup', { job_id: backupridgeAdmin.State.currentJobId }, function(res) {
      if (res.success && res.data && res.data.job_id) {
        backupridgeAdmin.State.currentJobId = res.data.job_id;
        backupridgeAdmin.State.backupHandled = false;
        if (res.data.status === 'queued') {
          backupridgeAdmin.Dashboard.hideActiveBackupPanel();
          backupridgeAdmin.Dashboard.showBackupForm();
          backupridgeAdmin.Dashboard.loadBackupList(1);
          if (backupridgeAdmin.Toast) backupridgeAdmin.Toast.show('info', toastQueuedMessage(res.data.queue_position));
        } else {
          // Hide failed alert.
          const failedAlert = document.getElementById('backupridge-failed-alert');
          if (failedAlert) {
            failedAlert.style.display = 'none';
          }
          // Show action buttons
          const actionButtons = document.querySelector('.backupridge-active-backup__actions');
          if (actionButtons) {
            actionButtons.style.display = 'flex';
          }
          // Reset card title
          const cardTitle = document.querySelector('.backupridge-card--active-backup .backupridge-card__title');
          if (cardTitle) {
            cardTitle.textContent = t('backup_in_progress_title', 'Backup in Progress');
            cardTitle.classList.remove('backupridge-card__title--error');
          }
          // Reset progress bar
          const progressFill = document.querySelector('.backupridge-progress__fill');
          if (progressFill) {
            progressFill.parentElement.classList.remove('backupridge-progress--complete', 'backupridge-progress--error');
            progressFill.style.width = '0%';
          }
          const progressLabel = document.querySelector('.backupridge-progress__label');
          if (progressLabel) {
            progressLabel.textContent = '0%';
          }
          // Reset phase timeline
          const phases = ['init', 'db', 'files', 'archive', 'upload', 'finalize'];
          phases.forEach(function(phase) {
            const segment = document.querySelector('.backupridge-phase-timeline__segment[data-phase="' + phase + '"]');
            const label = document.querySelector('.backupridge-phase-label[data-phase="' + phase + '"]');
            if (segment) {
              segment.classList.remove('is-completed', 'is-current');
              const fill = segment.querySelector('.backupridge-phase-timeline__fill');
              if (fill) {
                fill.style.width = '0%';
              }
            }
            if (label) {
              label.classList.remove('is-completed', 'is-current');
            }
          });
          backupridgeAdmin.Dashboard.setStartingState();
          backupridgeAdmin.Dashboard.startPolling();
          if (backupridgeAdmin.Toast) {
            backupridgeAdmin.Toast.show('info', t('retry_started', 'Retry started'));
          }
        }
      } else {
        if (retryBtn) {
          retryBtn.disabled = false;
        }
        if (continueBtn) {
          continueBtn.disabled = false;
        }
        if (backupridgeAdmin.Toast) {
          backupridgeAdmin.Toast.show('error', res.data && res.data.message || t('retry_failed', 'Retry failed'));
        }
      }
    }, { timeout: 120000 });
  };

  /**
   * Handle view log from failed alert
   */
  backupridgeAdmin.Dashboard.handleViewLogFromFailed = function() {
    if (!backupridgeAdmin.State.currentJobId) {
      return;
    }
    backupridgeAdmin.Dashboard.handleViewLog(backupridgeAdmin.State.currentJobId);
  };

  /**
   * Dismiss active backup panel
   */
  backupridgeAdmin.Dashboard.dismissActiveBackupPanel = function() {
    if (backupridgeAdmin.State.autoDismissTimer) {
      clearTimeout(backupridgeAdmin.State.autoDismissTimer);
      backupridgeAdmin.State.autoDismissTimer = null;
    }
    if (backupridgeAdmin.State.completionStatusBarTimer) {
      clearTimeout(backupridgeAdmin.State.completionStatusBarTimer);
      backupridgeAdmin.State.completionStatusBarTimer = null;
    }
    this.stopPolling();
    const panel = document.getElementById('backupridge-active-backup-panel');
    const formCard = document.querySelector('.backupridge-card--backup-now');
    const stopBtn = document.getElementById('backupridge-stop-backup-btn');

    if (stopBtn) {
      stopBtn.dataset.dismissMode = '';
    }
    backupridgeAdmin.State.backupHandled = false;
    backupridgeAdmin.State.currentJobId = null;

    // stopPolling() above already called hideRunningStatus() which shows the status bar.

    // Hide overlay
    const overlay = document.getElementById('backupridge-form-overlay');
    if (overlay) {
      overlay.style.display = 'none';
      overlay.setAttribute('aria-hidden', 'true');
    }

    if (panel) {
      panel.style.transition = 'opacity 0.3s ease, transform 0.3s ease';
      panel.style.opacity = '0';
      panel.style.transform = 'translateY(-20px)';
      
      setTimeout(function() {
        panel.style.display = 'none';
      }, 300);
    }

    // Show form again
    if (formCard) {
      formCard.style.display = 'block';
      formCard.style.opacity = '0';
      formCard.style.transform = 'translateY(20px)';
      formCard.style.maxHeight = 'none';
      formCard.style.overflow = 'visible';
      formCard.style.marginBottom = '';
      
      setTimeout(function() {
        formCard.style.transition = 'opacity 0.3s ease, transform 0.3s ease';
        formCard.style.opacity = '1';
        formCard.style.transform = 'translateY(0)';
      }, 50);
    }

    // Final refresh of backup history table so the user sees the latest state
    this.loadBackupList(1);
    this.updateStatusBar();
  };

  /**
   * Handle View Log button click
   */
  backupridgeAdmin.Dashboard.handleViewLog = function(jobId) {
    this.currentLogJobId = jobId;
    const modal = document.getElementById('backupridge-log-modal');
    const title = document.getElementById('backupridge-log-modal-title');
    const content = document.getElementById('backupridge-log-modal-content');
    
    if (!modal || !title || !content) return;

    // Update title
    title.textContent = formatWithString(t('backup_log_modal_title', 'Backup Log: %s'), jobId);

    // Show loading state
    content.innerHTML = '<div class="backupridge-empty-state backupridge-empty-state--compact"><span class="backupridge-empty-state__icon dashicons dashicons-list-view" aria-hidden="true"></span><p class="backupridge-empty-state__description">' + t('loadingLog', 'Loading log...') + '</p></div>';

    // Open modal
    if (backupridgeAdmin.Modal) {
      backupridgeAdmin.Modal.open('backupridge-log-modal');
    }

    // Load log content
    backupridgeAdmin.Core.ajax('backupridge_get_log', { job_id: jobId }, function(res) {
      var i18n = (typeof backupridgeAdmin !== 'undefined' && backupridgeAdmin.i18n) ? backupridgeAdmin.i18n : {};
      var failMsg = i18n.failedToLoadLog || 'Failed to load log.';
      var emptyMsg = i18n.backupLogEmpty || 'No log lines found for this backup.';
      var reloadHint = i18n.logLoadReloadHint || 'Reload this page and try again if you were logged out during restore.';
      if (res && res.success && res.data && Object.prototype.hasOwnProperty.call(res.data, 'log')) {
        var logText = res.data.log;
        if (typeof logText === 'string' && logText.length > 0) {
          backupridgeAdmin.Dashboard.renderLogModal(logText);
        } else {
          content.innerHTML = '<div class="backupridge-empty-state backupridge-empty-state--compact"><span class="backupridge-empty-state__icon dashicons dashicons-list-view" aria-hidden="true"></span><p class="backupridge-empty-state__description">' + emptyMsg + '</p><p class="backupridge-text-secondary backupridge-text-small backupridge-mt-sm backupridge-mb-0">' + reloadHint + '</p></div>';
        }
      } else {
        var errExtra = (res && res.data && res.data.message) ? (' ' + String(res.data.message)) : '';
        content.innerHTML = '<div class="backupridge-empty-state backupridge-empty-state--compact"><span class="backupridge-empty-state__icon dashicons dashicons-warning" aria-hidden="true"></span><p class="backupridge-empty-state__description">' + failMsg + errExtra + '</p><p class="backupridge-text-secondary backupridge-text-small backupridge-mt-sm backupridge-mb-0">' + reloadHint + '</p></div>';
      }
    });
  };

  /**
   * Render log entries in modal
   */
  backupridgeAdmin.Dashboard.renderLogModal = function(logContent) {
    const content = document.getElementById('backupridge-log-modal-content');
    if (!content) return;

    // Parse log content (raw string from backend)
    const lines = logContent.split('\n').filter(function(line) { return line.trim(); });
    const entries = [];

    lines.forEach(function(line) {
      // Parse format: [timestamp] [level] message
      const match = line.match(/^\[([^\]]+)\]\s*\[([^\]]+)\]\s*(.*)$/);
      if (match) {
        entries.push({
          timestamp: match[1],
          level: match[2],
          message: match[3]
        });
      } else {
        // Fallback: treat as INFO
        entries.push({
          timestamp: new Date().toISOString(),
          level: 'INFO',
          message: line
        });
      }
    });

    // Store entries for filtering
    this.logEntries = entries;
    this.filterLogEntries();
  };

  /**
   * Log modal entries after level + search filter (shared by list + copy).
   *
   * @return {Array<Object>} Filtered entries.
   */
  backupridgeAdmin.Dashboard.getLogModalFilteredEntries = function() {
    if (!this.logEntries || !this.logEntries.length) {
      return [];
    }
    const levelFilter = document.getElementById('backupridge-log-modal-level-filter');
    const searchInput = document.getElementById('backupridge-log-modal-search');
    const level = levelFilter ? levelFilter.value : '';
    const search = searchInput ? searchInput.value.toLowerCase() : '';
    return this.logEntries.filter(function(entry) {
      if (level && entry.level !== level) {
        return false;
      }
      if (search && !entry.message.toLowerCase().includes(search)) {
        return false;
      }
      return true;
    });
  };

  /**
   * Copy filtered log lines from the backup log modal to the clipboard (UX 1.6.5).
   */
  backupridgeAdmin.Dashboard.handleLogModalCopy = function() {
    const filtered = this.getLogModalFilteredEntries();
    const i18n = (typeof backupridgeAdmin !== 'undefined' && backupridgeAdmin.i18n) ? backupridgeAdmin.i18n : {};
    const msgOk = i18n.logCopiedToClipboard || 'Log copied to clipboard.';
    const msgEmpty = i18n.logCopyNothingToCopy || 'No log lines to copy. Load a log or adjust your filters.';
    const msgFail = i18n.logCopyFailed || 'Could not copy to clipboard.';
    if (!filtered.length) {
      if (backupridgeAdmin.Toast) {
        backupridgeAdmin.Toast.show('warning', msgEmpty, 5000);
      }
      return;
    }
    if (!navigator.clipboard || typeof navigator.clipboard.writeText !== 'function') {
      if (backupridgeAdmin.Toast) {
        backupridgeAdmin.Toast.show('error', msgFail, 6000);
      }
      return;
    }
    const text = filtered.map(function(entry) {
      return '[' + entry.timestamp + '] [' + entry.level + '] ' + entry.message;
    }).join('\n');
    const copyBtn = document.getElementById('backupridge-log-modal-copy');
    navigator.clipboard.writeText(text).then(function() {
      if (backupridgeAdmin.Toast) {
        backupridgeAdmin.Toast.show('success', msgOk, 4000);
      }
      if (copyBtn) {
        const textSpan = copyBtn.querySelector('.backupridge-btn__text');
        if (textSpan) {
          const prev = textSpan.textContent;
          textSpan.textContent = i18n.copied || t('copied', 'Copied!');
          setTimeout(function() {
            textSpan.textContent = prev;
          }, 1500);
        }
      }
    }).catch(function() {
      if (backupridgeAdmin.Toast) {
        backupridgeAdmin.Toast.show('error', msgFail, 6000);
      }
    });
  };

  /**
   * Filter log entries based on level filter and search
   */
  backupridgeAdmin.Dashboard.filterLogEntries = function() {
    const content = document.getElementById('backupridge-log-modal-content');
    
    if (!content || !this.logEntries) return;

    const filtered = this.getLogModalFilteredEntries();

    // Render filtered entries
    if (filtered.length === 0) {
      content.innerHTML = '<div class="backupridge-empty-state backupridge-empty-state--compact"><span class="backupridge-empty-state__icon dashicons dashicons-search" aria-hidden="true"></span><p class="backupridge-empty-state__description">' + t('noLogEntriesMatch', 'No log entries match the filter.') + '</p></div>';
      return;
    }

    let html = '<div class="backupridge-log-entries">';
    filtered.forEach(function(entry, index) {
      const time = entry.timestamp ? new Date(entry.timestamp).toLocaleTimeString() : '';
      const level = entry.level || 'INFO';
      const message = entry.message || '';
      const levelClass = domSanitizeLogLevel(level);

      html += '<div class="backupridge-log-entry">';
      html += '<span class="backupridge-log-entry__line">' + (index + 1) + '</span>';
      html += '<span class="backupridge-log-entry__time">[' + domEscapeHtml(time) + ']</span> ';
      html += '<span class="backupridge-log-entry__level backupridge-log-entry__level--' + levelClass + '">[' + domEscapeHtml(level) + ']</span> ';
      html += '<span class="backupridge-log-entry__message">' + domEscapeHtml(message) + '</span>';
      html += '</div>';
    });
    html += '</div>';
    content.innerHTML = html;
  };

  /**
   * Handle log download
   */
  backupridgeAdmin.Dashboard.handleLogDownload = function() {
    if (!this.currentLogJobId) return;
    var base = backupridgeAdmin.ajaxUrl;
    var sep = base.indexOf('?') >= 0 ? '&' : '?';
    var url = base + sep + 'action=backupridge_get_log&job_id=' + encodeURIComponent(this.currentLogJobId) + '&download=1&security=' + (backupridgeAdmin && backupridgeAdmin.nonce ? encodeURIComponent(backupridgeAdmin.nonce) : '');
    window.open(url, '_blank', 'noopener,noreferrer');
  };

  /**
   * Handle per-page change
   */
  backupridgeAdmin.Dashboard.handlePerPageChange = function(e) {
    const perPage = parseInt(e.target.value, 10);
    if (perPage && perPage !== this.pagination.perPage) {
      this.pagination.perPage = perPage;
      this.pagination.page = 1; // Reset to first page
      this.loadBackupList(1);
      this.saveListPreferences();
    }
  };

  /**
   * Toggle filter panel visibility with smooth animation
   */
  backupridgeAdmin.Dashboard.toggleFilterPanel = function() {
    const panel = document.getElementById('backupridge-filter-panel');
    const button = document.getElementById('backupridge-filter-backups-btn');
    if (!panel || !button) return;

    const isExpanded = button.getAttribute('aria-expanded') === 'true';
    
    if (isExpanded) {
      // Collapse panel
      panel.setAttribute('aria-hidden', 'true');
      button.setAttribute('aria-expanded', 'false');
      panel.style.maxHeight = '0';
      panel.style.opacity = '0';
      setTimeout(function() {
        panel.style.overflow = 'hidden';
      }, 300);
    } else {
      // Expand panel
      panel.setAttribute('aria-hidden', 'false');
      button.setAttribute('aria-expanded', 'true');
      panel.style.overflow = 'hidden';
      // Set max-height to actual content height for smooth animation
      const content = panel.querySelector('.backupridge-filter-panel__content');
      if (content) {
        panel.style.maxHeight = content.scrollHeight + 'px';
      } else {
        panel.style.maxHeight = '500px'; // Fallback
      }
      panel.style.opacity = '1';
      // Allow scrolling after animation
      setTimeout(function() {
        panel.style.overflow = '';
      }, 300);
    }
  };

  /**
   * Apply filters
   */
  backupridgeAdmin.Dashboard.applyFilters = function() {
    const statusCheckboxes = document.querySelectorAll('input[name="filter_status[]"]:checked');
    const dateFrom = document.getElementById('backupridge-filter-date-from');
    const dateTo = document.getElementById('backupridge-filter-date-to');
    const componentCheckboxes = document.querySelectorAll('input[name="filter_components[]"]:checked');
    const storageSelect = document.getElementById('backupridge-filter-storage');
    const showFileless = document.getElementById('backupridge-filter-show-fileless');

    this.filters.status = Array.from(statusCheckboxes).map(function(cb) { return cb.value; });
    this.filters.date_from = dateFrom ? dateFrom.value : '';
    this.filters.date_to = dateTo ? dateTo.value : '';
    this.filters.components = Array.from(componentCheckboxes).map(function(cb) { return cb.value; });
    this.filters.storage = storageSelect ? storageSelect.value : '';
    this.filters.show_fileless = showFileless ? showFileless.checked : false;

    // Reset to page 1 and reload
    this.pagination.page = 1;
    this.loadBackupList(1);
    this.saveListPreferences();
    this.updateFilterButtonState();
  };

  /**
   * Check if any filters are currently active
   */
  backupridgeAdmin.Dashboard.hasActiveFilters = function() {
    // Check if status filters are not all selected (default is all selected)
    const statusCheckboxes = document.querySelectorAll('input[name="filter_status[]"]');
    const allStatusChecked = Array.from(statusCheckboxes).every(function(cb) { return cb.checked; });
    if (!allStatusChecked) return true;

    // Check date filters
    const dateFrom = document.getElementById('backupridge-filter-date-from');
    const dateTo = document.getElementById('backupridge-filter-date-to');
    if (dateFrom && dateFrom.value) return true;
    if (dateTo && dateTo.value) return true;

    // Check component filters
    const componentCheckboxes = document.querySelectorAll('input[name="filter_components[]"]:checked');
    if (componentCheckboxes.length > 0) return true;

    // Check storage filter
    const storageSelect = document.getElementById('backupridge-filter-storage');
    if (storageSelect && storageSelect.value) return true;

    // Check show-fileless filter (default is off)
    const showFileless = document.getElementById('backupridge-filter-show-fileless');
    if (showFileless && showFileless.checked) return true;

    return false;
  };

  /**
   * Clear filters
   */
  backupridgeAdmin.Dashboard.clearFilters = function() {
    // Reset filter state
    this.filters = {
      status: [],
      date_from: '',
      date_to: '',
      components: [],
      storage: '',
      show_fileless: false
    };

    // Reset filter UI
    document.querySelectorAll('input[name="filter_status[]"]').forEach(function(cb) {
      cb.checked = true;
    });
    document.querySelectorAll('input[name="filter_components[]"]').forEach(function(cb) {
      cb.checked = false;
    });
    const dateFrom = document.getElementById('backupridge-filter-date-from');
    const dateTo = document.getElementById('backupridge-filter-date-to');
    const storageSelect = document.getElementById('backupridge-filter-storage');
    const showFileless = document.getElementById('backupridge-filter-show-fileless');
    if (dateFrom) dateFrom.value = '';
    if (dateTo) dateTo.value = '';
    if (storageSelect) storageSelect.value = '';
    if (showFileless) showFileless.checked = false;

    // Reset to page 1 and reload
    this.pagination.page = 1;
    this.loadBackupList(1);
    this.saveListPreferences();
    this.updateFilterButtonState();
  };

  backupridgeAdmin.Dashboard.countActiveFilters = function() {
    var count = 0;
    var statusCheckboxes = document.querySelectorAll('input[name="filter_status[]"]');
    if (statusCheckboxes.length && !Array.from(statusCheckboxes).every(function(cb) { return cb.checked; })) {
      count += 1;
    }
    var dateFrom = document.getElementById('backupridge-filter-date-from');
    var dateTo = document.getElementById('backupridge-filter-date-to');
    if ((dateFrom && dateFrom.value) || (dateTo && dateTo.value)) {
      count += 1;
    }
    var componentCheckboxes = document.querySelectorAll('input[name="filter_components[]"]:checked');
    if (componentCheckboxes.length > 0) {
      count += 1;
    }
    var storageSelect = document.getElementById('backupridge-filter-storage');
    if (storageSelect && storageSelect.value) {
      count += 1;
    }
    var showFileless = document.getElementById('backupridge-filter-show-fileless');
    if (showFileless && showFileless.checked) {
      count += 1;
    }
    return count;
  };

  backupridgeAdmin.Dashboard.updateFilterButtonState = function() {
    var badge = document.getElementById('backupridge-filter-active-count');
    if (!badge) {
      return;
    }
    var count = this.countActiveFilters();
    if (count > 0) {
      badge.style.display = '';
      badge.textContent = String(count);
    } else {
      badge.style.display = 'none';
      badge.textContent = '';
    }
  };

  /**
   * Handle sort column click
   */
  backupridgeAdmin.Dashboard.handleSortClick = function(header) {
    const column = header.dataset.sort;
    if (!column) return;

    // Toggle direction if same column, otherwise default to desc
    if (this.sort.column === column) {
      this.sort.direction = this.sort.direction === 'asc' ? 'desc' : 'asc';
    } else {
      this.sort.column = column;
      this.sort.direction = 'desc';
    }

    // Reload list and persist
    this.loadBackupList(this.pagination.page);
    this.saveListPreferences();
  };

  /**
   * Update sort indicators
   */
  backupridgeAdmin.Dashboard.updateSortIndicators = function() {
    const headers = document.querySelectorAll('.backupridge-table--history th.backupridge-sortable');
    headers.forEach(function(header) {
      const indicator = header.querySelector('.backupridge-sort-indicator');
      const column = header.dataset.sort;

      if (column === backupridgeAdmin.Dashboard.sort.column) {
        header.setAttribute('aria-sort', backupridgeAdmin.Dashboard.sort.direction === 'asc' ? 'ascending' : 'descending');
        if (indicator) indicator.textContent = backupridgeAdmin.Dashboard.sort.direction === 'asc' ? ' ↑' : ' ↓';
        header.classList.add('is-sorted');
      } else {
        header.setAttribute('aria-sort', 'none');
        if (indicator) indicator.textContent = '';
        header.classList.remove('is-sorted');
      }
    });
  };

  /**
   * Current delete modal job ID
   */
  backupridgeAdmin.Dashboard.currentDeleteJobId = null;

  /**
   * Show delete confirmation modal
   */
  backupridgeAdmin.Dashboard.showDeleteModal = function(jobId, row) {
    this.currentDeleteJobId = jobId;
    var modal = document.getElementById('backupridge-delete-modal');
    var message = document.getElementById('backupridge-delete-modal-message');
    var container = document.getElementById('backupridge-delete-locations');
    var selectActions = document.getElementById('backupridge-delete-select-actions');

    if (!modal || !container) return;

    var nameCell = row.querySelector('.backupridge-backup-name');
    var backupName = nameCell ? nameCell.textContent.trim() : jobId;

    if (message) {
      message.textContent = formatWithString(t('delete_confirm_message', 'Are you sure you want to delete: %s?'), backupName);
    }

    var storageList = [];
    try {
      storageList = JSON.parse(row.dataset.storage || '["local"]');
    } catch (e) {
      storageList = ['local'];
    }

    var sizeCell = row.querySelector('td:nth-child(7)');
    var sizeText = sizeCell ? sizeCell.textContent.trim().split('\n')[0] : '';

    container.innerHTML = '';
    var checkboxCount = storageList.length;

    for (var i = 0; i < checkboxCount; i++) {
      var dest = storageList[i];
      var isLocal = (dest === 'local');
      var label = document.createElement('label');
      label.className = 'backupridge-checkbox';

      var input = document.createElement('input');
      input.type = 'checkbox';
      input.dataset.destination = dest;
      input.checked = isLocal;

      var span = document.createElement('span');
      if (isLocal) {
        span.textContent = sizeText ? formatWithString(t('delete_local_storage_label', 'Local (%s)'), sizeText) : t('storage_type_local', 'Local');
      } else {
        var providerName = dest;
        if (typeof backupridgeAdmin !== 'undefined' && backupridgeAdmin.settings && backupridgeAdmin.settings.storage_providers && backupridgeAdmin.settings.storage_providers[dest] && backupridgeAdmin.settings.storage_providers[dest].name) {
          providerName = backupridgeAdmin.settings.storage_providers[dest].name;
        }
        span.textContent = providerName;
      }

      label.appendChild(input);
      label.appendChild(span);
      container.appendChild(label);
    }

    if (selectActions) {
      selectActions.style.display = checkboxCount > 1 ? '' : 'none';
    }

    if (backupridgeAdmin.Modal) {
      backupridgeAdmin.Modal.open('backupridge-delete-modal');
    }
  };

  /**
   * Set all delete-modal checkboxes to a given state.
   */
  backupridgeAdmin.Dashboard.setAllDeleteCheckboxes = function(checked) {
    var container = document.getElementById('backupridge-delete-locations');
    if (!container) return;
    var boxes = container.querySelectorAll('input[type="checkbox"]');
    for (var i = 0; i < boxes.length; i++) {
      boxes[i].checked = checked;
    }
  };

  /**
   * Handle delete confirmation
   */
  backupridgeAdmin.Dashboard.handleDeleteConfirm = function() {
    var jobId = this.currentDeleteJobId;
    if (!jobId) return;

    var container = document.getElementById('backupridge-delete-locations');
    var boxes = container ? container.querySelectorAll('input[type="checkbox"]') : [];
    var deleteLocal = false;
    var deleteRemote = false;
    for (var i = 0; i < boxes.length; i++) {
      if (!boxes[i].checked) continue;
      if (boxes[i].dataset.destination === 'local') {
        deleteLocal = true;
      } else {
        deleteRemote = true;
      }
    }

    // Close modal
    if (backupridgeAdmin.Modal) {
      backupridgeAdmin.Modal.close('backupridge-delete-modal');
    }

    // Perform delete. On a baseline-dependency block (#343) or a pin block (#421) re-prompt
    // and retry with explicit confirmation.
    var doDelete = function(confirmBaseline, confirmPinned) {
      var payload = { job_id: jobId, delete_local: deleteLocal, delete_remote: deleteRemote };
      if (confirmBaseline) { payload.confirm_delete_baseline = '1'; }
      if (confirmPinned) { payload.confirm_delete_pinned = '1'; }
      backupridgeAdmin.Core.ajax('backupridge_delete_backup', payload, function(res) {
        if (res.success) {
          if (backupridgeAdmin.Toast) backupridgeAdmin.Toast.show('success', res.data && res.data.message || t('backup_deleted_toast', 'Backup deleted.'));
          backupridgeAdmin.Dashboard.loadBackupList(backupridgeAdmin.Dashboard.pagination.page);
          backupridgeAdmin.Dashboard.updateStatusBar();
          return;
        }
        var data = res.data || {};
        var errs = data.errors || {};
        if (errs.error_code === 'baseline_has_dependents' && !confirmBaseline) {
          var msg = (data.message || t('delete_baseline_dependents', 'This full backup is a baseline for other differential backups.')) +
            '\n\n' + t('delete_baseline_confirm', 'Delete it anyway? Those differential backups will no longer be restorable.');
          if (window.confirm(msg)) { doDelete(true, confirmPinned); }
          return;
        }
        if (errs.error_code === 'backup_pinned' && !confirmPinned) {
          var pinnedMsg = data.message || t('delete_pinned_confirm', 'This backup is pinned (kept forever). Delete it anyway?');
          if (window.confirm(pinnedMsg)) { doDelete(confirmBaseline, true); }
          return;
        }
        if (backupridgeAdmin.Toast) backupridgeAdmin.Toast.show('error', data.message || t('delete_failed_toast', 'Delete failed.'));
      });
    };
    doDelete(false, false);
  };

  /**
   * Current restore job ID (for modal and polling)
   */
  backupridgeAdmin.Dashboard.currentRestoreJobId = null;
  backupridgeAdmin.Dashboard.currentRestoreCompletionJobId = null;
  backupridgeAdmin.Dashboard.restorePollInterval = null;
  backupridgeAdmin.Dashboard.currentRestoreUploadPath = null;
  backupridgeAdmin.Dashboard.currentRestoreAvailability = null;
  /** Jobs list when Quick Restore is used (for dropdown selection). */
  backupridgeAdmin.Dashboard.quickRestoreJobList = [];

  /** @type {{ lastKey: string, lastChangeMs: number, warned120: boolean, warned300: boolean }|null} */
  backupridgeAdmin.Dashboard.restoreStuckState = null;

  /** @type {Array<{ value: string, label: string }>} */
  backupridgeAdmin.Dashboard.restoreCompletionComponents = [];

  /**
   * Check heartbeat age when polling the static JSON without WordPress.
   *
   * @param {Object} status Restore status file contents.
   * @param {number} nowMs Current time on the status server (ms).
   * @param {number} warningSeconds Age at which to show the warning.
   * @param {number} opaqueWarningSeconds Age during work with no progress callback.
   * @return {boolean} Whether a running restore has a stale heartbeat.
   */
  backupridgeAdmin.Dashboard.isRestoreHeartbeatStale = function(status, nowMs, warningSeconds, opaqueWarningSeconds) {
    var threshold = status.heartbeat_expected === false ? opaqueWarningSeconds : warningSeconds;
    return Boolean(status.phase) && status.phase !== 'complete' && status.phase !== 'failed' && !status.db_restore_id &&
      Number.isInteger(status.heartbeat_at) && threshold > 0 &&
      nowMs - status.heartbeat_at * 1000 >= threshold * 1000;
  };

  /**
   * Compute stuck-restore hint HTML and next stuck-tracking state (for tests and UI).
   *
   * @param {string} phase Restore phase.
   * @param {number|undefined} progress Progress 0–100.
   * @param {{ lastKey: string, lastChangeMs: number, warned120: boolean, warned300: boolean }|null} prev Previous state.
   * @param {number} nowMs Current time (ms).
   * @return {{ state: { lastKey: string, lastChangeMs: number, warned120: boolean, warned300: boolean }, html: string }}
   */
  backupridgeAdmin.Dashboard.computeRestoreStuckState = function(phase, progress, prev, nowMs) {
    var key = String(phase) + '\0' + String(typeof progress === 'number' ? progress : '');
    var next = {
      lastKey: key,
      lastChangeMs: (prev && prev.lastKey === key) ? prev.lastChangeMs : nowMs,
      warned120: (prev && prev.lastKey === key) ? prev.warned120 : false,
      warned300: (prev && prev.lastKey === key) ? prev.warned300 : false
    };
    var i18n = (typeof backupridgeAdmin !== 'undefined' && backupridgeAdmin.i18n) ? backupridgeAdmin.i18n : {};
    var slow = i18n.restoreStuckSlow || 'Restore is taking longer than expected. It may still be running.';
    var logHint = i18n.restoreStuckLog || '';
    if (phase === 'complete' || phase === 'failed') {
      return { state: next, html: '' };
    }
    var idle = nowMs - next.lastChangeMs;
    var parts = [];
    if (idle >= 300000 && !next.warned300) {
      next.warned300 = true;
      if (!next.warned120) {
        next.warned120 = true;
        parts.push(slow);
      }
      if (logHint) {
        parts.push(logHint);
      }
    } else if (idle >= 120000 && !next.warned120) {
      next.warned120 = true;
      parts.push(slow);
    }
    return { state: next, html: parts.join(' ') };
  };

  /**
   * Reset restore modal progress/completion UI when opening the modal.
   *
   * @return {void}
   */
  backupridgeAdmin.Dashboard.resetRestoreModalLayout = function() {
    var modal = document.getElementById('backupridge-restore-modal');
    if (!modal) {
      return;
    }
    var interactive = document.getElementById('backupridge-restore-interactive-fields');
    if (interactive) {
      interactive.style.display = '';
    }
    var prog = document.getElementById('backupridge-restore-progress-section');
    if (prog) {
      prog.style.display = 'none';
      prog.setAttribute('hidden', '');
    }
    var comp = document.getElementById('backupridge-restore-completion-summary');
    if (comp) {
      comp.style.display = 'none';
      comp.setAttribute('hidden', '');
      comp.classList.remove('backupridge-restore-completion-summary--warnings');
    }
    var stuck = document.getElementById('backupridge-restore-stuck-hint');
    if (stuck) {
      stuck.style.display = 'none';
      stuck.textContent = '';
    }
    var fill = document.getElementById('backupridge-restore-progress-fill');
    var label = document.getElementById('backupridge-restore-progress-label');
    var bar = document.getElementById('backupridge-restore-progress');
    if (fill) {
      fill.style.width = '0%';
    }
    if (label) {
      label.textContent = '0%';
    }
    if (bar) {
      bar.classList.remove('backupridge-progress--complete', 'backupridge-progress--error', 'backupridge-progress--low');
      bar.setAttribute('aria-valuenow', '0');
    }
    modal.querySelectorAll('.backupridge-restore-phase-timeline .backupridge-phase-timeline__segment').forEach(function(seg) {
      seg.classList.remove('is-current', 'is-completed', 'is-failed');
    });
    modal.querySelectorAll('.backupridge-restore-phase-labels .backupridge-phase-label').forEach(function(lab) {
      lab.classList.remove('is-current', 'is-completed', 'is-failed');
    });
    var startBtn = document.getElementById('backupridge-restore-start-btn');
    var cancelBtn = document.getElementById('backupridge-restore-modal-cancel');
    if (startBtn) {
      startBtn.style.display = '';
    }
    if (cancelBtn) {
      var c = (backupridgeAdmin.i18n && backupridgeAdmin.i18n.cancel) ? backupridgeAdmin.i18n.cancel : 'Cancel';
      cancelBtn.textContent = c;
    }
    this.restoreStuckState = null;
    var preSnapReset = document.getElementById('backupridge-restore-pre-snapshot');
    if (preSnapReset) {
      preSnapReset.checked = false;
    }
    var preNoteReset = document.getElementById('backupridge-restore-completion-pre-snapshot-note');
    if (preNoteReset) {
      preNoteReset.textContent = '';
      preNoteReset.style.display = 'none';
      preNoteReset.setAttribute('hidden', '');
    }
    var dbLoginHintReset = document.getElementById('backupridge-restore-db-login-hint');
    if (dbLoginHintReset) {
      dbLoginHintReset.style.display = 'none';
      dbLoginHintReset.setAttribute('hidden', '');
    }
    var incWarnReset = document.getElementById('backupridge-restore-incremental-warning');
    if (incWarnReset) {
      incWarnReset.style.display = 'none';
      incWarnReset.setAttribute('hidden', '');
    }
    var incAckReset = document.getElementById('backupridge-restore-incremental-ack');
    if (incAckReset) {
      incAckReset.checked = false;
    }
  };

  /**
   * Show or hide the notice about re-login after a database restore.
   *
   * @return {void}
   */
  backupridgeAdmin.Dashboard.syncRestoreDbLoginHint = function() {
    var db = document.getElementById('backupridge-restore-database');
    var hint = document.getElementById('backupridge-restore-db-login-hint');
    if (!hint) {
      return;
    }
    var show = db && !db.disabled && db.checked;
    if (show) {
      hint.style.display = '';
      hint.removeAttribute('hidden');
    } else {
      hint.style.display = 'none';
      hint.setAttribute('hidden', '');
    }
  };

  /**
   * Map server restore phase to timeline step index 0–4.
   *
   * @param {string} phase Phase name.
   * @return {number} Step index.
   */
  backupridgeAdmin.Dashboard.mapRestorePhaseToStep = function(phase) {
    if (phase === 'safety' || phase === 'starting') {
      return 0;
    }
    if (phase === 'extract' || phase === 'download' || phase === 'validating') {
      return 1;
    }
    if (phase === 'db') {
      return 2;
    }
    if (phase === 'search_replace') {
      return 3;
    }
    if (phase === 'complete') {
      return 4;
    }
    return 0;
  };

  /**
   * Update restore phase timeline segments and labels.
   *
   * @param {HTMLElement} modal Restore modal element.
   * @param {string} phase Current phase.
   * @param {string} lastPhase Last working phase when the restore failed.
   * @return {void}
   */
  backupridgeAdmin.Dashboard.updateRestorePhaseTimeline = function(modal, phase, lastPhase) {
    var step = this.mapRestorePhaseToStep(phase === 'failed' ? lastPhase : phase);
    for (var i = 0; i < 5; i++) {
      var seg = modal.querySelector('.backupridge-restore-phase-timeline [data-restore-step="' + i + '"]');
      var lab = modal.querySelector('.backupridge-restore-phase-labels [data-restore-step="' + i + '"]');
      [seg, lab].forEach(function(el) {
        if (!el) return;
        el.classList.toggle('is-completed', phase === 'complete' || i < step);
        el.classList.toggle('is-current', i === step && phase !== 'failed' && phase !== 'complete');
        el.classList.toggle('is-failed', i === step && phase === 'failed');
      });
    }
  };

  /**
   * Run one old->new URL search-replace pair via the existing backupridge_search_replace
   * endpoint (#718). Must use Core.ajax (sends backupridgeAdmin.nonce as "security") --
   * the migration.js-local ajax() helper sends a different nonce action and would fail
   * this handler's verification.
   *
   * @param {string} oldUrl
   * @param {string} newUrl
   * @param {function(object): void} callback
   * @return {void}
   */
  backupridgeAdmin.Dashboard.runSearchReplacePair = function(oldUrl, newUrl, callback) {
    backupridgeAdmin.Core.ajax('backupridge_search_replace', { old_url: oldUrl, new_url: newUrl }, callback);
  };

  /**
   * Show/hide the post-restore "unreliable URL detection" notice (#718). This is an
   * informational nudge, not a one-click actioner: the old/new URLs are a best-effort
   * guess (no manifest was available), so the button prefills the ad-hoc URL Search &
   * Replace card for the user to review/confirm rather than firing the AJAX call itself.
   *
   * @param {?{old_site_url: string, new_site_url: string, old_home_url: string, new_home_url: string}} mismatch
   * @return {void}
   */
  backupridgeAdmin.Dashboard.showRestoreUrlMismatchPrompt = function(mismatch) {
    var el = document.getElementById('backupridge-restore-url-mismatch');
    if (!el) {
      return;
    }
    if (!mismatch) {
      el.style.display = 'none';
      el.setAttribute('hidden', '');
      return;
    }
    el.dataset.oldSiteUrl = mismatch.old_site_url || '';
    el.dataset.newSiteUrl = mismatch.new_site_url || '';
    var textEl = document.getElementById('backupridge-restore-url-mismatch-text');
    if (textEl) {
      var tmpl = t('restoreUrlMismatchPrompt', "We couldn't confirm this backup's original URL. If it came from %1$s, replace it with %2$s below.");
      textEl.textContent = formatWithTwoStrings(tmpl, mismatch.old_site_url || '?', mismatch.new_site_url || '?');
    }
    el.style.display = '';
    el.removeAttribute('hidden');
  };

  /**
   * Show post-restore completion summary (success or warnings).
   *
   * @param {object} self Dashboard instance.
   * @param {string} jobId Job id for log viewer.
   * @param {Array<string>} warnings Server warning strings.
   * @param {boolean} hasWarnings Whether warnings should be shown.
   * @return {void}
   */
  backupridgeAdmin.Dashboard.showRestoreCompletionPanel = function(self, jobId, warnings, hasWarnings, preRestoreSnapshotCreated, searchReplaceMismatch) {
    var interactive = document.getElementById('backupridge-restore-interactive-fields');
    var progSec = document.getElementById('backupridge-restore-progress-section');
    var statusMsg = document.getElementById('backupridge-restore-status-message');
    var summary = document.getElementById('backupridge-restore-completion-summary');
    if (!summary) {
      return;
    }
    if (interactive) {
      interactive.style.display = 'none';
    }
    if (progSec) {
      progSec.style.display = 'none';
      progSec.setAttribute('hidden', '');
    }
    if (statusMsg) {
      statusMsg.style.display = 'none';
    }
    summary.style.display = '';
    summary.removeAttribute('hidden');
    var i18n = (typeof backupridgeAdmin !== 'undefined' && backupridgeAdmin.i18n) ? backupridgeAdmin.i18n : {};
    var heading = document.getElementById('backupridge-restore-completion-heading');
    var icon = document.getElementById('backupridge-restore-completion-icon');
    if (hasWarnings) {
      summary.classList.add('backupridge-restore-completion-summary--warnings');
      if (heading) {
        heading.textContent = i18n.restoreCompletedWithWarnings || 'Completed with warnings';
      }
      if (icon) {
        icon.classList.remove('dashicons-yes-alt');
        icon.classList.add('dashicons-warning');
      }
    } else {
      summary.classList.remove('backupridge-restore-completion-summary--warnings');
      if (heading) {
        heading.textContent = i18n.restoreCompletedSuccess || 'Restore completed successfully';
      }
      if (icon) {
        icon.classList.remove('dashicons-warning');
        icon.classList.add('dashicons-yes-alt');
      }
    }
    var list = document.getElementById('backupridge-restore-completion-components-list');
    if (list) {
      list.innerHTML = '';
      (self.restoreCompletionComponents || []).forEach(function(item) {
        var li = document.createElement('li');
        li.textContent = item.label;
        list.appendChild(li);
      });
    }
    var wwrap = document.getElementById('backupridge-restore-completion-warnings-wrap');
    var wlist = document.getElementById('backupridge-restore-completion-warnings-list');
    if (wwrap && wlist) {
      if (hasWarnings) {
        wwrap.style.display = '';
        wlist.innerHTML = '';
        warnings.forEach(function(w) {
          var li = document.createElement('li');
          li.textContent = String(w);
          wlist.appendChild(li);
        });
      } else {
        wwrap.style.display = 'none';
        wlist.innerHTML = '';
      }
    }
    var startBtn = document.getElementById('backupridge-restore-start-btn');
    var cancelBtn = document.getElementById('backupridge-restore-modal-cancel');
    if (startBtn) {
      startBtn.style.display = 'none';
    }
    if (cancelBtn) {
      cancelBtn.textContent = i18n.close || i18n.cancel || 'Close';
    }
    var preNote = document.getElementById('backupridge-restore-completion-pre-snapshot-note');
    if (preNote) {
      if (preRestoreSnapshotCreated) {
        preNote.textContent = i18n.restoreCompletionPreSnapshotNote || '';
        preNote.style.display = preNote.textContent ? '' : 'none';
        if (preNote.textContent) {
          preNote.removeAttribute('hidden');
        } else {
          preNote.setAttribute('hidden', '');
        }
      } else {
        preNote.textContent = '';
        preNote.style.display = 'none';
        preNote.setAttribute('hidden', '');
      }
    }
    backupridgeAdmin.Dashboard.showRestoreUrlMismatchPrompt(searchReplaceMismatch || null);
    self.currentRestoreCompletionJobId = jobId;
  };

  /**
   * Open restore modal with Quick Restore: backup dropdown first.
   */
  backupridgeAdmin.Dashboard.showQuickRestoreModal = function() {
    var quickChoice = document.getElementById('backupridge-restore-quick-choice');
    var quickSelect = document.getElementById('backupridge-restore-quick-select');
    var backupNameEl = document.getElementById('backupridge-restore-modal-backup-name');
    var sourceSection = document.getElementById('backupridge-restore-source-section');
    if (!quickChoice || !quickSelect) return;

    this.resetRestoreModalLayout();
    quickChoice.style.display = '';
    if (backupNameEl) backupNameEl.textContent = '';
    if (sourceSection) sourceSection.style.display = 'none';
    quickSelect.innerHTML = '<option value="">' + t('quick_restore_select_placeholder', '— Select a backup —') + '</option>';
    this.currentRestoreJobId = null;
    this.currentRestoreUploadPath = null;
    this.currentRestoreAvailability = null;

    var uploadOpt = document.createElement('option');
    uploadOpt.value = '__upload__';
    uploadOpt.textContent = (typeof backupridgeAdmin !== 'undefined' && backupridgeAdmin.i18n && backupridgeAdmin.i18n.upload_archive_file) ? backupridgeAdmin.i18n.upload_archive_file : 'Upload backup archive...';
    quickSelect.appendChild(uploadOpt);

    var self = this;
    backupridgeAdmin.Core.ajax('backupridge_get_backup_list', { page: 1, per_page: 100 }, function(res) {
      var jobs = (res.success && res.data && res.data.jobs) ? res.data.jobs : [];
      var completed = jobs.filter(function(j) { return (j.status === 'complete' || j.status === 'complete_with_warnings') && (j.archive_count == null || j.archive_count > 0); });
      self.quickRestoreJobList = completed;
      completed.forEach(function(job) {
        var d = new Date((job.created_at || 0) * 1000);
        var label = d.toLocaleDateString(undefined, { year: 'numeric', month: 'short', day: 'numeric' }) + ' ' + d.toLocaleTimeString(undefined, { hour: '2-digit', minute: '2-digit' }) + ' — ' + (job.backup_name || job.display_name || job.id || '');
        var opt = document.createElement('option');
        opt.value = job.id;
        opt.textContent = label;
        quickSelect.appendChild(opt);
      });
      if (backupridgeAdmin.Modal) backupridgeAdmin.Modal.open('backupridge-restore-modal');
    });
  };

  /**
   * Handle Quick Restore dropdown change: show restore options for selected backup or upload.
   */
  backupridgeAdmin.Dashboard.handleQuickRestoreSelect = function() {
    var quickSelect = document.getElementById('backupridge-restore-quick-select');
    var quickChoice = document.getElementById('backupridge-restore-quick-choice');
    var value = quickSelect && quickSelect.value ? quickSelect.value : '';
    if (!value || !quickChoice) return;
    if (value === '__upload__') {
      quickChoice.style.display = 'none';
      backupridgeAdmin.Dashboard.showRestoreModalForUpload();
      return;
    }
    var job = backupridgeAdmin.Dashboard.quickRestoreJobList && backupridgeAdmin.Dashboard.quickRestoreJobList.find(function(j) { return j.id === value; });
    if (!job) return;
    quickChoice.style.display = 'none';
    var fakeRow = backupridgeAdmin.Dashboard.makeFakeRowForJob(job);
    backupridgeAdmin.Dashboard.showRestoreModal(job.id, fakeRow);
  };

  /**
   * Build a fake table row object from job data (for Quick Restore → showRestoreModal).
   */
  backupridgeAdmin.Dashboard.makeFakeRowForJob = function(job) {
    var comps = job.backup_components || {};
    var compList = Object.keys(comps).filter(function(k) { return comps[k]; });
    var d = new Date((job.created_at || 0) * 1000);
    var label = d.toLocaleDateString(undefined, { year: 'numeric', month: 'short', day: 'numeric' }) + ' ' + d.toLocaleTimeString(undefined, { hour: '2-digit', minute: '2-digit' }) + ' — ' + (job.backup_name || job.display_name || job.id || '');
    return {
      dataset: {
        jobId: job.id,
        backupComponents: JSON.stringify(compList)
      },
      querySelector: function(sel) {
        if (sel === '.backupridge-backup-name') {
          return { textContent: label };
        }
        return null;
      }
    };
  };

  /**
   * Open restore modal for an explicit job id.
   */
  backupridgeAdmin.Dashboard.openRestoreForJobId = function(jobId) {
    if (!jobId) {
      return;
    }
    var row = document.querySelector('.backupridge-history-table__row[data-job-id="' + jobId + '"]');
    if (row) {
      this.showRestoreModal(jobId, row);
      return;
    }

    var self = this;
    backupridgeAdmin.Core.ajax('backupridge_get_backup_list', { page: 1, per_page: 100 }, function(res) {
      if (!res.success || !res.data || !Array.isArray(res.data.jobs)) {
        if (backupridgeAdmin.Toast) backupridgeAdmin.Toast.show('error', t('restore_load_list_failed', 'Could not load backup list for restore.'));
        return;
      }
      var job = res.data.jobs.find(function(item) { return item.id === jobId; });
      if (!job) {
        if (backupridgeAdmin.Toast) backupridgeAdmin.Toast.show('warning', t('restore_upload_not_in_list', 'Uploaded backup was not found in restore list.'));
        return;
      }
      self.showRestoreModal(job.id, self.makeFakeRowForJob(job));
    });
  };

  /**
   * Show restore modal for Quick Restore → Upload backup archive (no backup selected).
   */
  backupridgeAdmin.Dashboard.showRestoreModalForUpload = function() {
    this.currentRestoreJobId = 'backupridge-restore-upload';
    this.currentRestoreUploadPath = null;
    this.currentRestoreAvailability = null;
    var modal = document.getElementById('backupridge-restore-modal');
    var backupNameEl = document.getElementById('backupridge-restore-modal-backup-name');
    var confirmInput = document.getElementById('backupridge-restore-confirm-input');
    var startBtn = document.getElementById('backupridge-restore-start-btn');
    var statusMsg = document.getElementById('backupridge-restore-status-message');
    var sourceSection = document.getElementById('backupridge-restore-source-section');
    var sourceOptionsEl = document.getElementById('backupridge-restore-source-options');
    var uploadWrap = document.getElementById('backupridge-restore-upload-wrap');
    var uploadInput = document.getElementById('backupridge-restore-upload-input');
    if (!modal) return;

    this.resetRestoreModalLayout();
    if (backupNameEl) {
      backupNameEl.textContent = t('restore_from_archive_hint', 'Upload a backup archive (.zip, or an All-in-One WP Migration .wpress file) to restore from.');
    }
    if (sourceSection) sourceSection.style.display = '';
    if (sourceOptionsEl) {
      sourceOptionsEl.innerHTML = '<label class="backupridge-radio"><input type="radio" name="backupridge-restore-source" value="upload" checked><span>' + ((typeof backupridgeAdmin !== 'undefined' && backupridgeAdmin.i18n && backupridgeAdmin.i18n.upload_archive_file) ? backupridgeAdmin.i18n.upload_archive_file : 'Upload backup archive') + '</span></label>';
    }
    if (uploadWrap) uploadWrap.style.display = '';
    if (uploadInput) uploadInput.value = '';

    var compIds = [ 'backupridge-restore-database', 'backupridge-restore-themes', 'backupridge-restore-plugins', 'backupridge-restore-mu-plugins', 'backupridge-restore-uploads', 'backupridge-restore-other', 'backupridge-restore-core' ];
    compIds.forEach(function(id) {
      var el = document.getElementById(id);
      if (!el) return;
      var label = el.closest('label');
      if (label) label.style.display = '';
      el.disabled = false;
      el.checked = true;
    });
    if (backupridgeAdmin.Dashboard.syncRestoreDbLoginHint) {
      backupridgeAdmin.Dashboard.syncRestoreDbLoginHint();
    }
    if (confirmInput) confirmInput.value = '';
    if (startBtn) startBtn.disabled = true;
    if (statusMsg) {
      statusMsg.style.display = 'none';
      statusMsg.textContent = '';
    }

    var self = this;
    if (uploadInput) {
      uploadInput.onchange = function() {
        var file = uploadInput.files && uploadInput.files[0];
        if (!file || !self.currentRestoreJobId) return;
        var fd = new FormData();
        fd.append('action', 'backupridge_upload_restore_archive');
        fd.append('security', (typeof backupridgeAdmin !== 'undefined' && backupridgeAdmin.nonce) ? backupridgeAdmin.nonce : '');
        fd.append('job_id', self.currentRestoreJobId);
        fd.append('restore_archive', file);
        if (statusMsg) {
          statusMsg.style.display = '';
          statusMsg.textContent = t('uploading_ellipsis', 'Uploading...');
        }
        var xhr = new XMLHttpRequest();
        xhr.open('POST', (typeof backupridgeAdmin !== 'undefined' && backupridgeAdmin.ajaxUrl) ? backupridgeAdmin.ajaxUrl : '');
        xhr.onload = function() {
          try {
            var j = JSON.parse(xhr.responseText);
            if (j.success && j.data && j.data.path) {
              self.currentRestoreUploadPath = j.data.path;
              if (statusMsg) {
                statusMsg.textContent = (typeof backupridgeAdmin !== 'undefined' && backupridgeAdmin.i18n && backupridgeAdmin.i18n.file_uploaded_start_restore) ? backupridgeAdmin.i18n.file_uploaded_start_restore : t('file_uploaded_start_restore_short', 'File uploaded. You can start restore.');
              }
            } else {
              self.currentRestoreUploadPath = null;
              if (statusMsg) statusMsg.textContent = (j.data && j.data.message) ? j.data.message : t('upload_failed_generic', 'Upload failed.');
            }
          } catch (e) {
            self.currentRestoreUploadPath = null;
            if (statusMsg) statusMsg.textContent = t('upload_failed_generic', 'Upload failed.');
          }
        };
        xhr.send(fd);
      };
    }
    if (backupridgeAdmin.Modal) backupridgeAdmin.Modal.open('backupridge-restore-modal');
  };

  /**
   * Show restore modal (UDD §10.3). Fetches availability then opens modal with source options.
   */
  backupridgeAdmin.Dashboard.showRestoreModal = function(jobId, row) {
    this.currentRestoreJobId = jobId;
    this.currentRestoreUploadPath = null;
    this.currentRestoreAvailability = null;
    var modal = document.getElementById('backupridge-restore-modal');
    var quickChoice = document.getElementById('backupridge-restore-quick-choice');
    if (quickChoice) quickChoice.style.display = 'none';
    var backupNameEl = document.getElementById('backupridge-restore-modal-backup-name');
    var confirmInput = document.getElementById('backupridge-restore-confirm-input');
    var startBtn = document.getElementById('backupridge-restore-start-btn');
    var statusMsg = document.getElementById('backupridge-restore-status-message');
    var sourceSection = document.getElementById('backupridge-restore-source-section');
    var sourceOptionsEl = document.getElementById('backupridge-restore-source-options');
    var uploadWrap = document.getElementById('backupridge-restore-upload-wrap');
    var uploadInput = document.getElementById('backupridge-restore-upload-input');
    if (!modal) return;

    this.resetRestoreModalLayout();
    this.restoreBlockedByEncryption = false;
    var nameCell = row.querySelector('.backupridge-backup-name');
    var backupName = nameCell ? nameCell.textContent.trim() : jobId;
    if (backupNameEl) {
      backupNameEl.textContent = formatWithString(t('restore_about_to_restore', 'You are about to restore from: %s'), backupName);
    }

    var compIds = [ 'backupridge-restore-database', 'backupridge-restore-themes', 'backupridge-restore-plugins', 'backupridge-restore-mu-plugins', 'backupridge-restore-uploads', 'backupridge-restore-other', 'backupridge-restore-core' ];
    var backupComponents = [];
    try {
      backupComponents = JSON.parse(row.dataset.backupComponents || '[]');
    } catch (e) {
      backupComponents = [];
    }
    compIds.forEach(function(id) {
      var el = document.getElementById(id);
      if (!el) return;
      var value = el.value;
      var inBackup = backupComponents.indexOf(value) !== -1;
      var label = el.closest('label');
      if (label) {
        label.style.display = inBackup ? '' : 'none';
      }
      el.checked = inBackup;
      el.disabled = !inBackup;
    });
    if (backupridgeAdmin.Dashboard.syncRestoreDbLoginHint) {
      backupridgeAdmin.Dashboard.syncRestoreDbLoginHint();
    }

    if (confirmInput) {
      confirmInput.value = '';
    }
    if (startBtn) {
      startBtn.disabled = true;
    }
    if (statusMsg) {
      statusMsg.style.display = 'none';
      statusMsg.textContent = '';
    }
    if (uploadWrap) {
      uploadWrap.style.display = 'none';
    }
    if (uploadInput) {
      uploadInput.value = '';
    }

    var self = this;
    backupridgeAdmin.Core.ajax('backupridge_check_restore_availability', { job_id: jobId }, function(res) {
      if (!res.success || !res.data) {
        if (sourceSection) {
          sourceSection.style.display = 'none';
        }
        if (backupridgeAdmin.Modal) {
          backupridgeAdmin.Modal.open('backupridge-restore-modal');
        }
        if (backupridgeAdmin.Dashboard.syncRestoreDbLoginHint) {
          backupridgeAdmin.Dashboard.syncRestoreDbLoginHint();
        }
        return;
      }
      self.currentRestoreAvailability = res.data;
      var data = res.data;
      // Encrypted backup on a build that cannot decrypt (#1391): explain it up front rather than
      // letting the restore fail later with a generic "Failed to open archive".
      if (data.encrypted_blocked) {
        self.restoreBlockedByEncryption = true;
        if (startBtn) {
          startBtn.disabled = true;
        }
        if (statusMsg) {
          statusMsg.textContent = data.encrypted_message || t('encrypted_restore_requires_pro', 'This backup is encrypted. Restoring it requires BackupRidge Pro.');
          if (data.key_export_url) {
            var keyLink = document.createElement('a');
            keyLink.href = data.key_export_url;
            keyLink.className = 'button button-secondary';
            keyLink.style.marginLeft = '8px';
            keyLink.textContent = t('encrypted_download_key', 'Download encryption key');
            statusMsg.appendChild(document.createElement('br'));
            statusMsg.appendChild(keyLink);
          }
          statusMsg.style.display = '';
        }
      }
      var incWarn = document.getElementById('backupridge-restore-incremental-warning');
      var incPlan = document.getElementById('backupridge-restore-incremental-plan');
      var chain = data.incremental_chain || null;
      // A differential with a resolvable baseline (#339) is restored as a 2-archive chain
      // (baseline + differential) and needs no acknowledgement. Only a legacy/standalone or
      // baseline-missing differential shows the "incomplete" warning + confirm checkbox.
      var showChainPlan = !!(chain && chain.mode === 'chain');
      var showWarning = !!data.is_incremental && !showChainPlan;
      if (incPlan) {
        var planText = document.getElementById('backupridge-restore-incremental-plan-text');
        if (planText && showChainPlan) {
          var baseLabel = chain.baseline_date || chain.baseline_name || '';
          planText.textContent = t(
            'restore_incremental_chain_plan',
            'Its baseline full backup will be restored first, then this differential applied over it—including files deleted since the baseline. Two archives will be used.'
          ) + (baseLabel ? ' (' + t('restore_incremental_baseline_label', 'Baseline:') + ' ' + baseLabel + ')' : '');
        }
        incPlan.style.display = showChainPlan ? '' : 'none';
        if (showChainPlan) { incPlan.removeAttribute('hidden'); } else { incPlan.setAttribute('hidden', ''); }
      }
      if (incWarn) {
        var warnText = document.getElementById('backupridge-restore-incremental-warning-text');
        var ackLabel = document.getElementById('backupridge-restore-incremental-ack-label');
        var ackEl = document.getElementById('backupridge-restore-incremental-ack');
        var baselineMissing = !!(chain && chain.mode === 'baseline_missing');
        if (warnText && baselineMissing) {
          warnText.textContent = t(
            'restore_incremental_baseline_missing',
            'This differential backup depends on its baseline full backup, which is missing or unreachable from the selected source. Restore or re-download that full backup first.'
          );
        }
        // Acknowledgement only helps a standalone/legacy restore; hide it when the baseline
        // is simply missing (restoring anyway cannot complete).
        if (ackLabel) { ackLabel.style.display = baselineMissing ? 'none' : ''; }
        if (ackEl && baselineMissing) { ackEl.checked = false; }
        incWarn.style.display = showWarning ? '' : 'none';
        if (showWarning) { incWarn.removeAttribute('hidden'); } else { incWarn.setAttribute('hidden', ''); }
      }
      updateRestoreStartBtnState();
      var localAvailable = !!data.local_available;
      var localPartial = !!data.local_partial;
      var remoteSources = Array.isArray(data.remote_sources) ? data.remote_sources : [];
      var uploadAllowed = data.upload_allowed !== false;

      var html = '';
      var firstValue = null;
      if (localAvailable || localPartial) {
        var localLabel = localAvailable ? t('restore_local_available', 'Local Storage (available)') : t('restore_local_partial', 'Local Storage (partial)');
        html += '<label class="backupridge-radio"><input type="radio" name="backupridge-restore-source" value="local" ' + (localAvailable ? '' : 'disabled') + '><span>' + localLabel + '</span></label>';
        if (localAvailable) {
          firstValue = 'local';
        }
      }
      remoteSources.forEach(function(src) {
        var pid = src.provider_id || '';
        if (pid === 'local') {
          return;
        }
        var baseRemote = src.name || pid || t('restore_remote_fallback', 'Remote');
        var name = src.available ? formatWithString(t('restore_source_available', '%s (available)'), baseRemote) : formatWithString(t('restore_source_unavailable', '%s (unavailable)'), baseRemote);
        html += '<label class="backupridge-radio"><input type="radio" name="backupridge-restore-source" value="remote-' + pid + '" data-provider-id="' + pid + '" ' + (src.available ? '' : 'disabled') + '><span>' + name + '</span></label>';
        if (src.available && firstValue === null) {
          firstValue = 'remote-' + pid;
        }
      });
      if (uploadAllowed) {
        html += '<label class="backupridge-radio"><input type="radio" name="backupridge-restore-source" value="upload"><span>' + t('restore_upload_archive_radio', 'Upload backup archive') + '</span></label>';
        if (firstValue === null) {
          firstValue = 'upload';
        }
      }
      if (sourceOptionsEl) {
        sourceOptionsEl.innerHTML = html;
      }
      if (sourceSection) {
        sourceSection.style.display = html ? '' : 'none';
      }
      if (firstValue) {
        var firstRadio = modal.querySelector('input[name="backupridge-restore-source"][value="' + firstValue + '"]');
        if (firstRadio && !firstRadio.disabled) {
          firstRadio.checked = true;
          if (firstValue === 'upload' && uploadWrap) {
            uploadWrap.style.display = '';
          }
        } else {
          var anyRadio = modal.querySelector('input[name="backupridge-restore-source"]:not([disabled])');
          if (anyRadio) {
            anyRadio.checked = true;
            if (anyRadio.value === 'upload' && uploadWrap) {
              uploadWrap.style.display = '';
            }
          }
        }
      }
      modal.querySelectorAll('input[name="backupridge-restore-source"][value="upload"]').forEach(function(radio) {
        radio.addEventListener('change', function() {
          if (uploadWrap) {
            uploadWrap.style.display = this.checked ? '' : 'none';
          }
        });
      });
      if (uploadInput) {
        uploadInput.onchange = function() {
          var file = uploadInput.files && uploadInput.files[0];
          if (!file || !self.currentRestoreJobId) return;
          var fd = new FormData();
          fd.append('action', 'backupridge_upload_restore_archive');
          fd.append('security', (typeof backupridgeAdmin !== 'undefined' && backupridgeAdmin.nonce) ? backupridgeAdmin.nonce : '');
          fd.append('job_id', self.currentRestoreJobId);
          fd.append('restore_archive', file);
          if (statusMsg) {
            statusMsg.style.display = '';
            statusMsg.textContent = t('uploading_ellipsis', 'Uploading...');
          }
          var xhr = new XMLHttpRequest();
          xhr.open('POST', (typeof backupridgeAdmin !== 'undefined' && backupridgeAdmin.ajaxUrl) ? backupridgeAdmin.ajaxUrl : '');
          xhr.onload = function() {
            try {
              var j = JSON.parse(xhr.responseText);
              if (j.success && j.data && j.data.path) {
                self.currentRestoreUploadPath = j.data.path;
                if (statusMsg) {
                  statusMsg.textContent = (typeof backupridgeAdmin !== 'undefined' && backupridgeAdmin.i18n && backupridgeAdmin.i18n.file_uploaded_start_restore) ? backupridgeAdmin.i18n.file_uploaded_start_restore : t('file_uploaded_start_restore_short', 'File uploaded. You can start restore.');
                }
              } else {
                self.currentRestoreUploadPath = null;
                if (statusMsg) statusMsg.textContent = (j.data && j.data.message) ? j.data.message : t('upload_failed_generic', 'Upload failed.');
              }
            } catch (e) {
              self.currentRestoreUploadPath = null;
              if (statusMsg) statusMsg.textContent = t('upload_failed_generic', 'Upload failed.');
            }
          };
          xhr.send(fd);
        };
      }
      if (backupridgeAdmin.Modal) {
        backupridgeAdmin.Modal.open('backupridge-restore-modal');
      }
      if (backupridgeAdmin.Dashboard.syncRestoreDbLoginHint) {
        backupridgeAdmin.Dashboard.syncRestoreDbLoginHint();
      }
    });
  };

  /**
   * Handle restore start: POST then poll restore status
   */
  backupridgeAdmin.Dashboard.handleRestoreStart = function() {
    var jobId = this.currentRestoreJobId;
    if (!jobId) return;
    if (this.restoreBlockedByEncryption) return;

    var components = {};
    var compIds = [ 'backupridge-restore-database', 'backupridge-restore-themes', 'backupridge-restore-plugins', 'backupridge-restore-mu-plugins', 'backupridge-restore-uploads', 'backupridge-restore-other', 'backupridge-restore-core' ];
    var self = this;
    self.restoreCompletionComponents = [];
    compIds.forEach(function(id) {
      var el = document.getElementById(id);
      if (el && !el.disabled) {
        components[el.value] = el.checked ? '1' : '0';
        if (el.checked) {
          var sp = el.parentNode && el.parentNode.querySelector('span');
          self.restoreCompletionComponents.push({ value: el.value, label: sp ? sp.textContent.trim() : el.value });
        }
      }
    });
    var hasAny = Object.keys(components).some(function(k) { return components[k] === '1'; });
    if (!hasAny) {
      if (backupridgeAdmin.Toast) backupridgeAdmin.Toast.show('error', t('restore_select_component', 'Select at least one component to restore.'));
      return;
    }

    var startBtn = document.getElementById('backupridge-restore-start-btn');
    var statusMsg = document.getElementById('backupridge-restore-status-message');
    if (startBtn) startBtn.disabled = true;
    if (statusMsg) {
      statusMsg.style.display = '';
      statusMsg.textContent = t('restore_starting', 'Starting restore...');
    }

    var source = 'local';
    var providerId = '';
    var uploadPath = '';
    var srcRadio = document.querySelector('input[name="backupridge-restore-source"]:checked');
    if (srcRadio) {
      var val = srcRadio.value;
      if (val === 'upload') {
        source = 'upload';
        uploadPath = this.currentRestoreUploadPath || '';
        if (!uploadPath) {
          if (backupridgeAdmin.Toast) backupridgeAdmin.Toast.show('error', t('restore_upload_zip_first', 'Please upload a backup archive first.'));
          if (startBtn) startBtn.disabled = false;
          return;
        }
      } else if (val && val.indexOf('remote-') === 0) {
        source = 'remote';
        providerId = srcRadio.getAttribute('data-provider-id') || '';
      }
    }
    var payload = { job_id: jobId, components: components, source: source };
    if (source === 'remote') {
      payload.provider_id = providerId;
    }
    if (source === 'upload') {
      payload.upload_path = uploadPath;
    }
    var preSnapEl = document.getElementById('backupridge-restore-pre-snapshot');
    if (preSnapEl && preSnapEl.checked) {
      payload.pre_restore_snapshot = '1';
    }
    var incAckEl = document.getElementById('backupridge-restore-incremental-ack');
    if (incAckEl && incAckEl.checked) {
      payload.acknowledge_incremental_restore = '1';
    }

    backupridgeAdmin.Core.ajax('backupridge_start_restore', payload, function(res) {
      if (!res.success) {
        if (statusMsg) {
          statusMsg.textContent = res.data && res.data.message ? res.data.message : t('restore_failed_start', 'Failed to start restore.');
        }
        if (startBtn) startBtn.disabled = false;
        if (backupridgeAdmin.Toast) backupridgeAdmin.Toast.show('error', res.data && res.data.message || t('restore_failed_start', 'Failed to start restore.'));
        return;
      }
      var interactive = document.getElementById('backupridge-restore-interactive-fields');
      if (interactive) {
        interactive.style.display = 'none';
      }
      if (startBtn) {
        startBtn.style.display = 'none';
      }
      var progSec = document.getElementById('backupridge-restore-progress-section');
      if (progSec) {
        progSec.style.display = '';
        progSec.removeAttribute('hidden');
      }
      self.restoreStuckState = null;
      var stuckEl0 = document.getElementById('backupridge-restore-stuck-hint');
      if (stuckEl0) {
        stuckEl0.style.display = 'none';
        stuckEl0.textContent = '';
      }
      if (statusMsg) {
        statusMsg.style.display = '';
        statusMsg.textContent = t('restore_started_checking', 'Restore started. Checking progress...');
      }
      var statusUrl = (res.data && res.data.status_url) ? res.data.status_url : '';
      var restoreFinished = false;
      var lastRestorePhase = 'starting';

      function handleRestoreStatus(data, statusServerTime) {
        if (restoreFinished || !data || typeof data !== 'object' || Array.isArray(data)) return;
        var modalEl = document.getElementById('backupridge-restore-modal');
        if (!modalEl) return;

        var phase = (data.phase != null && data.phase !== '') ? String(data.phase) : '';
        restoreFinished = phase === 'complete' || phase === 'failed';
        if (!restoreFinished && phase && phase !== 'pending') lastRestorePhase = phase;
        var msg = (data.message != null && data.message !== '') ? String(data.message) : '';
        var err = (data.error != null && data.error !== '') ? String(data.error) : '';
        var warnings = Array.isArray(data.warnings) ? data.warnings : [];
        var progressNum = typeof data.progress === 'number' ? data.progress : 0;
        var preRestoreSnapshotCreated = data.pre_restore_snapshot_created === true;

        if (phase && phase !== 'pending') {
          var psec = document.getElementById('backupridge-restore-progress-section');
          if (psec) {
            psec.style.display = '';
            psec.removeAttribute('hidden');
          }
        }

        var fill = document.getElementById('backupridge-restore-progress-fill');
        var label = document.getElementById('backupridge-restore-progress-label');
        var bar = document.getElementById('backupridge-restore-progress');
        var pct = Math.max(0, Math.min(100, progressNum));
        if (fill) {
          fill.style.width = pct + '%';
        }
        if (label) {
          label.textContent = String(Math.round(pct)) + '%';
        }
        if (bar) {
          bar.setAttribute('aria-valuenow', String(Math.round(pct)));
          if (pct < 12) {
            bar.classList.add('backupridge-progress--low');
          } else {
            bar.classList.remove('backupridge-progress--low');
          }
        }

        backupridgeAdmin.Dashboard.updateRestorePhaseTimeline(modalEl, phase, data.failed_phase || lastRestorePhase);

        if (phase === 'complete' && bar) {
          bar.classList.add('backupridge-progress--complete');
          bar.classList.remove('backupridge-progress--error');
        } else if (phase === 'failed' && bar) {
          bar.classList.add('backupridge-progress--error');
          bar.classList.remove('backupridge-progress--complete');
        }

        var stuckEl = document.getElementById('backupridge-restore-stuck-hint');
        if (stuckEl) {
          if (phase === 'complete' || phase === 'failed' || data.db_restore_id) {
            stuckEl.style.display = 'none';
            stuckEl.textContent = '';
          } else if (Number.isInteger(data.heartbeat_at)) {
            var heartbeatStale = typeof data.heartbeat_stale === 'boolean' ? data.heartbeat_stale :
              backupridgeAdmin.Dashboard.isRestoreHeartbeatStale(
                data, statusServerTime, backupridgeAdmin.restoreHeartbeatWarningSeconds, backupridgeAdmin.restoreOpaqueHeartbeatWarningSeconds
              );
            stuckEl.textContent = heartbeatStale ? backupridgeAdmin.i18n.restoreHeartbeatStale : '';
            stuckEl.style.display = heartbeatStale ? '' : 'none';
          } else {
            // Older status files did not include a heartbeat.
            var stuckRes = backupridgeAdmin.Dashboard.computeRestoreStuckState(phase, data.progress, self.restoreStuckState, Date.now());
            self.restoreStuckState = stuckRes.state;
            if (stuckRes.html) {
              stuckEl.style.display = '';
              stuckEl.textContent = stuckRes.html;
            }
          }
        }

        if (statusMsg) {
          var display = msg || err || phase;
          if (!display) display = statusMsg.textContent || t('restore_checking_progress', 'Checking progress...');
          statusMsg.style.display = '';
          statusMsg.textContent = display;
        }

        if (phase === 'complete') {
          if (self.restorePollInterval) {
            clearInterval(self.restorePollInterval);
            self.restorePollInterval = null;
          }
          var hasWarnings = warnings.length > 0;
          if (statusMsg) {
            if (!hasWarnings) {
              statusMsg.style.display = 'none';
            } else {
              statusMsg.textContent = msg || (backupridgeAdmin.i18n && backupridgeAdmin.i18n.restoreCompletedWithWarnings) || 'Completed with warnings';
            }
          }
          if (backupridgeAdmin.Toast) {
            if (hasWarnings) {
              backupridgeAdmin.Toast.show('warning', (backupridgeAdmin.i18n && backupridgeAdmin.i18n.restoreCompletedWithWarnings) || 'Completed with warnings');
            } else {
              backupridgeAdmin.Toast.show('success', (backupridgeAdmin.i18n && backupridgeAdmin.i18n.restoreCompletedSuccess) || t('restore_complete_toast', 'Restore complete.'));
            }
          }
          backupridgeAdmin.Dashboard.loadBackupList(backupridgeAdmin.Dashboard.pagination.page);
          backupridgeAdmin.Dashboard.updateStatusBar();
          backupridgeAdmin.Dashboard.showRestoreCompletionPanel(self, jobId, warnings, hasWarnings, preRestoreSnapshotCreated, data.search_replace || null);
        } else if (phase === 'failed') {
          if (self.restorePollInterval) {
            clearInterval(self.restorePollInterval);
            self.restorePollInterval = null;
          }
          var interactiveF = document.getElementById('backupridge-restore-interactive-fields');
          if (interactiveF) {
            interactiveF.style.display = '';
          }
          if (startBtn) {
            startBtn.style.display = '';
            startBtn.disabled = false;
          }
          if (statusMsg) statusMsg.textContent = err || t('restore_failed_generic', 'Restore failed.');
          if (backupridgeAdmin.Toast) backupridgeAdmin.Toast.show('error', err || t('restore_failed_generic', 'Restore failed.'));
        }
      }

      function pollStatusFileDirect() {
        if (!statusUrl) return;
        var xhr = new XMLHttpRequest();
        xhr.open('GET', statusUrl + '?t=' + Date.now(), true);
        xhr.timeout = 5000;
        xhr.onload = function() {
          if (xhr.status === 200) {
            try {
              var data = JSON.parse(xhr.responseText);
              var serverTime = Date.parse(xhr.getResponseHeader('Date'));
              handleRestoreStatus(data, Number.isFinite(serverTime) ? serverTime : Date.now());
            } catch (e) { /* ignore parse errors */ }
          }
        };
        xhr.send();
      }

      var continuationToken = res.data && res.data.continuation_token;
      var batchPending = false;

      function doRestorePoll() {
        if (continuationToken) {
          if (batchPending) return;
          batchPending = true;
          backupridgeAdmin.Core.ajax('backupridge_continue_database_restore', {
            job_id: jobId,
            continuation_token: continuationToken
          }, function(batchRes) {
            batchPending = false;
            if (batchRes && batchRes.success) {
              handleRestoreStatus(batchRes.data);
            } else {
              pollStatusFileDirect();
            }
          }, { timeout: 45000, suppressSlowFeedback: true });
          return;
        }
        backupridgeAdmin.Core.ajax('backupridge_get_restore_status', { job_id: jobId }, function(pollRes) {
          if (!pollRes || !pollRes.success) {
            pollStatusFileDirect();
            return;
          }
          handleRestoreStatus(pollRes.data);
        });
      }
      doRestorePoll();
      setTimeout(function() { doRestorePoll(); }, 500);
      self.restorePollInterval = setInterval(doRestorePoll, 3000);
    });
  };

  BackupridgeAdmin.Dashboard = backupridgeAdmin.Dashboard;

  // Initialize on DOM ready
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', function() {
      backupridgeAdmin.Dashboard.init();
    });
  } else {
    backupridgeAdmin.Dashboard.init();
  }

})();

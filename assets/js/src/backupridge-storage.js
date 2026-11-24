/**
 * BackupRidge - Storage Page (Add/Edit/Delete provider, modal steps)
 * Version: 1.0.0
 */

(function() {
  'use strict';

  window.backupridgeAdmin = window.backupridgeAdmin || {};
  backupridgeAdmin.Storage = backupridgeAdmin.Storage || {};

  var state = { selectedType: null, editingProviderId: null, pendingDeleteId: null, testsInProgress: {} };

  var SENTINEL_KEEP = 'BACKUPRIDGE_KEEP_EXISTING';

  function escapeHtmlBr(s) {
    var BR = window.BackupridgeAdmin;
    if (BR && BR.escapeHtml) {
      return BR.escapeHtml(s);
    }
    return String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#39;');
  }

  function escapeAttrBr(s) {
    var BR = window.BackupridgeAdmin;
    if (BR && BR.escapeAttr) {
      return BR.escapeAttr(s);
    }
    return String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/"/g, '&quot;').replace(/'/g, '&#039;');
  }

  function t(key, fallback) {
    return (typeof backupridgeAdmin !== 'undefined' && backupridgeAdmin.i18n && backupridgeAdmin.i18n[key])
      ? backupridgeAdmin.i18n[key] : fallback;
  }

  function defaultRemotePathForType(type) {
    return (type === 'ftp' || type === 'sftp') ? '/' : '/backups';
  }

  function formatBytes(bytes) {
    var n = Number(bytes) || 0;
    if (n <= 0) return '0 B';
    var units = ['B', 'KB', 'MB', 'GB', 'TB'];
    var i = Math.min(Math.floor(Math.log(n) / Math.log(1024)), units.length - 1);
    var value = n / Math.pow(1024, i);
    return (i === 0 ? value : value.toFixed(1)) + ' ' + units[i];
  }

  var ORPHAN_CLASS_LABEL_KEYS = {
    in_flight: ['orphanClassInFlight', 'In progress'],
    foreign: ['orphanClassForeign', 'Another site'],
    failed_run: ['orphanClassFailedRun', 'Failed run'],
    partial_upload: ['orphanClassPartialUpload', 'Incomplete upload'],
    purged_job: ['orphanClassPurgedJob', 'Not in this site’s history']
  };

  // Why a row is or isn't offered "Add to Backup History", shown as the row's hint so a user
  // rebuilding a site is told what to do next rather than left guessing at a classification
  // badge. Mirrors the reasoning on StorageManager::ADOPTABLE_ORPHAN_CLASSES (#462/#716).
  var ORPHAN_CLASS_HINT_KEYS = {
    in_flight: ['orphanHintInFlight', 'Still uploading — wait for it to finish.'],
    foreign: ['orphanHintForeign', 'The name does not match this site’s backups. If it’s your own backup from another site, you can adopt it.'],
    failed_run: ['orphanHintFailedRun', 'Left over from a backup that failed.'],
    partial_upload: ['orphanHintPartialUpload', 'Part of this backup is missing, so it cannot be restored.'],
    purged_job: ['orphanHintPurgedJob', 'A complete backup of this site. Add it to restore from it.']
  };

  // Mirrors StorageManager::DELETABLE_ORPHAN_CLASSES (#459) — in_flight/foreign never get a
  // delete button, but the server re-verifies classification itself regardless of this list.
  var ORPHAN_DELETABLE_CLASSES = ['failed_run', 'partial_upload', 'purged_job'];

  var ORPHAN_CLASS_BADGE_VARIANT = {
    in_flight: 'backupridge-badge--info',
    foreign: 'backupridge-badge--warning',
    failed_run: 'backupridge-badge--error',
    partial_upload: 'backupridge-badge--warning',
    purged_job: 'backupridge-badge--primary'
  };

  function normalizeRemotePath(path, type) {
    var def = defaultRemotePathForType(type || 's3');
    var raw = String(path || '').trim();
    if (!raw || raw.indexOf('..') !== -1) {
      return def;
    }
    if (raw.charAt(0) !== '/') {
      raw = '/' + raw;
    }
    if (raw.length > 1) {
      while (raw.length > 1 && raw.charAt(raw.length - 1) === '/') {
        raw = raw.slice(0, -1);
      }
      if (raw === '') {
        raw = '/';
      }
    }
    return raw;
  }

  function getHostRequirements() {
    return (typeof backupridgeAdmin !== 'undefined' && backupridgeAdmin.storageHostRequirements)
      ? backupridgeAdmin.storageHostRequirements
      : { providers: {}, requirementsUrl: '' };
  }

  function isProviderHostUnavailable(type) {
    var req = getHostRequirements();
    var providers = req.providers || {};
    var entry = providers[type];
    return !!(entry && entry.available === false);
  }

  function getHostUnavailableMessage(type) {
    var req = getHostRequirements();
    var providers = req.providers || {};
    var entry = providers[type];
    if (entry && entry.message) {
      return entry.message;
    }
    return t('storageHostUnavailableGeneric', 'This storage type is not available on this server. See the host requirements documentation for setup steps.');
  }

  function showHostUnavailableToast(type) {
    var msg = getHostUnavailableMessage(type);
    var url = getHostRequirements().requirementsUrl || '';
    if (url && backupridgeAdmin.Toast) {
      backupridgeAdmin.Toast.show('error', msg + ' ' + url);
    } else if (backupridgeAdmin.Toast) {
      backupridgeAdmin.Toast.show('error', msg);
    }
  }

  var providerFields = {
    ftp: [
      { name: 'host', label: 'Host', type: 'text', required: true, placeholder: 'ftp.example.com' },
      { name: 'port', label: 'Port', type: 'text', required: false, placeholder: '21', default: '21' },
      { name: 'username', label: 'Username', type: 'text', required: true, placeholder: '' },
      { name: 'password', label: 'Password', type: 'password', required: true, placeholder: '', keepPlaceholder: 'Leave blank to keep existing' },
      { name: 'passive', label: 'Passive mode', type: 'checkbox', required: false, default: true },
      { name: 'ssl', label: 'Use SSL/TLS', type: 'checkbox', required: false, default: false }
    ],
    sftp: [
      { name: 'host', label: 'Host', type: 'text', required: true, placeholder: '' },
      { name: 'port', label: 'Port', type: 'text', required: false, placeholder: '22', default: '22' },
      { name: 'username', label: 'Username', type: 'text', required: true, placeholder: '' },
      { name: 'password', label: 'Password', type: 'password', required: false, placeholder: '', keepPlaceholder: 'Leave blank to keep existing' },
      { name: 'private_key', label: 'Private key (optional)', type: 'textarea', required: false, placeholder: 'PEM content', keepPlaceholder: 'Leave blank to keep existing' }
    ],
    s3: [
      { name: 'access_key', label: 'Access Key ID', type: 'text', required: true, placeholder: '' },
      { name: 'secret_key', label: 'Secret Access Key', type: 'password', required: true, placeholder: '', keepPlaceholder: 'Leave blank to keep existing' },
      { name: 'bucket', label: 'Bucket name', type: 'text', required: true, placeholder: '' },
      { name: 'region', label: 'Region', type: 'text', required: false, placeholder: 'us-east-1', default: 'us-east-1' },
      { name: 'endpoint', label: 'Custom endpoint (optional)', type: 'text', required: false, placeholder: 'https://...' }
    ],
    r2: [
      { name: 'access_key', label: 'Access Key ID', type: 'text', required: true, placeholder: '' },
      { name: 'secret_key', label: 'Secret Access Key', type: 'password', required: true, placeholder: '', keepPlaceholder: 'Leave blank to keep existing' },
      { name: 'bucket', label: 'Bucket name', type: 'text', required: true, placeholder: '' },
      { name: 'endpoint', label: 'R2 endpoint URL', type: 'text', required: true, placeholder: 'https://<account_id>.r2.cloudflarestorage.com' }
    ],
  };

  var oauthButtonLabels = {};

  function getStepType() {
    return document.getElementById('backupridge-modal-step-type');
  }
  function getStepConfig() {
    return document.getElementById('backupridge-modal-step-config');
  }
  function getBackBtn() {
    return document.getElementById('backupridge-modal-back-btn');
  }
  function getSaveBtn() {
    return document.getElementById('backupridge-modal-save-btn');
  }
  function getTestBtn() {
    return document.getElementById('backupridge-modal-test-connection-btn');
  }
  function getModal() {
    return document.getElementById('backupridge-storage-modal');
  }

  function resetStorageModalTitle() {
    var iconWrap = document.getElementById('backupridge-storage-modal-title-icon');
    var textEl = document.getElementById('backupridge-storage-modal-title-text');
    if (iconWrap) {
      iconWrap.innerHTML = '';
    }
    if (textEl) {
      textEl.textContent = t('storageModalAdd', 'Add Storage Provider');
    }
  }

  function updateStorageModalHeader() {
    var iconWrap = document.getElementById('backupridge-storage-modal-title-icon');
    var textEl = document.getElementById('backupridge-storage-modal-title-text');
    var type = state.selectedType || 's3';
    var card = document.querySelector('.backupridge-provider-type-card[data-type="' + type + '"]');
    if (iconWrap && card) {
      var iconEl = card.querySelector('.backupridge-provider-type-card__icon');
      if (iconEl) {
        iconWrap.innerHTML = iconEl.innerHTML;
      } else {
        iconWrap.innerHTML = '';
      }
    } else if (iconWrap) {
      iconWrap.innerHTML = '';
    }
    var labelEl = card ? card.querySelector('.backupridge-provider-type-card__name') : null;
    var label = labelEl ? labelEl.textContent.trim() : type;
    if (!textEl) {
      return;
    }
    if (state.editingProviderId) {
      var providers = (window.backupridgeAdmin && window.backupridgeAdmin.settings && window.backupridgeAdmin.settings.storage_providers) || {};
      var p = providers[state.editingProviderId];
      var editLabel = (p && p.name) ? String(p.name).trim() : label;
      var editTpl = t('storageModalEdit', 'Edit %s');
      textEl.textContent = editTpl.indexOf('%s') !== -1 ? editTpl.replace('%s', editLabel) : ('Edit ' + editLabel);
    } else {
      var cfgTpl = t('storageModalConfigure', 'Configure %s');
      textEl.textContent = cfgTpl.indexOf('%s') !== -1 ? cfgTpl.replace('%s', label) : ('Configure ' + label);
    }
  }

  function showStepType() {
    var stepType = getStepType();
    var stepConfig = getStepConfig();
    var backBtn = getBackBtn();
    var testBtn = getTestBtn();
    var saveBtn = getSaveBtn();
    if (stepType) stepType.style.display = '';
    if (stepConfig) stepConfig.style.display = 'none';
    if (backBtn) backBtn.style.display = 'none';
    if (testBtn) testBtn.style.display = 'none';
    if (saveBtn) saveBtn.style.display = 'none';
    state.selectedType = null;
    state.editingProviderId = null;
    resetStorageModalTitle();
  }

  function showStepConfig() {
    var stepType = getStepType();
    var stepConfig = getStepConfig();
    var backBtn = getBackBtn();
    var testBtn = getTestBtn();
    var saveBtn = getSaveBtn();
    if (stepType) stepType.style.display = 'none';
    if (stepConfig) stepConfig.style.display = '';
    if (backBtn) backBtn.style.display = '';
    if (testBtn) testBtn.style.display = '';
    if (saveBtn) saveBtn.style.display = '';
    updateStorageModalHeader();
  }

  function handleModalTestConnection() {
    if (isProviderHostUnavailable(state.selectedType)) {
      showHostUnavailableToast(state.selectedType);
      return;
    }
    applyRemotePathToInput();
    var pathValidation = validateRemotePath();
    if (!pathValidation.valid) {
      if (backupridgeAdmin.Toast) {
        backupridgeAdmin.Toast.show('error', pathValidation.message);
      }
      return;
    }
    var payload = {
      provider_type: state.selectedType || 's3',
      config_json: JSON.stringify(getConfigFromForm())
    };
    if (state.editingProviderId) {
      payload.provider_id = state.editingProviderId;
    }
    backupridgeAdmin.Core.ajax('backupridge_test_storage', payload, function(res) {
      if (res && res.success) {
        if (backupridgeAdmin.Toast) backupridgeAdmin.Toast.show('success', (res.data && res.data.message) ? res.data.message : t('connectionTested', 'Connection test successful.'));
      } else if (backupridgeAdmin.Toast) {
        backupridgeAdmin.Toast.show('error', (res && res.data && res.data.message) ? res.data.message : t('connectionFailed', 'Connection test failed.'));
      }
    });
  }

  function validateRemotePath() {
    var pathEl = document.getElementById('backupridge-storage-path');
    var path = pathEl ? String(pathEl.value || '').trim() : '';
    if (!path) {
      return { valid: true };
    }
    if (path.indexOf('..') !== -1) {
      return { valid: false, message: t('storage_path_no_dot_dot', 'Path cannot include "..".') };
    }
    if (path.charAt(0) !== '/') {
      return { valid: false, message: t('storage_path_must_start_slash', 'Path must start with "/".') };
    }
    return { valid: true };
  }

  function applyRemotePathToInput() {
    var pathEl = document.getElementById('backupridge-storage-path');
    if (!pathEl) {
      return;
    }
    var type = state.selectedType || 's3';
    pathEl.value = normalizeRemotePath(pathEl.value, type);
  }

  function resetForm() {
    var nameEl = document.getElementById('backupridge-storage-name');
    var pathEl = document.getElementById('backupridge-storage-path');
    var fieldsEl = document.getElementById('backupridge-storage-provider-fields');
    if (nameEl) nameEl.value = '';
    if (pathEl) pathEl.value = defaultRemotePathForType(state.selectedType || 's3');
    if (fieldsEl) fieldsEl.innerHTML = '';
    state.selectedType = null;
    state.editingProviderId = null;
    document.querySelectorAll('.backupridge-provider-type-card').forEach(function(c) { c.classList.remove('is-selected'); });
  }

  function isSecretField(f) {
    return f.type === 'password' || f.name === 'private_key' || f.name === 'secret_key' || f.name === 'application_key' || f.name === 'client_secret';
  }

  function renderProviderFields(type, isEdit, existingConfig) {
    var fieldsEl = document.getElementById('backupridge-storage-provider-fields');
    if (!fieldsEl) return;
    if (isProviderHostUnavailable(type)) {
      var reqUrl = getHostRequirements().requirementsUrl || '';
      var hostMsg = getHostUnavailableMessage(type);
      var linkHtml = reqUrl
        ? ' <a href="' + String(reqUrl).replace(/"/g, '&quot;') + '" target="_blank" rel="noopener noreferrer">' + t('storageHostRequirementsLink', 'View host requirements') + '</a>'
        : '';
      fieldsEl.innerHTML = '<div class="backupridge-info-box backupridge-storage-host-requirements-notice" role="note">'
        + '<span class="dashicons dashicons-info backupridge-storage-host-requirements-notice__icon" aria-hidden="true"></span>'
        + '<div class="backupridge-info-box__content"><p class="backupridge-storage-host-requirements-notice__text">'
        + escapeHtmlBr(hostMsg) + linkHtml + '</p></div></div>';
      return;
    }
    var fields = providerFields[type];
    if (!fields || fields.length === 0) {
      fieldsEl.innerHTML = '';
      return;
    }
    var isOAuth = oauthButtonLabels[type];
    var html = '';
    if (isOAuth) {
      // On edit, default the radio to how this destination was actually connected (#971) --
      // otherwise the modal always shows Quick Connect selected regardless of provenance,
      // risking the user clobbering working credentials by switching modes unknowingly.
      // existingConfig.is_quick_connect is absent on destinations saved before this field
      // existed, which correctly falls back to the prior always-Quick-Connect default.
      var defaultToOwn = !!(isEdit && existingConfig && existingConfig.is_quick_connect === false);
      html += '<div class="backupridge-form-group backupridge-storage-oauth-mode"><label class="backupridge-form-group__label">Connection method</label>' +
        '<div class="backupridge-form-group__radio-group">' +
        '<label class="backupridge-radio"><input type="radio" name="backupridge_oauth_mode" value="quick"' + (defaultToOwn ? '' : ' checked') + '> Quick connect (sign in with your account)</label>' +
        '<label class="backupridge-radio"><input type="radio" name="backupridge_oauth_mode" value="own"' + (defaultToOwn ? ' checked' : '') + '> Use your own app (Client ID and secret)</label>' +
        '</div></div>' +
        '<div class="backupridge-storage-oauth-own-fields" style="display:none;">';
    }
    fields.forEach(function(f) {
      var id = 'backupridge-storage-' + f.name;
      var req = f.required ? ' <span class="backupridge-form-group__required">*</span>' : '';
      var ph = (isEdit && f.keepPlaceholder && (f.type === 'password' || f.type === 'textarea')) ? f.keepPlaceholder : (f.placeholder || '');
      var val = f.default !== undefined ? f.default : '';
      if (existingConfig && typeof existingConfig[f.name] !== 'undefined' && existingConfig[f.name] !== null && existingConfig[f.name] !== '') {
        if (!isSecretField(f)) {
          if (f.type === 'checkbox') {
            val = existingConfig[f.name];
          } else {
            val = String(existingConfig[f.name]);
          }
        }
      }
      if (f.type === 'checkbox') {
        var checked = (val === true || val === '1' || val === 1) ? ' checked' : '';
        html += '<div class="backupridge-form-group"><label for="' + id + '" class="backupridge-form-group__label">' + f.label + '</label>' +
          '<input type="checkbox" id="' + id + '" name="' + f.name + '" class="backupridge-input"' + checked + '></div>';
      } else if (f.type === 'textarea') {
        html += '<div class="backupridge-form-group"><label for="' + id + '" class="backupridge-form-group__label">' + f.label + req + '</label>' +
          '<textarea id="' + id + '" name="' + f.name + '" class="backupridge-input" rows="4" placeholder="' + (ph.replace(/"/g, '&quot;')) + '">' + (val.replace(/</g, '&lt;')) + '</textarea></div>';
      } else {
        html += '<div class="backupridge-form-group"><label for="' + id + '" class="backupridge-form-group__label">' + f.label + req + '</label>' +
          '<input type="' + (f.type || 'text') + '" id="' + id + '" name="' + f.name + '" class="backupridge-input" placeholder="' + (ph.replace(/"/g, '&quot;')) + '" value="' + (val.replace(/"/g, '&quot;').replace(/</g, '&lt;')) + '"></div>';
      }
    });
    if (isOAuth) {
      html += '</div>';
      if (type === 'gdrive' && backupridgeAdmin.storageDocs && backupridgeAdmin.storageDocs.gdrive) {
        html += '<p class="backupridge-form-group__help"><a href="' + String(backupridgeAdmin.storageDocs.gdrive).replace(/"/g, '&quot;') + '" target="_blank" rel="noopener noreferrer">' +
          t('storage_gdrive_setup_docs_link', 'Google Drive setup guide') + '</a> — ' +
          t('storage_gdrive_setup_docs_intro', 'Enable the Google Drive API on your OAuth project, set the redirect URI, then Connect before Save.') + '</p>';
      }
      if (type === 'dropbox' && backupridgeAdmin.storageDocs && backupridgeAdmin.storageDocs.dropbox) {
        html += '<p class="backupridge-form-group__help"><a href="' + String(backupridgeAdmin.storageDocs.dropbox).replace(/"/g, '&quot;') + '" target="_blank" rel="noopener noreferrer">' +
          t('storage_dropbox_setup_docs_link', 'Dropbox setup guide') + '</a> — ' +
          t('storage_dropbox_setup_docs_intro', 'Enable file permissions in the Dropbox app console, click Submit, set the redirect URI, then Connect before Save.') + '</p>';
      }
      if (type === 'onedrive' && backupridgeAdmin.storageDocs && backupridgeAdmin.storageDocs.onedrive) {
        html += '<p class="backupridge-form-group__help"><a href="' + String(backupridgeAdmin.storageDocs.onedrive).replace(/"/g, '&quot;') + '" target="_blank" rel="noopener noreferrer">' +
          t('storage_onedrive_setup_docs_link', 'OneDrive setup guide') + '</a> — ' +
          t('storage_onedrive_setup_docs_intro', 'Azure: personal accounts app, redirect URI without query string (wp-admin/admin.php), Graph permissions, then Connect before Save.') + '</p>';
      }
      html += '<div class="backupridge-form-group"><button type="button" class="backupridge-btn backupridge-btn--primary backupridge-storage-oauth-btn" data-provider="' + type + '">Connect with ' + (type === 'gdrive' ? 'Google' : type === 'dropbox' ? 'Dropbox' : 'Microsoft') + '</button>' +
        '<p class="backupridge-form-group__help">You will be redirected to sign in, then returned here. Name this provider and save.</p></div>';
    }
    if (type === 's3' && backupridgeAdmin.storageDocs && backupridgeAdmin.storageDocs.s3) {
      html += '<p class="backupridge-form-group__help"><a href="' + String(backupridgeAdmin.storageDocs.s3).replace(/"/g, '&quot;') + '" target="_blank" rel="noopener noreferrer">' +
        t('storage_s3_setup_docs_link', 'Amazon S3 setup guide') + '</a> — ' +
        t('storage_s3_setup_docs_intro', 'Dedicated backup bucket: IAM ListBucket on the bucket and PutObject on bucket/* so Remote path can change. BackupRidge creates the folder automatically. Leave custom endpoint empty for AWS.') + '</p>';
      html += '<p class="backupridge-form-group__help">Custom endpoint supports S3-compatible providers (for example Wasabi, MinIO, and DigitalOcean Spaces).</p>';
    }
    if (type === 'r2' && backupridgeAdmin.storageDocs && backupridgeAdmin.storageDocs.r2) {
      html += '<p class="backupridge-form-group__help"><a href="' + String(backupridgeAdmin.storageDocs.r2).replace(/"/g, '&quot;') + '" target="_blank" rel="noopener noreferrer">' +
        t('storage_r2_setup_docs_link', 'Cloudflare R2 setup guide') + '</a> — ' +
        t('storage_r2_setup_docs_intro', 'R2 Overview: copy S3 API from Account details; create an Account API token via { } Manage (or Manage account → Account API tokens). Permission Object Read & Write.') + '</p>';
    }
    if (type === 'b2' && backupridgeAdmin.storageDocs && backupridgeAdmin.storageDocs.b2) {
      html += '<p class="backupridge-form-group__help"><a href="' + String(backupridgeAdmin.storageDocs.b2).replace(/"/g, '&quot;') + '" target="_blank" rel="noopener noreferrer">' +
        t('storage_b2_setup_docs_link', 'Backblaze B2 setup guide') + '</a> — ' +
        t('storage_b2_setup_docs_intro', 'Use the Bucket ID (not the bucket name) and an application key with read/write access to that bucket.') + '</p>';
    }
    fieldsEl.innerHTML = html;
    if (isOAuth) {
      var ownFields = fieldsEl.querySelector('.backupridge-storage-oauth-own-fields');
      var radios = fieldsEl.querySelectorAll('input[name="backupridge_oauth_mode"]');
      var toggleOwnFields = function() {
        var own = fieldsEl.querySelector('input[name="backupridge_oauth_mode"][value="own"]');
        if (ownFields) ownFields.style.display = own && own.checked ? '' : 'none';
      };
      radios.forEach(function(r) { r.addEventListener('change', toggleOwnFields); });
      toggleOwnFields();
      var oauthBtn = fieldsEl.querySelector('.backupridge-storage-oauth-btn');
    }
  }


  function getConfigFromForm() {
    var pathEl = document.getElementById('backupridge-storage-path');
    var type = state.selectedType || 's3';
    var path = pathEl ? pathEl.value.trim() : '';
    var config = { remote_path: normalizeRemotePath(path, type) };
    var fields = providerFields[type];
    if (!fields) return config;
    var isEdit = !!state.editingProviderId;
    fields.forEach(function(f) {
      var el = document.querySelector('#backupridge-storage-provider-fields [name="' + f.name + '"]');
      if (!el) return;
      var val = f.type === 'checkbox' ? (el.checked ? '1' : '') : (el.value ? el.value.trim() : '');
      var isSecret = f.type === 'password' || f.name === 'private_key' || f.name === 'secret_key' || f.name === 'application_key' || f.name === 'client_secret';
      if (isSecret && isEdit && (val === '' || val === SENTINEL_KEEP)) {
        config[f.name] = SENTINEL_KEEP;
      } else if (f.type === 'checkbox') {
        config[f.name] = el.checked;
      } else {
        config[f.name] = val;
      }
    });
    return config;
  }

  /**
   * Get icon markup for a provider type from the Add Storage modal (single source of truth).
   * Reads the same icon DOM used by the modal's provider type cards.
   *
   * @param {string} providerType Lowercase provider type (local, s3, r2, etc.).
   * @returns {string} HTML string for the icon.
   */
  function getProviderIconFromModal( providerType ) {
    var modal = document.getElementById('backupridge-storage-modal');
    if (!modal) return '';
    var card = modal.querySelector('.backupridge-provider-type-card[data-type="' + providerType + '"]');
    if (card) {
      var iconEl = card.querySelector('.backupridge-provider-type-card__icon');
      if (iconEl && iconEl.innerHTML && iconEl.innerHTML.trim() !== '') {
        return iconEl.innerHTML.trim();
      }
    }
    var icons = (typeof backupridgeAdmin !== 'undefined' && backupridgeAdmin.storage && backupridgeAdmin.storage.providerIcons)
      ? backupridgeAdmin.storage.providerIcons : {};
    if (icons[providerType] && String(icons[providerType]).trim() !== '') {
      return String(icons[providerType]).trim();
    }
    return '';
  }

  function refreshGrid() {
    var grid = document.getElementById('backupridge-storage-grid');
    var emptyState = document.getElementById('backupridge-empty-state-no-storage');
    var gridHeader = document.getElementById('backupridge-storage-grid-header');
    if (!grid || !window.backupridgeAdmin || !window.backupridgeAdmin.settings) return;
    var providers = window.backupridgeAdmin.settings.storage_providers || {};
    // them out of storage_providers and lists them here so they render as inert cards.
    var lockedProviders = window.backupridgeAdmin.settings.storage_providers_locked || {};
    grid.innerHTML = '';
    if (Object.keys(providers).length === 0 && Object.keys(lockedProviders).length === 0) {
      grid.style.display = 'none';
      if (gridHeader) gridHeader.style.display = 'none';
      if (emptyState) emptyState.style.display = 'block';
      return;
    }
    grid.style.display = '';
    if (gridHeader) gridHeader.style.display = '';
    if (emptyState) emptyState.style.display = 'none';
    var typeLabels = { local: 'Local', ftp: 'FTP', sftp: 'SFTP', s3: 'Amazon S3', r2: 'Cloudflare R2', gdrive: 'Google Drive', dropbox: 'Dropbox', onedrive: 'OneDrive', b2: 'Backblaze B2' };
    Object.keys(providers).forEach(function(id) {
      var p = providers[id];
      var name = (p && p.name) ? p.name : id;
      var type = (p && p.type) ? (typeLabels[p.type] || p.type) : '';
      var path = normalizeRemotePath((p && p.remote_path) ? p.remote_path : '/backups', (p && p.type) ? p.type : 's3');
      var nameEsc = escapeHtmlBr(name);
      var typeEsc = escapeHtmlBr(type);
      var pathEsc = escapeHtmlBr(path);
      var idAttr = escapeAttrBr(id);
      var providerType = (p && p.type) ? String(p.type).toLowerCase() : 's3';
      var icon = getProviderIconFromModal( providerType );
      var status = (p && p.status) ? String(p.status) : 'not_tested';
      // The token endpoint refused this destination's OAuth sign-in for good (#1524): say what
      // fixes it rather than a bare "Unavailable".
      var needsReconnect = !!(p && p.needs_reconnect) && status !== 'available';
      var isError = needsReconnect || status === 'unavailable' || status === 'key_mismatch';
      var statusClass = status === 'available' ? 'backupridge-badge--success' : (isError ? 'backupridge-badge--error' : 'backupridge-badge--secondary');
      var statusText = needsReconnect
        ? escapeHtmlBr(t('needsReconnect', '%s needs to be reconnected').replace('%s', type || name))
        : (status === 'available' ? t('connected', 'Connected') : (status === 'unavailable' ? t('unavailable', 'Unavailable') : (status === 'key_mismatch' ? t('keyMismatch', 'Key mismatch — re-enter credentials') : t('notTested', 'Not tested'))));
      var quota = p && p.quota && typeof p.quota.used === 'number' && typeof p.quota.total === 'number' && p.quota.total > 0 ? p.quota : null;
      var quotaHtml = '';
      if (quota) {
        var pct = Math.round((quota.used / quota.total) * 100);
        var pctBadgeClass = pct >= 90 ? 'backupridge-badge--error' : (pct >= 75 ? 'backupridge-badge--warning' : 'backupridge-badge--secondary');
        quotaHtml = '<div class="backupridge-storage-card__detail"><strong>' + t('quotaLabel', 'Storage:') + '</strong> ' +
          '<span>' + escapeHtmlBr(formatBytes(quota.used)) + ' ' + t('quotaOf', 'of') + ' ' + escapeHtmlBr(formatBytes(quota.total)) + '</span> ' +
          '<span class="backupridge-badge ' + pctBadgeClass + '">' + pct + '%</span></div>';
      }
      var card = document.createElement('div');
      card.className = 'backupridge-storage-card';
      card.setAttribute('data-provider-id', id);
      card.innerHTML = '<div class="backupridge-storage-card__header">' +
        '<div class="backupridge-storage-card__icon">' + icon + '</div>' +
        '<div class="backupridge-storage-card__title-group"><h3 class="backupridge-storage-card__title">' + nameEsc + '</h3>' +
        '<span class="backupridge-badge ' + statusClass + '">' + statusText + '</span></div>' +
        '<div class="backupridge-storage-card__actions">' +
        '<button type="button" class="backupridge-btn backupridge-btn--icon backupridge-storage-edit" aria-label="' + t('edit', 'Edit') + '" data-provider-id="' + idAttr + '"><span class="dashicons dashicons-edit" aria-hidden="true"></span></button>' +
        '<button type="button" class="backupridge-btn backupridge-btn--icon backupridge-storage-delete" aria-label="' + t('delete', 'Delete') + '" data-provider-id="' + idAttr + '"><span class="dashicons dashicons-trash" aria-hidden="true"></span></button></div></div>' +
        '<div class="backupridge-storage-card__body">' +
        '<div class="backupridge-storage-card__detail"><strong>' + t('typeLabel', 'Type:') + '</strong> <span>' + typeEsc + '</span></div>' +
        '<div class="backupridge-storage-card__detail"><strong>' + t('pathLabel', 'Path:') + '</strong> <span>' + pathEsc + '</span></div>' + quotaHtml + '</div>' +
        '<div class="backupridge-storage-card__footer">' +
        '<button type="button" class="backupridge-btn backupridge-btn--secondary backupridge-btn--sm backupridge-storage-scan-orphans" data-provider-id="' + idAttr + '">' + t('scanForOrphans', 'Find backups in this storage') + '</button>' +
        '<button type="button" class="backupridge-btn backupridge-btn--secondary backupridge-btn--sm backupridge-storage-test" data-provider-id="' + idAttr + '">' + t('testConnection', 'Test Connection') + '</button></div>' +
        '<div class="backupridge-storage-card__orphans" data-provider-id="' + idAttr + '" style="display: none;"></div>';
      grid.appendChild(card);
    });
    Object.keys(lockedProviders).forEach(function(id) {
      var lp = lockedProviders[id] || {};
      var lpName = lp.name ? lp.name : id;
      var lpType = lp.type ? (typeLabels[lp.type] || lp.type) : '';
      var lpIdAttr = escapeAttrBr(id);
      // lp.message is server-produced get_invalid_provider_type_message() text.
      var lpMessage = lp.message ? String(lp.message) : t('requiresProCardHint', 'This destination requires BackupRidge Pro.');
      var lockedCard = document.createElement('div');
      lockedCard.className = 'backupridge-storage-card backupridge-storage-card--locked';
      lockedCard.setAttribute('data-provider-id', id);
      lockedCard.innerHTML = '<div class="backupridge-storage-card__header">' +
        '<div class="backupridge-storage-card__icon">' + getProviderIconFromModal(String(lp.type || '').toLowerCase()) + '</div>' +
        '<div class="backupridge-storage-card__title-group"><h3 class="backupridge-storage-card__title">' + escapeHtmlBr(lpName) + '</h3>' +
        '<span class="backupridge-badge backupridge-badge--warning">' + escapeHtmlBr(t('requiresProBadge', 'Requires Pro')) + '</span></div>' +
        '<div class="backupridge-storage-card__actions">' +
        '<button type="button" class="backupridge-btn backupridge-btn--icon backupridge-storage-delete" aria-label="' + escapeAttrBr(t('delete', 'Delete')) + '" data-provider-id="' + lpIdAttr + '"><span class="dashicons dashicons-trash" aria-hidden="true"></span></button></div></div>' +
        '<div class="backupridge-storage-card__body">' +
        '<div class="backupridge-storage-card__detail"><strong>' + t('typeLabel', 'Type:') + '</strong> <span>' + escapeHtmlBr(lpType) + '</span></div>' +
        '<div class="backupridge-storage-card__detail">' + escapeHtmlBr(lpMessage) + '</div>' +
        '<div class="backupridge-storage-card__detail">' + escapeHtmlBr(t('requiresProCardHint', 'This destination was set up with BackupRidge Pro. It is inactive here and backups are not sent to it. You can remove it, or reinstall BackupRidge Pro to use it again.')) + '</div></div>';
      grid.appendChild(lockedCard);
    });
    bindCardActions();
  }

  function bindCardActions() {
    document.querySelectorAll('.backupridge-storage-edit').forEach(function(btn) {
      btn.addEventListener('click', handleEditClick);
    });
    document.querySelectorAll('.backupridge-storage-delete').forEach(function(btn) {
      btn.addEventListener('click', handleDeleteClick);
    });
    document.querySelectorAll('.backupridge-storage-test').forEach(function(btn) {
      btn.addEventListener('click', handleTestClick);
    });
    document.querySelectorAll('.backupridge-storage-scan-orphans').forEach(function(btn) {
      btn.addEventListener('click', handleScanOrphansClick);
    });
  }

  function handleEditClick(e) {
    var id = e.currentTarget.getAttribute('data-provider-id');
    var providers = (window.backupridgeAdmin && window.backupridgeAdmin.settings && window.backupridgeAdmin.settings.storage_providers) || {};
    var p = providers[id];
    if (!p) return;
    state.editingProviderId = id;
    state.selectedType = p.type || 's3';
    // Open modal first, then configure
    if (backupridgeAdmin.Modal && getModal()) {
      backupridgeAdmin.Modal.open('backupridge-storage-modal');
    }
    // Wait a tick for modal to open, then configure
    setTimeout(function() {
      var nameEl = document.getElementById('backupridge-storage-name');
      var pathEl = document.getElementById('backupridge-storage-path');
      if (nameEl) nameEl.value = p.name || '';
      if (pathEl) pathEl.value = normalizeRemotePath(p.remote_path || defaultRemotePathForType(state.selectedType), state.selectedType);
      showStepConfig();
      var existingConfig = (p.config && typeof p.config === 'object') ? p.config : null;
      renderProviderFields(state.selectedType, true, existingConfig);
    }, 100);
  }

  // Providers with a real OAuth revoke endpoint (#972) -- kept in sync with
  // RevocableProviderInterface implementers that actually revoke (OneDrive
  // implements the interface too but always reports unsupported, so it's
  // left out here rather than offering a checkbox that can't do anything).
  var REVOCABLE_PROVIDER_TYPES = ['gdrive', 'dropbox'];

  function handleDeleteClick(e) {
    var id = e.currentTarget.getAttribute('data-provider-id');
    if (!id) return;
    state.pendingDeleteId = id;
    var providers = (window.backupridgeAdmin && window.backupridgeAdmin.settings && window.backupridgeAdmin.settings.storage_providers) || {};
    var p = providers[id];
    var revokeWrap = document.getElementById('backupridge-delete-storage-modal-revoke-wrap');
    var revokeCheckbox = document.getElementById('backupridge-delete-storage-modal-revoke');
    var showRevoke = !!(p && REVOCABLE_PROVIDER_TYPES.indexOf(p.type) !== -1);
    if (revokeWrap) revokeWrap.style.display = showRevoke ? '' : 'none';
    if (revokeCheckbox) revokeCheckbox.checked = showRevoke;
    if (backupridgeAdmin.Modal && backupridgeAdmin.Modal.open) {
      backupridgeAdmin.Modal.open('backupridge-delete-storage-modal');
    }
  }

  function performDeleteAndCloseModal() {
    var id = state.pendingDeleteId;
    state.pendingDeleteId = null;
    var revokeCheckbox = document.getElementById('backupridge-delete-storage-modal-revoke');
    var revoke = (revokeCheckbox && revokeCheckbox.checked) ? '1' : '0';
    if (backupridgeAdmin.Modal && backupridgeAdmin.Modal.close) {
      backupridgeAdmin.Modal.close('backupridge-delete-storage-modal');
    }
    if (!id) return;
    backupridgeAdmin.Core.ajax('backupridge_delete_storage', { provider_id: id, revoke: revoke }, function(res) {
      if (res.success) {
        if (backupridgeAdmin.Toast) backupridgeAdmin.Toast.show('success', res.data && res.data.message ? res.data.message : t('storage_provider_removed', 'Provider removed.'));
        if (window.backupridgeAdmin && window.backupridgeAdmin.settings && window.backupridgeAdmin.settings.storage_providers) {
          delete window.backupridgeAdmin.settings.storage_providers[id];
        }
        if (window.backupridgeAdmin && window.backupridgeAdmin.settings && window.backupridgeAdmin.settings.storage_providers_locked) {
          delete window.backupridgeAdmin.settings.storage_providers_locked[id];
        }
        refreshGrid();
      } else {
        if (backupridgeAdmin.Toast) backupridgeAdmin.Toast.show('error', (res.data && res.data.message) || t('storage_delete_failed', 'Delete failed.'));
      }
    });
  }

  function handleTestClick(e) {
    var id = e.currentTarget.getAttribute('data-provider-id');
    if (!id) return;
    // Guard against a stray double-click (or a click racing another in-flight test for the
    // same provider) sending a second concurrent backupridge_test_storage request (#970).
    if (state.testsInProgress[id]) return;
    state.testsInProgress[id] = true;
    var btn = e.currentTarget;
    btn.disabled = true;
    backupridgeAdmin.Core.ajax('backupridge_test_storage', { provider_id: id }, function(res) {
      delete state.testsInProgress[id];
      btn.disabled = false;
      // code 409 means a concurrent test was already running for this provider (#970) --
      // nothing was actually tested, so the cached status must not be flipped to unavailable.
      var locked = !res.success && res.data && res.data.code === 409;
      if (!locked && window.backupridgeAdmin && window.backupridgeAdmin.settings && window.backupridgeAdmin.settings.storage_providers && window.backupridgeAdmin.settings.storage_providers[id]) {
        window.backupridgeAdmin.settings.storage_providers[id].status = res.success ? 'available' : 'unavailable';
        if (res.success) {
          delete window.backupridgeAdmin.settings.storage_providers[id].needs_reconnect;
        }
        // Surface get_quota() (#1098) if the test returned it -- most providers
        // return null (no quota concept), in which case the card shows nothing extra.
        window.backupridgeAdmin.settings.storage_providers[id].quota = (res.success && res.data && res.data.quota) ? res.data.quota : null;
      }
      refreshGrid();
      if (res.success && backupridgeAdmin.Toast) {
        backupridgeAdmin.Toast.show('success', (res.data && res.data.message) ? res.data.message : t('connectionTested', 'Connection test successful.'));
      } else {
        if (backupridgeAdmin.Toast) backupridgeAdmin.Toast.show('error', (res.data && res.data.message) ? res.data.message : t('connectionFailed', 'Connection test failed.'));
      }
    });
  }

  /**
   * Render a table of remote archive groups this site's history does not track, for one provider.
   *
   * Two audiences share this table. The maintenance one (#459/#460) gets a per-group Delete on
   * deletable classifications and an Ignore on every row. The disaster-recovery one (#716) — a
   * rebuilt site that just connected the bucket its predecessor backed up to — gets "Add to
   * Backup History" on adoptable rows, which is the only route from "my backups are visible" to
   * "my backups are restorable". Adoptability comes from the server's `adoptable` flag rather
   * than a rule duplicated here, and the adopt endpoint re-derives it server-side regardless of
   * what this render decides.
   *
   * @param {HTMLElement} panel Container element for this provider's results. Falls back to this
   *   element's `data-provider-id` attribute when providerId isn't passed explicitly.
   * @param {Array} groups Backup groups from the scan_remote_orphans AJAX response.
   * @param {string} [providerId] Provider these groups belong to, for the action buttons'
   *   data attributes.
   * @returns {void}
   */
  function renderOrphanResults(panel, groups, providerId) {
    if (!groups || groups.length === 0) {
      panel.innerHTML = '<p class="backupridge-text-secondary">' + t('noOrphansFound', 'No backups found here that are missing from your history.') + '</p>';
      panel.style.display = '';
      return;
    }
    providerId = providerId || panel.getAttribute('data-provider-id') || '';
    var rows = groups.map(function(g) {
      var labelPair = ORPHAN_CLASS_LABEL_KEYS[g.classification] || [null, g.classification];
      var label = t(labelPair[0], labelPair[1]);
      var hintPair = ORPHAN_CLASS_HINT_KEYS[g.classification];
      var hint = hintPair ? t(hintPair[0], hintPair[1]) : '';
      var badgeClass = ORPHAN_CLASS_BADGE_VARIANT[g.classification] || 'backupridge-badge--primary';
      var modified = g.modified ? new Date(g.modified * 1000).toLocaleString() : '';
      var deletable = ORPHAN_DELETABLE_CLASSES.indexOf(g.classification) !== -1;
      var adoptBtn = g.adoptable
        ? '<button type="button" class="backupridge-btn backupridge-btn--primary backupridge-btn--sm backupridge-orphan-adopt" data-provider-id="' + escapeAttrBr(providerId) + '" data-group-key="' + escapeAttrBr(g.key) + '">' + t('orphanAdopt', 'Add to Backup History') + '</button>'
        : '';
      // Separate, always-confirmed action (#717) — never merged into adoptBtn's styling or
      // click handler, since a foreign-classified group is a guess the user must confirm every
      // time, not just when it would exceed retention.
      var adoptForeignBtn = g.foreign_adoptable
        ? '<button type="button" class="backupridge-btn backupridge-btn--warning backupridge-btn--sm backupridge-orphan-adopt-foreign" data-provider-id="' + escapeAttrBr(providerId) + '" data-group-key="' + escapeAttrBr(g.key) + '">' + t('orphanAdoptForeign', 'Adopt from another site…') + '</button>'
        : '';
      var deleteBtn = deletable
        ? '<button type="button" class="backupridge-btn backupridge-btn--danger backupridge-btn--sm backupridge-orphan-delete" data-provider-id="' + escapeAttrBr(providerId) + '" data-group-key="' + escapeAttrBr(g.key) + '">' + t('orphanDelete', 'Delete') + '</button>'
        : '';
      var ignoreBtn = '<button type="button" class="backupridge-btn backupridge-btn--secondary backupridge-btn--sm backupridge-orphan-ignore" data-provider-id="' + escapeAttrBr(providerId) + '" data-key="' + escapeAttrBr(g.key) + '">' + t('ignoreOrphanGroup', 'Ignore') + '</button>';
      var hintHtml = hint ? '<div class="backupridge-text-secondary backupridge-text-small">' + escapeHtmlBr(hint) + '</div>' : '';
      return '<tr data-orphan-key="' + escapeAttrBr(g.key) + '">' +
        '<td>' + escapeHtmlBr(g.key) + '</td>' +
        '<td><span class="backupridge-badge ' + badgeClass + '">' + escapeHtmlBr(label) + '</span>' + hintHtml + '</td>' +
        '<td>' + escapeHtmlBr(String(g.part_count)) + '</td>' +
        '<td>' + escapeHtmlBr(formatBytes(g.total_size)) + '</td>' +
        '<td>' + escapeHtmlBr(modified) + '</td>' +
        '<td>' + adoptBtn + ' ' + adoptForeignBtn + ' ' + deleteBtn + ' ' + ignoreBtn + '</td>' +
        '</tr>';
    }).join('');
    // Bulk reclaim (#1424): only when at least one row is deletable. The click handler asks the
    // server for a fresh preview and confirms with the real count/size before deleting anything.
    var hasDeletable = groups.some(function(g) { return ORPHAN_DELETABLE_CLASSES.indexOf(g.classification) !== -1; });
    var pruneBar = hasDeletable
      ? '<p><button type="button" class="backupridge-btn backupridge-btn--danger backupridge-btn--sm backupridge-orphan-prune-all" data-provider-id="' + escapeAttrBr(providerId) + '">' + t('orphanPruneAll', 'Delete all leftover backups…') + '</button></p>'
      : '';
    panel.innerHTML = pruneBar + '<div class="backupridge-table-container"><table class="backupridge-table backupridge-table--orphans">' +
      '<thead><tr>' +
      '<th>' + t('orphanColGroup', 'Backup') + '</th>' +
      '<th>' + t('orphanColClass', 'Status') + '</th>' +
      '<th>' + t('orphanColParts', 'Parts') + '</th>' +
      '<th>' + t('orphanColSize', 'Size') + '</th>' +
      '<th>' + t('orphanColModified', 'Modified') + '</th>' +
      '<th></th>' +
      '</tr></thead><tbody>' + rows + '</tbody></table></div>';
    panel.style.display = '';
    panel.querySelectorAll('.backupridge-orphan-adopt').forEach(function(btn) {
      btn.addEventListener('click', handleAdoptOrphanClick);
    });
    panel.querySelectorAll('.backupridge-orphan-adopt-foreign').forEach(function(btn) {
      btn.addEventListener('click', handleAdoptForeignOrphanClick);
    });
    panel.querySelectorAll('.backupridge-orphan-delete').forEach(function(btn) {
      btn.addEventListener('click', handleDeleteOrphanGroupClick);
    });
    panel.querySelectorAll('.backupridge-orphan-ignore').forEach(function(btn) {
      btn.addEventListener('click', handleDismissOrphanClick);
    });
    panel.querySelectorAll('.backupridge-orphan-prune-all').forEach(function(btn) {
      btn.addEventListener('click', handlePruneAllOrphansClick);
    });
  }

  /**
   * Handle "Delete all leftover backups" (#1424). Two requests: a preview that deletes nothing,
   * then — after the user confirms the server's real count and size — the delete itself. The
   * server decides what is deletable (pinned and ignored groups are never included), so this
   * only relays the numbers. Re-runs the scan afterwards so the table shows what remains.
   *
   * @param {Event} e Click event from a .backupridge-orphan-prune-all button.
   * @returns {void}
   */
  function handlePruneAllOrphansClick(e) {
    var btn = e.currentTarget;
    var providerId = btn.getAttribute('data-provider-id');
    if (!providerId) return;
    btn.disabled = true;
    var toastError = function(res, fallback) {
      var msg = (res && res.data && res.data.message) ? res.data.message : fallback;
      if (backupridgeAdmin.Toast) backupridgeAdmin.Toast.show('error', msg);
    };
    backupridgeAdmin.Core.ajax('backupridge_prune_remote_orphans', { provider_id: providerId }, function(preview) {
      if (!preview || !preview.success) {
        btn.disabled = false;
        toastError(preview, t('orphanPruneFailed', 'Could not delete leftover backups.'));
        return;
      }
      var count = preview.data.group_count || 0;
      if (count === 0) {
        btn.disabled = false;
        if (backupridgeAdmin.Toast) backupridgeAdmin.Toast.show('info', t('orphanPruneNothing', 'Nothing here can be safely deleted.'));
        return;
      }
      var prompt = t('orphanPruneConfirm', 'Delete %1$d leftover backup(s), freeing about %2$s? Backups you pinned or chose to ignore are kept. This cannot be undone.')
        .replace('%1$d', count)
        .replace('%2$s', formatBytes(preview.data.bytes || 0));
      if (!window.confirm(prompt)) {
        btn.disabled = false;
        return;
      }
      backupridgeAdmin.Core.ajax('backupridge_prune_remote_orphans', { provider_id: providerId, confirm: 1 }, function(res) {
        btn.disabled = false;
        if (res && res.success) {
          if (backupridgeAdmin.Toast) backupridgeAdmin.Toast.show(res.data.partial ? 'warning' : 'success', res.data.message || t('orphanDeleted', 'Orphaned files deleted.'));
          var scanBtn = document.querySelector('.backupridge-storage-scan-orphans[data-provider-id="' + providerId + '"]');
          if (scanBtn) scanBtn.click();
        } else {
          toastError(res, t('orphanPruneFailed', 'Could not delete leftover backups.'));
        }
      });
    });
  }

  /**
   * Handle "Add to Backup History" on a scanned remote backup (#462, the #716 DR path).
   *
   * Two-step whenever adopting would push this storage's retention pool past the configured
   * limit: the first request writes nothing and answers `requires_confirmation` with the server's
   * message, which is shown verbatim before retrying with `confirmed`. The warning matters
   * because an adopted stem does join the *remote* retention pool, so the next cleanup on this
   * provider could prune a real backup to get back under the limit.
   *
   * @param {Event} e Click event from a `.backupridge-orphan-adopt` button.
   * @returns {void}
   */
  function handleAdoptOrphanClick(e) {
    var btn = e.currentTarget;
    var providerId = btn.getAttribute('data-provider-id');
    var groupKey = btn.getAttribute('data-group-key');
    if (!providerId || !groupKey) return;

    var send = function(confirmed) {
      btn.disabled = true;
      var originalText = btn.textContent;
      btn.textContent = t('orphanAdopting', 'Adding…');
      var payload = { provider_id: providerId, group_key: groupKey };
      if (confirmed) payload.confirmed = '1';
      backupridgeAdmin.Core.ajax('backupridge_adopt_remote_backup', payload, function(res) {
        btn.disabled = false;
        btn.textContent = originalText;
        if (!res || !res.success) {
          var msg = (res && res.data && res.data.message) ? res.data.message : t('orphanAdoptFailed', 'Could not add this backup.');
          if (backupridgeAdmin.Toast) backupridgeAdmin.Toast.show('error', msg);
          return;
        }
        if (res.data && res.data.requires_confirmation) {
          if (window.confirm(res.data.message || t('orphanAdoptRetentionConfirm', 'Adding this backup exceeds your retention limit. Add it anyway?'))) {
            send(true);
          }
          return;
        }
        if (backupridgeAdmin.Toast) {
          backupridgeAdmin.Toast.show('success', (res.data && res.data.message) || t('orphanAdopted', 'Backup added to Backup History.'));
        }
        // The row is no longer untracked, so it will not come back in the next scan; drop it now
        // rather than making the user rescan to see that the action took effect.
        var row = btn.closest('tr');
        if (row && row.parentNode) row.parentNode.removeChild(row);
      });
    };

    send(false);
  }

  /**
   * Handle "Adopt from another site…" on a foreign-classified scanned backup (#717) — the
   * cross-domain counterpart of handleAdoptOrphanClick().
   *
   * Always two-step, unlike handleAdoptOrphanClick(): the server answers `requires_confirmation`
   * on every unconfirmed call here, not only when adopting would exceed retention, because a
   * foreign-classified group is always a guess about who it belongs to. The server's message
   * (which folds in the retention warning too, when that also applies) is shown via
   * window.confirm before retrying with `confirmed`.
   *
   * @param {Event} e Click event from a `.backupridge-orphan-adopt-foreign` button.
   * @returns {void}
   */
  function handleAdoptForeignOrphanClick(e) {
    var btn = e.currentTarget;
    var providerId = btn.getAttribute('data-provider-id');
    var groupKey = btn.getAttribute('data-group-key');
    if (!providerId || !groupKey) return;

    var send = function(confirmed) {
      btn.disabled = true;
      var originalText = btn.textContent;
      btn.textContent = t('orphanAdopting', 'Adding…');
      var payload = { provider_id: providerId, group_key: groupKey };
      if (confirmed) payload.confirmed = '1';
      backupridgeAdmin.Core.ajax('backupridge_adopt_foreign_backup', payload, function(res) {
        btn.disabled = false;
        btn.textContent = originalText;
        if (!res || !res.success) {
          var msg = (res && res.data && res.data.message) ? res.data.message : t('orphanAdoptFailed', 'Could not add this backup.');
          if (backupridgeAdmin.Toast) backupridgeAdmin.Toast.show('error', msg);
          return;
        }
        if (res.data && res.data.requires_confirmation) {
          if (window.confirm(res.data.message || t('orphanAdoptForeignConfirm', 'This backup does not match this site’s name. Adopt it anyway?'))) {
            send(true);
          }
          return;
        }
        if (backupridgeAdmin.Toast) {
          backupridgeAdmin.Toast.show('success', (res.data && res.data.message) || t('orphanAdopted', 'Backup added to Backup History.'));
        }
        var row = btn.closest('tr');
        if (row && row.parentNode) row.parentNode.removeChild(row);
      });
    };

    send(false);
  }

  /**
   * Handle a per-group orphan delete click. Always requires an explicit confirm (#459) — there is
   * the separate bulk action (#1424) is confirmed against a server preview.
   *
   * @param {Event} e Click event from a .backupridge-orphan-delete button.
   * @returns {void}
   */
  function handleDeleteOrphanGroupClick(e) {
    var btn = e.currentTarget;
    var providerId = btn.getAttribute('data-provider-id');
    var groupKey = btn.getAttribute('data-group-key');
    if (!providerId || !groupKey) return;
    if (!window.confirm(t('orphanDeleteConfirm', 'Delete this orphaned file group? This cannot be undone.'))) {
      return;
    }
    btn.disabled = true;
    backupridgeAdmin.Core.ajax('backupridge_delete_remote_orphan_group', { provider_id: providerId, group_key: groupKey }, function(res) {
      if (res && res.success) {
        if (backupridgeAdmin.Toast) backupridgeAdmin.Toast.show('success', (res.data && res.data.message) || t('orphanDeleted', 'Orphaned files deleted.'));
        var row = btn.closest('tr');
        if (row && row.parentNode) row.parentNode.removeChild(row);
      } else {
        btn.disabled = false;
        var msg = (res && res.data && res.data.message) ? res.data.message : t('orphanDeleteFailed', 'Delete failed.');
        if (backupridgeAdmin.Toast) backupridgeAdmin.Toast.show('error', msg);
      }
    });
  }

  /**
   * Handle clicking a rendered orphan row's "Ignore" button: persist the dismissal via
   * dismiss_orphan_group (#460), then drop the row from view on success so the ignored group
   * disappears immediately rather than waiting for the next scan.
   *
   * @param {Event} e Click event from a `.backupridge-orphan-ignore` button.
   * @returns {void}
   */
  function handleDismissOrphanClick(e) {
    var btn = e.currentTarget;
    var providerId = btn.getAttribute('data-provider-id');
    var key = btn.getAttribute('data-key');
    if (!providerId || !key) return;
    btn.disabled = true;
    backupridgeAdmin.Core.ajax('backupridge_dismiss_orphan_group', { provider_id: providerId, key: key }, function(res) {
      if (res && res.success) {
        var row = btn.closest('tr');
        if (row && row.parentNode) row.parentNode.removeChild(row);
        if (backupridgeAdmin.Toast) {
          backupridgeAdmin.Toast.show('success', (res.data && res.data.message) ? res.data.message : t('orphanGroupIgnored', 'Orphan group ignored.'));
        }
      } else {
        btn.disabled = false;
        var msg = (res && res.data && res.data.message) ? res.data.message : t('orphanIgnoreFailed', 'Failed to ignore orphan group.');
        if (backupridgeAdmin.Toast) backupridgeAdmin.Toast.show('error', msg);
      }
    });
  }

  var TEMP_DIR_STATE_LABEL_KEYS = {
    in_use: ['tempDirsStateInUse', 'In use'],
    recent: ['tempDirsStateRecent', 'Recently written'],
    orphaned: ['tempDirsStateOrphaned', 'Leftover']
  };

  var TEMP_DIR_STATE_BADGE_VARIANT = {
    in_use: 'backupridge-badge--info',
    recent: 'backupridge-badge--secondary',
    orphaned: 'backupridge-badge--warning'
  };

  /**
   * Render the local job working directories under uploads/backupridge/tmp (#621).
   *
   * Only directories the server reported as deletable get a delete button — a directory a
   * running job still owns, or one written to moments ago, gets none. The server re-runs both
   * checks on the delete request regardless of what this render decides.
   *
   * @param {HTMLElement} panel Container for the results table.
   * @param {Array} entries Entries from the scan_temp_dirs AJAX response.
   * @returns {void}
   */
  function renderTempDirResults(panel, entries) {
    if (!entries || entries.length === 0) {
      panel.innerHTML = '<p class="backupridge-text-secondary">' + t('tempDirsNone', 'No temporary files left over. Nothing to reclaim.') + '</p>';
      panel.style.display = '';
      return;
    }
    var rows = entries.map(function(entry) {
      var labelPair = TEMP_DIR_STATE_LABEL_KEYS[entry.state] || [null, entry.state];
      var label = t(labelPair[0], labelPair[1]);
      var badgeClass = TEMP_DIR_STATE_BADGE_VARIANT[entry.state] || 'backupridge-badge--secondary';
      var modified = entry.modified ? new Date(entry.modified * 1000).toLocaleString() : '';
      var deleteBtn = entry.deletable
        ? '<button type="button" class="backupridge-btn backupridge-btn--danger backupridge-btn--sm backupridge-temp-dir-delete" data-name="' + escapeAttrBr(entry.name) + '">' + t('tempDirsDelete', 'Delete') + '</button>'
        : '';
      return '<tr data-temp-dir="' + escapeAttrBr(entry.name) + '">' +
        '<td>' + escapeHtmlBr(entry.name) + '</td>' +
        '<td><span class="backupridge-badge ' + badgeClass + '">' + escapeHtmlBr(label) + '</span></td>' +
        '<td>' + escapeHtmlBr(formatBytes(entry.bytes)) + '</td>' +
        '<td>' + escapeHtmlBr(modified) + '</td>' +
        '<td>' + deleteBtn + '</td>' +
        '</tr>';
    }).join('');
    panel.innerHTML = '<div class="backupridge-table-container"><table class="backupridge-table backupridge-table--temp-dirs">' +
      '<thead><tr>' +
      '<th>' + t('tempDirsColName', 'Directory') + '</th>' +
      '<th>' + t('tempDirsColState', 'Status') + '</th>' +
      '<th>' + t('tempDirsColSize', 'Size') + '</th>' +
      '<th>' + t('tempDirsColModified', 'Last written') + '</th>' +
      '<th></th>' +
      '</tr></thead><tbody>' + rows + '</tbody></table></div>';
    panel.style.display = '';
    panel.querySelectorAll('.backupridge-temp-dir-delete').forEach(function(btn) {
      btn.addEventListener('click', handleDeleteTempDirClick);
    });
  }

  /**
   * Handle a per-directory reclaim click. Always requires an explicit confirm — the directory
   * and everything below it goes, and there is no bulk "delete all" action.
   *
   * @param {Event} e Click event from a `.backupridge-temp-dir-delete` button.
   * @returns {void}
   */
  function handleDeleteTempDirClick(e) {
    var btn = e.currentTarget;
    var name = btn.getAttribute('data-name');
    if (!name) return;
    if (!window.confirm(t('tempDirsDeleteConfirm', 'Delete this leftover directory and everything in it? This cannot be undone.'))) {
      return;
    }
    btn.disabled = true;
    backupridgeAdmin.Core.ajax('backupridge_delete_temp_dir', { name: name }, function(res) {
      if (res && res.success) {
        if (backupridgeAdmin.Toast) backupridgeAdmin.Toast.show('success', (res.data && res.data.message) || t('tempDirsDeleted', 'Temporary files deleted.'));
        var row = btn.closest('tr');
        if (row && row.parentNode) row.parentNode.removeChild(row);
      } else {
        btn.disabled = false;
        var msg = (res && res.data && res.data.message) ? res.data.message : t('tempDirsDeleteFailed', 'Delete failed.');
        if (backupridgeAdmin.Toast) backupridgeAdmin.Toast.show('error', msg);
      }
    });
  }

  /**
   * Scan the local temp root on demand and render what is there (#621).
   *
   * @param {Event} e Click event from the scan button.
   * @returns {void}
   */
  function handleScanTempDirsClick(e) {
    var btn = e.currentTarget;
    var panel = document.getElementById('backupridge-temp-dirs-results');
    btn.disabled = true;
    var originalText = btn.textContent;
    btn.textContent = t('tempDirsScanning', 'Scanning…');
    backupridgeAdmin.Core.ajax('backupridge_scan_temp_dirs', {}, function(res) {
      btn.disabled = false;
      btn.textContent = originalText;
      if (res && res.success) {
        var entries = (res.data && res.data.entries) || [];
        if (panel) renderTempDirResults(panel, entries);
        if (backupridgeAdmin.Toast) {
          if (entries.length > 0) {
            var reclaimable = formatBytes((res.data && res.data.reclaimable_bytes) || 0);
            backupridgeAdmin.Toast.show('info', t('tempDirsFound', 'Found %1$d leftover director(ies); %2$s can be reclaimed now.')
              .replace('%1$d', entries.length).replace('%2$s', reclaimable));
          } else {
            backupridgeAdmin.Toast.show('success', t('tempDirsNone', 'No temporary files left over. Nothing to reclaim.'));
          }
        }
      } else {
        var msg = (res && res.data && res.data.message) ? res.data.message : t('tempDirsScanFailed', 'Could not read the temporary files directory.');
        if (backupridgeAdmin.Toast) backupridgeAdmin.Toast.show('error', msg);
      }
    });
  }

  function handleScanOrphansClick(e) {
    var btn = e.currentTarget;
    var id = btn.getAttribute('data-provider-id');
    if (!id) return;
    var panel = document.querySelector('.backupridge-storage-card__orphans[data-provider-id="' + id + '"]');
    btn.disabled = true;
    var originalText = btn.textContent;
    btn.textContent = t('scanningOrphans', 'Searching…');
    backupridgeAdmin.Core.ajax('backupridge_scan_remote_orphans', { provider_id: id }, function(res) {
      btn.disabled = false;
      btn.textContent = originalText;
      if (res && res.success) {
        var groups = (res.data && res.data.groups) || [];
        if (panel) renderOrphanResults(panel, groups, id);
        if (backupridgeAdmin.Toast) {
          if (groups.length > 0) {
            backupridgeAdmin.Toast.show('info', t('orphanGroupsFound', 'Found %d backup(s) not in your history.').replace('%d', groups.length));
          } else {
            backupridgeAdmin.Toast.show('success', t('noOrphansFound', 'No backups found here that are missing from your history.'));
          }
        }
      } else {
        var msg = (res && res.data && res.data.message) ? res.data.message : t('orphanScanFailed', 'Scan failed.');
        if (backupridgeAdmin.Toast) backupridgeAdmin.Toast.show('error', msg);
      }
    });
  }

  function doSave() {
    if (isProviderHostUnavailable(state.selectedType)) {
      showHostUnavailableToast(state.selectedType);
      return;
    }
    var nameEl = document.getElementById('backupridge-storage-name');
    var pathEl = document.getElementById('backupridge-storage-path');
    var name = nameEl ? nameEl.value.trim() : '';
    applyRemotePathToInput();
    var path = pathEl ? pathEl.value.trim() : defaultRemotePathForType(state.selectedType || 's3');
    if (!name) {
      if (backupridgeAdmin.Toast) backupridgeAdmin.Toast.show('error', t('scheduleNameRequired', 'Name is required.'));
      return;
    }
    var pathValidation = validateRemotePath();
    if (!pathValidation.valid) {
      if (backupridgeAdmin.Toast) backupridgeAdmin.Toast.show('error', pathValidation.message);
      return;
    }
    var nameLower = name.toLowerCase();
    var providers = (window.backupridgeAdmin && window.backupridgeAdmin.settings && window.backupridgeAdmin.settings.storage_providers) || {};
    for (var pid in providers) {
      if (Object.prototype.hasOwnProperty.call(providers, pid) && pid !== state.editingProviderId) {
        var other = (providers[pid].name || '').trim().toLowerCase();
        if (other && other === nameLower) {
          if (backupridgeAdmin.Toast) backupridgeAdmin.Toast.show('error', t('storage_name_exists', 'A storage destination with this name already exists.'));
          return;
        }
      }
    }
    var config = getConfigFromForm();
    var payload = {
      type: state.selectedType || 's3',
      name: name,
      config_json: JSON.stringify(config)
    };
    if (state.editingProviderId) {
      payload.provider_id = state.editingProviderId;
    }
    backupridgeAdmin.Core.ajax('backupridge_save_storage', payload, function(res) {
      if (res.success) {
        if (backupridgeAdmin.Toast) backupridgeAdmin.Toast.show('success', (res.data && res.data.message) ? res.data.message : t('storage_saved_toast', 'Saved.'));
        if (backupridgeAdmin.Modal) backupridgeAdmin.Modal.close('backupridge-storage-modal');
        resetForm();
        showStepType();
        if (res.data && res.data.provider_id && window.backupridgeAdmin && window.backupridgeAdmin.settings) {
          if (!window.backupridgeAdmin.settings.storage_providers) window.backupridgeAdmin.settings.storage_providers = {};
          var existing = window.backupridgeAdmin.settings.storage_providers[res.data.provider_id];
          var updated = {
            id: res.data.provider_id,
            name: name,
            type: payload.type,
            remote_path: normalizeRemotePath(path, payload.type),
            enabled: state.editingProviderId ? (existing && existing.enabled) : true,
            status: 'available'
          };
          if (state.editingProviderId && existing && existing.config) {
            updated.config = existing.config;
          } else if (!state.editingProviderId && config) {
            updated.config = config;
          }
          window.backupridgeAdmin.settings.storage_providers[res.data.provider_id] = updated;
        }
        refreshGrid();
      } else {
        if (backupridgeAdmin.Toast) backupridgeAdmin.Toast.show('error', (res.data && res.data.message) ? res.data.message : t('storage_save_failed_toast', 'Save failed.'));
      }
    });
  }

  backupridgeAdmin.Storage.init = function() {
    var modal = getModal();
    if (!modal) return;

    // Use event delegation on modal for all button clicks (more reliable)
    // Attach once - event delegation works even if elements are added/removed
    modal.addEventListener('click', function(e) {
      var card = e.target.closest('.backupridge-provider-type-card');
      if (card) {
        if (card.tagName === 'A') {
          return;
        }
        e.stopPropagation();
        if (card.getAttribute('data-host-unavailable') === '1' || card.disabled) {
          var blockedType = card.getAttribute('data-type') || '';
          if (blockedType && isProviderHostUnavailable(blockedType)) {
            showHostUnavailableToast(blockedType);
          }
          return;
        }
        state.selectedType = card.getAttribute('data-type') || 's3';
        document.querySelectorAll('.backupridge-provider-type-card').forEach(function(c) { c.classList.remove('is-selected'); });
        card.classList.add('is-selected');
        showStepConfig();
        var pathInput = document.getElementById('backupridge-storage-path');
        if (pathInput && !state.editingProviderId) {
          pathInput.value = defaultRemotePathForType(state.selectedType);
        }
        renderProviderFields(state.selectedType, false);
        return;
      }

      // Handle Back button click
      var backBtn = e.target.closest('#backupridge-modal-back-btn');
      if (!backBtn && e.target.id === 'backupridge-modal-back-btn') {
        backBtn = e.target;
      }
      if (backBtn) {
        e.preventDefault();
        e.stopPropagation();
        showStepType();
        resetForm();
        return;
      }

      // Handle Save button click
      var saveBtn = e.target.closest('#backupridge-modal-save-btn');
      if (!saveBtn && e.target.id === 'backupridge-modal-save-btn') {
        saveBtn = e.target;
      }
      if (saveBtn) {
        e.preventDefault();
        e.stopPropagation();
        doSave();
        return;
      }

      var testBtn = e.target.closest('#backupridge-modal-test-connection-btn');
      if (!testBtn && e.target.id === 'backupridge-modal-test-connection-btn') {
        testBtn = e.target;
      }
      if (testBtn) {
        e.preventDefault();
        e.stopPropagation();
        handleModalTestConnection();
        return;
      }
    }, true); // Use capture phase to ensure we catch the event early

    // Watch for modal opening/closing to reset form
    var observer = new MutationObserver(function(mutations) {
      mutations.forEach(function(mutation) {
        if (mutation.type === 'attributes' && mutation.attributeName === 'aria-hidden') {
          var isHidden = modal.getAttribute('aria-hidden') === 'true';
          if (!isHidden) {
            // Modal just opened - reset form only if not editing (edit mode shows config step directly)
            if (!state.editingProviderId) {
              resetForm();
              showStepType();
            }
          } else {
            // Modal just closed - clear editing state
            state.editingProviderId = null;
          }
        }
      });
    });
    observer.observe(modal, { attributes: true, attributeFilter: ['aria-hidden'] });

    // Modal opening/closing is handled by MutationObserver above

    var pathInput = document.getElementById('backupridge-storage-path');
    if (pathInput) {
      pathInput.addEventListener('blur', applyRemotePathToInput);
    }

    // Grid icons are read from the Add Storage modal DOM (single source of truth).
    refreshGrid();

    // Bind delete confirmation modal (no browser confirm dialog).
    var deleteModal = document.getElementById('backupridge-delete-storage-modal');
    if (deleteModal) {
      var deleteConfirmBtn = document.getElementById('backupridge-delete-storage-modal-confirm');
      var deleteCancelBtn = document.getElementById('backupridge-delete-storage-modal-cancel');
      var deleteCloseBtn = deleteModal.querySelector('.backupridge-modal__close');
      var deleteBackdrop = deleteModal.querySelector('.backupridge-modal__backdrop');
      if (deleteConfirmBtn) {
        deleteConfirmBtn.addEventListener('click', function() {
          performDeleteAndCloseModal();
        });
      }
      if (deleteCancelBtn) {
        deleteCancelBtn.addEventListener('click', function() {
          state.pendingDeleteId = null;
          if (backupridgeAdmin.Modal && backupridgeAdmin.Modal.close) {
            backupridgeAdmin.Modal.close('backupridge-delete-storage-modal');
          }
        });
      }
      if (deleteCloseBtn) {
        deleteCloseBtn.addEventListener('click', function() {
          state.pendingDeleteId = null;
          if (backupridgeAdmin.Modal && backupridgeAdmin.Modal.close) {
            backupridgeAdmin.Modal.close('backupridge-delete-storage-modal');
          }
        });
      }
      if (deleteBackdrop) {
        deleteBackdrop.addEventListener('click', function() {
          state.pendingDeleteId = null;
          if (backupridgeAdmin.Modal && backupridgeAdmin.Modal.close) {
            backupridgeAdmin.Modal.close('backupridge-delete-storage-modal');
          }
        });
      }
    }

  };

  /**
   * Bind the local temp-files scan button (#621). Kept out of Storage.init, which bails when
   * the provider modal is absent — this panel stands on its own.
   *
   * @returns {void}
   */
  backupridgeAdmin.Storage.initTempDirs = function() {
    var scanBtn = document.getElementById('backupridge-scan-temp-dirs');
    if (scanBtn) {
      scanBtn.addEventListener('click', handleScanTempDirsClick);
    }
  };

  function bootstrapStoragePage() {
    if (document.querySelector('#backupridge-storage-modal')) {
      backupridgeAdmin.Storage.init();
    }
    backupridgeAdmin.Storage.initTempDirs();
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', bootstrapStoragePage);
  } else {
    bootstrapStoragePage();
  }

  /**
   * Open the add-provider flow from the command palette (new provider, type-selection step).
   *
   * @return {void}
   */
  backupridgeAdmin.Storage.openAddProviderModalFromPalette = function() {
    state.editingProviderId = null;
    if (backupridgeAdmin.Modal && typeof backupridgeAdmin.Modal.open === 'function' && getModal()) {
      backupridgeAdmin.Modal.open('backupridge-storage-modal');
    }
  };

  backupridgeAdmin.Storage.providerFields = providerFields;
  backupridgeAdmin.Storage.normalizeRemotePath = normalizeRemotePath;
  backupridgeAdmin.Storage.defaultRemotePathForType = defaultRemotePathForType;
  backupridgeAdmin.Storage.getConfigFromForm = getConfigFromForm;
  backupridgeAdmin.Storage._state = state;
  backupridgeAdmin.Storage.SENTINEL_KEEP = SENTINEL_KEEP;
  backupridgeAdmin.Storage.refreshGrid = refreshGrid;
  backupridgeAdmin.Storage.handleEditClick = handleEditClick;
  backupridgeAdmin.Storage.handleDeleteClick = handleDeleteClick;
  backupridgeAdmin.Storage.handleTestClick = handleTestClick;
  backupridgeAdmin.Storage.handleScanOrphansClick = handleScanOrphansClick;
  backupridgeAdmin.Storage.renderOrphanResults = renderOrphanResults;
  backupridgeAdmin.Storage.handleDeleteOrphanGroupClick = handleDeleteOrphanGroupClick;
  backupridgeAdmin.Storage.formatBytes = formatBytes;
  backupridgeAdmin.Storage.renderTempDirResults = renderTempDirResults;
  backupridgeAdmin.Storage.handleScanTempDirsClick = handleScanTempDirsClick;
  backupridgeAdmin.Storage.handleDeleteTempDirClick = handleDeleteTempDirClick;
  backupridgeAdmin.Storage.handleDismissOrphanClick = handleDismissOrphanClick;
  backupridgeAdmin.Storage.bindCardActions = bindCardActions;
  backupridgeAdmin.Storage.refreshGrid = refreshGrid;
  window.backupridgeAdmin = window.backupridgeAdmin || {};
})();

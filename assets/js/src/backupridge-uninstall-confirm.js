/**
 * BackupRidge - Uninstall confirmation interception
 *
 * Intercepts our own plugin row's "Delete" link on plugins.php when
 * `delete_data_on_uninstall` is enabled: pauses the action, shows a modal warning about
 * the settings/local backups (and, if also enabled, remote destinations) about to be
 * permanently removed, then replays the *same* click once confirmed so WordPress's own
 * unmodified delete flow does the rest. Canceling leaves the plugin untouched. See #826.
 *
 * Same capture-phase click/replay strategy as backupridge-pre-update.js.
 */
(function() {
  'use strict';

  if (typeof backupridgeUninstallConfirm === 'undefined' || !backupridgeUninstallConfirm.pluginBasename) {
    return;
  }

  var cfg = backupridgeUninstallConfirm;
  var MODAL_ID = 'backupridge-uninstall-confirm-modal';
  var bypassEl = null;

  function t(key, fallback) {
    return (cfg.i18n && cfg.i18n[key]) ? cfg.i18n[key] : fallback;
  }

  function buildModalBody() {
    var body = t('bodyLocal', 'This will permanently delete all BackupRidge settings and all local backups.');
    if (cfg.remoteEnabled && cfg.remoteNames && cfg.remoteNames.length) {
      body += ' ' + t('bodyRemote', 'This will also delete all backups on your configured remote destinations: %s.')
        .replace('%s', cfg.remoteNames.join(', '));
    }
    return body;
  }

  function ensureModal() {
    var existing = document.getElementById(MODAL_ID);
    if (existing) {
      return existing;
    }

    var modal = document.createElement('div');
    modal.className = 'backupridge-modal';
    modal.id = MODAL_ID;
    modal.setAttribute('aria-hidden', 'true');
    modal.setAttribute('aria-modal', 'false');
    modal.setAttribute('role', 'dialog');
    modal.innerHTML =
      '<div class="backupridge-modal__backdrop"></div>' +
      '<div class="backupridge-modal__container">' +
        '<div class="backupridge-modal__header">' +
          '<h2 class="backupridge-modal__title">' + t('title', 'Confirm destructive delete') + '</h2>' +
          '<button type="button" class="backupridge-modal__close" aria-label="' + t('cancel', 'Cancel') + '">' +
            '<span class="dashicons dashicons-no-alt" aria-hidden="true"></span>' +
          '</button>' +
        '</div>' +
        '<div class="backupridge-modal__body backupridge-modal__body--warning">' +
          '<p></p>' +
        '</div>' +
        '<div class="backupridge-modal__footer">' +
          '<button type="button" class="backupridge-btn backupridge-btn--secondary" id="backupridge-uninstall-confirm-cancel"></button>' +
          '<button type="button" class="backupridge-btn backupridge-btn--danger" id="backupridge-uninstall-confirm-confirm"></button>' +
        '</div>' +
      '</div>';

    modal.querySelector('.backupridge-modal__body p').textContent = buildModalBody();
    var cancelBtn = modal.querySelector('#backupridge-uninstall-confirm-cancel');
    var confirmBtn = modal.querySelector('#backupridge-uninstall-confirm-confirm');
    cancelBtn.textContent = t('cancel', 'Cancel');
    confirmBtn.textContent = t('confirm', 'Delete BackupRidge');

    document.body.appendChild(modal);

    if (window.backupridgeAdmin && backupridgeAdmin.Modal && backupridgeAdmin.Modal.bindCloseHandlers) {
      backupridgeAdmin.Modal.bindCloseHandlers(modal);
    }

    return modal;
  }

  function showConfirmModal(link) {
    var modal = ensureModal();
    var confirmBtn = modal.querySelector('#backupridge-uninstall-confirm-confirm');
    var cancelBtn = modal.querySelector('#backupridge-uninstall-confirm-cancel');

    function close() {
      if (window.backupridgeAdmin && backupridgeAdmin.Modal && backupridgeAdmin.Modal.close) {
        backupridgeAdmin.Modal.close(MODAL_ID);
      }
    }

    function onConfirm() {
      cleanup();
      close();
      bypassEl = link;
      link.click();
    }

    function onCancel() {
      cleanup();
      close();
    }

    function cleanup() {
      confirmBtn.removeEventListener('click', onConfirm);
      cancelBtn.removeEventListener('click', onCancel);
    }

    confirmBtn.addEventListener('click', onConfirm);
    cancelBtn.addEventListener('click', onCancel);

    if (window.backupridgeAdmin && backupridgeAdmin.Modal && backupridgeAdmin.Modal.open) {
      backupridgeAdmin.Modal.open(MODAL_ID);
    }
  }

  document.addEventListener('click', function(event) {
    if (bypassEl && event.target === bypassEl) {
      bypassEl = null;
      return;
    }

    var link = event.target.closest && event.target.closest('a.delete');
    if (!link) {
      return;
    }
    var row = link.closest('[data-plugin="' + cfg.pluginBasename + '"]');
    if (!row) {
      return;
    }

    event.preventDefault();
    event.stopPropagation();
    showConfirmModal(link);
  }, true);

  // Exposed for Jest coverage of the pure copy-building helper.
  if (typeof module !== 'undefined' && module.exports) {
    module.exports = { buildModalBody: buildModalBody };
  }
})();

/**
 * BackupRidge - Restore points widget
 *
 * Lists pre-update snapshots (#780/#781) and pre-migration restore points (#323) on the
 * Dashboard and drives one-click rollback via
 * the existing restore path (backupridge_start_restore / backupridge_get_restore_status) --
 * see #783 (part of epic #778). This module never introduces a new restore mechanism; it
 * only surfaces the restore points and pre-fills the existing restore request with the
 * snapshot's job_id and protected component(s).
 */
(function() {
  'use strict';

  var COMPONENT_LABELS = {
    database: 'database',
    plugins: 'plugins',
    themes: 'themes',
    mu_plugins: 'must-use plugins',
    uploads: 'uploads',
    wp_content_other: 'other files',
    wp_core: 'WordPress core'
  };

  var TIME_UNITS = [
    [604800, 'week'],
    [86400, 'day'],
    [3600, 'hour'],
    [60, 'minute']
  ];

  /**
   * Render "N units ago" (or "just now") for a unix timestamp.
   *
   * @param {number} timestamp Unix seconds.
   * @param {number} [nowSeconds] Override "now" (unix seconds) -- for tests.
   * @return {string}
   */
  function relativeTime(timestamp, nowSeconds) {
    var now = 'number' === typeof nowSeconds ? nowSeconds : Math.floor(Date.now() / 1000);
    var diff = Math.max(0, now - timestamp);
    for (var i = 0; i < TIME_UNITS.length; i++) {
      var n = Math.floor(diff / TIME_UNITS[i][0]);
      if (n >= 1) {
        return n + ' ' + TIME_UNITS[i][1] + (n > 1 ? 's' : '') + ' ago';
      }
    }
    return 'just now';
  }

  /**
   * Map component keys to human-readable labels, dropping unrecognized keys.
   *
   * @param {Array<string>} components Component keys.
   * @return {Array<string>}
   */
  function componentLabels(components) {
    return (components || []).map(function(c) {
      return COMPONENT_LABELS[c] || c;
    });
  }

  /**
   * Confirmation text for rolling back to a restore point.
   *
   * A pre-migration point undoes a whole push migration; when it includes the database the
   * user accounts revert too, so the person clicking (logged in with the *source* site's
   * account) is about to be signed out.
   *
   * @param {Object} point Restore point data from backupridge_get_restore_points.
   * @return {string}
   */
  function rollbackConfirmMessage(point) {
    var componentNames = componentLabels(point.components).join(', ');
    if ('pre_migration' === point.kind) {
      return 'This will undo the push migration' +
        (point.source_host ? ' from ' + point.source_host : '') + ' by restoring ' + componentNames +
        ' to their state immediately before it. Any changes made to those areas since then will be lost.' +
        (point.includes_database
          ? ' User accounts will also return to how they were before the migration, so you will be logged out and need to sign in with this site\'s original login.'
          : '') +
        ' Continue?';
    }
    return 'This will restore ' + componentNames + ' to their state immediately before the update' +
      (point.label ? ' (' + point.label + ')' : '') + '. Any changes made to those areas since then will be lost. ' +
      'WordPress will offer the update again once you have fixed the issue. Continue?';
  }

  /**
   * job_id from the ?restore_point= query param (deep link from the "site rescued"
   * notice, #1013 part of epic #1009), or '' if not present.
   *
   * @return {string}
   */
  function deepLinkedJobId() {
    try {
      return new URLSearchParams(window.location.search).get('restore_point') || '';
    } catch (e) {
      return '';
    }
  }

  function init() {
    var card = document.getElementById('backupridge-restore-points-card');
    var list = document.getElementById('backupridge-restore-points-list');
    if (!card || !list || typeof backupridgeAdmin === 'undefined' || !backupridgeAdmin.Core || !backupridgeAdmin.Core.ajax) {
      return;
    }
    loadPoints(card, list);
  }

  function loadPoints(card, list) {
    backupridgeAdmin.Core.ajax(
      'backupridge_get_restore_points',
      {},
      function(response) {
        if (!response || !response.success) {
          return;
        }
        var points = (response.data && response.data.points) || [];
        if (!points.length) {
          return;
        }
        renderPoints(card, list, points);
      },
      { suppressSlowFeedback: true }
    );
  }

  function renderPoints(card, list, points) {
    list.innerHTML = '';
    var deepLinkId = deepLinkedJobId();
    var highlighted = null;
    points.forEach(function(point) {
      var li = renderPoint(point);
      if (deepLinkId && point.job_id === deepLinkId) {
        highlighted = li;
      }
      list.appendChild(li);
    });
    card.style.display = '';
    if (highlighted) {
      highlighted.classList.add('backupridge-setup-guide-pulse');
      window.setTimeout(function() {
        highlighted.classList.remove('backupridge-setup-guide-pulse');
      }, 2600);
      if (backupridgeAdmin.Core._scrollIntoViewBelowAdminBar) {
        backupridgeAdmin.Core._scrollIntoViewBelowAdminBar(highlighted);
      } else if (highlighted.scrollIntoView) {
        highlighted.scrollIntoView({ behavior: 'smooth', block: 'center' });
      }
    }
  }

  function renderPoint(point) {
    var li = document.createElement('li');
    li.className = 'backupridge-restore-point';

    var labelEl = document.createElement('span');
    labelEl.className = 'backupridge-restore-point__label';
    labelEl.textContent = point.label || ('pre_migration' === point.kind ? 'Before push migration' : 'Pre-update snapshot');
    li.appendChild(labelEl);

    if (point.may_include_post_update_files) {
      var badge = document.createElement('span');
      badge.className = 'backupridge-badge backupridge-badge--warning';
      badge.title = 'The update proceeded before this restore point finished, so it may ' +
        'contain some post-update files alongside the pre-update database.';
      badge.textContent = 'may include post-update files';
      li.appendChild(badge);
    }

    var metaEl = document.createElement('span');
    metaEl.className = 'backupridge-restore-point__meta';
    var initiatorText = 'migration' === point.initiator
      ? 'before push migration'
      : ('auto_update' === point.initiator ? 'automatic update' : 'manual update');
    metaEl.textContent = relativeTime(point.timestamp) + ' · ' + initiatorText;
    li.appendChild(metaEl);

    var btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'backupridge-btn backupridge-btn--secondary backupridge-btn--sm backupridge-restore-point__rollback';
    btn.textContent = 'Roll back';
    btn.addEventListener('click', function() {
      handleRollback(point, btn);
    });
    li.appendChild(btn);

    return li;
  }

  /**
   * Confirm, then start a restore scoped to exactly the components this snapshot captured
   * (MVP: whole-component restore, no partial-component picking -- see #783's PR notes).
   *
   * @param {Object}  point Restore point data from backupridge_get_restore_points.
   * @param {Element} btn   The clicked "Roll back" button.
   */
  function handleRollback(point, btn) {
    var hasCore = (point.targets || []).some(function(t) {
      return 'core' === t.type;
    }) || ('pre_migration' === point.kind && (point.components || []).indexOf('wp_core') !== -1);

    if (!window.confirm(rollbackConfirmMessage(point))) { // eslint-disable-line no-alert
      return;
    }

    if (hasCore) {
      var coreMsg = 'This rollback includes WordPress core files -- the riskiest kind of restore. Are you sure you want to continue?';
      if (!window.confirm(coreMsg)) { // eslint-disable-line no-alert
        return;
      }
    }

    var originalText = btn.textContent;
    btn.disabled = true;
    btn.textContent = 'Rolling back…';

    var components = {};
    (point.components || []).forEach(function(c) {
      components[c] = '1';
    });

    backupridgeAdmin.Core.ajax(
      'backupridge_start_restore',
      { job_id: point.job_id, components: components, source: 'local' },
      function(response) {
        if (!response || !response.success) {
          btn.disabled = false;
          btn.textContent = originalText;
          window.alert('Rollback failed to start: ' + ((response && response.data && response.data.message) || 'unknown error')); // eslint-disable-line no-alert
          return;
        }
        pollRestoreStatus((response.data && response.data.job_id) || point.job_id, btn, originalText);
      },
      { suppressSlowFeedback: true }
    );
  }

  function pollRestoreStatus(jobId, btn, originalText) {
    backupridgeAdmin.Core.ajax(
      'backupridge_get_restore_status',
      { job_id: jobId },
      function(response) {
        if (!response || !response.success) {
          btn.disabled = false;
          btn.textContent = originalText;
          return;
        }
        var phase = response.data && response.data.phase;
        if ('complete' === phase) {
          btn.textContent = 'Rolled back';
          window.location.reload();
          return;
        }
        if ('failed' === phase) {
          btn.disabled = false;
          btn.textContent = originalText;
          window.alert('Rollback failed: ' + ((response.data && response.data.message) || 'unknown error')); // eslint-disable-line no-alert
          return;
        }
        setTimeout(function() {
          pollRestoreStatus(jobId, btn, originalText);
        }, 2000);
      },
      { suppressSlowFeedback: true, timeout: 15000 }
    );
  }

  if ('loading' === document.readyState) {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }

  // Exposed for Jest coverage of the pure helpers.
  if (typeof module !== 'undefined' && module.exports) {
    module.exports = { relativeTime: relativeTime, componentLabels: componentLabels, rollbackConfirmMessage: rollbackConfirmMessage };
  }
})();

/**
 * BackupRidge - Pre-update snapshot interception
 *
 * Intercepts plugin/theme/core update actions on plugins.php, themes.php, and
 * update-core.php: runs a component-scoped snapshot first, waits for it to finish, then
 * lets the original WordPress update proceed unmodified. See #781 (part of epic #778).
 *
 * Strategy: a single capture-phase click/submit listener on document (fires before any
 * bubble-phase jQuery-delegated handler WP core binds, regardless of script load order),
 * which pauses the action, runs the snapshot, then replays the *same* click/submit once so
 * WordPress's own unmodified update code does all the real work. We never reimplement
 */
(function() {
  'use strict';

  if (typeof backupridgeAdmin === 'undefined' || !backupridgeAdmin.preUpdate) {
    return;
  }

  var cfg = backupridgeAdmin.preUpdate;
  var POLL_INTERVAL_MS = 2000;
  var MAX_POLL_MS = 20 * 60 * 1000;
  var MAX_CONSECUTIVE_POLL_ERRORS = 3;
  var NO_STATUS_GRACE_MS = 4000;
  var TERMINAL_SUCCESS = ['complete', 'complete_with_warnings'];
  var TERMINAL_FAILURE = ['failed', 'aborted'];

  var bypassEl = null;
  var bypassForm = null;
  var pending = false;
  var originalTitle = null;

  function t(key, fallback) {
    return (cfg.i18n && cfg.i18n[key]) ? cfg.i18n[key] : fallback;
  }

  /**
   * Prefix the browser tab's title while a snapshot is being polled, so switching away to
   * another tab (the exact scenario that leaves the real update stuck forever, since the
   * replay only happens from inside this page's own JS -- see #1405) still gives a visible
   * cue in the tab strip / task switcher to come back once it's done.
   */
  function markTabTitle() {
    if (null === originalTitle) {
      originalTitle = document.title;
      document.title = t('snapshotTabTitlePrefix', '⏳ Restore point in progress — ') + originalTitle;
    }
  }

  function restoreTabTitle() {
    if (null !== originalTitle) {
      document.title = originalTitle;
      originalTitle = null;
    }
  }

  function confirmProceedAfterFailure(reasonText) {
    var msg = t('snapshotFailedConfirm', 'The pre-update restore point could not be created (%s). Continue with the update anyway?')
      .replace('%s', reasonText || t('snapshotFailedUnknown', 'unknown error'));
    return window.confirm(msg); // eslint-disable-line no-alert
  }

  function showStatus(el, text) {
    if (!el) return null;
    var status = document.createElement('span');
    status.className = 'backupridge-pre-update-status';
    status.setAttribute('aria-live', 'polite');
    status.style.marginLeft = '8px';
    status.textContent = text;
    el.insertAdjacentElement ? el.insertAdjacentElement('afterend', status) : el.parentNode.appendChild(status);
    return status;
  }

  function updateStatus(statusEl, text) {
    if (statusEl) statusEl.textContent = text;
  }

  function removeStatus(statusEl) {
    if (statusEl && statusEl.parentNode) statusEl.parentNode.removeChild(statusEl);
  }

  /**
   * Poll backupridge_get_status until the job reaches a terminal state, or degrade
   * gracefully (fixed grace period) when status polling isn't available to this user
   * (edge case: a custom role with update capabilities but not manage_options).
   *
   * Every other exit path fails *closed*: the poll cap and a run of consecutive status
   * errors (client timeout, host 5xx, nonce/cap rejection) surface the same confirm
   * dialog a terminal `failed`/`aborted` job gets, instead of silently letting the
   * update proceed while the snapshot is still archiving (#1369). A single transient
   * error just retries -- one dropped admin-ajax poll on a slow host shouldn't force
   * the dialog on an otherwise-healthy snapshot.
   */
  function pollUntilDone(jobId, statusEl, onDone) {
    markTabTitle();
    if (!cfg.mainNonce) {
      setTimeout(function() { onDone(true); }, NO_STATUS_GRACE_MS);
      return;
    }
    var startedAt = Date.now();
    var consecutiveErrors = 0;
    function tick() {
      if (Date.now() - startedAt > MAX_POLL_MS) {
        onDone(confirmProceedAfterFailure(t('snapshotStillRunningReason', 'the restore point is taking longer than expected')));
        return;
      }
      backupridgeAdmin.Core.ajax(
        'backupridge_get_status',
        { job_id: jobId },
        function(response) {
          if (!response || !response.success) {
            consecutiveErrors++;
            if (consecutiveErrors < MAX_CONSECUTIVE_POLL_ERRORS) {
              setTimeout(tick, POLL_INTERVAL_MS);
              return;
            }
            onDone(confirmProceedAfterFailure(t('snapshotStatusUnavailableReason', 'the restore point status could not be checked')));
            return;
          }
          consecutiveErrors = 0;
          var data = response.data || {};
          if (TERMINAL_SUCCESS.indexOf(data.status) !== -1) {
            onDone(true);
            return;
          }
          if (TERMINAL_FAILURE.indexOf(data.status) !== -1) {
            onDone(confirmProceedAfterFailure(data.error_message));
            return;
          }
          var pct = typeof data.overall_progress === 'number' ? Math.round(data.overall_progress) : null;
          updateStatus(statusEl, null !== pct
            ? t('snapshotInProgressPct', 'Creating restore point… (%d%) Keep this browser tab open until this finishes.').replace('%d', String(pct))
            : t('snapshotInProgress', 'Creating restore point… Keep this browser tab open until this finishes.'));
          setTimeout(tick, POLL_INTERVAL_MS);
        },
        { nonce: cfg.mainNonce, suppressSlowFeedback: true, timeout: 15000 }
      );
    }
    tick();
  }

  /**
   * Request a pre-update snapshot for the given targets, then invoke onDone(proceed).
   *
   * @param {Array}    targets Update targets: [{ type, slug, name }].
   * @param {Element}  anchorEl Element to attach the inline status message to.
   * @param {Function} onDone  Called with true/false once resolved.
   */
  function requestSnapshot(targets, anchorEl, onDone) {
    if (pending) {
      // A snapshot is already in flight for a previous action in this same page load
      // (e.g. rapid double-click); don't stack requests -- just let this one through.
      onDone(true);
      return;
    }
    pending = true;
    var statusEl = showStatus(anchorEl, t('snapshotInProgress', 'Creating restore point… Keep this browser tab open until this finishes.'));

    function finish(proceed) {
      pending = false;
      removeStatus(statusEl);
      restoreTabTitle();
      onDone(proceed);
    }

    backupridgeAdmin.Core.ajax(
      'backupridge_request_pre_update_snapshot',
      { targets: JSON.stringify(targets) },
      function(response) {
        if (!response || !response.success) {
          finish(confirmProceedAfterFailure(response && response.data && response.data.message));
          return;
        }
        var data = response.data || {};
        if ('skipped' === data.action || !data.job_id) {
          finish(true);
          return;
        }
        pollUntilDone(data.job_id, statusEl, finish);
      },
      { nonce: cfg.nonce, suppressSlowFeedback: true }
    );
  }

  function replayClick(el) {
    bypassEl = el;
    el.click();
  }

  function replaySubmit(form) {
    bypassForm = form;
    if (form.requestSubmit) {
      form.requestSubmit();
    } else {
      form.submit();
    }
  }

  function pluginTargetFromRow(row) {
    return {
      type: 'plugin',
      slug: row.getAttribute('data-slug') || '',
      name: (function() {
        var titleEl = row.querySelector('.plugin-title strong');
        return titleEl ? titleEl.textContent.trim() : '';
      })()
    };
  }

  document.addEventListener('click', function(event) {
    if (bypassEl && event.target === bypassEl) {
      bypassEl = null;
      return;
    }

    var link = event.target.closest && event.target.closest('.update-link');
    if (link) {
      var row = link.closest('[data-plugin]');
      if (row) {
        event.preventDefault();
        event.stopPropagation();
        requestSnapshot([pluginTargetFromRow(row)], link, function(proceed) {
          if (proceed) replayClick(link);
        });
        return;
      }
    }

    var applyBtn = event.target.closest && event.target.closest('#bulk-action-form [type="submit"]:not([name="clear-recent-list"])');
    if (applyBtn && ('plugins' === window.pagenow || 'plugins-network' === window.pagenow)) {
      var form = applyBtn.closest('#bulk-action-form');
      var select = form && form.querySelector('select');
      var action = select ? select.value : '';
      if ('update-selected' === action) {
        var rows = form.querySelectorAll('input[name="checked[]"]:checked');
        var targets = [];
        rows.forEach(function(checkbox) {
          var row = checkbox.closest('[data-plugin]');
          if (row) targets.push(pluginTargetFromRow(row));
        });
        if (targets.length) {
          event.preventDefault();
          event.stopPropagation();
          requestSnapshot(targets, applyBtn, function(proceed) {
            if (proceed) replayClick(applyBtn);
          });
          return;
        }
      }
    }

    var themeUpdateBtn = event.target.closest && event.target.closest('#update-theme');
    if (themeUpdateBtn) {
      var themeEl = themeUpdateBtn.closest('.theme') || document.querySelector('.theme-overlay .theme');
      var slug = themeEl ? themeEl.getAttribute('data-slug') : '';
      event.preventDefault();
      event.stopPropagation();
      requestSnapshot(
        // name intentionally omitted: PreUpdateSnapshotManager resolves the theme's real
        // display name server-side from the slug (#1251) -- hardcoding the slug here would
        // permanently shadow that lookup, since it's a non-empty `name`.
        [ { type: 'theme', slug: slug || '', name: '' } ],
        themeUpdateBtn,
        function(proceed) {
          if (proceed) replayClick(themeUpdateBtn);
        }
      );
    }
  }, true);

  document.addEventListener('submit', function(event) {
    if (bypassForm && event.target === bypassForm) {
      bypassForm = null;
      return;
    }
    if (event.target && event.target.matches && event.target.matches('form[name="upgrade"]')) {
      var form = event.target;
      event.preventDefault();
      requestSnapshot([ { type: 'core', slug: 'wordpress', name: 'WordPress' } ], form.querySelector('[type="submit"]'), function(proceed) {
        if (proceed) replaySubmit(form);
      });
    }
  }, true);

  // Exposed for Jest coverage of the pure target-extraction helper.
  if (typeof module !== 'undefined' && module.exports) {
    module.exports = { pluginTargetFromRow: pluginTargetFromRow };
  }
})();

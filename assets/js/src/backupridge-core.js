/**
 * BackupRidge - Core JavaScript
 * Version: 1.0.0
 */

(function() {
  'use strict';

  /** @type {{ bound: boolean, dialog: HTMLDialogElement|null, search: HTMLInputElement|null, results: HTMLElement|null, empty: HTMLElement|null, list: Array<Object>, filtered: Array<Object>, selectedIndex: number }} */
  var paletteUi = {
    bound: false,
    dialog: null,
    search: null,
    results: null,
    empty: null,
    list: [],
    filtered: [],
    selectedIndex: 0
  };

  // Main namespace (local binding so ESLint recognizes references; same object as window.BackupridgeAdmin).
  /** @type {Object} */
  var BackupridgeAdmin = window.BackupridgeAdmin || {};
  window.BackupridgeAdmin = BackupridgeAdmin;

  /**
   * Shared "slow request" toast: overlapping Core.ajax calls use one timer and one toast.
   *
   * @type {number}
   */
  var slowAjaxSharedCount = 0;
  /** @type {ReturnType<typeof setTimeout>|null} */
  var slowAjaxSharedTimer = null;
  /** @type {HTMLElement|null} */
  var slowAjaxSharedToast = null;

  /**
   * Toast API: backupridge-toast attaches to backupridgeAdmin; dashboard mirrors onto BackupridgeAdmin.
   *
   * @return {{ show: Function, dismiss: Function }|null}
   */
  function getBackupridgeToastApi() {
    if (typeof BackupridgeAdmin !== 'undefined' && BackupridgeAdmin.Toast && BackupridgeAdmin.Toast.show) {
      return BackupridgeAdmin.Toast;
    }
    if (typeof backupridgeAdmin !== 'undefined' && backupridgeAdmin.Toast && backupridgeAdmin.Toast.show) {
      return backupridgeAdmin.Toast;
    }
    return null;
  }

  /**
   * Register interest in slow-AJAX user feedback (15s non-blocking toast).
   */
  function registerSlowAjaxFeedback() {
    slowAjaxSharedCount++;
    if (slowAjaxSharedCount !== 1) {
      return;
    }
    slowAjaxSharedTimer = setTimeout(function() {
      slowAjaxSharedTimer = null;
      var toastApi = getBackupridgeToastApi();
      if (!toastApi) {
        return;
      }
      var msg = (typeof backupridgeAdmin !== 'undefined' && backupridgeAdmin.i18n && backupridgeAdmin.i18n.ajaxTakingLong)
        ? backupridgeAdmin.i18n.ajaxTakingLong
        : 'This is taking longer than usual. Please wait…';
      slowAjaxSharedToast = toastApi.show('info', msg, 0);
    }, 15000);
  }

  /**
   * Clear slow-AJAX feedback when a request finishes (last one out dismisses toast / timer).
   */
  function unregisterSlowAjaxFeedback() {
    if (slowAjaxSharedCount > 0) {
      slowAjaxSharedCount--;
    }
    if (slowAjaxSharedCount > 0) {
      return;
    }
    if (slowAjaxSharedTimer) {
      clearTimeout(slowAjaxSharedTimer);
      slowAjaxSharedTimer = null;
    }
    var toastApi = getBackupridgeToastApi();
    if (slowAjaxSharedToast && toastApi && toastApi.dismiss) {
      toastApi.dismiss(slowAjaxSharedToast);
      slowAjaxSharedToast = null;
    }
  }

  /**
   * Core utilities and state management
   */
  BackupridgeAdmin.Core = {
    /**
     * Initialize core functionality
     */
    init: function() {
      this.initCommandPalette();
      this.initDashboardShortcutsHelp();
      this.initApplyRecommendedSettingsNoticeButtons();
      this.initSetupGuideLanding();
      this.initReviewRequestNotice();
      this.initSiteRescuedNotice();
      this.initProDownloadNotice();
    },

    /**
     * WP.org review-request notice (#311): can appear on any BackupRidge admin
     * page (server-side gated by ReviewRequestNotice::should_show()), so this
     * lives in core.js rather than backupridge-dashboard.js.
     */
    initReviewRequestNotice: function() {
      var notice = document.getElementById('backupridge-review-request-notice');
      if (!notice) {
        return;
      }
      var buttons = notice.querySelectorAll('[data-backupridge-review-action]');
      var i;
      for (i = 0; i < buttons.length; i++) {
        buttons[i].addEventListener('click', function(e) {
          var reason = e.currentTarget.getAttribute('data-backupridge-review-action');
          notice.parentNode.removeChild(notice);
          BackupridgeAdmin.Core.ajax('backupridge_dismiss_review_request', { reason: reason }, function() {});
        });
      }
    },

    /**
     * "Site rescued" notice (#1013, part of self-healing epic #1009): can appear on
     * any BackupRidge admin page (server-side gated by SiteRescuedNotice::should_show()),
     * so this lives in core.js rather than backupridge-dashboard.js.
     */
    initSiteRescuedNotice: function() {
      var notice = document.getElementById('backupridge-site-rescued-notice');
      if (!notice) {
        return;
      }
      var button = notice.querySelector('[data-backupridge-dismiss-rescue]');
      if (!button) {
        return;
      }
      button.addEventListener('click', function() {
        var jobId = notice.getAttribute('data-job-id');
        notice.parentNode.removeChild(notice);
        BackupridgeAdmin.Core.ajax('backupridge_dismiss_site_rescued', { job_id: jobId }, function() {});
      });
    },

    /**
     * server-side by ProDownloadNotice::should_show(), so this lives in core.js
     * rather than backupridge-dashboard.js in case it ever renders elsewhere.
     */
    initProDownloadNotice: function() {
      var notice = document.getElementById('backupridge-pro-download-notice');
      if (!notice) {
        return;
      }
      var button = notice.querySelector('[data-backupridge-dismiss-pro-download-notice]');
      if (!button) {
        return;
      }
      button.addEventListener('click', function() {
        notice.parentNode.removeChild(notice);
        BackupridgeAdmin.Core.ajax('backupridge_dismiss_pro_download_notice', {}, function() {});
      });
    },

    /**
     * "Apply recommended settings" button inside server-rendered admin notices
     * (#521): the post-struggle health-advisory banner and the settings drift
     * nudge can appear on any BackupRidge admin page, not just Settings, so this
     * listener lives in core.js (always loaded) rather than backupridge-settings.js
     * (Settings page only). Delegated so it also catches notices printed after
     * this script's initial run.
     */
    initApplyRecommendedSettingsNoticeButtons: function() {
      if (BackupridgeAdmin.Core._applyRecommendedNoticeBound) {
        return;
      }
      BackupridgeAdmin.Core._applyRecommendedNoticeBound = true;
      document.addEventListener('click', function(e) {
        var btn = e.target.closest ? e.target.closest('.backupridge-apply-recommended-settings-notice-btn') : null;
        if (!btn || btn.disabled) {
          return;
        }
        e.preventDefault();

        var i18n = (typeof backupridgeAdmin !== 'undefined' && backupridgeAdmin.i18n) ? backupridgeAdmin.i18n : {};
        var label = btn.querySelector('span') || btn;
        var originalText = label.textContent;
        btn.disabled = true;
        label.textContent = i18n.applyRecommendedButtonWorking || 'Applying…';

        BackupridgeAdmin.Core.ajax('backupridge_apply_recommended_settings', {}, function(response) {
          if (response.success) {
            label.textContent = i18n.applyRecommendedApplied || 'Recommended settings applied and saved.';
            var notice = btn.closest('.notice');
            if (notice) {
              notice.classList.add('backupridge-notice-applied');
            }
            var toastApi = window.backupridgeAdmin && window.backupridgeAdmin.Toast;
            if (toastApi && toastApi.show) {
              toastApi.show('success', (response.data && response.data.message) || i18n.applyRecommendedSuccess || 'Recommended settings applied.');
            }
          } else {
            btn.disabled = false;
            label.textContent = originalText;
            var msg = (response.data && response.data.message) || i18n.applyRecommendedFailed || 'Could not apply recommended settings.';
            var errToastApi = window.backupridgeAdmin && window.backupridgeAdmin.Toast;
            if (errToastApi && errToastApi.show) {
              errToastApi.show('error', msg);
            }
          }
        });
      });
    },

    /**
     * How long to wait before acting on the setup-guide landing target, in ms:
     * long enough to clear the 300ms collapsible expand transition on Settings.
     *
     * @type {number}
     */
    _SETUP_GUIDE_SETTLE_MS: 400,

    /**
     * How long a collapsible takes to finish opening, in ms: the 300ms max-height
     * transition in admin.css plus a little slack. Waited out after we expand a
     * section ourselves, so the scroll is measured against its final height.
     *
     * @type {number}
     */
    _COLLAPSIBLE_EXPAND_MS: 350,

    /**
     * The `bur_setup` slug on the current request, i.e. which onboarding setup-guide
     * step sent the user to this page (#708). Restricted to a safe slug charset so
     * the value can be used directly in a CSS attribute selector.
     *
     * @return {string} Slug (e.g. "schedule", "storage", "resume"), or '' when absent.
     */
    getSetupGuideParam: function() {
      var match = /[?&]bur_setup=([a-z_-]+)/.exec(String(window.location.search || ''));
      return match ? match[1] : '';
    },

    /**
     * Guided landing for a setup-guide hand-off (#708).
     *
     * The onboarding wizard sends the user from the Dashboard to Settings (schedule)
     * or Remote Storage. Both pages render a hidden guidance notice per step; this
     * reveals the one matching `bur_setup`, pulses the section it points at, scrolls
     * it into view below the admin bar, and focuses it so screen readers announce
     * what to do. Lives in core.js because the notice can appear on more than one
     * page, like initApplyRecommendedSettingsNoticeButtons above.
     */
    initSetupGuideLanding: function() {
      var slug = BackupridgeAdmin.Core.getSetupGuideParam();
      if ('' === slug) {
        return;
      }
      var notice = document.querySelector('[data-setup-guide="' + slug + '"]');
      if (!notice) {
        return;
      }
      notice.hidden = false;
      notice.style.display = '';

      var targetId = notice.getAttribute('data-setup-guide-target') || '';
      var target = '' !== targetId ? document.getElementById(targetId) : null;
      // Settings sections are collapsibles. A collapsed one hides the very fields
      // the notice points at, so it gets expanded below. Pulse the wrapper rather
      // than the content, whose overflow:hidden would clip the ring.
      var collapsible = target && typeof target.closest === 'function'
        ? target.closest('.backupridge-collapsible')
        : null;
      var pulsed = collapsible || target || notice;
      pulsed.classList.add('backupridge-setup-guide-pulse');
      window.setTimeout(function() {
        pulsed.classList.remove('backupridge-setup-guide-pulse');
      }, 2600);

      var reveal = function() {
        BackupridgeAdmin.Core._scrollIntoViewBelowAdminBar(pulsed);
        try {
          notice.focus({ preventScroll: true });
        } catch (e) {
          /* focus is a nicety; never block the landing on it. */
        }
      };

      // Act only once the page has settled (#744). core.js is a dependency of
      // backupridge-settings.js, so this DOMContentLoaded handler runs *first* —
      // expanding here and now would only flip aria-expanded, and initCollapsibles()
      // would then rewrite every section from its data-default and undo it. Waiting
      // means the toggle listener exists and the defaults are already applied, so
      // the click sticks.
      window.setTimeout(function() {
        var expanding = collapsible && BackupridgeAdmin.Core._expandCollapsible(collapsible);
        // Measuring the scroll is a second stage: our own expand starts a fresh
        // 300ms max-height transition, and anything measured against the still-short
        // section (including the browser's own anchor jump) lands in the wrong place.
        // Reveal the pulsed element rather than the notice so the section's own
        // heading stays on screen above the guidance.
        if (expanding) {
          window.setTimeout(reveal, BackupridgeAdmin.Core._COLLAPSIBLE_EXPAND_MS);
        } else {
          reveal();
        }
      }, BackupridgeAdmin.Core._SETUP_GUIDE_SETTLE_MS);

      var dismiss = notice.querySelector('[data-setup-guide-dismiss]');
      if (dismiss) {
        dismiss.addEventListener('click', function() {
          notice.hidden = true;
          notice.style.display = 'none';
          pulsed.classList.remove('backupridge-setup-guide-pulse');
          // Drop the param so a reload does not bring the notice back.
          if (window.history && typeof window.history.replaceState === 'function') {
            var cleaned = String(window.location.search || '').replace(/([?&])bur_setup=[a-z_-]*&?/, '$1').replace(/[?&]$/, '');
            window.history.replaceState(null, '', window.location.pathname + cleaned);
          }
        });
      }
    },

    /**
     * Expand a collapsible settings section if it is currently collapsed.
     *
     * Synthesises a click so backupridge-settings.js stays the single owner of
     * collapsible state (aria-expanded plus the inline max-height/opacity), which
     * means it only works once that script has bound its toggle listener — see the
     * deferral in initSetupGuideLanding.
     *
     * @param {HTMLElement} collapsible A .backupridge-collapsible element.
     * @return {boolean} True when a collapsed section was clicked open, false when
     *                   it was already expanded or has no header to click.
     */
    _expandCollapsible: function(collapsible) {
      var header = collapsible.querySelector('.backupridge-collapsible__header');
      if (header && 'true' !== header.getAttribute('aria-expanded')) {
        header.click();
        return true;
      }
      return false;
    },

    /**
     * Scroll an element into view, offset by the sticky WordPress admin bar so the
     * top of the element is not hidden underneath it. No-op when the element is
     * already comfortably on screen — scrolling then would only push the page
     * heading and tab navigation out of sight for no gain.
     *
     * @param {HTMLElement} el Element to reveal.
     * @return {void}
     */
    _scrollIntoViewBelowAdminBar: function(el) {
      if (typeof window.scrollTo !== 'function' || typeof el.getBoundingClientRect !== 'function') {
        return;
      }
      var adminBar = document.getElementById('wpadminbar');
      var offset = (adminBar ? adminBar.offsetHeight || 32 : 0) + 24;
      var rect = el.getBoundingClientRect();
      var viewport = window.innerHeight || 0;
      // Already clear of the admin bar and well inside the viewport: leave the
      // scroll position alone rather than nudging the page for no gain.
      if (rect.top >= offset && rect.top < viewport * 0.6) {
        return;
      }
      var top = rect.top + (window.pageYOffset || 0) - offset;
      var reduceMotion = typeof window.matchMedia === 'function' &&
        window.matchMedia('(prefers-reduced-motion: reduce)').matches;
      try {
        window.scrollTo({ top: Math.max(0, top), behavior: reduceMotion ? 'auto' : 'smooth' });
      } catch (e) {
        window.scrollTo(0, Math.max(0, top));
      }
    },

    /**
     * True when the event target is a field where global shortcuts should not fire.
     *
     * @param {EventTarget|null} target Focus target from keydown.
     * @return {boolean}
     */
    isShortcutTargetTypingContext: function(target) {
      if (!target) {
        return false;
      }
      var tag = target.tagName ? target.tagName.toLowerCase() : '';
      if ('input' === tag || 'textarea' === tag || 'select' === tag) {
        return true;
      }
      if (target.isContentEditable) {
        return true;
      }
      if (1 === target.nodeType && typeof target.getAttribute === 'function') {
        var ceAttr = target.getAttribute('contenteditable');
        if (null !== ceAttr && 'false' !== String(ceAttr).toLowerCase()) {
          return true;
        }
      }
      return false;
    },

    /**
     * Dashboard: ? toggles shortcuts help dialog (skipped while typing in inputs).
     */
    initDashboardShortcutsHelp: function() {
      if (BackupridgeAdmin.Core._dashboardShortcutsHelpBound) {
        return;
      }
      var wrap = document.querySelector('.backupridge-wrap');
      var form = document.getElementById('backupridge-backup-form');
      var dlg = document.getElementById('backupridge-shortcuts-help-dialog');
      if (!wrap || !form || !dlg || typeof dlg.showModal !== 'function') {
        return;
      }
      BackupridgeAdmin.Core._dashboardShortcutsHelpBound = true;
      var toggle = function() {
        if (dlg.open) {
          dlg.close();
        } else {
          dlg.showModal();
        }
      };
      document.addEventListener('keydown', function(e) {
        var isQuestion =
          '?' === e.key ||
          ('Slash' === e.key && e.shiftKey) ||
          ('Slash' === e.code && e.shiftKey);
        if (!isQuestion) {
          return;
        }
        if (e.ctrlKey || e.metaKey || e.altKey) {
          return;
        }
        if (BackupridgeAdmin.Core.isShortcutTargetTypingContext(e.target)) {
          return;
        }
        e.preventDefault();
        toggle();
      });
      dlg.addEventListener('click', function(ev) {
        if (ev.target === dlg) {
          dlg.close();
        }
      });
      var closeBtn = dlg.querySelector('[data-backupridge-close-shortcuts-help]');
      if (closeBtn) {
        closeBtn.addEventListener('click', function() {
          dlg.close();
        });
      }
    }
  };

  /**
   * State management object (shared via backupridgeAdmin.State for dashboard/scripts using lowercase namespace).
   */
  BackupridgeAdmin.State = {
    currentJobId: null,
    status: null,
    backupList: [],
    settings: {},
    storageProviders: [],
    pollingInterval: null,
    pollingFallbackTimer: null,
    listRefreshInterval: null,
    /** True while a backupridge_get_status request is in flight (avoid overlapping polls on slow hosts). */
    statusPollInFlight: false,
    isPolling: false,
    backupHandled: false,
    autoDismissTimer: null,
    _visibilityHandlerBound: false
  };

  /**
   * Escape string for safe insertion into HTML text nodes (when using innerHTML).
   *
   * @param {*} value Raw value.
   * @return {string} Escaped text.
   */
  BackupridgeAdmin.escapeHtml = function(value) {
    if (null === value || undefined === value) {
      return '';
    }
    return String(value)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#39;');
  };

  /**
   * Escape string for HTML attribute values (double-quoted).
   *
   * @param {*} value Raw value.
   * @return {string} Escaped attribute text.
   */
  BackupridgeAdmin.escapeAttr = function(value) {
    if (null === value || undefined === value) {
      return '';
    }
    return String(value)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#039;');
  };

  /**
   * Map arbitrary log level labels to a safe CSS class token (C-3).
   *
   * @param {*} level Raw level from API.
   * @return {string} Safe suffix for backupridge-log-entry__level--*.
   */
  BackupridgeAdmin.sanitizeLogLevelForClass = function(level) {
    var k = String(level || 'info').toLowerCase();
    var map = {
      info: 'info',
      warn: 'warn',
      warning: 'warn',
      error: 'error',
      debug: 'debug',
      trace: 'trace',
      notice: 'notice',
      fatal: 'fatal',
      verbose: 'verbose'
    };
    return map[k] ? map[k] : 'info';
  };

  // Expose State and Core on backupridgeAdmin so dashboard and other scripts using backupridgeAdmin can access them.
  if (typeof backupridgeAdmin !== 'undefined') {
    backupridgeAdmin.State = BackupridgeAdmin.State;
    backupridgeAdmin.Core = BackupridgeAdmin.Core;
    backupridgeAdmin.escapeHtml = BackupridgeAdmin.escapeHtml;
    backupridgeAdmin.escapeAttr = BackupridgeAdmin.escapeAttr;
    backupridgeAdmin.sanitizeLogLevelForClass = BackupridgeAdmin.sanitizeLogLevelForClass;
  }

  /**
   * Default AJAX timeout in milliseconds (90 s). Prevents hung requests from leaving UI stuck.
   */
  var BACKUPRIDGE_AJAX_DEFAULT_TIMEOUT_MS = 90000;

  /**
   * Default fetch timeout in milliseconds (90 s) for Settings and other fetch calls.
   */
  /**
   * Fetch with timeout. Aborts the request after timeoutMs and rejects with a clear error.
   *
   * @param {string} url        URL to fetch.
   * @param {Object} options    Fetch options (method, headers, body, etc.). signal is set by this helper.
   * @param {number} timeoutMs  Timeout in milliseconds.
   * @return {Promise<Response>} Promise that resolves with the Response or rejects on timeout/network error.
   */
  BackupridgeAdmin.Core.fetchWithTimeout = function(url, options, timeoutMs) {
    var controller = new AbortController();
    var opts = Object.assign({}, options, { signal: controller.signal });
    var timeoutId = setTimeout(function() {
      controller.abort();
    }, timeoutMs);
    return fetch(url, opts).then(
      function(r) {
        clearTimeout(timeoutId);
        return r;
      },
      function(err) {
        clearTimeout(timeoutId);
        if (err.name === 'AbortError') {
          var timeoutMsg = (typeof backupridgeAdmin !== 'undefined' && backupridgeAdmin.i18n && backupridgeAdmin.i18n.requestFetchTimeout)
            ? backupridgeAdmin.i18n.requestFetchTimeout
            : 'Request timed out. Please try again.';
          throw new Error(timeoutMsg);
        }
        throw err;
      }
    );
  };

  /**
   * AJAX helper for WordPress AJAX endpoints
   *
   * @param {string}   action   AJAX action name.
   * @param {Object}   data     Request payload (merged with action and nonce).
   * @param {Function} callback Called with { success, data } on success or error/timeout.
   * @param {Object}   [options] Optional. { timeout: number } overrides default timeout (ms).
   *                             { suppressSlowFeedback: true } skips the 15s "taking longer" toast.
   *                             { nonce: string } overrides backupridgeAdmin.nonce -- for
   *                             endpoints gated on a different capability (e.g. the pre-update
   *                             snapshot action, which uses update_plugins/themes/core rather
   *                             than manage_options and so needs its own nonce, see #781).
   */
  BackupridgeAdmin.Core.ajax = function(action, data, callback, options) {
    // Check if backupridgeAdmin object is available (localized by WordPress)
    if (typeof backupridgeAdmin === 'undefined') {
      console.error('BackupridgeAdmin: backupridgeAdmin object not found. Assets may not be loaded.');
      if (callback) {
        callback({
          success: false,
          data: {
            message: 'AJAX configuration not available.'
          }
        });
      }
      return;
    }

    // Prepare AJAX data
    var ajaxData = {
      action: action,
      security: (options && typeof options.nonce === 'string') ? options.nonce : backupridgeAdmin.nonce
    };

    // Merge additional data
    if (data && typeof data === 'object') {
      jQuery.extend(ajaxData, data);
    }

    var timeoutMs = BACKUPRIDGE_AJAX_DEFAULT_TIMEOUT_MS;
    if (options && typeof options === 'object' && typeof options.timeout === 'number' && options.timeout > 0) {
      timeoutMs = options.timeout;
    }

    var useSlowFeedback = !options || true !== options.suppressSlowFeedback;
    if (useSlowFeedback) {
      registerSlowAjaxFeedback();
    }

    // Make AJAX request
    jQuery.ajax({
      url: backupridgeAdmin.ajaxUrl,
      type: 'POST',
      data: ajaxData,
      timeout: timeoutMs,
      success: function(response) {
        if (useSlowFeedback) {
          unregisterSlowAjaxFeedback();
        }
        if (callback) {
          callback(response);
        }
      },
      error: function(xhr, status, error) {
        if (useSlowFeedback) {
          unregisterSlowAjaxFeedback();
        }
        if (callback) {
          var message = error || ((typeof backupridgeAdmin !== 'undefined' && backupridgeAdmin.i18n && backupridgeAdmin.i18n.ajaxRequestFailed) ? backupridgeAdmin.i18n.ajaxRequestFailed : 'AJAX request failed');
          var data = { status: xhr.status };
          if (status === 'timeout') {
            message = (typeof backupridgeAdmin !== 'undefined' && backupridgeAdmin.i18n && backupridgeAdmin.i18n.ajaxRequestTimeout) ? backupridgeAdmin.i18n.ajaxRequestTimeout : 'Request timed out. The server may be slow or busy. Please try again.';
          } else if (xhr.responseJSON) {
            if (xhr.responseJSON.data && typeof xhr.responseJSON.data.message === 'string') {
              message = xhr.responseJSON.data.message;
            } else if (xhr.responseJSON.data && typeof xhr.responseJSON.data === 'string') {
              message = xhr.responseJSON.data;
            }
            if (xhr.responseJSON.data && typeof xhr.responseJSON.data === 'object') {
              data = Object.assign({}, data, xhr.responseJSON.data);
            }
          } else if (xhr.responseText) {
            try {
              var parsed = JSON.parse(xhr.responseText);
              if (parsed.data && parsed.data.message) {
                message = parsed.data.message;
              }
            } catch (e) { /* ignore */ }
          }
          data.message = message;
          callback({
            success: false,
            data: data
          });
        }
      }
    });
  };

  /**
   * localStorage key for recent palette command ids (newest first).
   *
   * @return {string}
   */
  BackupridgeAdmin.Core._paletteRecentsStorageKey = function() {
    return 'backupridge_palette_recents_v1';
  };

  /**
   * Read recent command ids from localStorage.
   *
   * @return {Array<string>}
   */
  BackupridgeAdmin.Core._getPaletteRecentIds = function() {
    try {
      var raw = localStorage.getItem(BackupridgeAdmin.Core._paletteRecentsStorageKey());
      var arr = JSON.parse(raw);
      if (!Array.isArray(arr)) {
        return [];
      }
      return arr.filter(function(id) {
        return typeof id === 'string' && id.length > 0;
      }).slice(0, 8);
    } catch (e) {
      return [];
    }
  };

  /**
   * Prepend a command id to recents (dedupe, cap length).
   *
   * @param {string} id Command id.
   * @return {void}
   */
  BackupridgeAdmin.Core._recordPaletteCommandId = function(id) {
    if (!id || typeof id !== 'string') {
      return;
    }
    var cur = BackupridgeAdmin.Core._getPaletteRecentIds();
    var next = [id].concat(cur.filter(function(x) {
      return x !== id;
    })).slice(0, 8);
    try {
      localStorage.setItem(BackupridgeAdmin.Core._paletteRecentsStorageKey(), JSON.stringify(next));
    } catch (e) { /* ignore quota / private mode */ }
  };

  /**
   * Match score for palette filter: higher is better; -1 = no match.
   *
   * @param {string} labelLower Lowercased label.
   * @param {string} q Lowercased trimmed query.
   * @return {number}
   */
  BackupridgeAdmin.Core._paletteLabelMatchScore = function(labelLower, q) {
    if (!q) {
      return 0;
    }
    if (!labelLower) {
      return -1;
    }
    if (labelLower === q) {
      return 1000;
    }
    if (labelLower.indexOf(q) === 0) {
      return 500;
    }
    var idx = labelLower.indexOf(q);
    if (idx === -1) {
      return -1;
    }
    var boundary = idx === 0 || /[\s\-/]/.test(labelLower.charAt(idx - 1));
    return boundary ? (300 - idx) : (100 - idx);
  };

  /**
   * Filter palette commands by label; empty query returns recents-first order.
   * Non-empty query: substring match with relevance sort (starts-with, word boundary, then position).
   *
   * @param {Array<Object>} commands Command objects with label and optional id.
   * @param {string} query Search string.
   * @return {Array<Object>} Matching commands.
   */
  BackupridgeAdmin.Core.filterCommands = function(commands, query) {
    if (!commands || !commands.length) {
      return [];
    }
    var q = (query || '').trim().toLowerCase();
    var list = commands.slice();
    if (!q) {
      var recent = BackupridgeAdmin.Core._getPaletteRecentIds();
      var byId = {};
      list.forEach(function(c) {
        if (c && c.id) {
          byId[c.id] = c;
        }
      });
      var ordered = [];
      var seen = {};
      var ri;
      for (ri = 0; ri < recent.length; ri++) {
        var rid = recent[ri];
        if (byId[rid]) {
          ordered.push(byId[rid]);
          seen[rid] = true;
        }
      }
      list.forEach(function(c) {
        if (!c) {
          return;
        }
        if (c.id) {
          if (!seen[c.id]) {
            ordered.push(c);
            seen[c.id] = true;
          }
        } else {
          ordered.push(c);
        }
      });
      return ordered;
    }
    var scored = [];
    var i;
    for (i = 0; i < list.length; i++) {
      var cmd = list[i];
      var label = (cmd && cmd.label) ? String(cmd.label).toLowerCase() : '';
      var score = BackupridgeAdmin.Core._paletteLabelMatchScore(label, q);
      if (score >= 0) {
        scored.push({ cmd: cmd, score: score });
      }
    }
    scored.sort(function(a, b) {
      if (a.score !== b.score) {
        return b.score - a.score;
      }
      return String(a.cmd.label || '').localeCompare(String(b.cmd.label || ''));
    });
    var out = [];
    for (i = 0; i < scored.length; i++) {
      out.push(scored[i].cmd);
    }
    return out;
  };

  /**
   * Close the command palette dialog.
   *
   * @return {void}
   */
  BackupridgeAdmin.Core.closeCommandPalette = function() {
    var d = paletteUi.dialog;
    if (d && typeof d.close === 'function') {
      d.close();
    }
  };

  /**
   * Open the command palette and reset the filter.
   *
   * @return {void}
   */
  BackupridgeAdmin.Core.openCommandPalette = function() {
    var d = paletteUi.dialog;
    if (!d || typeof d.showModal !== 'function') {
      return;
    }
    paletteUi.list = (typeof backupridgeAdmin !== 'undefined' && backupridgeAdmin.paletteCommands)
      ? backupridgeAdmin.paletteCommands
      : [];
    paletteUi.filtered = BackupridgeAdmin.Core.filterCommands(paletteUi.list, '');
    paletteUi.selectedIndex = 0;
    if (paletteUi.search) {
      paletteUi.search.value = '';
    }
    BackupridgeAdmin.Core._renderPaletteResults();
    d.showModal();
    if (paletteUi.search) {
      paletteUi.search.focus();
    }
  };

  /**
   * Render filtered results and selection highlight.
   *
   * @return {void}
   */
  BackupridgeAdmin.Core._renderPaletteResults = function() {
    var results = paletteUi.results;
    var empty = paletteUi.empty;
    if (!results) {
      return;
    }
    results.innerHTML = '';
    var list = paletteUi.filtered;
    var n = list.length;
    if (empty) {
      if (n === 0) {
        empty.removeAttribute('hidden');
      } else {
        empty.setAttribute('hidden', 'hidden');
      }
    }
    var i;
    for (i = 0; i < n; i++) {
      (function(idx) {
        var cmd = list[idx];
        var btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'backupridge-command-palette__option';
        btn.setAttribute('role', 'option');
        btn.setAttribute('aria-selected', idx === paletteUi.selectedIndex ? 'true' : 'false');
        btn.setAttribute('data-palette-index', String(idx));
        btn.textContent = (cmd && cmd.label) ? cmd.label : '';
        btn.addEventListener('click', function() {
          paletteUi.selectedIndex = idx;
          BackupridgeAdmin.Core._executePaletteCommand(cmd);
        });
        results.appendChild(btn);
      })(i);
    }
  };

  /**
   * Move selection in the palette list.
   *
   * @param {number} delta Direction (-1 or 1).
   * @return {void}
   */
  BackupridgeAdmin.Core._paletteSelectRelative = function(delta) {
    var n = paletteUi.filtered.length;
    if (n === 0) {
      return;
    }
    paletteUi.selectedIndex = (paletteUi.selectedIndex + delta + n) % n;
    BackupridgeAdmin.Core._renderPaletteResults();
    var opt = paletteUi.results ? paletteUi.results.querySelector('[aria-selected="true"]') : null;
    if (opt && typeof opt.scrollIntoView === 'function') {
      opt.scrollIntoView({ block: 'nearest' });
    }
  };

  /**
   * Navigate to a URL or apply hash on the current admin screen without full reload when possible.
   *
   * @param {string} url Target URL.
   * @return {void}
   */
  BackupridgeAdmin.Core._navigatePaletteUrl = function(url) {
    if (!url || typeof url !== 'string') {
      return;
    }
    try {
      var next = new URL(url, window.location.href);
      var cur = new URL(window.location.href);
      if (next.pathname === cur.pathname && next.search === cur.search && next.hash) {
        window.location.hash = next.hash;
        var id = next.hash.replace(/^#/, '');
        var el = document.getElementById(id);
        if (el) {
          el.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }
        return;
      }
    } catch (e) { /* ignore */ }
    window.location.assign(url);
  };

  /**
   * Run the selected palette command (action or URL).
   *
   * @param {Object} cmd Command object.
   * @return {void}
   */
  BackupridgeAdmin.Core._executePaletteCommand = function(cmd) {
    if (!cmd) {
      return;
    }
    if (cmd.id) {
      BackupridgeAdmin.Core._recordPaletteCommandId(cmd.id);
    }
    BackupridgeAdmin.Core.closeCommandPalette();
    if (cmd.action) {
      if (cmd.action === 'focus-backup-form') {
        var form = document.getElementById('backupridge-backup-now-form');
        if (form) {
          form.scrollIntoView({ behavior: 'smooth', block: 'start' });
        }
        return;
      }
      if (cmd.action === 'open-onboarding') {
        if (typeof backupridgeAdmin !== 'undefined' && backupridgeAdmin.Dashboard && backupridgeAdmin.Dashboard.openOnboardingWizardModal) {
          backupridgeAdmin.Dashboard.openOnboardingWizardModal();
        } else if (typeof BackupridgeAdmin.Modal !== 'undefined' && BackupridgeAdmin.Modal.open) {
          BackupridgeAdmin.Modal.open('backupridge-onboarding-wizard-modal');
        }
        return;
      }
      if (cmd.action === 'focus-quick-restore') {
        var qr = document.getElementById('backupridge-quick-restore-btn');
        if (qr && typeof qr.focus === 'function') {
          qr.focus();
        }
        return;
      }
      if (cmd.action === 'open-backup-filters') {
        var fb = document.getElementById('backupridge-filter-backups-btn');
        if (fb && typeof fb.click === 'function') {
          fb.click();
        }
        return;
      }
      if (cmd.action === 'focus-settings-search') {
        var ss = document.getElementById('backupridge-settings-search');
        if (ss && typeof ss.focus === 'function') {
          ss.focus();
        }
        return;
      }
      if (cmd.action === 'save-settings') {
        if (typeof backupridgeAdmin !== 'undefined' && backupridgeAdmin.State && backupridgeAdmin.State.settingsDirty &&
          backupridgeAdmin.Settings && typeof backupridgeAdmin.Settings.handleSave === 'function') {
          backupridgeAdmin.Settings.handleSave();
        }
        return;
      }
      if (cmd.action === 'open-add-storage-modal') {
        if (typeof backupridgeAdmin !== 'undefined' && backupridgeAdmin.Storage &&
          typeof backupridgeAdmin.Storage.openAddProviderModalFromPalette === 'function') {
          backupridgeAdmin.Storage.openAddProviderModalFromPalette();
        }
        return;
      }
      if (cmd.action === 'focus-log-files-list') {
        if (typeof backupridgeAdmin !== 'undefined' && backupridgeAdmin.Logs &&
          typeof backupridgeAdmin.Logs.focusLogFilesRegion === 'function') {
          backupridgeAdmin.Logs.focusLogFilesRegion();
        }
        return;
      }
      if (cmd.action === 'copy-current-log') {
        if (typeof backupridgeAdmin !== 'undefined' && backupridgeAdmin.Logs &&
          typeof backupridgeAdmin.Logs.copyCurrentLogFromPalette === 'function') {
          backupridgeAdmin.Logs.copyCurrentLogFromPalette();
        }
        return;
      }
      return;
    }
    if (cmd.url) {
      BackupridgeAdmin.Core._navigatePaletteUrl(cmd.url);
    }
  };

  /**
   * Wire the command palette (Ctrl+K / ⌘K), search, and keyboard selection.
   *
   * @return {void}
   */
  BackupridgeAdmin.Core.initCommandPalette = function() {
    var dialog = document.getElementById('backupridge-command-palette');
    if (!dialog || paletteUi.bound) {
      return;
    }
    paletteUi.bound = true;
    paletteUi.dialog = dialog;
    paletteUi.search = document.getElementById('backupridge-command-palette-search');
    paletteUi.results = document.getElementById('backupridge-command-palette-results');
    paletteUi.empty = document.getElementById('backupridge-command-palette-empty');

    document.addEventListener('keydown', function(e) {
      var isK = e.key === 'k' || e.key === 'K';
      if (!isK || (!e.ctrlKey && !e.metaKey) || e.altKey) {
        return;
      }
      if (e.shiftKey) {
        return;
      }
      var t = e.target;
      if (BackupridgeAdmin.Core.isShortcutTargetTypingContext(t)) {
        if (!t || t.id !== 'backupridge-command-palette-search') {
          return;
        }
      }
      if (!document.querySelector('.backupridge-wrap')) {
        return;
      }
      e.preventDefault();
      if (dialog.open) {
        BackupridgeAdmin.Core.closeCommandPalette();
        return;
      }
      BackupridgeAdmin.Core.openCommandPalette();
    });

    dialog.addEventListener('cancel', function(e) {
      e.preventDefault();
      BackupridgeAdmin.Core.closeCommandPalette();
    });

    if (paletteUi.search) {
      paletteUi.search.addEventListener('input', function() {
        paletteUi.list = (typeof backupridgeAdmin !== 'undefined' && backupridgeAdmin.paletteCommands)
          ? backupridgeAdmin.paletteCommands
          : [];
        paletteUi.filtered = BackupridgeAdmin.Core.filterCommands(paletteUi.list, paletteUi.search.value);
        paletteUi.selectedIndex = 0;
        BackupridgeAdmin.Core._renderPaletteResults();
      });
      paletteUi.search.addEventListener('keydown', function(e) {
        if (!dialog.open) {
          return;
        }
        if (e.key === 'ArrowDown') {
          e.preventDefault();
          BackupridgeAdmin.Core._paletteSelectRelative(1);
        } else if (e.key === 'ArrowUp') {
          e.preventDefault();
          BackupridgeAdmin.Core._paletteSelectRelative(-1);
        } else if (e.key === 'Enter') {
          e.preventDefault();
          var cmd = paletteUi.filtered[paletteUi.selectedIndex];
          BackupridgeAdmin.Core._executePaletteCommand(cmd);
        } else if (e.key === 'Escape') {
          e.preventDefault();
          BackupridgeAdmin.Core.closeCommandPalette();
        }
      });
    }

    var closeBtns = document.querySelectorAll('[data-backupridge-close-command-palette]');
    var bi;
    for (bi = 0; bi < closeBtns.length; bi++) {
      closeBtns[bi].addEventListener('click', function() {
        BackupridgeAdmin.Core.closeCommandPalette();
      });
    }

    var focusSearchBtn = document.getElementById('backupridge-command-palette-focus-search');
    if (focusSearchBtn) {
      focusSearchBtn.addEventListener('click', function() {
        var inp = document.getElementById('backupridge-settings-search');
        BackupridgeAdmin.Core.closeCommandPalette();
        if (inp) {
          inp.focus();
          if (typeof inp.select === 'function') {
            inp.select();
          }
        }
      });
    }
  };

  // Initialize on DOM ready
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', function() {
      BackupridgeAdmin.Core.init();
    });
  } else {
    BackupridgeAdmin.Core.init();
  }

})();

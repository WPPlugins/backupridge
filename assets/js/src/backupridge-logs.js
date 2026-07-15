/**
 * BackupRidge - Logs Page JavaScript
 * Version: 1.0.0
 */

(function() {
  'use strict';

  window.backupridgeAdmin = window.backupridgeAdmin || {};
  backupridgeAdmin.Logs = backupridgeAdmin.Logs || {};

  /**
   * Current log entries for filtering
   */
  backupridgeAdmin.Logs.currentEntries = null;
  backupridgeAdmin.Logs.currentJobId = null;

  /** Removes scroll listener from the virtual log list, if any. */
  backupridgeAdmin.Logs._virtualScrollCleanup = null;

  var LOG_VIRTUAL_ROW_HEIGHT = 40;
  var LOG_VIRTUAL_BUFFER = 10;
  var LOG_VIRTUAL_THRESHOLD = 500;
  var LOG_TIME_GAP_MS = 30000;
  var VALID_LEVELS = { 'INFO': 'info', 'WARNING': 'warning', 'ERROR': 'error', 'CRITICAL': 'critical', 'DEBUG': 'debug' };

  /**
   * Get localized string with fallback
   */
  backupridgeAdmin.Logs.i18n = function(key, fallback) {
    return (typeof backupridgeAdmin !== 'undefined' && backupridgeAdmin.i18n && backupridgeAdmin.i18n[key])
      ? backupridgeAdmin.i18n[key] : fallback;
  };

  /**
   * Initialize logs page
   */
  backupridgeAdmin.Logs.init = function() {
    // Ensure backupridgeAdmin is available
    if (typeof window.backupridgeAdmin === 'undefined') {
      console.error('backupridgeAdmin.Logs: backupridgeAdmin object not found. Retrying in 100ms...');
      setTimeout(function() {
        backupridgeAdmin.Logs.init();
      }, 100);
      return;
    }

    backupridgeAdmin.Logs.initLogList();
    backupridgeAdmin.Logs.bindEvents();
  };

  /**
   * Initialize log file list from backend data
   */
  backupridgeAdmin.Logs.initLogList = function() {
    const tbody = document.getElementById('backupridge-log-files-tbody');
    if (!tbody) {
      console.error('backupridgeAdmin.Logs: backupridge-log-files-tbody not found');
      return;
    }

    // Ensure table is visible in all code paths.
    function ensureVisible() {
      tbody.style.display = '';
      tbody.style.visibility = 'visible';
      var table = tbody.closest('table');
      if (table) {
        table.style.display = '';
        table.style.visibility = 'visible';
      }
      var container = tbody.closest('.backupridge-table-container');
      if (container) {
        container.style.display = '';
        container.style.visibility = 'visible';
      }
      var sidebar = tbody.closest('.backupridge-logs-sidebar');
      if (sidebar) {
        sidebar.style.display = '';
        sidebar.style.visibility = 'visible';
      }
    }

    var existingRows = tbody.querySelectorAll('.backupridge-log-file-row');
    var list = window.backupridgeAdmin && Array.isArray(window.backupridgeAdmin.logFiles) ? window.backupridgeAdmin.logFiles : null;

    // If server already rendered rows, keep them and only ensure visibility + active state + first log load.
    if (existingRows.length > 0) {
      ensureVisible();
      var firstRow = existingRows[0];
      var firstId = firstRow.getAttribute('data-log-id');
      existingRows.forEach(function(row, idx) {
        if (idx === 0) {
          row.classList.add('is-active');
        } else {
          row.classList.remove('is-active');
        }
      });
      if (firstId && firstId.indexOf('log-') !== 0) {
        backupridgeAdmin.Logs.selectLogFile(firstId);
      }
      return;
    }

    if (!window.backupridgeAdmin) {
      console.error('backupridgeAdmin.Logs: backupridgeAdmin object not found');
      if (tbody.children.length === 0) {
        tbody.innerHTML = '<tr><td colspan="3"><em>' + backupridgeAdmin.Logs.i18n('logs_no_log_files', 'No log files') + '</em></td></tr>';
      }
      ensureVisible();
      return;
    }

    if (!window.backupridgeAdmin.logFiles) {
      if (tbody.children.length === 0) {
        tbody.innerHTML = '<tr><td colspan="3"><em>' + backupridgeAdmin.Logs.i18n('logs_no_log_files', 'No log files') + '</em></td></tr>';
      }
      ensureVisible();
      return;
    }

    list = window.backupridgeAdmin.logFiles;

    if (!Array.isArray(list)) {
      tbody.innerHTML = '<tr><td colspan="3"><em>' + backupridgeAdmin.Logs.i18n('logs_error_loading_list', 'Error loading log files') + '</em></td></tr>';
      ensureVisible();
      return;
    }

    tbody.innerHTML = '';

    if (list.length === 0) {
      tbody.innerHTML = '<tr><td colspan="3"><em>' + backupridgeAdmin.Logs.i18n('logs_no_log_files', 'No log files') + '</em></td></tr>';
      ensureVisible();
      return;
    }

    try {
      list.forEach(function(file, i) {
        if (!file || !file.id) {
          console.warn('backupridgeAdmin.Logs: Invalid file object at index', i, file);
          return;
        }
        
        const tr = document.createElement('tr');
        tr.className = 'backupridge-log-file-row' + (i === 0 ? ' is-active' : '');
        tr.setAttribute('data-log-id', file.id);
        
        const dateStr = backupridgeAdmin.Logs.formatDate(file.modified || 0);
        const parts = dateStr.split('\n');
        
        var shortId = String(file.id).slice(-8);
        var backupLabel = backupridgeAdmin.Logs.i18n('logs_backup_prefix', 'Backup') + ' #' + backupridgeAdmin.Logs.escapeHtml(shortId);
        var dateCompact = (parts[0] || '') + (parts[1] ? ' ' + parts[1] : '');
        tr.innerHTML = '<td><span class="backupridge-log-backup-label" title="' + backupridgeAdmin.Logs.escapeAttr(file.id) + '">' + backupLabel + '</span>' +
          '<div class="backupridge-text-secondary">' + dateCompact + '</div></td>' +
          '<td>' + backupridgeAdmin.Logs.formatSize(file.size || 0) + '</td>' +
          '<td><div class="backupridge-log-file-actions">' +
          '<button type="button" class="backupridge-btn backupridge-btn--icon backupridge-log-view-btn" aria-label="' + backupridgeAdmin.Logs.escapeAttr( backupridgeAdmin.Logs.i18n('view', 'View') ) + '" data-log-id="' + backupridgeAdmin.Logs.escapeAttr(file.id) + '"><span class="dashicons dashicons-visibility" aria-hidden="true"></span></button>' +
          '<button type="button" class="backupridge-btn backupridge-btn--icon backupridge-log-download-btn" aria-label="' + backupridgeAdmin.Logs.escapeAttr( backupridgeAdmin.Logs.i18n('download', 'Download') ) + '" data-log-id="' + backupridgeAdmin.Logs.escapeAttr(file.id) + '"><span class="dashicons dashicons-download" aria-hidden="true"></span></button>' +
          '<button type="button" class="backupridge-btn backupridge-btn--icon backupridge-log-delete-btn" aria-label="' + backupridgeAdmin.Logs.escapeAttr( backupridgeAdmin.Logs.i18n('delete', 'Delete') ) + '" data-log-id="' + backupridgeAdmin.Logs.escapeAttr(file.id) + '"><span class="dashicons dashicons-trash" aria-hidden="true"></span></button>' +
          '</div></td>';
        
        tbody.appendChild(tr);
      });
    } catch (e) {
      console.error('backupridgeAdmin.Logs: Error rendering log files:', e);
      tbody.innerHTML = '<tr><td colspan="3"><em>' + backupridgeAdmin.Logs.i18n('logs_error_rendering_list', 'Error rendering log files') + '</em></td></tr>';
    }

    ensureVisible();

    if (list.length > 0) {
      backupridgeAdmin.Logs.selectLogFile(list[0].id);
    }
  };

  /**
   * Bind event listeners
   */
  /**
   * Focus the log file list region (command palette / keyboard shortcuts).
   *
   * @return {void}
   */
  backupridgeAdmin.Logs.focusLogFilesRegion = function() {
    var el = document.getElementById('backupridge-log-files-region');
    if (el && typeof el.focus === 'function') {
      el.focus();
    }
  };

  /**
   * Copy the current log viewer content (same as toolbar button).
   *
   * @return {void}
   */
  backupridgeAdmin.Logs.copyCurrentLogFromPalette = function() {
    var copyBtn = document.getElementById('backupridge-log-copy-btn');
    backupridgeAdmin.Logs.handleCopyCurrentLog(copyBtn);
  };

  /**
   * j/k moves selection when focus is inside the log file list region (not in inputs).
   *
   * @return {void}
   */
  backupridgeAdmin.Logs.bindLogFileListKeyboardNav = function() {
    if (backupridgeAdmin.Logs._logListJkNavBound) {
      return;
    }
    backupridgeAdmin.Logs._logListJkNavBound = true;
    document.addEventListener('keydown', function(e) {
      if ('j' !== e.key && 'J' !== e.key && 'k' !== e.key && 'K' !== e.key) {
        return;
      }
      if (e.ctrlKey || e.metaKey || e.altKey) {
        return;
      }
      var region = document.getElementById('backupridge-log-files-region');
      if (!region) {
        return;
      }
      var active = document.activeElement;
      if (!active || (!region.contains(active) && active !== region)) {
        return;
      }
      if (window.backupridgeAdmin && window.backupridgeAdmin.Core &&
        typeof window.backupridgeAdmin.Core.isShortcutTargetTypingContext === 'function' &&
        window.backupridgeAdmin.Core.isShortcutTargetTypingContext(active)) {
        return;
      }
      var rows = region.querySelectorAll('.backupridge-log-file-row');
      if (!rows.length) {
        return;
      }
      e.preventDefault();
      var currentIdx = -1;
      var i;
      for (i = 0; i < rows.length; i++) {
        if (rows[i].classList.contains('is-active')) {
          currentIdx = i;
          break;
        }
      }
      if (currentIdx < 0) {
        currentIdx = 0;
      }
      var delta = ('j' === e.key || 'J' === e.key) ? 1 : -1;
      var nextIdx = currentIdx + delta;
      if (nextIdx < 0 || nextIdx >= rows.length) {
        return;
      }
      var nextId = rows[nextIdx].getAttribute('data-log-id');
      if (nextId) {
        backupridgeAdmin.Logs.selectLogFile(nextId);
      }
    });
  };

  backupridgeAdmin.Logs.bindEvents = function() {
    backupridgeAdmin.Logs.bindLogFileListKeyboardNav();
    // Search input
    const searchInput = document.getElementById('backupridge-log-search');
    if (searchInput) {
      searchInput.addEventListener('input', function() {
        backupridgeAdmin.Logs.handleSearch();
      });
    }

    // Level filter
    const levelFilter = document.getElementById('backupridge-log-level-filter');
    if (levelFilter) {
      levelFilter.addEventListener('change', function() {
        backupridgeAdmin.Logs.handleLevelFilter();
      });
    }

    // Copy current log content
    const copyBtn = document.getElementById('backupridge-log-copy-btn');
    if (copyBtn) {
      if (!copyBtn.dataset.backupridgeAriaLabelOriginal) {
        copyBtn.dataset.backupridgeAriaLabelOriginal = copyBtn.getAttribute('aria-label') || '';
      }
      copyBtn.addEventListener('click', function() {
        backupridgeAdmin.Logs.handleCopyCurrentLog(copyBtn);
      });
    }
    const scrollBottomBtn = document.getElementById('backupridge-log-scroll-bottom-btn');
    if (scrollBottomBtn) {
      scrollBottomBtn.addEventListener('click', function() {
        backupridgeAdmin.Logs.scrollToBottom();
      });
    }

    // Support Bundle: copy to clipboard
    const bundleCopyBtn = document.getElementById('backupridge-support-bundle-copy-btn');
    if (bundleCopyBtn) {
      bundleCopyBtn.addEventListener('click', function() {
        backupridgeAdmin.Logs.handleCopySupportBundle(bundleCopyBtn);
      });
    }

    // Support Bundle: download as .txt
    const bundleDownloadBtn = document.getElementById('backupridge-support-bundle-download-btn');
    if (bundleDownloadBtn) {
      bundleDownloadBtn.addEventListener('click', function() {
        backupridgeAdmin.Logs.handleDownloadSupportBundle();
      });
    }

    // Log file row clicks (delegated)
    const tbody = document.getElementById('backupridge-log-files-tbody');
    if (tbody) {
      tbody.addEventListener('click', function(e) {
        const row = e.target.closest('.backupridge-log-file-row');
        if (row) {
          const logId = row.getAttribute('data-log-id');
          if (logId) {
            backupridgeAdmin.Logs.selectLogFile(logId);
          }
        }

        // View button
        const viewBtn = e.target.closest('.backupridge-log-view-btn');
        if (viewBtn) {
          const logId = viewBtn.getAttribute('data-log-id');
          if (logId) {
            e.stopPropagation();
            backupridgeAdmin.Logs.selectLogFile(logId);
          }
        }

        // Download button
        const downloadBtn = e.target.closest('.backupridge-log-download-btn');
        if (downloadBtn) {
          const logId = downloadBtn.getAttribute('data-log-id');
          if (logId) {
            e.stopPropagation();
            backupridgeAdmin.Logs.handleDownload(logId);
          }
        }

        const deleteBtn = e.target.closest('.backupridge-log-delete-btn');
        if (deleteBtn) {
          const logId = deleteBtn.getAttribute('data-log-id');
          if (logId) {
            e.stopPropagation();
            backupridgeAdmin.Logs.handleDeleteLog(logId);
          }
        }
      });
    }
  };

  /**
   * Delete log file after confirmation (AJAX).
   */
  backupridgeAdmin.Logs.handleDeleteLog = function(logId) {
    if (!logId || typeof window.backupridgeAdmin === 'undefined' || !window.backupridgeAdmin.Core || typeof window.backupridgeAdmin.Core.ajax !== 'function') {
      return;
    }
    var msg = backupridgeAdmin.Logs.i18n('logDeleteConfirm', 'Delete this log file from the server? This cannot be undone.');
    if (!window.confirm(msg)) {
      return;
    }
    window.backupridgeAdmin.Core.ajax('backupridge_delete_log', { log_id: logId }, function(res) {
      if (res.success && res.data && res.data.logFiles) {
        window.backupridgeAdmin.logFiles = res.data.logFiles;
        if (typeof window.backupridgeAdmin !== 'undefined' && window.backupridgeAdmin.Toast && typeof window.backupridgeAdmin.Toast.show === 'function') {
          window.backupridgeAdmin.Toast.show('success', backupridgeAdmin.Logs.i18n('logDeleted', 'Log file deleted.'));
        }
        backupridgeAdmin.Logs.currentJobId = null;
        backupridgeAdmin.Logs.currentEntries = null;
        // Clear existing rows so initLogList() re-renders from the updated logFiles list
        // rather than taking the early-return path that preserves stale DOM rows.
        var tbody = document.getElementById('backupridge-log-files-tbody');
        if (tbody) {
          tbody.innerHTML = '';
        }
        backupridgeAdmin.Logs.initLogList();
        return;
      }
      var err = res.data && res.data.message ? res.data.message : backupridgeAdmin.Logs.i18n('error', 'An error occurred.');
      if (typeof window.backupridgeAdmin !== 'undefined' && window.backupridgeAdmin.Toast && typeof window.backupridgeAdmin.Toast.show === 'function') {
        window.backupridgeAdmin.Toast.show('error', err);
      }
    });
  };

  backupridgeAdmin.Logs.handleCopyCurrentLog = function(copyBtn) {
    var entries = backupridgeAdmin.Logs.currentEntries || [];
    if (!entries.length || !navigator.clipboard || typeof navigator.clipboard.writeText !== 'function') {
      return;
    }
    var text = entries.map(function(entry) {
      return '[' + entry.timestamp + '] [' + entry.level + '] ' + entry.message;
    }).join('\n');
    var iconHtml = '<span class="dashicons dashicons-clipboard" aria-hidden="true"></span>';
    var origAria = copyBtn && copyBtn.dataset.backupridgeAriaLabelOriginal ? copyBtn.dataset.backupridgeAriaLabelOriginal : '';
    navigator.clipboard.writeText(text).then(function() {
      if (copyBtn) {
        copyBtn.innerHTML = '<span class="dashicons dashicons-yes" aria-hidden="true"></span>';
        copyBtn.setAttribute('aria-label', backupridgeAdmin.Logs.i18n('copied', 'Copied!'));
        setTimeout(function() {
          copyBtn.innerHTML = iconHtml;
          copyBtn.setAttribute('aria-label', origAria);
        }, 1200);
      }
    });
  };

  /**
   * Scroll the current log viewer to latest lines.
   */
  backupridgeAdmin.Logs.scrollToBottom = function() {
    var viewer = document.getElementById('backupridge-log-viewer-content');
    if (!viewer) {
      return;
    }
    viewer.scrollTop = viewer.scrollHeight;
  };

  /**
   * Handle search input
   */
  backupridgeAdmin.Logs.handleSearch = function() {
    // Only filter if log entries are loaded
    if (backupridgeAdmin.Logs.currentEntries && backupridgeAdmin.Logs.currentEntries.length > 0) {
      backupridgeAdmin.Logs.filterLogEntries();
    }
  };

  /**
   * Handle level filter change
   */
  backupridgeAdmin.Logs.handleLevelFilter = function() {
    // Only filter if log entries are loaded
    if (backupridgeAdmin.Logs.currentEntries && backupridgeAdmin.Logs.currentEntries.length > 0) {
      backupridgeAdmin.Logs.filterLogEntries();
    }
  };

  /**
   * Select and load a log file
   */
  backupridgeAdmin.Logs.selectLogFile = function(jobId) {
    if (!jobId) {
      return;
    }

    var lineCountEl = document.getElementById('backupridge-log-line-count');
    if (lineCountEl) {
      lineCountEl.style.display = 'none';
      lineCountEl.textContent = '';
    }
    var matchCountEl = document.getElementById('backupridge-log-match-count');
    if (matchCountEl) {
      matchCountEl.style.display = 'none';
      matchCountEl.textContent = '';
    }

    backupridgeAdmin.Logs.currentJobId = jobId;

    // Update active row
    const rows = document.querySelectorAll('.backupridge-log-file-row');
    rows.forEach(function(row) {
      if (row.getAttribute('data-log-id') === jobId) {
        row.classList.add('is-active');
        row.setAttribute('tabindex', '-1');
        if (typeof row.focus === 'function') {
          row.focus();
        }
      } else {
        row.classList.remove('is-active');
        row.removeAttribute('tabindex');
      }
    });

    // Update viewer title
    const title = document.getElementById('backupridge-log-viewer-title');
    if (title) {
      title.textContent = backupridgeAdmin.Logs.i18n('logPrefix', 'Log:') + ' ' + jobId;
    }

    // Show loading state
    const viewerContent = document.getElementById('backupridge-log-viewer-content');
    const logEntries = document.getElementById('backupridge-log-entries');
    const emptyState = viewerContent ? viewerContent.querySelector('.backupridge-empty-state') : null;

    if (viewerContent) {
      if (emptyState) {
        emptyState.style.display = 'none';
      }
      if (logEntries) {
        logEntries.style.display = 'none';
      }
      viewerContent.innerHTML = '<div class="backupridge-empty-state backupridge-empty-state--compact"><span class="backupridge-empty-state__icon dashicons dashicons-list-view" aria-hidden="true"></span><p class="backupridge-empty-state__description">' + backupridgeAdmin.Logs.escapeHtml(backupridgeAdmin.Logs.i18n('loadingLog', 'Loading log...')) + '</p></div>';
    }

    // Load log content via AJAX
    if (backupridgeAdmin.Core && backupridgeAdmin.Core.ajax) {
      backupridgeAdmin.Core.ajax('backupridge_get_log', { job_id: jobId }, function(res) {
        if (res && res.success && res.data && Object.prototype.hasOwnProperty.call(res.data, 'log')) {
          var logText = res.data.log;
          if (typeof logText === 'string' && logText.length > 0) {
            backupridgeAdmin.Logs.renderLogContent(logText);
          } else {
            const viewerContent = document.getElementById('backupridge-log-viewer-content');
            const emptyMsg = backupridgeAdmin.Logs.i18n('backupLogEmpty', 'No log lines found for this backup.');
            const reloadHint = backupridgeAdmin.Logs.i18n('logLoadReloadHint', 'Reload this page and try again if you were logged out during restore.');
            if (viewerContent) {
              viewerContent.innerHTML = '<div class="backupridge-empty-state backupridge-empty-state--compact"><span class="backupridge-empty-state__icon dashicons dashicons-list-view" aria-hidden="true"></span><p class="backupridge-empty-state__description">' + backupridgeAdmin.Logs.escapeHtml(emptyMsg) + '</p><p class="backupridge-text-secondary backupridge-text-small backupridge-mt-sm backupridge-mb-0">' + backupridgeAdmin.Logs.escapeHtml(reloadHint) + '</p></div>';
            }
          }
        } else {
          const errorMsg = res && res.data && res.data.message ? res.data.message : backupridgeAdmin.Logs.i18n('failedToLoadLog', 'Failed to load log.');
          const reloadHint = backupridgeAdmin.Logs.i18n('logLoadReloadHint', 'Reload this page and try again if you were logged out during restore.');
          backupridgeAdmin.Logs.showError(errorMsg + ' ' + reloadHint);
        }
      });
    } else {
      backupridgeAdmin.Logs.showError(backupridgeAdmin.Logs.i18n('ajaxNotAvailable', 'AJAX functionality not available.'));
    }
  };

  /**
   * Render log content in viewer
   */
  backupridgeAdmin.Logs.renderLogContent = function(logContent) {
    const viewerContent = document.getElementById('backupridge-log-viewer-content');
    if (!viewerContent) {
      return;
    }

    // Parse log content (format: [timestamp] [level] message)
    const lines = logContent.split('\n').filter(function(line) {
      return line.trim();
    });
    const entries = [];

    lines.forEach(function(line) {
      // Parse format: [timestamp] [level] message
      const match = line.match(/^\[([^\]]+)\]\s*\[([^\]]+)\]\s*(.*)$/);
      if (match) {
        entries.push({
          timestamp: match[1],
          level: match[2].toUpperCase(),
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
    backupridgeAdmin.Logs.currentEntries = entries;

    var lineBadge = document.getElementById('backupridge-log-line-count');
    if (lineBadge) {
      if (entries.length > 0) {
        lineBadge.textContent = String(entries.length) + ' ' + backupridgeAdmin.Logs.i18n('logLinesLabel', 'lines');
        lineBadge.style.display = '';
      } else {
        lineBadge.style.display = 'none';
        lineBadge.textContent = '';
      }
    }

    // Render entries
    backupridgeAdmin.Logs.filterLogEntries();
  };

  /**
   * Precompute whether each row should show the time-gap visual (30s threshold).
   *
   * @param {Array<{timestamp: string, level: string, message: string}>} filtered Filtered entries.
   * @return {boolean[]} showGap flag per index.
   */
  function precomputeGapBefore(filtered) {
    var gapBefore = [];
    var lastBefore = NaN;
    var i;
    var curMs;
    for (i = 0; i < filtered.length; i++) {
      curMs = backupridgeAdmin.Logs.parseTimestampMs(filtered[i].timestamp ? String(filtered[i].timestamp) : '');
      gapBefore[i] = !Number.isNaN(lastBefore) && !Number.isNaN(curMs) && (curMs - lastBefore) > LOG_TIME_GAP_MS;
      if (!Number.isNaN(curMs)) {
        lastBefore = curMs;
      }
    }
    return gapBefore;
  }

  /**
   * Single log row HTML (shared by full and virtual render paths).
   *
   * @param {{timestamp: string, level: string, message: string}} entry Entry.
   * @param {number} lineNumber 1-based line number in filtered list.
   * @param {boolean} showGap Whether to apply time-gap styling.
   * @return {string} HTML fragment.
   */
  function buildLogEntryRowHtml(entry, lineNumber, showGap) {
    var time = entry.timestamp ? backupridgeAdmin.Logs.formatTimestamp(entry.timestamp) : '';
    var level = entry.level || 'INFO';
    var safeLevel = VALID_LEVELS[level] || 'info';
    var message = backupridgeAdmin.Logs.escapeHtml(entry.message || '');
    var rowClass = 'backupridge-log-entry' + (showGap ? ' backupridge-log-entry--time-gap' : '');
    var html = '<div class="' + rowClass + '">';
    html += '<span class="backupridge-log-entry__line">' + lineNumber + '</span>';
    html += '<span class="backupridge-log-entry__time">[' + backupridgeAdmin.Logs.escapeHtml(time) + ']</span> ';
    html += '<span class="backupridge-log-entry__level backupridge-log-entry__level--' + safeLevel + '">[' + backupridgeAdmin.Logs.escapeHtml(level) + ']</span> ';
    html += '<span class="backupridge-log-entry__message">' + message + '</span>';
    html += '</div>';
    return html;
  }

  /**
   * Filter log entries based on search and level filter
   */
  backupridgeAdmin.Logs.filterLogEntries = function() {
    var viewerContent = document.getElementById('backupridge-log-viewer-content');
    var levelFilter = document.getElementById('backupridge-log-level-filter');
    var searchInput = document.getElementById('backupridge-log-search');
    var matchCountEl = document.getElementById('backupridge-log-match-count');

    function updateLogMatchCountDisplay(filteredLen) {
      if (!matchCountEl) {
        return;
      }
      var q = searchInput ? searchInput.value.trim() : '';
      var lvl = levelFilter ? levelFilter.value : '';
      if (!backupridgeAdmin.Logs.currentEntries || backupridgeAdmin.Logs.currentEntries.length === 0) {
        matchCountEl.style.display = 'none';
        matchCountEl.textContent = '';
        return;
      }
      if (q || lvl) {
        matchCountEl.textContent = String(filteredLen) + (filteredLen === 1 ? ' match' : ' matches');
        matchCountEl.style.display = '';
      } else {
        matchCountEl.style.display = 'none';
        matchCountEl.textContent = '';
      }
    }

    if (backupridgeAdmin.Logs._virtualScrollCleanup) {
      backupridgeAdmin.Logs._virtualScrollCleanup();
      backupridgeAdmin.Logs._virtualScrollCleanup = null;
    }

    if (!viewerContent || !backupridgeAdmin.Logs.currentEntries) {
      if (matchCountEl) {
        matchCountEl.style.display = 'none';
        matchCountEl.textContent = '';
      }
      return;
    }

    var level = levelFilter ? levelFilter.value : '';
    var search = searchInput ? searchInput.value.toLowerCase() : '';

    var filtered = backupridgeAdmin.Logs.currentEntries.filter(function(entry) {
      if (level && entry.level !== level.toUpperCase()) {
        return false;
      }
      if (search && !entry.message.toLowerCase().includes(search)) {
        return false;
      }
      return true;
    });

    if (filtered.length === 0) {
      updateLogMatchCountDisplay(0);
      viewerContent.innerHTML = '<div class="backupridge-empty-state backupridge-empty-state--compact"><span class="backupridge-empty-state__icon dashicons dashicons-search" aria-hidden="true"></span><p class="backupridge-empty-state__description">' + backupridgeAdmin.Logs.escapeHtml(backupridgeAdmin.Logs.i18n('noLogEntriesMatch', 'No log entries match the filter.')) + '</p></div>';
      return;
    }

    var gapBefore = precomputeGapBefore(filtered);
    var i;
    var html;

    if (filtered.length > LOG_VIRTUAL_THRESHOLD) {
      var trackHeight = filtered.length * LOG_VIRTUAL_ROW_HEIGHT;
      viewerContent.innerHTML = '<div id="backupridge-log-entries" class="backupridge-log-entries backupridge-log-entries--virtual" style="display:block;visibility:visible">' +
        '<div class="backupridge-log-virtual-track" style="min-height:' + trackHeight + 'px">' +
        '<div class="backupridge-log-virtual-window"></div></div></div>';

      var virtualWindow = viewerContent.querySelector('.backupridge-log-virtual-window');
      var rafId = null;

      var paintVirtualWindow = function() {
        if (!virtualWindow) {
          return;
        }
        var st = viewerContent.scrollTop;
        var ch = viewerContent.clientHeight;
        if (ch < 1) {
          ch = 400;
        }
        var total = filtered.length;
        var startIndex = Math.max(0, Math.floor(st / LOG_VIRTUAL_ROW_HEIGHT) - LOG_VIRTUAL_BUFFER);
        var endIndex = Math.min(total - 1, Math.floor((st + ch) / LOG_VIRTUAL_ROW_HEIGHT) + LOG_VIRTUAL_BUFFER);
        var padTop = startIndex * LOG_VIRTUAL_ROW_HEIGHT;
        var padBottom = Math.max(0, (total - endIndex - 1) * LOG_VIRTUAL_ROW_HEIGHT);
        var rowsHtml = '';
        var j;
        for (j = startIndex; j <= endIndex; j++) {
          rowsHtml += buildLogEntryRowHtml(filtered[j], j + 1, gapBefore[j]);
        }
        virtualWindow.style.paddingTop = padTop + 'px';
        virtualWindow.style.paddingBottom = padBottom + 'px';
        virtualWindow.innerHTML = rowsHtml;
      };

      var onScroll = function() {
        if (rafId !== null) {
          return;
        }
        rafId = window.requestAnimationFrame(function() {
          rafId = null;
          paintVirtualWindow();
        });
      };

      viewerContent.addEventListener('scroll', onScroll);
      backupridgeAdmin.Logs._virtualScrollCleanup = function() {
        viewerContent.removeEventListener('scroll', onScroll);
        if (rafId !== null) {
          window.cancelAnimationFrame(rafId);
          rafId = null;
        }
      };

      paintVirtualWindow();
    } else {
      html = '<div class="backupridge-log-entries" id="backupridge-log-entries">';
      for (i = 0; i < filtered.length; i++) {
        html += buildLogEntryRowHtml(filtered[i], i + 1, gapBefore[i]);
      }
      html += '</div>';
      viewerContent.innerHTML = html;
    }

    updateLogMatchCountDisplay(filtered.length);

    var logEntriesDiv = document.getElementById('backupridge-log-entries');
    if (logEntriesDiv) {
      logEntriesDiv.style.display = 'block';
      logEntriesDiv.style.visibility = 'visible';
    }
  };

  /**
   * Copy the Support Bundle (diagnostics report) to the clipboard.
   */
  backupridgeAdmin.Logs.handleCopySupportBundle = function(copyBtn) {
    if (typeof window.backupridgeAdmin === 'undefined' || !window.backupridgeAdmin.Core || typeof window.backupridgeAdmin.Core.ajax !== 'function') {
      return;
    }
    if (!navigator.clipboard || typeof navigator.clipboard.writeText !== 'function') {
      return;
    }
    window.backupridgeAdmin.Core.ajax('backupridge_get_support_bundle', {}, function(res) {
      if (res.success && res.data && typeof res.data.bundle === 'string') {
        navigator.clipboard.writeText(res.data.bundle).then(function() {
          if (window.backupridgeAdmin.Toast && typeof window.backupridgeAdmin.Toast.show === 'function') {
            window.backupridgeAdmin.Toast.show('success', backupridgeAdmin.Logs.i18n('bundleCopied', 'Support bundle copied to clipboard.'));
          }
        });
        return;
      }
      var err = res.data && res.data.message ? res.data.message : backupridgeAdmin.Logs.i18n('error', 'An error occurred.');
      if (window.backupridgeAdmin.Toast && typeof window.backupridgeAdmin.Toast.show === 'function') {
        window.backupridgeAdmin.Toast.show('error', err);
      }
    });
  };

  /**
   * Download the Support Bundle (diagnostics report) as a .txt file.
   */
  backupridgeAdmin.Logs.handleDownloadSupportBundle = function() {
    const url = backupridgeAdmin.ajaxUrl + '?action=backupridge_get_support_bundle&download=1&security=' + encodeURIComponent(backupridgeAdmin.nonce);
    window.location.href = url;
  };

  /**
   * Handle download button click
   */
  backupridgeAdmin.Logs.handleDownload = function(jobId) {
    if (!jobId) {
      return;
    }

    // Create download URL
    const url = backupridgeAdmin.ajaxUrl + '?action=backupridge_get_log&job_id=' + encodeURIComponent(jobId) + '&download=1&security=' + encodeURIComponent(backupridgeAdmin.nonce);
    window.location.href = url;
  };

  /**
   * Show error message in viewer
   */
  backupridgeAdmin.Logs.showError = function(message) {
    const viewerContent = document.getElementById('backupridge-log-viewer-content');
    if (viewerContent) {
      viewerContent.innerHTML = '<div class="backupridge-empty-state backupridge-empty-state--compact"><span class="backupridge-empty-state__icon dashicons dashicons-warning" aria-hidden="true"></span><p class="backupridge-empty-state__description">' + backupridgeAdmin.Logs.escapeHtml(message) + '</p></div>';
    }
  };

  /**
   * Format file size
   */
  backupridgeAdmin.Logs.formatSize = function(bytes) {
    if (bytes < 1024) {
      return bytes + ' B';
    }
    if (bytes < 1024 * 1024) {
      return (bytes / 1024).toFixed(1) + ' KB';
    }
    return (bytes / (1024 * 1024)).toFixed(1) + ' MB';
  };

  /**
   * Format date timestamp
   */
  backupridgeAdmin.Logs.formatDate = function(timestamp) {
    const d = new Date(timestamp * 1000);
    return d.toLocaleDateString() + '\n' + d.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
  };

  /**
   * Format timestamp for log entry display
   */
  backupridgeAdmin.Logs.formatTimestamp = function(timestampStr) {
    var date = new Date(timestampStr);
    if (Number.isNaN(date.getTime())) {
      return timestampStr;
    }
    return date.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit', second: '2-digit' });
  };

  /**
   * Parse log line timestamp to milliseconds for gap detection (resumption pauses).
   *
   * @param {string} timestampStr Raw bracket content from the log line.
   * @return {number} Epoch ms, or NaN if not parseable.
   */
  backupridgeAdmin.Logs.parseTimestampMs = function(timestampStr) {
    if (!timestampStr || typeof timestampStr !== 'string') {
      return NaN;
    }
    var d = new Date(timestampStr);
    var t = d.getTime();
    return Number.isNaN(t) ? NaN : t;
  };

  /**
   * Escape HTML
   */
  backupridgeAdmin.Logs.escapeHtml = function(text) {
    var div = document.createElement('div');
    div.textContent = text;
    return div.innerHTML.replace(/"/g, '&quot;');
  };

  /**
   * Escape HTML attribute
   */
  backupridgeAdmin.Logs.escapeAttr = function(text) {
    return backupridgeAdmin.Logs.escapeHtml(text).replace(/"/g, '&quot;');
  };

  // Initialize on DOM ready (similar to backupridge-dashboard.js pattern)
  function attemptInit() {
    // Wait for backupridgeAdmin to be available (it's localized by WordPress)
    if (typeof window.backupridgeAdmin === 'undefined') {
      setTimeout(attemptInit, 50);
      return;
    }
    
    // Check if already initialized
    const tbody = document.getElementById('backupridge-log-files-tbody');
    if (tbody && tbody.children.length > 0) {
      // Already initialized
      return;
    }
    
    // Initialize
    if (typeof backupridgeAdmin.Logs.init === 'function') {
      backupridgeAdmin.Logs.init();
    } else {
      console.error('backupridgeAdmin.Logs: init function not found');
    }
  }
  
  // Start initialization when DOM is ready
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', function() {
      setTimeout(attemptInit, 100);
    });
  } else {
    // DOM already loaded, wait a bit for scripts to be ready
    setTimeout(attemptInit, 200);
  }
  
  // Fallback: try after window load
  window.addEventListener('load', function() {
    setTimeout(attemptInit, 300);
  });

})();

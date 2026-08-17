/**
 * BackupRidge - Progress Bar Component
 * Version: 1.1.0
 *
 * All visual values are monotonic: they never decrease during a single backup.
 * This protects against out-of-order AJAX responses and stale persisted data.
 */

(function() {
  'use strict';

  window.backupridgeAdmin = window.backupridgeAdmin || {};
  backupridgeAdmin.Progress = backupridgeAdmin.Progress || {};

  /** Monotonic guards — only increase, never decrease */
  var _maxPhaseIndex = -1;
  var _maxOverallProgress = 0;

  /** Last known file count (files phase only); used so we never show bytes in Processed line during upload */
  var _lastFileCountProcessed = null;
  var _lastFileCountTotal = null;

  /** Last valid ETA (seconds); keep showing it when backend sends null so we don't flip to "Calculating..." */
  var _lastValidEtaSeconds = null;

  /** F17: Last announced phase and progress decile for live region throttling */
  var _lastAnnouncedPhase = null;
  var _lastAnnouncedProgressDecile = -1;

  /** Ordered phase list */
  var PHASES = ['init', 'db', 'files', 'archive', 'upload', 'finalize'];

  /** Human-readable phase labels (English fallbacks when i18n missing). */
  var PHASE_LABELS_FALLBACK = {
    'init':     'Initializing',
    'db':       'Backing up database',
    'files':    'Backing up files',
    'archive':  'Creating archive',
    'upload':   'Uploading',
    'finalize': 'Finalizing',
    'complete': 'Complete'
  };

  function pi18n(key, fallback) {
    return (typeof backupridgeAdmin !== 'undefined' && backupridgeAdmin.i18n && backupridgeAdmin.i18n[key])
      ? backupridgeAdmin.i18n[key]
      : fallback;
  }

  function fmtDurTwo(template, a, b) {
    return String(template).replace('%1$d', String(a)).replace('%2$d', String(b));
  }

  function phaseLabelFor(phaseKey) {
    var map = {
      'init': 'phase_init',
      'db': 'phase_db',
      'files': 'phase_files',
      'archive': 'phase_archive',
      'upload': 'phase_upload',
      'finalize': 'phase_finalize',
      'complete': 'phase_complete'
    };
    var i18nKey = map[phaseKey];
    if (i18nKey) {
      var translated = pi18n(i18nKey, '');
      if (translated) {
        return translated;
      }
    }
    return PHASE_LABELS_FALLBACK[phaseKey] || phaseKey;
  }

  function formatAnnouncerPhasePercent(template, phaseText, pct) {
    return String(template).replace('%1$s', phaseText).replace('%2$d', String(pct));
  }

  /** Max length for current item display before truncation (F9). */
  var CURRENT_ITEM_MAX_LEN = 50;

  /**
   * Human-readable component label (e.g. uploads → Uploads, wp_core → Wp core).
   *
   * @param {string} component - Component key.
   * @return {string} Label for UI.
   */
  function componentLabel(component) {
    if (!component) {
      return '';
    }
    return String(component).replace(/_/g, ' ').replace(/^./, function(c) {
      return c.toUpperCase();
    });
  }

  /**
   * Resolve the effective phase index from a status response.
   * Returns the highest of: reported current_phase, completed_phases count, or previous max.
   */
  function resolvePhaseIndex(status) {
    // From current_phase field
    var reported = status.current_phase || 'init';
    var idxReported = PHASES.indexOf(reported);
    if (idxReported < 0) {
      // 'complete' or unknown → past all phases
      idxReported = (status.status === 'complete') ? PHASES.length : 0;
    }

    // From completed_phases array (most reliable — only grows)
    var completed = status.completed_phases || [];
    var idxFromCompleted = 0;
    for (var i = 0; i < PHASES.length; i++) {
      if (completed.indexOf(PHASES[i]) === -1) {
        idxFromCompleted = i;
        break;
      }
      idxFromCompleted = i + 1; // all checked so far are done; current is next
    }

    // Take the maximum to ensure we never go backward
    var idx = Math.max(idxReported, idxFromCompleted, _maxPhaseIndex);
    _maxPhaseIndex = idx;
    return idx;
  }

  /** While the job is running, 100% must be reached only via terminal status (F17b guard) */
  var MAX_RUNNING_PERCENTAGE = 99;

  /**
   * Clamp a displayed percentage so a running job can never show a full bar.
   * _applyBackupCompleteUI() (backupridge-dashboard.js) is the sole legitimate
   * writer of 100%, firing only on terminal status.
   */
  function clampRunningPercentage(status, pct) {
    if (status.status === 'running') {
      return Math.min(pct, MAX_RUNNING_PERCENTAGE);
    }
    return pct;
  }

  /**
   * Update progress bar from status object
   */
  backupridgeAdmin.Progress.update = function(status) {
    if (!status) {
      return;
    }

    var effectiveIndex = resolvePhaseIndex(status);

    // Update overall progress (monotonic: never decrease)
    var progressFill = document.querySelector('.backupridge-progress__fill');
    var progressLabel = document.querySelector('.backupridge-progress__label');

    if (progressFill && status.overall_progress !== undefined) {
      var percentage = Math.round(status.overall_progress);
      percentage = clampRunningPercentage(status, percentage);
      percentage = Math.max(percentage, _maxOverallProgress);
      _maxOverallProgress = percentage;

      progressFill.style.width = percentage + '%';
      var bar = progressFill.parentElement;
      if (bar) {
        bar.classList.toggle('backupridge-progress--low', percentage < 50);
      }
      if (progressLabel) {
        progressLabel.textContent = percentage + '%';
      }
    }

    // Update phase timeline segments
    this.updatePhaseTimeline(status, effectiveIndex);

    // Update status detail text
    this.updateStatusDetails(status, effectiveIndex);

    // Mirror brief running indicator into the unified status bar.
    if (typeof backupridgeAdmin !== 'undefined' && backupridgeAdmin.Dashboard && backupridgeAdmin.Dashboard.showRunningStatus) {
      var curPhase = (effectiveIndex >= PHASES.length) ? 'complete' : PHASES[effectiveIndex];
      var phaseLabel = phaseLabelFor(curPhase);
      var pct = typeof status.overall_progress === 'number' ? Math.round(status.overall_progress) : 0;
      pct = clampRunningPercentage(status, pct);
      backupridgeAdmin.Dashboard.showRunningStatus(phaseLabel, pct);
    }
  };

  /**
   * Update phase timeline segments.
   * Uses effectiveIndex (monotonic) so segments never jump backward.
   */
  backupridgeAdmin.Progress.updatePhaseTimeline = function(status, effectiveIndex) {
    // Allow direct calls without effectiveIndex (for tests / external callers)
    if (effectiveIndex === undefined) {
      effectiveIndex = resolvePhaseIndex(status);
    }
    PHASES.forEach(function(phase, index) {
      var segment = document.querySelector('.backupridge-phase-timeline__segment[data-phase="' + phase + '"]');
      var label = document.querySelector('.backupridge-phase-label[data-phase="' + phase + '"]');

      if (!segment) {
        return;
      }

      // Remove all state classes
      segment.classList.remove('is-completed', 'is-current');
      if (label) {
        label.classList.remove('is-completed', 'is-current');
      }

      if (index < effectiveIndex) {
        // Completed phase
        segment.classList.add('is-completed');
        if (label) {
          label.classList.add('is-completed');
        }
        var fill = segment.querySelector('.backupridge-phase-timeline__fill');
        if (fill) {
          fill.style.width = '100%';
        }
      } else if (index === effectiveIndex) {
        // Current phase
        segment.classList.add('is-current');
        if (label) {
          label.classList.add('is-current');
        }
        var phaseFill = segment.querySelector('.backupridge-phase-timeline__fill');
        if (phaseFill && status.phase_progress !== undefined) {
          phaseFill.style.width = status.phase_progress + '%';
        }
      }
    });
  };

  /**
   * Update status detail values.
   * Phase label uses the monotonic effectiveIndex, not raw status.current_phase.
   */
  backupridgeAdmin.Progress.updateStatusDetails = function(status, effectiveIndex) {
    if (effectiveIndex === undefined) {
      effectiveIndex = resolvePhaseIndex(status);
    }
    // Phase label — use the monotonic effective phase; append component during files (F6)
    var phaseEl = document.getElementById('backupridge-status-phase');
    if (phaseEl) {
      var curPhase = (effectiveIndex >= PHASES.length) ? 'complete' : PHASES[effectiveIndex];
      var phaseText = phaseLabelFor(curPhase);
      if (curPhase === 'files' && status.current_component) {
        phaseText += ' (' + componentLabel(status.current_component) + ')';
      }
      phaseEl.textContent = phaseText;
    }

    // Current item — truncate long paths and set title for full value (F9)
    var currentEl = document.getElementById('backupridge-status-current');
    if (currentEl) {
      var raw = status.current_item || '';
      if (raw.length > CURRENT_ITEM_MAX_LEN) {
        currentEl.textContent = raw.substring(0, CURRENT_ITEM_MAX_LEN - 3) + '...';
        currentEl.setAttribute('title', raw);
      } else {
        currentEl.textContent = raw || '\u2014';
        currentEl.removeAttribute('title');
      }
    }

    // Processed — file count only; never show upload bytes or stale partial at completion
    var processedEl = document.getElementById('backupridge-status-processed');
    if (processedEl) {
      var effectivePhase = (effectiveIndex >= PHASES.length) ? 'complete' : PHASES[effectiveIndex];
      var total, processed;
      if (effectivePhase === 'files') {
        total = status.items_total;
        processed = (status.items_processed !== undefined) ? status.items_processed : 0;
        if (total !== undefined && total > 0) {
          _lastFileCountProcessed = processed;
          _lastFileCountTotal = total;
        }
      } else if (effectivePhase === 'complete') {
        total = status.items_total;
        processed = (total !== undefined && total > 0) ? total : (_lastFileCountTotal || 0);
        total = total || _lastFileCountTotal;
      } else {
        // upload / archive / finalize: items_* may be bytes; show last file count or placeholder.
        // After a page reload the JS cache is empty; fall back to session_items_* from the backend.
        total = _lastFileCountTotal;
        processed = _lastFileCountProcessed;
        if (total === null && status.session_items_total) {
          total = status.session_items_total;
          processed = status.session_items_processed || 0;
          _lastFileCountTotal = total;
          _lastFileCountProcessed = processed;
        }
      }
      if (total !== undefined && total !== null && total > 0) {
        processedEl.textContent = this.formatNumber(processed) + ' / ' + this.formatNumber(total);
      } else if (processed > 0) {
        // During scan total is unknown; show "files found so far / —".
        processedEl.textContent = this.formatNumber(processed) + ' / \u2014';
      } else {
        processedEl.textContent = '\u2014 / \u2014';
      }
    }

    // Data (show "—" until total is known from file scan; then show processed / total)
    var dataEl = document.getElementById('backupridge-status-data');
    if (dataEl) {
      if (status.bytes_total !== undefined && status.bytes_total > 0) {
        var bytesTotal = status.bytes_total;
        var bytesProcessed = Math.min(status.bytes_processed || 0, bytesTotal);
        dataEl.textContent = this.formatBytes(bytesProcessed) + ' / ' + this.formatBytes(bytesTotal);
      } else {
        dataEl.textContent = '\u2014';
      }
    }

    // Uploaded (phase-scoped row, #1068): only shown during the upload phase, once the
    // server has reported at least one cumulative upload_bytes_total/parts_total sample
    // (#1064). Files/Data above are files-phase totals that read as "everything done"
    // for the whole upload phase otherwise -- this is the one row with a true in-phase
    // position.
    var uploadedRow = document.getElementById('backupridge-status-uploaded-row');
    var uploadedEl = document.getElementById('backupridge-status-uploaded');
    if (uploadedRow && uploadedEl) {
      var uploadedPhase = (effectiveIndex >= PHASES.length) ? 'complete' : PHASES[effectiveIndex];
      if (uploadedPhase === 'upload' && status.upload_parts_total) {
        uploadedRow.style.display = '';
        var uploadedTmpl = pi18n('progress_uploaded_format', '%1$d / %2$d parts \u00b7 %3$s / %4$s');
        uploadedEl.textContent = String(uploadedTmpl)
          .replace('%1$d', this.formatNumber(status.upload_parts_done || 0))
          .replace('%2$d', this.formatNumber(status.upload_parts_total))
          .replace('%3$s', this.formatBytes(status.upload_bytes_done || 0))
          .replace('%4$s', this.formatBytes(status.upload_bytes_total || 0));
      } else {
        uploadedRow.style.display = 'none';
      }
    }

    // Speed (F13: tooltip)
    var speedEl = document.getElementById('backupridge-status-speed');
    if (speedEl) {
      if (status.bytes_per_second !== undefined) {
        var speedFmt = pi18n('progress_speed_format', '%s/s');
        speedEl.textContent = String(speedFmt).replace('%s', this.formatBytes(status.bytes_per_second));
        var speedTitle = (status.current_phase === 'upload')
          ? pi18n('progress_speed_upload_title', 'Current upload speed.')
          : pi18n('progress_speed_avg_title', 'Average speed since backup started.');
        speedEl.setAttribute('title', speedTitle);
      } else {
        speedEl.removeAttribute('title');
      }
    }

    // Elapsed
    var elapsedEl = document.getElementById('backupridge-status-elapsed');
    if (elapsedEl && status.elapsed_time !== undefined) {
      elapsedEl.textContent = this.formatDuration(status.elapsed_time);
    }

    // ETA: use last valid value when backend sends null; set tooltips (F11, F12)
    var etaEl = document.getElementById('backupridge-status-eta');
    if (etaEl) {
      var remaining = status.remaining_time;
      if (remaining !== undefined && remaining !== null) {
        _lastValidEtaSeconds = remaining;
      }
      var displayEta = _lastValidEtaSeconds !== null ? _lastValidEtaSeconds : remaining;
      var isComplete = (effectiveIndex >= PHASES.length) || (status.status === 'complete');
      if (isComplete) {
        etaEl.textContent = pi18n('progress_eta_completed', 'Completed');
        etaEl.removeAttribute('title');
      } else if (displayEta !== undefined && displayEta !== null) {
        if (displayEta > 0) {
          etaEl.textContent = '~' + this.formatDuration(displayEta);
          etaEl.setAttribute('title', pi18n('progress_eta_based_on_speed', 'Based on current speed; may vary.'));
        } else {
          etaEl.textContent = pi18n('progress_eta_almost_done', 'Almost done');
          etaEl.removeAttribute('title');
        }
      } else {
        etaEl.textContent = pi18n('progress_eta_calculating', 'Calculating...');
        etaEl.setAttribute('title', pi18n('progress_eta_will_appear', 'ETA will appear once enough data is available.'));
      }
    }

    // Resumptions — when at max and still running, clarify that backup continues; tooltip when frequent (F15)
    var resumptionsEl = document.getElementById('backupridge-status-resumptions');
    if (resumptionsEl && status.resumption_count !== undefined) {
      var maxAttempts = status.max_resumption_attempts || 20;
      var atMax = maxAttempts > 0 && status.resumption_count >= maxAttempts;
      var isRunning = status.status === 'running';
      var label = status.resumption_count + ' / ' + maxAttempts;
      if (atMax && isRunning) {
        label += ' (' + (typeof backupridgeAdmin !== 'undefined' && backupridgeAdmin.i18n && backupridgeAdmin.i18n.resumptions_continuing ? backupridgeAdmin.i18n.resumptions_continuing : 'continuing') + ')';
      }
      resumptionsEl.textContent = label;
      if (maxAttempts > 0 && status.resumption_count > maxAttempts / 2) {
        resumptionsEl.setAttribute('title', pi18n('progress_resumptions_frequent', 'Frequent resumptions are normal for large backups.'));
      } else {
        resumptionsEl.removeAttribute('title');
      }
    }

    // F16: Paused-between-resumptions indicator when status is stale > 60s
    var pausedEl = document.getElementById('backupridge-status-paused');
    if (pausedEl) {
      var lastUpdated = status.last_updated;
      var isStale = status.status === 'running' && lastUpdated && (Date.now() / 1000 - lastUpdated) > 60;
      if (isStale) {
        pausedEl.style.display = '';
        pausedEl.setAttribute('aria-hidden', 'false');
      } else {
        pausedEl.style.display = 'none';
        pausedEl.setAttribute('aria-hidden', 'true');
      }
    }

    // F17: Screen reader live region — announce on phase change or ~10% progress change
    var announcerEl = document.getElementById('backupridge-status-announcer');
    if (announcerEl) {
      var announcerPhase = (effectiveIndex >= PHASES.length) ? 'complete' : PHASES[effectiveIndex];
      var progressPct = clampRunningPercentage(status, Math.round(status.overall_progress || 0));
      var decile = progressPct >= 100 ? 10 : Math.floor(progressPct / 10);
      var phaseChanged = announcerPhase !== _lastAnnouncedPhase;
      var progressChanged = decile !== _lastAnnouncedProgressDecile && decile >= 0;
      if (phaseChanged || progressChanged) {
        _lastAnnouncedPhase = announcerPhase;
        _lastAnnouncedProgressDecile = decile;
        var phaseLabel = phaseLabelFor(announcerPhase);
        if (announcerPhase === 'complete') {
          announcerEl.textContent = pi18n('announcer_backup_complete', 'Backup complete.');
        } else {
          var tmpl = pi18n('announcer_phase_percent', '%1$s, %2$d percent complete.');
          announcerEl.textContent = formatAnnouncerPhasePercent(tmpl, phaseLabel, progressPct);
        }
      }
    }
  };

  /**
   * Reset monotonic guards and file-count cache (call when starting a new backup)
   */
  backupridgeAdmin.Progress.resetPhaseIndex = function() {
    _maxPhaseIndex = -1;
    _maxOverallProgress = 0;
    _lastFileCountProcessed = null;
    _lastFileCountTotal = null;
    _lastValidEtaSeconds = null;
    _lastAnnouncedPhase = null;
    _lastAnnouncedProgressDecile = -1;
    var pausedEl = document.getElementById('backupridge-status-paused');
    if (pausedEl) {
      pausedEl.style.display = 'none';
      pausedEl.setAttribute('aria-hidden', 'true');
    }
    var uploadedRowReset = document.getElementById('backupridge-status-uploaded-row');
    if (uploadedRowReset) {
      uploadedRowReset.style.display = 'none';
    }
    var announcerEl = document.getElementById('backupridge-status-announcer');
    if (announcerEl) {
      announcerEl.textContent = '';
    }
  };

  /**
   * Reset all visual progress state (progress bar, phase timeline, status details)
   * Call this when starting a new backup to clear leftover state from previous runs.
   */
  backupridgeAdmin.Progress.resetVisualState = function() {
    // Reset monotonic guards
    this.resetPhaseIndex();

    // Reset progress bar
    const progressFill = document.querySelector('.backupridge-progress__fill');
    const progressLabel = document.querySelector('.backupridge-progress__label');
    if (progressFill) {
      progressFill.style.width = '0%';
      progressFill.parentElement.classList.remove('backupridge-progress--complete', 'backupridge-progress--error', 'backupridge-progress--low');
      progressFill.style.setProperty('--backupridge-progress-stripe', ''); // Restore animation
    }
    if (progressLabel) {
      progressLabel.textContent = '0%';
    }

    // Reset phase timeline - clear all completed/current states
    PHASES.forEach(function(phase) {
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

    // Reset status details
    const phaseEl = document.getElementById('backupridge-status-phase');
    if (phaseEl) {
      phaseEl.textContent = pi18n('progress_initializing_short', PHASE_LABELS_FALLBACK.init);
    }
    
    const currentEl = document.getElementById('backupridge-status-current');
    if (currentEl) {
      currentEl.textContent = '\u2014';
    }
    
    const processedEl = document.getElementById('backupridge-status-processed');
    if (processedEl) {
      processedEl.textContent = '0 / 0';
    }
    
    const dataEl = document.getElementById('backupridge-status-data');
    if (dataEl) {
      dataEl.textContent = '0 B / 0 B';
    }
    
    const speedEl = document.getElementById('backupridge-status-speed');
    if (speedEl) {
      speedEl.textContent = '0 B/s';
    }
    
    const elapsedEl = document.getElementById('backupridge-status-elapsed');
    if (elapsedEl) {
      elapsedEl.textContent = '0s';
    }
    
    const etaEl = document.getElementById('backupridge-status-eta');
    if (etaEl) {
      etaEl.textContent = pi18n('progress_eta_calculating', 'Calculating...');
    }
    
    const resumptionsEl = document.getElementById('backupridge-status-resumptions');
    if (resumptionsEl) {
      resumptionsEl.textContent = '\u2014 / \u2014';
    }
    
    // Reset Backup Summary stats
    const summaryContainer = document.getElementById('backupridge-completion-summary');
    if (summaryContainer) {
      summaryContainer.style.display = 'none';
      
      const sizeOnDiskEl = document.getElementById('backupridge-summary-size-on-disk');
      if (sizeOnDiskEl) {
        sizeOnDiskEl.textContent = '\u2014';
      }
      
      const sizeEl = document.getElementById('backupridge-summary-size');
      if (sizeEl) {
        sizeEl.textContent = '\u2014';
      }
      
      const filesEl = document.getElementById('backupridge-summary-files');
      if (filesEl) {
        filesEl.textContent = '\u2014';
      }
      
      const durationEl = document.getElementById('backupridge-summary-duration');
      if (durationEl) {
        durationEl.textContent = '\u2014';
      }
      
      const partsEl = document.getElementById('backupridge-summary-parts');
      if (partsEl) {
        partsEl.textContent = '\u2014';
      }
    }
  };

  /**
   * Format number with thousand separators
   */
  backupridgeAdmin.Progress.formatNumber = function(num) {
    return num.toString().replace(/\B(?=(\d{3})+(?!\d))/g, ',');
  };

  /**
   * Format bytes to human-readable format
   */
  backupridgeAdmin.Progress.formatBytes = function(bytes) {
    var b0 = pi18n('byteUnitB', 'B');
    if (bytes === 0) {
      return '0 ' + b0;
    }

    var k = 1024;
    var sizes = [
      b0,
      pi18n('byteUnitKb', 'KB'),
      pi18n('byteUnitMb', 'MB'),
      pi18n('byteUnitGb', 'GB'),
      pi18n('byteUnitTb', 'TB')
    ];
    var i = Math.floor(Math.log(bytes) / Math.log(k));

    return Math.round((bytes / Math.pow(k, i)) * 100) / 100 + ' ' + sizes[i];
  };

  /**
   * Format duration in seconds to human-readable format
   */
  backupridgeAdmin.Progress.formatDuration = function(seconds) {
    var fmtSec = pi18n('duration_format_seconds', '%ds');
    var fmtMinSec = pi18n('duration_format_min_sec', '%1$dm %2$ds');
    var lt1 = pi18n('duration_less_than_one_second', '<1s');
    if (seconds === 0 || Math.round(seconds) === 0) {
      return lt1;
    }
    if (seconds < 60) {
      return String(fmtSec).replace('%d', String(Math.round(seconds)));
    }

    var minutes = Math.floor(seconds / 60);
    var remainingSeconds = Math.round(seconds % 60);

    if (minutes < 60) {
      return fmtDurTwo(fmtMinSec, minutes, remainingSeconds);
    }

    var hours = Math.floor(minutes / 60);
    var remainingMinutes = minutes % 60;

    return fmtDurTwo(pi18n('progress_duration_hours_minutes', '%1$dh %2$dm'), hours, remainingMinutes);
  };

})();

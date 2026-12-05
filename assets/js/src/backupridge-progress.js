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

  /** Last valid ETA (seconds); keep showing it when backend sends null so we don't flip to "Calculating..."
   *  #1080: only a short bridge over gaps -- invalidated on phase change (a files-phase
   *  projection is not an upload-phase projection) and aged out after ETA_CACHE_MAX_AGE_MS
   *  without a fresh backend value, so a frozen estimate never renders as live for hours. */
  var _lastValidEtaSeconds = null;
  var _lastValidEtaPhaseIndex = -1;
  var _lastValidEtaAtMs = 0;

  /** #1080: how long a cached ETA may keep rendering after the backend stops sending one (ms). */
  var ETA_CACHE_MAX_AGE_MS = 30000;

  /** F17: Last announced phase and progress decile for live region throttling */
  var _lastAnnouncedPhase = null;
  var _lastAnnouncedProgressDecile = -1;

  /** #1083: last known state per destination id, so a destination finishing/failing can be
   *  announced exactly once (diffed against the previous status poll) rather than re-announced
   *  on every subsequent poll while it stays complete/failed. */
  var _lastDestinationStates = {};

  /** #1083: whether the destination breakdown list is currently expanded (user's own choice;
   *  survives across status polls until resetVisualState()). */
  var _destinationsExpanded = false;

  /** #1083: whether the show/hide toggle's click handler has been bound yet. */
  var _destinationsToggleBound = false;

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

  /**
   * Replace %1$d/%1$s..%N$d/%N$s-style placeholders in template with values[0..N-1], in order.
   * Used where a format string needs more placeholders than the fixed two-arg helpers above
   * handle (#1083's destination row format has seven).
   */
  function fmtMulti(template, values) {
    var out = String(template);
    for (var i = 0; i < values.length; i++) {
      var n = i + 1;
      out = out.split('%' + n + '$d').join(String(values[i]));
      out = out.split('%' + n + '$s').join(String(values[i]));
    }
    return out;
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
   * Render the active backup bar from one percentage and optional embed snapshot.
   */
  backupridgeAdmin.Progress.renderBar = function(percentage, embed) {
    var progressFill = document.querySelector('.backupridge-progress__fill');
    var progressLabel = document.querySelector('.backupridge-progress__label');
    var heading = document.getElementById('backupridge-progress-heading');
    if (!progressFill) {
      return;
    }
    if (heading) {
      heading.textContent = embed ? embed.message : heading.dataset.overallLabel;
      heading.title = embed ? '' : heading.dataset.overallTooltip;
    }

    progressFill.style.width = percentage + '%';
    var bar = progressFill.parentElement;
    if (bar) {
      bar.classList.toggle('backupridge-progress--low', percentage < 50);
      bar.setAttribute('aria-valuenow', percentage);
    }
    if (progressLabel) {
      progressLabel.textContent = percentage + '%';
    }
    return progressFill;
  };

  /**
   * Update progress bar from status object
   */
  backupridgeAdmin.Progress.update = function(status) {
    if (!status) {
      return;
    }

    var effectiveIndex = resolvePhaseIndex(status);

    if (status.overall_progress !== undefined) {
      var percentage = clampRunningPercentage(status, Math.round(status.overall_progress));
      _maxOverallProgress = Math.max(percentage, _maxOverallProgress);
      var embed = status.database_embed;
      var displayed = embed && embed.total > 0
        ? Math.min(100, Math.floor(100 * embed.done / embed.total))
        : _maxOverallProgress;
      this.renderBar(displayed, embed);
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
    var uploadedPhase = (effectiveIndex >= PHASES.length) ? 'complete' : PHASES[effectiveIndex];
    if (uploadedRow && uploadedEl) {
      if (uploadedPhase === 'upload' && status.upload_parts_total) {
        uploadedRow.style.display = '';

        // #1082/#1083: with more than one destination, name which one is current and how
        // far *it* has gotten, alongside the existing phase-wide total -- "610/620" alone
        // does not say whether that is 4 of 5 destinations done or one destination stuck.
        // Falls back to the plain phase-wide row for a single destination (redundant to
        // repeat "Destination 1 of 1") or when no destination is currently active (all
        // done, or between destinations).
        var destinations = Array.isArray(status.upload_destinations) ? status.upload_destinations : [];
        var destinationsTotal = status.upload_destinations_total || 0;
        var current = null;
        var currentIndex = -1;
        for (var di = 0; di < destinations.length; di++) {
          if (destinations[di] && destinations[di].state === 'active') {
            current = destinations[di];
            currentIndex = di + 1;
            break;
          }
        }

        if (destinationsTotal > 1 && current) {
          var destTmpl = pi18n('progress_uploaded_destination_format', 'Destination %1$d of %2$d (%3$s) \u00b7 %4$d / %5$d parts \u00b7 %6$d / %7$d total');
          uploadedEl.textContent = fmtMulti(destTmpl, [
            currentIndex,
            destinationsTotal,
            current.label || current.id || '',
            current.parts_done || 0,
            current.parts_total || 0,
            status.upload_parts_done || 0,
            status.upload_parts_total
          ]);
        } else {
          var uploadedTmpl = pi18n('progress_uploaded_format', '%1$d / %2$d parts \u00b7 %3$s / %4$s');
          uploadedEl.textContent = String(uploadedTmpl)
            .replace('%1$d', this.formatNumber(status.upload_parts_done || 0))
            .replace('%2$d', this.formatNumber(status.upload_parts_total))
            .replace('%3$s', this.formatBytes(status.upload_bytes_done || 0))
            .replace('%4$s', this.formatBytes(status.upload_bytes_total || 0));
        }
      } else {
        uploadedRow.style.display = 'none';
      }
    }

    // #1083: per-destination breakdown table (collapsed by default), shown only for the
    // duration of the upload phase and only when there is more than one destination.
    this.updateUploadDestinations(status, uploadedPhase);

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
      // #1080: the backend's rolling ETA is the live fallback the sticky cache was
      // standing in for. It is evidence-guarded and nulled on phase change server-side,
      // so it can never resurrect another phase's projection.
      if ((remaining === undefined || remaining === null)
          && status.rolling_eta_seconds !== undefined && status.rolling_eta_seconds !== null) {
        remaining = status.rolling_eta_seconds;
      }
      if (remaining !== undefined && remaining !== null) {
        _lastValidEtaSeconds = remaining;
        _lastValidEtaPhaseIndex = effectiveIndex;
        _lastValidEtaAtMs = Date.now();
      } else if (_lastValidEtaSeconds !== null
          && (_lastValidEtaPhaseIndex !== effectiveIndex || (Date.now() - _lastValidEtaAtMs) > ETA_CACHE_MAX_AGE_MS)) {
        _lastValidEtaSeconds = null;
      }
      var isCachedEta = (remaining === undefined || remaining === null) && _lastValidEtaSeconds !== null;
      var displayEta = isCachedEta ? _lastValidEtaSeconds : remaining;
      var isComplete = (effectiveIndex >= PHASES.length) || (status.status === 'complete');
      var etaPhase = (effectiveIndex >= PHASES.length) ? 'complete' : PHASES[effectiveIndex];
      if (isComplete) {
        etaEl.textContent = pi18n('progress_eta_completed', 'Completed');
        etaEl.removeAttribute('title');
      } else if (displayEta !== undefined && displayEta !== null) {
        if (displayEta > 0) {
          // #1081: name what is being estimated -- the ETA is always phase-scoped (never
          // a whole-job total), but a bare "~14m" gave no way to tell. The tooltip also
          // names its basis so it agrees with what "Speed" is showing.
          etaEl.textContent = fmtMulti(pi18n('progress_eta_phase_format', '%1$s left in %2$s'), [
            '~' + this.formatDuration(displayEta),
            phaseLabelFor(etaPhase)
          ]);
          etaEl.setAttribute('title', isCachedEta
            ? pi18n('progress_eta_last_estimate', 'Last estimate; awaiting fresh data.')
            : (etaPhase === 'upload'
              ? pi18n('progress_eta_based_on_upload_speed', 'Based on recent upload throughput to remote destinations; may vary.')
              : pi18n('progress_eta_based_on_speed', 'Based on file-processing throughput this phase; may vary.')));
        } else {
          etaEl.textContent = pi18n('progress_eta_almost_done', 'Almost done');
          etaEl.removeAttribute('title');
        }
      } else if (status.degradation_detected || status.health_advisory) {
        // #1081: a stalled/degraded backup used to render the same "Calculating..."
        // shrug as ordinary evidence-gathering, even though degradation_detected /
        // health_advisory were already in the payload unused for this field.
        etaEl.textContent = pi18n('progress_eta_degraded', 'Running slower than usual');
        etaEl.setAttribute('title', (typeof status.health_advisory === 'string' && status.health_advisory)
          ? status.health_advisory
          : pi18n('progress_eta_degraded_title', 'Throughput has dropped; the backup is continuing but taking longer than typical.'));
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
   * #1082/#1083: per-destination upload breakdown -- an expandable list under the Uploaded
   * row showing each destination's own state/progress, so a multi-destination job can answer
   * "is my data offsite anywhere yet", "which destination is slow", and "did any of them
   * fail" while the backup is still running (not just at completion, via
   * complete_with_warnings, #597).
   *
   * Degrades cleanly: absent upload_destinations (older status option mid-resumption, or a
   * backend that has not reported one yet this segment) and a single-destination job both
   * collapse to hiding this whole block, leaving the plain Uploaded row above as the only
   * upload-phase detail -- exactly today's behaviour.
   */
  backupridgeAdmin.Progress.updateUploadDestinations = function(status, uploadedPhase) {
    var container = document.getElementById('backupridge-upload-destinations');
    var list = document.getElementById('backupridge-upload-destinations-list');
    var toggle = document.getElementById('backupridge-upload-destinations-toggle');
    if (!container || !list || !toggle) {
      return;
    }

    var destinations = Array.isArray(status.upload_destinations) ? status.upload_destinations : [];
    var destinationsTotal = status.upload_destinations_total || 0;

    if (uploadedPhase !== 'upload' || destinationsTotal <= 1 || destinations.length === 0) {
      container.style.display = 'none';
      return;
    }

    if (!_destinationsToggleBound) {
      _destinationsToggleBound = true;
      toggle.addEventListener('click', function() {
        _destinationsExpanded = !_destinationsExpanded;
        backupridgeAdmin.Progress.applyDestinationsExpandedState();
      });
    }

    container.style.display = '';
    this.applyDestinationsExpandedState();

    var announcerEl = document.getElementById('backupridge-status-announcer');

    var stateIcon = { complete: '✓', failed: '✗', active: '▸', pending: '•' };
    var html = '';
    for (var i = 0; i < destinations.length; i++) {
      var dest = destinations[i] || {};
      var state = dest.state || 'pending';
      var label = dest.label || dest.id || '';
      var partsDone = dest.parts_done || 0;
      var partsTotal = dest.parts_total || 0;
      var bytesDone = dest.bytes_done || 0;
      var bytesTotal = dest.bytes_total || 0;
      var pct = bytesTotal > 0 ? Math.min(100, Math.round((bytesDone / bytesTotal) * 100)) : 0;

      var statusText;
      if ('complete' === state) {
        var doneSeconds = (dest.started_at && status.last_updated) ? Math.max(0, status.last_updated - dest.started_at) : 0;
        statusText = String(pi18n('progress_destination_done_in', 'done in %s')).replace('%s', this.formatDuration(doneSeconds));
      } else if ('failed' === state) {
        statusText = pi18n('progress_destination_failed', 'Failed') + (dest.error ? ' — ' + dest.error : '');
      } else if ('active' === state) {
        statusText = dest.bytes_per_second ? this.formatBytes(dest.bytes_per_second) + '/s' : '';
      } else {
        statusText = pi18n('progress_destination_pending', 'Waiting…');
      }

      html += '<li class="backupridge-upload-destination backupridge-upload-destination--' + state + '" data-id="' + this.escapeHtml(dest.id || '') + '">'
        + '<span class="backupridge-upload-destination__icon" aria-hidden="true">' + (stateIcon[state] || stateIcon.pending) + '</span>'
        + '<span class="backupridge-upload-destination__label">' + this.escapeHtml(label) + '</span>'
        + '<span class="backupridge-upload-destination__parts">' + this.formatNumber(partsDone) + ' / ' + this.formatNumber(partsTotal) + '</span>'
        + '<span class="backupridge-upload-destination__bytes">' + this.formatBytes(bytesDone) + '</span>'
        + '<span class="backupridge-upload-destination__bar"><span class="backupridge-upload-destination__bar-fill" style="width:' + pct + '%"></span></span>'
        + '<span class="backupridge-upload-destination__status">' + this.escapeHtml(statusText) + '</span>'
        + '</li>';

      // A destination reaching complete/failed for the first time is worth announcing --
      // the only way to know a destination finished before this was to read the log.
      var prevState = _lastDestinationStates[dest.id];
      if (prevState !== state && ('complete' === state || 'failed' === state)) {
        if (announcerEl) {
          var announceTmpl = 'complete' === state
            ? pi18n('announcer_destination_complete', '%s destination complete.')
            : pi18n('announcer_destination_failed', '%s destination failed.');
          announcerEl.textContent = String(announceTmpl).replace('%s', label);
        }
      }
      _lastDestinationStates[dest.id] = state;
    }
    list.innerHTML = html;
  };

  /**
   * #1083: apply the current expand/collapse choice to the toggle button and list. Split out
   * from updateUploadDestinations so the click handler can re-apply it without waiting for
   * the next status poll.
   */
  backupridgeAdmin.Progress.applyDestinationsExpandedState = function() {
    var list = document.getElementById('backupridge-upload-destinations-list');
    var toggle = document.getElementById('backupridge-upload-destinations-toggle');
    if (!list || !toggle) {
      return;
    }
    list.hidden = !_destinationsExpanded;
    toggle.setAttribute('aria-expanded', _destinationsExpanded ? 'true' : 'false');
    toggle.textContent = _destinationsExpanded
      ? pi18n('progress_destinations_hide', 'Hide destination breakdown')
      : pi18n('progress_destinations_show', 'Show destination breakdown');
  };

  /**
   * Minimal HTML-escape for text interpolated into innerHTML (destination labels/ids are
   * user-configured provider names).
   */
  backupridgeAdmin.Progress.escapeHtml = function(str) {
    return String(str)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;');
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
    _lastValidEtaPhaseIndex = -1;
    _lastValidEtaAtMs = 0;
    _lastAnnouncedPhase = null;
    _lastAnnouncedProgressDecile = -1;
    _lastDestinationStates = {};
    _destinationsExpanded = false;
    var pausedEl = document.getElementById('backupridge-status-paused');
    if (pausedEl) {
      pausedEl.style.display = 'none';
      pausedEl.setAttribute('aria-hidden', 'true');
    }
    var uploadedRowReset = document.getElementById('backupridge-status-uploaded-row');
    if (uploadedRowReset) {
      uploadedRowReset.style.display = 'none';
    }
    var destinationsReset = document.getElementById('backupridge-upload-destinations');
    if (destinationsReset) {
      destinationsReset.style.display = 'none';
    }
    var destinationsListReset = document.getElementById('backupridge-upload-destinations-list');
    if (destinationsListReset) {
      destinationsListReset.innerHTML = '';
      destinationsListReset.hidden = true;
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

    const progressFill = this.renderBar(0);
    if (progressFill) {
      progressFill.parentElement.classList.remove('backupridge-progress--complete', 'backupridge-progress--error');
      progressFill.style.removeProperty('--backupridge-progress-stripe');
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

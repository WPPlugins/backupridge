/**
 * Chunked backup upload (Plupload) and Import Backup UI.
 *
 * Uses Plupload with chunk_size to upload .zip to backupridge_upload_backup_chunk,
 * then calls backupridge_upload_backup_finish. Cancel calls backupridge_cancel_upload.
 */
(function() {
  'use strict';
  /* global plupload */

  window.backupridgeAdmin = window.backupridgeAdmin || {};
  backupridgeAdmin.Upload = backupridgeAdmin.Upload || {};

  var uploader = null;
  var fileList = [];
  var uploadedJobIds = [];

  // .wpress (All-in-One WP Migration export) is accepted read-only for import (#1223/#1226);
  // ZIP remains BackupRidge's own creation format.
  var ALLOWED_EXT = /\.(zip|wpress)$/i;

  function tu(key, fallback) {
    return (typeof backupridgeAdmin !== 'undefined' && backupridgeAdmin.i18n && backupridgeAdmin.i18n[key])
      ? backupridgeAdmin.i18n[key]
      : fallback;
  }

  function fmtUploadOne(template, value) {
    return String(template).replace('%s', String(value));
  }

  function escapeHtmlUpload(s) {
    var BR = window.BackupridgeAdmin;
    if (BR && BR.escapeHtml) {
      return BR.escapeHtml(s);
    }
    return String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#39;');
  }

  backupridgeAdmin.Upload.init = function(containerIdArg) {
    void (containerIdArg || 'backupridge-upload-modal');
    if (typeof plupload === 'undefined') {
      if (backupridgeAdmin.Toast) backupridgeAdmin.Toast.show('error', tu('upload_not_available', 'Upload not available.'));
      return;
    }
    var browseBtn = document.getElementById('backupridge-upload-browse');
    var dropEl = document.getElementById('backupridge-upload-zone');
    var chunkSize = (backupridgeAdmin.uploadChunkSize && backupridgeAdmin.uploadChunkSize > 0)
      ? backupridgeAdmin.uploadChunkSize * 1024 * 1024
      : 2 * 1024 * 1024;
    if (backupridgeAdmin.uploadImportChunkLimits && typeof backupridgeAdmin.uploadImportChunkLimits.effective_max_chunk_mb === 'number') {
      var capMb = backupridgeAdmin.uploadImportChunkLimits.effective_max_chunk_mb;
      if (capMb > 0) {
        var capBytes = capMb * 1024 * 1024;
        if (chunkSize > capBytes) {
          chunkSize = capBytes;
        }
      }
    }
    uploader = new plupload.Uploader({
      runtimes: 'html5,html4',
      browse_button: browseBtn || undefined,
      drop_element: dropEl || undefined,
      url: backupridgeAdmin.ajaxUrl,
      chunk_size: chunkSize + '',
      max_file_size: '10gb',
      max_retries: 3,
      multi_selection: true,
      file_data_name: 'file',
      multipart_params: {
        action: 'backupridge_upload_backup_chunk',
        security: backupridgeAdmin.nonce || ''
      },
      filters: {
        mime_types: [{ title: tu('plupload_filter_title_archives', 'Backup archives'), extensions: 'zip,wpress' }]
      }
    });
    uploader.bind('BeforeUpload', function(up, file) {
      up.settings.multipart_params.name = file.name;
    });
    uploader.bind('FilesAdded', function(up, files) {
      backupridgeAdmin.Upload.hideSuccessState();
      var added = 0;
      files.forEach(function(file) {
        if (!ALLOWED_EXT.test(file.name)) {
          if (backupridgeAdmin.Toast) backupridgeAdmin.Toast.show('error', fmtUploadOne(tu('upload_invalid_type', 'Invalid type: %s. Use .zip or .wpress.'), file.name));
          up.removeFile(file);
          return;
        }
        if (fileList.some(function(f) { return f.name === file.name; })) {
          if (backupridgeAdmin.Toast) backupridgeAdmin.Toast.show('warning', fmtUploadOne(tu('upload_already_in_list', 'Already in list: %s'), file.name));
          up.removeFile(file);
          return;
        }
        fileList.push(file);
        backupridgeAdmin.Upload.renderFileItem(file);
        added++;
      });
      if (added > 0) {
        var startBtn = document.getElementById('backupridge-upload-start');
        if (startBtn) startBtn.style.display = '';
      }
    });
    uploader.bind('UploadProgress', function(_up, file) {
      backupridgeAdmin.Upload.updateProgress(file.id, file.percent);
    });
    uploader.bind('FileUploaded', function(_up, file, response) {
      var data = {};
      try {
        data = typeof response.response === 'string' ? JSON.parse(response.response) : response.response;
      } catch (e) {
        // Ignore parse errors; data stays {}.
      }
      if (!data.success) {
        if (backupridgeAdmin.Toast) backupridgeAdmin.Toast.show('error', (data.data && data.data.message) || tu('chunk_upload_failed', 'Chunk upload failed.'));
      }
    });
    uploader.bind('UploadComplete', function(_up) {
      backupridgeAdmin.Upload.finalize();
    });
    uploader.bind('Error', function(_up, err) {
      if (backupridgeAdmin.Toast) backupridgeAdmin.Toast.show('error', err.message || tu('upload_error_generic', 'Upload error.'));
    });
    uploader.init();
  };

  backupridgeAdmin.Upload.start = function() {
    if (!uploader || fileList.length === 0) return;
    uploader.start();
    var startBtn = document.getElementById('backupridge-upload-start');
    var cancelBtn = document.getElementById('backupridge-upload-cancel');
    if (startBtn) startBtn.disabled = true;
    if (cancelBtn) cancelBtn.style.display = '';
  };

  backupridgeAdmin.Upload.cancel = function() {
    if (uploader) {
      uploader.stop();
      backupridgeAdmin.Core.ajax('backupridge_cancel_upload', {}, function() {
        backupridgeAdmin.Upload.resetModalState();
        if (backupridgeAdmin.Toast) backupridgeAdmin.Toast.show('info', tu('upload_cancelled_info', 'Upload cancelled.'));
      });
    }
  };

  backupridgeAdmin.Upload.resetModalState = function() {
    fileList = [];
    uploadedJobIds = [];

    var listEl = document.getElementById('backupridge-upload-file-list');
    if (listEl) listEl.innerHTML = '';

    backupridgeAdmin.Upload.hideSuccessState();

    var startBtn = document.getElementById('backupridge-upload-start');
    var cancelBtn = document.getElementById('backupridge-upload-cancel');
    if (startBtn) {
      startBtn.disabled = false;
      startBtn.style.display = 'none';
    }
    if (cancelBtn) cancelBtn.style.display = 'none';
  };

  backupridgeAdmin.Upload.showSuccessState = function(createdJobs) {
    uploadedJobIds = Array.isArray(createdJobs) ? createdJobs.slice(0) : [];

    var zoneEl = document.getElementById('backupridge-upload-zone');
    var successEl = document.getElementById('backupridge-upload-success-state');
    var startBtn = document.getElementById('backupridge-upload-start');
    var cancelBtn = document.getElementById('backupridge-upload-cancel');
    var restoreBtn = document.getElementById('backupridge-upload-restore');
    var anotherBtn = document.getElementById('backupridge-upload-another');

    if (zoneEl) zoneEl.style.display = 'none';
    if (successEl) successEl.style.display = '';
    if (startBtn) startBtn.style.display = 'none';
    if (cancelBtn) cancelBtn.style.display = 'none';
    if (anotherBtn) anotherBtn.style.display = '';
    if (restoreBtn) {
      restoreBtn.style.display = '';
      restoreBtn.disabled = uploadedJobIds.length < 1;
    }

    // Move keyboard focus to the primary next action.
    if (restoreBtn && !restoreBtn.disabled) {
      restoreBtn.focus();
    } else if (anotherBtn) {
      anotherBtn.focus();
    }
  };

  backupridgeAdmin.Upload.hideSuccessState = function() {
    var zoneEl = document.getElementById('backupridge-upload-zone');
    var successEl = document.getElementById('backupridge-upload-success-state');
    var restoreBtn = document.getElementById('backupridge-upload-restore');
    var anotherBtn = document.getElementById('backupridge-upload-another');

    if (zoneEl) zoneEl.style.display = '';
    if (successEl) successEl.style.display = 'none';
    if (restoreBtn) {
      restoreBtn.style.display = 'none';
      restoreBtn.disabled = false;
    }
    if (anotherBtn) anotherBtn.style.display = 'none';
  };

  backupridgeAdmin.Upload.restoreLatestUploaded = function() {
    var jobId = uploadedJobIds.length > 0 ? uploadedJobIds[0] : '';
    if (!jobId) {
      if (backupridgeAdmin.Toast) backupridgeAdmin.Toast.show('warning', tu('upload_no_job_for_restore', 'No uploaded backup was found in history yet.'));
      return;
    }
    if (backupridgeAdmin.Modal) backupridgeAdmin.Modal.close('backupridge-upload-modal');
    if (backupridgeAdmin.Dashboard && backupridgeAdmin.Dashboard.openRestoreForJobId) {
      backupridgeAdmin.Dashboard.openRestoreForJobId(jobId);
    }
  };

  backupridgeAdmin.Upload.updateProgress = function(fileId, percent) {
    var bar = document.querySelector('[data-file-id="' + fileId + '"] .backupridge-upload-progress__bar');
    if (bar) bar.style.width = Math.min(100, percent) + '%';
  };

  backupridgeAdmin.Upload.finalize = function() {
    backupridgeAdmin.Core.ajax('backupridge_upload_backup_finish', {}, function(response) {
      if (response.success) {
        if (backupridgeAdmin.Toast) backupridgeAdmin.Toast.show('success', tu('upload_complete_success', 'Upload complete.'));
        fileList = [];
        var listEl = document.getElementById('backupridge-upload-file-list');
        if (listEl) listEl.innerHTML = '';
        var createdJobs = (response.data && Array.isArray(response.data.created_jobs)) ? response.data.created_jobs : [];
        backupridgeAdmin.Upload.showSuccessState(createdJobs);
        if (backupridgeAdmin.Dashboard && backupridgeAdmin.Dashboard.loadBackupList) {
          backupridgeAdmin.Dashboard.loadBackupList(1);
        }
      }
      var startBtn = document.getElementById('backupridge-upload-start');
      var cancelBtn = document.getElementById('backupridge-upload-cancel');
      if (startBtn) startBtn.disabled = false;
      if (cancelBtn) cancelBtn.style.display = 'none';
    });
  };

  backupridgeAdmin.Upload.renderFileItem = function(file) {
    var listEl = document.getElementById('backupridge-upload-file-list');
    if (!listEl) return;
    var div = document.createElement('div');
    div.className = 'backupridge-upload-file-item';
    div.setAttribute('data-file-id', file.id);
    div.innerHTML =
      '<span class="backupridge-upload-file-item__name">' + escapeHtmlUpload(file.name || '') + '</span>' +
      '<span class="backupridge-upload-file-item__size">' + (file.size != null ? fmtUploadOne(tu('upload_file_size_mb', '%s MB'), (file.size / 1024 / 1024).toFixed(1)) : '') + '</span>' +
      '<div class="backupridge-upload-progress"><div class="backupridge-upload-progress__bar" style="width:0%"></div></div>';
    listEl.appendChild(div);
  };

  backupridgeAdmin.Upload.removeFileItem = function(fileId) {
    var el = document.querySelector('[data-file-id="' + fileId + '"]');
    if (el) el.remove();
  };
})();

/**
 * BackupRidge - Mock Data
 * Version: 1.0.0
 */

(function() {
  'use strict';

  window.backupridgeAdmin = window.backupridgeAdmin || {};
  backupridgeAdmin.MockData = backupridgeAdmin.MockData || {};

  /**
   * Mock job list
   */
  backupridgeAdmin.MockData.jobList = [
    {
      id: 'backupridge-20260210-143200',
      name: 'backup_20260210',
      note: 'Before plugin update',
      created_at: '2026-02-10T14:32:00Z',
      duration: 522, // seconds
      size: 245 * 1024 * 1024, // bytes
      archive_count: 3,
      status: 'complete',
      storage: ['local', 's3'],
      components: ['database', 'themes', 'plugins', 'uploads']
    },
    {
      id: 'backupridge-20260209-020000',
      name: 'backup_20260209',
      note: '',
      created_at: '2026-02-09T02:00:00Z',
      duration: 555,
      size: 241 * 1024 * 1024,
      archive_count: 3,
      status: 'complete',
      storage: ['local'],
      components: ['database', 'themes', 'plugins', 'uploads']
    },
    {
      id: 'backupridge-20260208-020000',
      name: 'backup_20260208',
      note: '',
      created_at: '2026-02-08T02:00:00Z',
      duration: null,
      size: null,
      archive_count: 0,
      status: 'failed',
      storage: [],
      components: []
    }
  ];

  /**
   * Mock status object
   */
  backupridgeAdmin.MockData.status = {
    job_id: 'backupridge-20260210-143200',
    status: 'running',
    overall_progress: 42.5,
    current_phase: 'files',
    phase_progress: 45.2,
    current_item: 'wp-content/themes/flavor/style.css',
    items_processed: 12847,
    items_total: 28419,
    bytes_processed: 1288490188, // ~1.2 GB
    bytes_total: 3006477107, // ~2.8 GB
    bytes_per_second: 15204352, // ~14.5 MB/s
    elapsed_time: 252, // seconds
    remaining_time: 348, // seconds
    resumption_count: 2,
    max_resumption_attempts: 20,
    log: [
      {
        timestamp: '2026-02-10T14:32:15Z',
        level: 'INFO',
        message: 'Starting phase: files'
      },
      {
        timestamp: '2026-02-10T14:32:15Z',
        level: 'INFO',
        message: 'Scanning themes directory (247 files)'
      },
      {
        timestamp: '2026-02-10T14:32:18Z',
        level: 'INFO',
        message: 'Completed component: themes'
      },
      {
        timestamp: '2026-02-10T14:32:18Z',
        level: 'INFO',
        message: 'Scanning plugins directory (3,842 files)'
      },
      {
        timestamp: '2026-02-10T14:32:22Z',
        level: 'WARNING',
        message: 'Skipped unreadable: debug.log'
      }
    ]
  };

  /**
   * Mock settings object
   */
  backupridgeAdmin.MockData.settings = {
    schedule_enabled: false,
    schedule_frequency: 'daily',
    schedule_backup_type: 'files+db',
    schedule_storage: ['local'],
    components: {
      database: true,
      themes: true,
      plugins: true,
      uploads: true,
      other: true,
      core: true
    },
    custom_exclusion_patterns: '',
    exclude_files_larger_than_mb: 0,
    archive_max_size_mb: 100,
    compression_level: 5,
    skip_compression_extensions: 'jpg,jpeg,png,gif,zip,rar,7z,tar,gz,bz2',
    db_method: 'auto',
    db_chunk_size: 10000,
    db_insert_buffer_kb: 50,
    db_table_exclusions: '',
    file_batch_size: 200,
    resumption_slice_seconds: 45,
    resume_interval_initial: 60,
    resume_interval_min: 60,
    resume_interval_max: 900,
    resume_max_attempts: 20,
    overlap_detection_window: 30,
    stale_job_threshold: 900,
    upload_chunk_size_mb: 5,
    upload_max_retries: 3,
    upload_retry_delay: 5,
    upload_delete_local: false,
    retention_count: 3,
    log_retention_days: 30,
    notification_email: '',
    email_on_success: true,
    email_on_scheduled_success: false,
    email_on_failure: true,
    webhook_enabled: false,
    webhook_on_success: true,
    webhook_on_failure: false,
    webhook_url: '',
    webhook_format: 'generic',
    delete_data_on_uninstall: false
  };

  /**
   * Mock storage providers
   */
  backupridgeAdmin.MockData.storageProviders = [
    {
      id: 'provider-1',
      name: 'My S3 Bucket',
      type: 's3',
      status: 'connected',
      region: 'us-east-1',
      path: '/backups/',
      last_error: null
    },
    {
      id: 'provider-2',
      name: 'Google Drive – Work',
      type: 'gdrive',
      status: 'not_tested',
      region: null,
      path: '/WP Backups/',
      last_error: null
    },
    {
      id: 'provider-3',
      name: 'Office FTP',
      type: 'ftp',
      status: 'error',
      region: null,
      path: '/backups/',
      last_error: 'Connection refused (port 21)'
    }
  ];

  /**
   * Mock log entries
   */
  backupridgeAdmin.MockData.logEntries = [
    {
      timestamp: '2026-02-10T14:32:00Z',
      level: 'INFO',
      message: 'Backup started: backupridge-20260210-143200'
    },
    {
      timestamp: '2026-02-10T14:32:01Z',
      level: 'INFO',
      message: 'Phase: init'
    },
    {
      timestamp: '2026-02-10T14:32:02Z',
      level: 'INFO',
      message: 'Estimated size: 2.8 GB'
    },
    {
      timestamp: '2026-02-10T14:32:03Z',
      level: 'INFO',
      message: 'Phase: db'
    },
    {
      timestamp: '2026-02-10T14:32:03Z',
      level: 'INFO',
      message: 'Using mysqldump handler'
    },
    {
      timestamp: '2026-02-10T14:32:04Z',
      level: 'INFO',
      message: 'Exporting table: wp_posts'
    },
    {
      timestamp: '2026-02-10T14:32:08Z',
      level: 'WARNING',
      message: 'Optional table skipped: bwps_log (table locked)'
    }
  ];

  /**
   * Get mock response for AJAX action
   */
  backupridgeAdmin.MockData.getResponse = function(action, _data) {
    switch (action) {
      case 'backupridge_start_backup':
        return {
          success: true,
          data: {
            job_id: 'backupridge-' + Date.now()
          }
        };

      case 'backupridge_get_status':
        // Simulate progress updates
        if (backupridgeAdmin.State.status) {
          const status = Object.assign({}, backupridgeAdmin.State.status);
          // Increment progress slightly
          if (status.overall_progress < 100) {
            status.overall_progress = Math.min(100, status.overall_progress + Math.random() * 5);
            status.phase_progress = Math.min(100, (status.phase_progress || 0) + Math.random() * 10);
            status.items_processed = Math.min(status.items_total, status.items_processed + Math.floor(Math.random() * 100));
            status.bytes_processed = Math.min(status.bytes_total, status.bytes_processed + Math.floor(Math.random() * 10485760));
            status.elapsed_time = (status.elapsed_time || 0) + 3;
            status.remaining_time = Math.max(0, status.remaining_time - 3);
            
            // Update status if complete
            if (status.overall_progress >= 100) {
              status.status = 'complete';
              status.current_phase = 'finalize';
              status.phase_progress = 100;
            }
          }
          backupridgeAdmin.State.status = status;
          return {
            success: true,
            data: status
          };
        }
        return {
          success: true,
          data: backupridgeAdmin.MockData.status
        };

      case 'backupridge_stop_backup':
        return {
          success: true,
          data: {
            message: 'Backup stopped'
          }
        };

      case 'backupridge_get_backup_list':
        return {
          success: true,
          data: {
            jobs: backupridgeAdmin.MockData.jobList,
            total: backupridgeAdmin.MockData.jobList.length,
            page: 1,
            per_page: 10
          }
        };

      case 'backupridge_save_settings':
        return {
          success: true,
          data: {
            message: 'Settings saved successfully'
          }
        };

      case 'backupridge_test_storage':
        return {
          success: true,
          data: {
            connected: true,
            message: 'Connection successful'
          }
        };

      case 'backupridge_save_storage':
        return {
          success: true,
          data: {
            provider_id: 'provider-' + Date.now(),
            message: 'Storage provider saved'
          }
        };

      case 'backupridge_delete_storage':
        return {
          success: true,
          data: {
            message: 'Storage provider deleted'
          }
        };

      case 'backupridge_get_log':
        return {
          success: true,
          data: {
            log: backupridgeAdmin.MockData.logEntries
          }
        };

      default:
        return {
          success: false,
          data: {
            message: 'Unknown action: ' + action
          }
        };
    }
  };

})();

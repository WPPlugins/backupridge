/**
 * BackupRidge - Main Admin JavaScript Entry Point
 *
 * Module Dependencies:
 * 1. backupridge-core.js - Core utilities, state management, AJAX helper
 * 2. backupridge-mock-data.js - Mock data and API contract (development only)
 * 3. backupridge-toast.js - Toast notification system
 * 4. backupridge-notices.js - Inline notice system
 * 5. backupridge-modal.js - Modal component with focus trap
 * 6. backupridge-forms.js - Form validation and dirty tracking
 * 7. backupridge-progress.js - Progress bar component
 * 8. backupridge-dashboard.js - Dashboard page logic (requires: core, progress, toast)
 * 9. backupridge-settings.js - Settings page logic (requires: core, forms, toast)
 *
 * Page-Specific Modules:
 * - Dashboard: backupridge-dashboard.js, backupridge-progress.js
 * - Settings: backupridge-settings.js, backupridge-forms.js
 * - Storage: backupridge-storage.js
 * - Logs: backupridge-logs.js
 */

(function() {
  'use strict';

  if (typeof backupridgeAdmin !== 'undefined' && backupridgeAdmin.Core) {
    backupridgeAdmin.Core.init();
  }
})();

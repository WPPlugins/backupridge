/**
 * BackupRidge - Toast Notification System
 * Version: 1.0.0
 */

(function() {
  'use strict';

  window.backupridgeAdmin = window.backupridgeAdmin || {};
  backupridgeAdmin.Toast = backupridgeAdmin.Toast || {};

  function toastDismissAriaLabel() {
    return (typeof window !== 'undefined' && window.backupridgeAdmin && window.backupridgeAdmin.i18n && window.backupridgeAdmin.i18n.dismissToast)
      ? window.backupridgeAdmin.i18n.dismissToast
      : 'Dismiss';
  }

  /**
   * Show a toast notification
   */
  backupridgeAdmin.Toast.show = function(type, message, duration) {
    duration = duration || 5000;

    const container = this.getContainer();
    const toast = this.createToast(type, message);
    
    container.appendChild(toast);

    // Trigger animation
    setTimeout(function() {
      toast.classList.add('is-visible');
    }, 10);

    // Auto-dismiss
    if (duration > 0) {
      setTimeout(function() {
        backupridgeAdmin.Toast.dismiss(toast);
      }, duration);
    }

    return toast;
  };

  /**
   * Create toast element
   */
  backupridgeAdmin.Toast.createToast = function(type, message) {
    const toast = document.createElement('div');
    toast.className = 'backupridge-toast backupridge-toast--' + type;
    toast.setAttribute('role', 'alert');
    toast.setAttribute('aria-live', type === 'error' ? 'assertive' : 'polite');

    const icon = this.getIcon(type);
    const iconEl = document.createElement('span');
    iconEl.className = 'backupridge-toast__icon dashicons';
    iconEl.setAttribute('aria-hidden', 'true');
    iconEl.textContent = icon;

    const messageEl = document.createElement('span');
    messageEl.className = 'backupridge-toast__message';
    messageEl.textContent = message;

    const closeBtn = document.createElement('button');
    closeBtn.className = 'backupridge-toast__close';
    closeBtn.setAttribute('aria-label', toastDismissAriaLabel());
    closeBtn.innerHTML = '<span class="dashicons dashicons-no-alt" aria-hidden="true"></span>';
    closeBtn.addEventListener('click', function() {
      backupridgeAdmin.Toast.dismiss(toast);
    });

    toast.appendChild(iconEl);
    toast.appendChild(messageEl);
    toast.appendChild(closeBtn);

    return toast;
  };

  /**
   * Get icon for toast type
   */
  backupridgeAdmin.Toast.getIcon = function(type) {
    const icons = {
      'success': '\u2713',
      'error': '\u2717',
      'warning': '\u26A0',
      'info': '\u2139'
    };
    return icons[type] || icons.info;
  };

  /**
   * Dismiss a toast
   */
  backupridgeAdmin.Toast.dismiss = function(toast) {
    toast.classList.remove('is-visible');
    toast.classList.add('is-dismissing');
    
    setTimeout(function() {
      if (toast.parentNode) {
        toast.parentNode.removeChild(toast);
      }
    }, 300);
  };

  /**
   * Get or create toast container
   */
  backupridgeAdmin.Toast.getContainer = function() {
    let container = document.querySelector('.backupridge-toast-container');
    
    if (!container) {
      container = document.createElement('div');
      container.className = 'backupridge-toast-container';
      container.setAttribute('role', 'status');
      container.setAttribute('aria-live', 'polite');
      document.body.appendChild(container);
    }
    
    return container;
  };

  /**
   * Show success toast
   */
  backupridgeAdmin.Toast.success = function(message, duration) {
    return this.show('success', message, duration);
  };

  /**
   * Show error toast
   */
  backupridgeAdmin.Toast.error = function(message, duration) {
    return this.show('error', message, duration);
  };

  /**
   * Show warning toast
   */
  backupridgeAdmin.Toast.warning = function(message, duration) {
    return this.show('warning', message, duration);
  };

  /**
   * Show info toast
   */
  backupridgeAdmin.Toast.info = function(message, duration) {
    return this.show('info', message, duration);
  };

  /**
   * Show a toast with an indeterminate progress bar and a dismissible message (duration 0).
   *
   * @param {string} message Initial message.
   * @returns {{ setMessage: function(string): void, setPercent: function(number): void, dismiss: function(): void }}
   */
  backupridgeAdmin.Toast.showProgressToast = function(message) {
    const toast = document.createElement('div');
    toast.className = 'backupridge-toast backupridge-toast--info backupridge-toast--has-progress';
    toast.setAttribute('role', 'status');
    toast.setAttribute('aria-live', 'polite');

    const row = document.createElement('div');
    row.className = 'backupridge-toast__row';

    const iconEl = document.createElement('span');
    iconEl.className = 'backupridge-toast__icon dashicons';
    iconEl.setAttribute('aria-hidden', 'true');
    iconEl.textContent = this.getIcon('info');

    const messageEl = document.createElement('span');
    messageEl.className = 'backupridge-toast__message';
    messageEl.textContent = message;

    const closeBtn = document.createElement('button');
    closeBtn.className = 'backupridge-toast__close';
    closeBtn.setAttribute('aria-label', toastDismissAriaLabel());
    closeBtn.innerHTML = '<span class="dashicons dashicons-no-alt" aria-hidden="true"></span>';
    closeBtn.addEventListener('click', function() {
      backupridgeAdmin.Toast.dismiss(toast);
    });

    row.appendChild(iconEl);
    row.appendChild(messageEl);
    row.appendChild(closeBtn);

    const track = document.createElement('div');
    track.className = 'backupridge-toast__progress-track';
    const bar = document.createElement('div');
    bar.className = 'backupridge-toast__progress-bar backupridge-toast__progress-bar--indeterminate';
    bar.setAttribute('role', 'progressbar');
    bar.setAttribute('aria-valuetext', message);
    track.appendChild(bar);

    toast.appendChild(row);
    toast.appendChild(track);

    const container = this.getContainer();
    container.appendChild(toast);

    setTimeout(function() {
      toast.classList.add('is-visible');
    }, 10);

    return {
      toast: toast,
      setMessage: function(m) {
        messageEl.textContent = m;
        bar.setAttribute('aria-valuetext', m);
      },
      setPercent: function(pct) {
        bar.classList.remove('backupridge-toast__progress-bar--indeterminate');
        bar.style.width = Math.min(100, Math.max(0, pct)) + '%';
        bar.setAttribute('aria-valuenow', String(pct));
      },
      dismiss: function() {
        backupridgeAdmin.Toast.dismiss(toast);
      }
    };
  };

})();

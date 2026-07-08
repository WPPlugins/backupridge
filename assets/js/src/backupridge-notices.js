/**
 * BackupRidge - Inline Notices System
 * Version: 1.0.0
 */

(function() {
  'use strict';

  window.backupridgeAdmin = window.backupridgeAdmin || {};
  backupridgeAdmin.Notices = backupridgeAdmin.Notices || {};

  /**
   * Localized label for the dismiss control (matches toast / AdminPage.php i18n).
   *
   * @return {string}
   */
  backupridgeAdmin.Notices.getDismissLabel = function() {
    var i18n = window.backupridgeAdmin && window.backupridgeAdmin.i18n;
    if (i18n && i18n.dismissToast) {
      return i18n.dismissToast;
    }
    return 'Dismiss';
  };

  /**
   * Show an inline notice
   */
  backupridgeAdmin.Notices.show = function(type, message, dismissible) {
    dismissible = dismissible !== false; // Default to true

    const container = this.getContainer();
    const notice = this.createNotice(type, message, dismissible);
    
    container.appendChild(notice);

    // Trigger animation
    setTimeout(function() {
      notice.classList.add('is-visible');
    }, 10);

    return notice;
  };

  /**
   * Create notice element
   */
  backupridgeAdmin.Notices.createNotice = function(type, message, dismissible) {
    const notice = document.createElement('div');
    notice.className = 'backupridge-notice backupridge-notice--' + type;
    notice.setAttribute('role', 'alert');
    notice.setAttribute('aria-live', type === 'error' ? 'assertive' : 'polite');

    const icon = this.getIcon(type);
    const iconEl = document.createElement('span');
    iconEl.className = 'backupridge-notice__icon dashicons';
    iconEl.setAttribute('aria-hidden', 'true');
    iconEl.textContent = icon;

    const messageEl = document.createElement('p');
    messageEl.className = 'backupridge-notice__message';
    messageEl.textContent = message;

    notice.appendChild(iconEl);
    notice.appendChild(messageEl);

    if (dismissible) {
      const closeBtn = document.createElement('button');
      closeBtn.className = 'backupridge-notice__close';
      closeBtn.setAttribute('aria-label', backupridgeAdmin.Notices.getDismissLabel());
      closeBtn.innerHTML = '<span class="dashicons dashicons-no-alt" aria-hidden="true"></span>';
      closeBtn.addEventListener('click', function() {
        backupridgeAdmin.Notices.dismiss(notice);
      });
      notice.appendChild(closeBtn);
    }

    return notice;
  };

  /**
   * Get icon for notice type
   */
  backupridgeAdmin.Notices.getIcon = function(type) {
    const icons = {
      'success': '\u2713',
      'error': '\u2717',
      'warning': '\u26A0',
      'info': '\u2139'
    };
    return icons[type] || icons.info;
  };

  /**
   * Dismiss a notice
   */
  backupridgeAdmin.Notices.dismiss = function(notice) {
    notice.classList.remove('is-visible');
    notice.classList.add('is-dismissing');
    
    setTimeout(function() {
      if (notice.parentNode) {
        notice.parentNode.removeChild(notice);
      }
    }, 300);
  };

  /**
   * Clear all notices
   */
  backupridgeAdmin.Notices.clear = function() {
    const container = this.getContainer();
    const notices = container.querySelectorAll('.backupridge-notice');
    notices.forEach(function(notice) {
      backupridgeAdmin.Notices.dismiss(notice);
    });
  };

  /**
   * Get or create notices container
   */
  backupridgeAdmin.Notices.getContainer = function() {
    let container = document.querySelector('.backupridge-notices');
    
    if (!container) {
      container = document.createElement('div');
      container.className = 'backupridge-notices';
      container.setAttribute('role', 'alert');
      container.setAttribute('aria-live', 'polite');
      
      const pageContent = document.querySelector('.backupridge-page-content');
      if (pageContent && pageContent.parentNode) {
        pageContent.parentNode.insertBefore(container, pageContent);
      } else {
        document.body.appendChild(container);
      }
    }
    
    return container;
  };

  /**
   * Show success notice
   */
  backupridgeAdmin.Notices.success = function(message, dismissible) {
    return this.show('success', message, dismissible);
  };

  /**
   * Show error notice
   */
  backupridgeAdmin.Notices.error = function(message, dismissible) {
    return this.show('error', message, dismissible);
  };

  /**
   * Show warning notice
   */
  backupridgeAdmin.Notices.warning = function(message, dismissible) {
    return this.show('warning', message, dismissible);
  };

  /**
   * Show info notice
   */
  backupridgeAdmin.Notices.info = function(message, dismissible) {
    return this.show('info', message, dismissible);
  };

})();

/**
 * BackupRidge - Modal Component with Focus Trap
 * Version: 1.0.0
 */

(function() {
  'use strict';

  window.backupridgeAdmin = window.backupridgeAdmin || {};
  backupridgeAdmin.Modal = backupridgeAdmin.Modal || {};

  let activeModal = null;
  let focusableElements = [];
  let firstFocusableElement = null;
  let lastFocusableElement = null;
  let previousActiveElement = null;

  /**
   * Remove focus-trap and close-button listeners from a modal (idempotent).
   *
   * @param {HTMLElement} modal Modal root element.
   * @return {void}
   */
  backupridgeAdmin.Modal.teardownModalListeners = function(modal) {
    if (!modal) {
      return;
    }
    if (modal._backupridgeKeydownTrap) {
      modal.removeEventListener('keydown', modal._backupridgeKeydownTrap);
      delete modal._backupridgeKeydownTrap;
    }
    if (modal._backupridgeCloseCleanup && Array.isArray(modal._backupridgeCloseCleanup)) {
      modal._backupridgeCloseCleanup.forEach(function(unbind) {
        if (typeof unbind === 'function') {
          unbind();
        }
      });
      modal._backupridgeCloseCleanup = null;
    }
  };

  /**
   * Open a modal
   */
  backupridgeAdmin.Modal.open = function(modalId) {
    const modal = document.getElementById(modalId);
    if (!modal) {
      return;
    }

    backupridgeAdmin.Modal.teardownModalListeners(modal);

    // Store previous active element
    previousActiveElement = document.activeElement;

    // Set modal as active
    activeModal = modal;
    modal.setAttribute('aria-hidden', 'false');
    modal.setAttribute('aria-modal', 'true');

    // Trap focus
    this.trapFocus(modal);

    // Focus the modal's declared entry point when it has one, so dialogs whose
    // first focusable element is the header Close button do not start keyboard
    // and screen-reader users on "Close".
    const initialFocus = backupridgeAdmin.Modal.resolveInitialFocus(modal);
    if (initialFocus) {
      initialFocus.focus();
    } else if (firstFocusableElement) {
      firstFocusableElement.focus();
    }

    // Prevent body scroll
    document.body.style.overflow = 'hidden';

    // Bind close handlers
    this.bindCloseHandlers(modal);
  };

  /**
   * Close a modal
   */
  backupridgeAdmin.Modal.close = function(modalId) {
    const modal = modalId ? document.getElementById(modalId) : activeModal;
    if (!modal) {
      return;
    }

    backupridgeAdmin.Modal.teardownModalListeners(modal);

    modal.setAttribute('aria-hidden', 'true');
    modal.removeAttribute('aria-modal');

    // Restore body scroll
    document.body.style.overflow = '';

    // Restore focus
    if (previousActiveElement) {
      previousActiveElement.focus();
    }

    // Clear active modal
    activeModal = null;
    focusableElements = [];
    firstFocusableElement = null;
    lastFocusableElement = null;
    previousActiveElement = null;
  };

  /**
   * Resolve the element named by data-modal-initial-focus, if any. Hidden
   * candidates (e.g. the heading of a step panel that is not the current one)
   * are skipped so a stepper focuses the panel actually on screen.
   *
   * @param {HTMLElement} modal Modal root element.
   * @return {?HTMLElement}
   */
  backupridgeAdmin.Modal.resolveInitialFocus = function(modal) {
    const selector = modal.getAttribute('data-modal-initial-focus');
    if (!selector) {
      return null;
    }
    let candidates;
    try {
      candidates = modal.querySelectorAll(selector);
    } catch (e) {
      return null;
    }
    for (let i = 0; i < candidates.length; i++) {
      const el = candidates[i];
      if (typeof el.focus !== 'function') {
        continue;
      }
      if (el.hasAttribute('hidden') || el.closest('[hidden]')) {
        continue;
      }
      return el;
    }
    return null;
  };

  /**
   * Trap focus within modal
   */
  backupridgeAdmin.Modal.trapFocus = function(modal) {
    // Get all focusable elements
    const selector = 'button, [href], input, select, textarea, [tabindex]:not([tabindex="-1"])';
    focusableElements = Array.from(modal.querySelectorAll(selector)).filter(function(el) {
      return !el.disabled && el.offsetParent !== null;
    });

    if (focusableElements.length === 0) {
      return;
    }

    firstFocusableElement = focusableElements[0];
    lastFocusableElement = focusableElements[focusableElements.length - 1];

    // Handle Tab / Escape (stable handler reference so open/close does not stack listeners).
    modal._backupridgeKeydownTrap = this.handleKeyDown.bind(this);
    modal.addEventListener('keydown', modal._backupridgeKeydownTrap);
  };

  /**
   * Handle keyboard events
   */
  backupridgeAdmin.Modal.handleKeyDown = function(e) {
    if (!activeModal) {
      return;
    }

    // Close on Escape
    if (e.key === 'Escape') {
      this.close();
      return;
    }

    // Trap Tab key
    if (e.key !== 'Tab') {
      return;
    }

    if (e.shiftKey) {
      // Shift + Tab
      if (document.activeElement === firstFocusableElement) {
        e.preventDefault();
        lastFocusableElement.focus();
      }
    } else {
      // Tab
      if (document.activeElement === lastFocusableElement) {
        e.preventDefault();
        firstFocusableElement.focus();
      }
    }
  };

  /**
   * Bind close handlers
   */
  backupridgeAdmin.Modal.bindCloseHandlers = function(modal) {
    const cleanup = [];
    const requestClose = function() {
      backupridgeAdmin.Modal.close(modal.id);
    };

    // Close button
    const closeBtn = modal.querySelector('.backupridge-modal__close');
    if (closeBtn) {
      closeBtn.addEventListener('click', requestClose);
      cleanup.push(function() {
        closeBtn.removeEventListener('click', requestClose);
      });
    }

    // Backdrop click
    const backdrop = modal.querySelector('.backupridge-modal__backdrop');
    if (backdrop) {
      backdrop.addEventListener('click', requestClose);
      cleanup.push(function() {
        backdrop.removeEventListener('click', requestClose);
      });
    }

    // Cancel button
    const cancelBtn = modal.querySelector('#backupridge-modal-cancel-btn');
    if (cancelBtn) {
      cancelBtn.addEventListener('click', requestClose);
      cleanup.push(function() {
        cancelBtn.removeEventListener('click', requestClose);
      });
    }

    modal._backupridgeCloseCleanup = cleanup;
  };

  /**
   * Initialize modals on page load
   */
  backupridgeAdmin.Modal.init = function() {
    // Auto-bind modals with data attributes
    const modals = document.querySelectorAll('.backupridge-modal');
    modals.forEach(function(modal) {
      modal.setAttribute('aria-hidden', 'true');
      modal.setAttribute('aria-modal', 'false');
    });

    // Bind open triggers
    document.addEventListener('click', function(e) {
      const trigger = e.target.closest('[data-modal]');
      if (trigger) {
        const modalId = trigger.getAttribute('data-modal');
        backupridgeAdmin.Modal.open(modalId);
      }
    });
  };

  // Initialize on DOM ready
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', function() {
      backupridgeAdmin.Modal.init();
    });
  } else {
    backupridgeAdmin.Modal.init();
  }

})();

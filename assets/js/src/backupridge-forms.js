/**
 * BackupRidge - Form Validation
 * Version: 1.0.0
 */

(function() {
  'use strict';

  window.backupridgeAdmin = window.backupridgeAdmin || {};
  backupridgeAdmin.Forms = backupridgeAdmin.Forms || {};

  /**
   * Validation rules per UDD Section 12.3
   */
  backupridgeAdmin.Forms.validationRules = {
    'archive_max_size_mb': function(value) {
      const num = parseInt(value, 10);
      if (isNaN(num) || num < 25) {
        return 'Minimum value is 25 MB.';
      }
      return null;
    },
    'archive_format': function(value) {
      if (value !== 'zip' && value !== 'tar.gz') {
        return 'Invalid archive format.';
      }
      return null;
    },
    'db_method': function(value) {
      if (value !== 'auto' && value !== 'mysqldump' && value !== 'php') {
        return 'Invalid database method.';
      }
      return null;
    },
    'db_chunk_size': function(value) {
      const num = parseInt(value, 10);
      if (isNaN(num) || num < 100 || num > 1000000) {
        return 'Must be between 100 and 1,000,000.';
      }
      return null;
    },
    'notification_email': function(value) {
      if (value && !this.isValidEmail(value)) {
        return 'Please enter a valid email address.';
      }
      return null;
    },
    'webhook_url': function(value) {
      if (value && !this.isValidUrl(value)) {
        return 'Please enter a valid URL.';
      }
      return null;
    },
    'webhook_format': function(value) {
      if (value !== 'generic' && value !== 'slack' && value !== 'discord') {
        return 'Invalid webhook format.';
      }
      return null;
    },
    'custom_exclusion_patterns': function(value) {
      if (!value) {
        return null;
      }
      const lines = value.split('\n');
      for (let i = 0; i < lines.length; i++) {
        const line = lines[i].trim();
        if (line && !this.isValidRegex(line)) {
          return 'Line ' + (i + 1) + ': Invalid regular expression.';
        }
      }
      return null;
    },
    'resume_interval_min': function(value, form) {
      const min = parseInt(value, 10);
      const maxInput = form.querySelector('[name="resume_interval_max"]');
      if (maxInput) {
        const max = parseInt(maxInput.value, 10);
        if (!isNaN(min) && !isNaN(max) && min > max) {
          return 'Minimum interval must not exceed maximum.';
        }
      }
      return null;
    }
  };

  /**
   * Initialize form validation
   */
  backupridgeAdmin.Forms.init = function(form) {
    if (!form) {
      return;
    }

    // Store initial form values for dirty tracking (skip Settings form; Settings.init does it after populate)
    if (form.id !== 'backupridge-settings-form') {
      this.storeInitialValues(form);
    }

    // Bind blur events for field-level validation
    const inputs = form.querySelectorAll('input, select, textarea');
    inputs.forEach(function(input) {
      input.addEventListener('blur', function() {
        backupridgeAdmin.Forms.validateField(input);
      });

      // Clear error on input (after initial error)
      input.addEventListener('input', function() {
        if (input.classList.contains('is-invalid')) {
          backupridgeAdmin.Forms.validateField(input);
        }
      });
    });

  };

  /**
   * Store initial form values
   */
  backupridgeAdmin.Forms.storeInitialValues = function(form) {
    const inputs = form.querySelectorAll('input, select, textarea');
    backupridgeAdmin.State.formInitialValues = {};

    inputs.forEach(function(input) {
      const name = input.name;
      if (!name) {
        return;
      }
      if (input.type === 'hidden' && 'schedule_start_time' !== name) {
        return;
      }
      if (input.type === 'checkbox') {
        if (name.indexOf('[]') !== -1) {
          if (!Array.isArray(backupridgeAdmin.State.formInitialValues[name])) {
            backupridgeAdmin.State.formInitialValues[name] = [];
          }
          if (input.checked) {
            backupridgeAdmin.State.formInitialValues[name].push(input.value);
          }
        } else {
          backupridgeAdmin.State.formInitialValues[name] = input.checked;
        }
      } else if (input.type === 'radio') {
        if (input.checked) {
          backupridgeAdmin.State.formInitialValues[name] = input.value;
        } else if (backupridgeAdmin.State.formInitialValues[name] === undefined) {
          backupridgeAdmin.State.formInitialValues[name] = '';
        }
      } else {
        backupridgeAdmin.State.formInitialValues[name] = input.value;
      }
    });
  };

  /**
   * Check if form is dirty
   */
  backupridgeAdmin.Forms.isFormDirty = function(form) {
    if (!backupridgeAdmin.State.formInitialValues) {
      return false;
    }

    const inputs = form.querySelectorAll('input, select, textarea');
    const seenRadioNames = {};
    const seenArrayCheckboxNames = {};
    for (let i = 0; i < inputs.length; i++) {
      const input = inputs[i];
      const name = input.name;
      if (!name) {
        continue;
      }
      if (input.type === 'hidden' && 'schedule_start_time' !== name) {
        continue;
      }

      let currentValue;
      if (input.type === 'checkbox') {
        if (name.indexOf('[]') !== -1) {
          if (seenArrayCheckboxNames[name]) {
            continue;
          }
          seenArrayCheckboxNames[name] = true;
          const checked = form.querySelectorAll('input[name="' + name + '"]:checked');
          currentValue = Array.from(checked).map(function(el) { return el.value; }).sort();
        } else {
          currentValue = input.checked;
        }
      } else if (input.type === 'radio') {
        if (seenRadioNames[name]) {
          continue;
        }
        seenRadioNames[name] = true;
        const checkedRadio = form.querySelector('input[name="' + name + '"]:checked');
        currentValue = checkedRadio ? checkedRadio.value : '';
      } else {
        currentValue = input.value;
      }

      const initialValue = backupridgeAdmin.State.formInitialValues[name];
      if (initialValue === undefined) {
        continue;
      }
      if (Array.isArray(initialValue)) {
        const initialSorted = initialValue.slice().sort();
        if (currentValue.length !== initialSorted.length || currentValue.some(function(v, idx) { return v !== initialSorted[idx]; })) {
          return true;
        }
      } else if (currentValue !== initialValue) {
        return true;
      }
    }

    return false;
  };

  /**
   * Validate a single field
   */
  backupridgeAdmin.Forms.validateField = function(field) {
    const name = field.name;
    if (!name) {
      return true;
    }

    const rule = this.validationRules[name];
    if (!rule) {
      return true;
    }

    const error = rule.call(this, field.value, field.form || field.closest('form'));
    
    if (error) {
      this.showFieldError(field, error);
      return false;
    } else {
      this.clearFieldError(field);
      return true;
    }
  };

  /**
   * Validate entire form
   */
  backupridgeAdmin.Forms.validateForm = function(form) {
    const inputs = form.querySelectorAll('input, select, textarea');
    let isValid = true;
    let firstErrorField = null;

    inputs.forEach(function(input) {
      if (!backupridgeAdmin.Forms.validateField(input)) {
        isValid = false;
        if (!firstErrorField) {
          firstErrorField = input;
        }
      }
    });

    if (!isValid && firstErrorField) {
      // Scroll to first error
      firstErrorField.scrollIntoView({ behavior: 'smooth', block: 'center' });
      firstErrorField.focus();
    }

    return isValid;
  };

  /**
   * Show field error
   */
  backupridgeAdmin.Forms.showFieldError = function(field, message) {
    // Remove existing error
    this.clearFieldError(field);

    // Add error class to field
    field.classList.add('is-invalid');
    field.setAttribute('aria-invalid', 'true');

    // Find form group
    const formGroup = field.closest('.backupridge-form-group');
    if (!formGroup) {
      return;
    }

    // Add error class to form group
    formGroup.classList.add('backupridge-form-group--error');

    // Create error message element
    const errorId = 'backupridge-error-' + field.id;
    let errorEl = document.getElementById(errorId);
    
    if (!errorEl) {
      errorEl = document.createElement('p');
      errorEl.id = errorId;
      errorEl.className = 'backupridge-form-group__error';
      errorEl.setAttribute('role', 'alert');
      
      // Insert after input or form group control
      const control = formGroup.querySelector('.backupridge-form-group__control') || field.parentElement;
      if (control.nextSibling) {
        control.parentNode.insertBefore(errorEl, control.nextSibling);
      } else {
        control.parentNode.appendChild(errorEl);
      }
    }

    errorEl.textContent = message;
    errorEl.hidden = false;

    // Update aria-describedby
    const describedBy = field.getAttribute('aria-describedby') || '';
    if (describedBy.indexOf(errorId) === -1) {
      field.setAttribute('aria-describedby', describedBy ? describedBy + ' ' + errorId : errorId);
    }
  };

  /**
   * Clear field error
   */
  backupridgeAdmin.Forms.clearFieldError = function(field) {
    field.classList.remove('is-invalid');
    field.removeAttribute('aria-invalid');

    const formGroup = field.closest('.backupridge-form-group');
    if (formGroup) {
      formGroup.classList.remove('backupridge-form-group--error');
    }

    const errorId = 'backupridge-error-' + field.id;
    const errorEl = document.getElementById(errorId);
    if (errorEl) {
      errorEl.hidden = true;
      errorEl.textContent = '';
    }
  };

  /**
   * Show field success state
   */
  backupridgeAdmin.Forms.showFieldSuccess = function(field) {
    const formGroup = field.closest('.backupridge-form-group');
    if (formGroup) {
      formGroup.classList.add('backupridge-form-group--success');
      
      // Remove success class after animation
      setTimeout(function() {
        formGroup.classList.remove('backupridge-form-group--success');
      }, 1000);
    }
  };

  /**
   * Validate email format
   */
  backupridgeAdmin.Forms.isValidEmail = function(email) {
    const re = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;
    return re.test(email);
  };

  /**
   * Validate URL format
   */
  backupridgeAdmin.Forms.isValidUrl = function(url) {
    try {
      new URL(url);
      return true;
    } catch (e) {
      return false;
    }
  };

  /**
   * Validate regex pattern
   */
  backupridgeAdmin.Forms.isValidRegex = function(pattern) {
    try {
      new RegExp(pattern);
      return true;
    } catch (e) {
      return false;
    }
  };

  // Initialize forms on DOM ready
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', function() {
      const settingsForm = document.getElementById('backupridge-settings-form');
      if (settingsForm) {
        backupridgeAdmin.Forms.init(settingsForm);
      }
    });
  } else {
    const settingsForm = document.getElementById('backupridge-settings-form');
    if (settingsForm) {
      backupridgeAdmin.Forms.init(settingsForm);
    }
  }

})();

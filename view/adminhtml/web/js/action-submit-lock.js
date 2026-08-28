(function () {
    'use strict';

    var FORM_SELECTOR = 'form[data-expw-action-lock="true"]';
    var BUTTON_SELECTOR = 'button[type="submit"], input[type="submit"]';
    var SUBMITTING = 'true';
    var SYNTHETIC_SUBMIT = 'true';
    var DEFAULT_LOADING_LABEL = 'Running…';

    function getLoadingLabel(button) {
        return button.getAttribute('data-expw-loading-label') || DEFAULT_LOADING_LABEL;
    }

    function setButtonText(button, text) {
        if (button.tagName.toLowerCase() === 'input') {
            if (!button.hasAttribute('data-expw-original-value')) {
                button.setAttribute('data-expw-original-value', button.value || '');
            }
            button.value = text;
            return;
        }

        var label = button.querySelector('[data-expw-action-label]') || button.querySelector('span');

        if (!label) {
            label = document.createElement('span');
            label.setAttribute('data-expw-action-label', 'true');
            button.appendChild(label);
        }

        if (!button.hasAttribute('data-expw-original-label')) {
            button.setAttribute('data-expw-original-label', label.textContent || '');
        }

        label.textContent = text;
    }

    function resetButton(button) {
        button.disabled = false;
        button.removeAttribute('aria-disabled');
        button.removeAttribute('aria-busy');
        button.classList.remove('expw-readiness-action-loading');

        if (button.tagName.toLowerCase() === 'input') {
            if (button.hasAttribute('data-expw-original-value')) {
                button.value = button.getAttribute('data-expw-original-value');
            }
            return;
        }

        var originalLabel = button.getAttribute('data-expw-original-label');
        var label = button.querySelector('[data-expw-action-label]') || button.querySelector('span');

        if (originalLabel !== null && label) {
            label.textContent = originalLabel;
        }
    }

    function lockButton(button) {
        if (!button) {
            return;
        }

        button.disabled = true;
        button.setAttribute('aria-disabled', 'true');
        button.setAttribute('aria-busy', 'true');
        button.classList.add('expw-readiness-action-loading');
        setButtonText(button, getLoadingLabel(button));
    }

    function findSubmitButton(form, eventSubmitter) {
        if (eventSubmitter && eventSubmitter.matches && eventSubmitter.matches(BUTTON_SELECTOR)) {
            return eventSubmitter;
        }

        return form.querySelector(BUTTON_SELECTOR);
    }

    function resetForm(form) {
        form.removeAttribute('data-expw-submitting');
        form.removeAttribute('data-expw-synthetic-submit');
        Array.prototype.forEach.call(form.querySelectorAll(BUTTON_SELECTOR), resetButton);
    }

    function formIsValid(form) {
        if (typeof form.checkValidity !== 'function') {
            return true;
        }

        if (form.checkValidity()) {
            return true;
        }

        if (typeof form.reportValidity === 'function') {
            form.reportValidity();
        }

        return false;
    }

    function handleSubmit(event) {
        var form = event.target;

        if (!form || !form.matches || !form.matches(FORM_SELECTOR)) {
            return;
        }

        if (form.getAttribute('data-expw-submitting') === SUBMITTING) {
            if (form.getAttribute('data-expw-synthetic-submit') === SYNTHETIC_SUBMIT) {
                form.removeAttribute('data-expw-synthetic-submit');
                return;
            }

            event.preventDefault();
            event.stopImmediatePropagation();
            return;
        }

        form.setAttribute('data-expw-submitting', SUBMITTING);
        lockButton(findSubmitButton(form, event.submitter));
    }

    function handleClick(event) {
        var button = event.target && event.target.closest ? event.target.closest(FORM_SELECTOR + ' ' + BUTTON_SELECTOR) : null;
        var form;

        if (!button) {
            return;
        }

        form = button.form;

        if (!form) {
            return;
        }

        if (form.getAttribute('data-expw-submitting') === SUBMITTING) {
            event.preventDefault();
            event.stopImmediatePropagation();
            return;
        }

        if (!formIsValid(form)) {
            resetForm(form);
            return;
        }

        event.preventDefault();
        event.stopImmediatePropagation();

        form.setAttribute('data-expw-submitting', SUBMITTING);
        lockButton(button);

        window.setTimeout(function () {
            if (typeof form.requestSubmit === 'function') {
                form.setAttribute('data-expw-synthetic-submit', SYNTHETIC_SUBMIT);
                form.requestSubmit();
                return;
            }

            form.submit();
        }, 0);
    }

    function bind() {
        document.addEventListener('click', handleClick, true);
        document.addEventListener('submit', handleSubmit, true);

        window.addEventListener('pageshow', function (event) {
            if (!event.persisted) {
                return;
            }

            Array.prototype.forEach.call(document.querySelectorAll(FORM_SELECTOR), resetForm);
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', bind);
        return;
    }

    bind();
}());

(function () {
    'use strict';

    function normalize(value) {
        return String(value || '').trim().replace(/\s+/g, ' ').toUpperCase();
    }

    function initForm(form) {
        if (!form || form.dataset.aacpsConfirmReady === '1') {
            return;
        }

        var input = form.querySelector('input[name="confirmation_phrase"]');
        var button = form.querySelector('button[type="submit"]');
        var requiredPhrase = normalize(form.getAttribute('data-required-phrase'));
        var serverBlocked = form.getAttribute('data-server-blocked') === '1';

        if (!input || !button || !requiredPhrase) {
            return;
        }

        form.dataset.aacpsConfirmReady = '1';

        function updateState() {
            var matches = normalize(input.value) === requiredPhrase;
            button.disabled = serverBlocked || !matches;
            button.setAttribute('aria-disabled', button.disabled ? 'true' : 'false');
        }

        input.addEventListener('input', updateState);
        input.addEventListener('change', updateState);
        input.addEventListener('paste', function () {
            window.setTimeout(updateState, 0);
        });

        form.addEventListener('submit', function (event) {
            // Client-side guard is intentionally duplicated by the existing
            // server-side phrase and safety-lock checks.
            if (serverBlocked || normalize(input.value) !== requiredPhrase) {
                event.preventDefault();
                updateState();
                input.focus();
            }
        });

        updateState();
    }

    function init() {
        document.querySelectorAll('.aacps-confirm-form[data-required-phrase]').forEach(initForm);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();

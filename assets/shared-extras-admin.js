(function () {
    'use strict';

    document.addEventListener('DOMContentLoaded', function () {
        var root = document.getElementById('aacps-shared-extra-pools');
        var add = document.getElementById('aacps-add-shared-extra');
        var template = document.getElementById('aacps-shared-extra-template');
        if (!root || !add || !template) {
            return;
        }

        var nextIndex = root.querySelectorAll('.aacps-shared-extra-pool').length;

        add.addEventListener('click', function () {
            var html = template.innerHTML.replace(/__INDEX__/g, String(nextIndex++));
            var wrapper = document.createElement('div');
            wrapper.innerHTML = html.trim();
            if (wrapper.firstElementChild) {
                root.appendChild(wrapper.firstElementChild);
            }
        });

        root.addEventListener('click', function (event) {
            var button = event.target.closest('.aacps-remove-shared-extra');
            if (!button) {
                return;
            }
            event.preventDefault();
            var pool = button.closest('.aacps-shared-extra-pool');
            if (pool) {
                pool.remove();
            }
        });

        root.addEventListener('input', function (event) {
            if (!event.target.matches('input[name$="[name]"]')) {
                return;
            }
            var pool = event.target.closest('.aacps-shared-extra-pool');
            var title = pool ? pool.querySelector('.aacps-shared-extra-title') : null;
            if (title) {
                title.textContent = event.target.value || 'New Shared Extra';
            }
        });
    });
})();

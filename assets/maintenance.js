(function () {
    'use strict';

    function pad(value) {
        return String(Math.max(0, value)).padStart(2, '0');
    }

    function updateCountdown(node) {
        var end = Number(node.getAttribute('data-end') || 0) * 1000;
        if (!end) {
            return false;
        }

        var remaining = Math.max(0, end - Date.now());
        var totalSeconds = Math.floor(remaining / 1000);
        var values = {
            days: Math.floor(totalSeconds / 86400),
            hours: Math.floor((totalSeconds % 86400) / 3600),
            minutes: Math.floor((totalSeconds % 3600) / 60),
            seconds: totalSeconds % 60
        };

        Object.keys(values).forEach(function (part) {
            var target = node.querySelector('[data-part="' + part + '"]');
            if (target) {
                target.textContent = pad(values[part]);
            }
        });

        if (remaining <= 0 && node.getAttribute('data-auto-restore') === '1' && node.getAttribute('data-reloading') !== '1') {
            node.setAttribute('data-reloading', '1');
            window.setTimeout(function () {
                window.location.reload();
            }, 1500);
        }

        return remaining > 0;
    }

    function init() {
        var nodes = Array.prototype.slice.call(document.querySelectorAll('.aacps-maintenance-countdown'));
        if (!nodes.length) {
            return;
        }

        nodes.forEach(updateCountdown);
        window.setInterval(function () {
            nodes.forEach(updateCountdown);
        }, 1000);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
}());

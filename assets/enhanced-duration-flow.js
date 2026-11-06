(function () {
    'use strict';

    if (!window.AACPS_SHARED_EXTRAS || !AACPS_SHARED_EXTRAS.enhancedDurationFlow || !AACPS_SHARED_EXTRAS.dateFirst) {
        return;
    }

    var state = {
        observer: null,
        rootWaitObserver: null,
        rootWaitTimer: 0,
        observedRoot: null,
        applyTimer: null,
        durationConfirmed: false,
        durationMenuOpen: false,
        gatedNodes: [],
        lastDurationMinutes: 0,
        suppressNativeDateScrollUntil: 0,
        fastScrollFrame: 0,
        fastScrollTimer: 0,
        fastScrollToken: 0,
        lastObservedStep: ''
    };

    function isVisible(el) {
        if (!el || !el.getClientRects) {
            return false;
        }
        var style = window.getComputedStyle(el);
        return style.display !== 'none' && style.visibility !== 'hidden' && el.getClientRects().length > 0;
    }

    function normalizedText(value) {
        return String(value || '').replace(/\s+/g, ' ').trim();
    }



    function visibleExactElements(label) {
        var wanted = normalizedText(label);
        var root = ameliaContainer() || document;
        var nodes = root.querySelectorAll('button,a,[role="button"],li,div,span,p,h1,h2,h3,h4,h5,strong');
        var result = [];
        for (var i = 0; i < nodes.length; i++) {
            if (!isVisible(nodes[i])) {
                continue;
            }
            if (normalizedText(nodes[i].textContent) === wanted) {
                result.push(nodes[i]);
            }
        }
        return result;
    }

    function countStepLabels(root) {
        if (!root) {
            return 0;
        }
        var wanted = {
            'Court Selection': 'court',
            'Extras': 'extras',
            'Date & Time': 'date',
            'Date and Time': 'date',
            'Your Information': 'info',
            'Payments': 'payment'
        };
        var seen = {};
        var matches = root.querySelectorAll('button,a,[role="button"],li,div,span,p,h1,h2,h3,h4,h5,strong');
        for (var i = 0; i < matches.length; i++) {
            if (!isVisible(matches[i])) {
                continue;
            }
            var key = wanted[normalizedText(matches[i].textContent)];
            if (key) {
                seen[key] = true;
            }
        }
        return Object.keys(seen).length;
    }

    function findSidebarRoot() {
        var extras = visibleExactElements('Extras');
        var best = null;
        var bestArea = Infinity;
        extras.forEach(function (el) {
            var node = el;
            for (var depth = 0; depth < 10 && node && node !== document.body; depth++) {
                if (isVisible(node) && countStepLabels(node) >= 4) {
                    var rect = node.getBoundingClientRect();
                    var area = Math.max(1, rect.width) * Math.max(1, rect.height);
                    if (area < bestArea) {
                        best = node;
                        bestArea = area;
                    }
                }
                node = node.parentElement;
            }
        });
        return best;
    }

    function activeStepName() {
        // Amelia 9.9 exposes the current step in one heading node. Use that fast
        // signal before the legacy sidebar scan; repeated full-DOM visibility checks
        // were the main cost behind the duration setTimeout warnings.
        var root = ameliaContainer() || document;
        var heading = root.querySelector ? root.querySelector('.am-fs__main-heading-inner-title') : null;
        if (heading) {
            var headingText = normalizedText(heading.textContent || '').toLowerCase();
            if (headingText === 'court selection') { return 'court'; }
            if (headingText === 'date & time' || headingText === 'date and time') { return 'date'; }
            if (headingText === 'extras') { return 'extras'; }
            if (headingText === 'your information') { return 'info'; }
            if (headingText === 'payments' || headingText === 'payment') { return 'payment'; }
        }

        var sidebar = findSidebarRoot();
        var checks = [
            {labels: ['Court Selection'], name: 'court'},
            {labels: ['Extras'], name: 'extras'},
            {labels: ['Date & Time', 'Date and Time'], name: 'date'},
            {labels: ['Your Information'], name: 'info'},
            {labels: ['Payments', 'Payment'], name: 'payment'}
        ];
        for (var c = 0; c < checks.length; c++) {
            for (var l = 0; l < checks[c].labels.length; l++) {
                var matches = visibleExactElements(checks[c].labels[l]);
                for (var i = 0; i < matches.length; i++) {
                    if (!sidebar || !sidebar.contains(matches[i])) {
                        return checks[c].name;
                    }
                }
            }
        }
        return '';
    }



    function ameliaContainer() {
        return document.querySelector('.amelia-v2-booking #amelia-container') || document.querySelector('#amelia-container');
    }

    function dateCellTarget(target) {
        if (!target || !target.closest) {
            return null;
        }
        var calendar = calendarRoot();
        if (!calendar || !calendar.contains(target)) {
            return null;
        }
        var cell = target.closest('[data-date], .fc-daygrid-day, .fc-daygrid-day-number');
        if (!cell || !calendar.contains(cell)) {
            return null;
        }
        var text = normalizedText(target.innerText || target.textContent || cell.innerText || cell.textContent || '');
        return /(^|\s)\d{1,2}(\s|$)/.test(text) ? cell : null;
    }

    function beginNativeDateScrollSuppression() {
        // Amelia 9.8 performs a delayed smooth scroll toward its time-slot area
        // after a calendar date is chosen. If the customer starts scrolling
        // immediately, that native animation can pull the panel back and then
        // slowly move it again. Suppress only that short-lived programmatic
        // smooth-scroll window; normal/manual scrolling remains untouched.
        state.suppressNativeDateScrollUntil = Date.now() + 1200;
    }

    function shouldSuppressAmeliaSmoothScroll(target, args) {
        if (Date.now() >= state.suppressNativeDateScrollUntil || activeStepName() !== 'date') {
            return false;
        }
        var container = ameliaContainer();
        if (!container) {
            return false;
        }
        var inside = target === window || target === document || target === document.documentElement || target === document.body;
        if (!inside && target && target.nodeType === 1) {
            inside = container.contains(target) || target.contains(container);
        }
        if (!inside) {
            return false;
        }
        var first = args && args.length ? args[0] : null;
        if (first && typeof first === 'object' && first.behavior && String(first.behavior).toLowerCase() !== 'smooth') {
            return false;
        }
        // Amelia's delayed scroll is smooth in 9.8. Block the call entirely so
        // it cannot fight a user's fast manual scroll after picking a date.
        return true;
    }

    function installNativeDateScrollGuard() {
        if (window.__aacpsV2NativeDateScrollGuardInstalled) {
            return;
        }
        window.__aacpsV2NativeDateScrollGuardInstalled = true;

        if (window.Element && Element.prototype && Element.prototype.scrollIntoView) {
            var originalScrollIntoView = Element.prototype.scrollIntoView;
            Element.prototype.scrollIntoView = function () {
                if (shouldSuppressAmeliaSmoothScroll(this, arguments)) {
                    return;
                }
                return originalScrollIntoView.apply(this, arguments);
            };
        }

        if (window.Element && Element.prototype && Element.prototype.scrollTo) {
            var originalElementScrollTo = Element.prototype.scrollTo;
            Element.prototype.scrollTo = function () {
                if (shouldSuppressAmeliaSmoothScroll(this, arguments)) {
                    return;
                }
                return originalElementScrollTo.apply(this, arguments);
            };
        }

        if (window.scrollTo) {
            var originalWindowScrollTo = window.scrollTo;
            window.scrollTo = function () {
                if (shouldSuppressAmeliaSmoothScroll(window, arguments)) {
                    return;
                }
                return originalWindowScrollTo.apply(window, arguments);
            };
        }
    }

    function cancelFastTimeScroll() {
        state.fastScrollToken++;
        if (state.fastScrollTimer) {
            window.clearTimeout(state.fastScrollTimer);
            state.fastScrollTimer = 0;
        }
        if (state.fastScrollFrame) {
            window.cancelAnimationFrame(state.fastScrollFrame);
            state.fastScrollFrame = 0;
        }
    }

    function firstVisibleTimeSlot() {
        var root = ameliaContainer() || document;
        var buttons = root.querySelectorAll('button,[role="button"]');
        for (var i = 0; i < buttons.length; i++) {
            if (isTimeSlotButton(buttons[i])) {
                return buttons[i];
            }
        }
        return null;
    }

    function scrollParentFor(target) {
        var container = ameliaContainer();
        var node = target ? target.parentElement : null;
        while (node && node !== document.body && node !== document.documentElement) {
            var style = window.getComputedStyle(node);
            var overflowY = style.overflowY || style.overflow;
            if ((overflowY === 'auto' || overflowY === 'scroll') && node.scrollHeight > node.clientHeight + 12) {
                return node;
            }
            if (container && node === container) {
                break;
            }
            node = node.parentElement;
        }
        if (container && container.scrollHeight > container.clientHeight + 12) {
            return container;
        }
        return document.scrollingElement || document.documentElement;
    }

    function fastEaseOut(t) {
        return 1 - Math.pow(1 - t, 3);
    }

    function animateScrollTop(scroller, targetTop, duration, token) {
        var startTop = scroller.scrollTop || 0;
        var distance = targetTop - startTop;
        if (Math.abs(distance) < 3) {
            scroller.scrollTop = targetTop;
            return;
        }
        var started = performance.now();
        function frame(now) {
            if (token !== state.fastScrollToken || activeStepName() !== 'date') {
                state.fastScrollFrame = 0;
                return;
            }
            var progress = Math.min(1, (now - started) / duration);
            scroller.scrollTop = startTop + (distance * fastEaseOut(progress));
            if (progress < 1) {
                state.fastScrollFrame = window.requestAnimationFrame(frame);
            } else {
                state.fastScrollFrame = 0;
            }
        }
        state.fastScrollFrame = window.requestAnimationFrame(frame);
    }

    function runFastTimeScroll(attempt, token) {
        if (token !== state.fastScrollToken || activeStepName() !== 'date' || !state.durationConfirmed) {
            return;
        }
        var slot = firstVisibleTimeSlot();
        if (!slot) {
            if (attempt < 12) {
                state.fastScrollTimer = window.setTimeout(function () {
                    state.fastScrollTimer = 0;
                    runFastTimeScroll(attempt + 1, token);
                }, 35);
            }
            return;
        }
        var scroller = scrollParentFor(slot);
        if (!scroller) {
            return;
        }
        var slotRect = slot.getBoundingClientRect();
        var scrollRect = (scroller === document.scrollingElement || scroller === document.documentElement || scroller === document.body)
            ? {top: 0}
            : scroller.getBoundingClientRect();
        var currentTop = scroller.scrollTop || 0;
        var targetTop = currentTop + (slotRect.top - scrollRect.top) - 18;
        var maxTop = Math.max(0, scroller.scrollHeight - scroller.clientHeight);
        targetTop = Math.max(0, Math.min(maxTop, targetTop));
        animateScrollTop(scroller, targetTop, 180, token);
    }

    function scheduleFastTimeScroll() {
        cancelFastTimeScroll();
        var token = state.fastScrollToken;
        state.fastScrollTimer = window.setTimeout(function () {
            state.fastScrollTimer = 0;
            runFastTimeScroll(0, token);
        }, 70);
    }

    function durationMinutesFromText(value) {
        var text = normalizedText(value).replace(/,/g, '.').toLowerCase();
        if (!text || text.indexOf(' - ') !== -1) {
            return 0;
        }
        var hours = 0;
        var minutes = 0;
        var hourMatch = text.match(/(\d+(?:\.\d+)?)\s*h(?:ours?|rs?)?\b/);
        var minuteMatch = text.match(/(\d+)\s*(?:m|min|mins|minute|minutes)\b/);
        if (hourMatch) {
            hours = parseFloat(hourMatch[1]) || 0;
        }
        if (minuteMatch) {
            minutes = parseInt(minuteMatch[1], 10) || 0;
        }
        return Math.max(0, Math.round((hours * 60) + minutes));
    }

    function selectDurationLabel() {
        return (window.AACPS_SHARED_EXTRAS && AACPS_SHARED_EXTRAS.durationSelectLabel) || 'Select Duration';
    }

    function durationBlock() {
        var root = ameliaContainer() || document;
        var el = root.querySelector('.am-advsc__duration');
        return el && isVisible(el) ? el : null;
    }

    function durationControl() {
        var duration = durationBlock();
        if (!duration) {
            return null;
        }
        var candidates = duration.querySelectorAll('button,[role="button"],input,[tabindex]');
        for (var i = 0; i < candidates.length; i++) {
            if (!isVisible(candidates[i])) {
                continue;
            }
            var rect = candidates[i].getBoundingClientRect();
            if (rect.width >= 120 && rect.height >= 28) {
                return candidates[i];
            }
        }
        return duration;
    }

    function calendarRoot() {
        var root = ameliaContainer() || document;
        var calendars = root.querySelectorAll('.am-advsc.fc, .am-advsc__calendar, .fc.fc-media-screen');
        for (var i = 0; i < calendars.length; i++) {
            if (isVisible(calendars[i])) {
                return calendars[i];
            }
        }
        return null;
    }

    function ensureStyles() {
        if (document.getElementById('aacps-v2-duration-gate-style')) {
            return;
        }
        var style = document.createElement('style');
        style.id = 'aacps-v2-duration-gate-style';
        style.textContent = '' +
            '.amelia-v2-booking #amelia-container .am-advsc__duration{margin-bottom:15px;}' +
            '.aacps-v2-duration-placeholder{position:absolute;left:12px;right:42px;top:1px;bottom:1px;display:flex;align-items:center;z-index:5;pointer-events:none;text-align:left;font-weight:500;}' +
            '[data-aacps-v2-duration-gated="1"]{opacity:.46!important;cursor:not-allowed!important;pointer-events:none!important;}' +
            '[data-aacps-v2-duration-gated="1"] *{cursor:not-allowed!important;pointer-events:none!important;}' +
            '.am-advsc.fc[data-aacps-v2-duration-gated="1"],.am-advsc__calendar[data-aacps-v2-duration-gated="1"],.fc.fc-media-screen[data-aacps-v2-duration-gated="1"]{filter:grayscale(.15);}';
        document.head.appendChild(style);
    }

    function clearDurationPlaceholder() {
        document.querySelectorAll('.aacps-v2-duration-placeholder').forEach(function (node) {
            node.remove();
        });
        document.querySelectorAll('[data-aacps-v2-duration-aria-old]').forEach(function (node) {
            var old = node.getAttribute('data-aacps-v2-duration-aria-old');
            if (old) {
                node.setAttribute('aria-label', old);
            } else {
                node.removeAttribute('aria-label');
            }
            node.removeAttribute('data-aacps-v2-duration-aria-old');
        });
    }

    function showDurationPlaceholder() {
        if (state.durationConfirmed) {
            clearDurationPlaceholder();
            return;
        }
        var control = durationControl();
        if (!control || !isVisible(control)) {
            return;
        }
        ensureStyles();
        if (window.getComputedStyle(control).position === 'static') {
            control.style.position = 'relative';
        }
        var placeholder = control.querySelector('.aacps-v2-duration-placeholder');
        if (!placeholder) {
            placeholder = document.createElement('span');
            placeholder.className = 'aacps-v2-duration-placeholder';
            var bg = window.getComputedStyle(control).backgroundColor;
            if (!bg || bg === 'rgba(0, 0, 0, 0)' || bg === 'transparent') {
                bg = '#fff';
            }
            placeholder.style.backgroundColor = bg;
            control.appendChild(placeholder);
        }
        placeholder.textContent = selectDurationLabel();
        if (!control.hasAttribute('data-aacps-v2-duration-aria-old')) {
            control.setAttribute('data-aacps-v2-duration-aria-old', control.getAttribute('aria-label') || '');
        }
        control.setAttribute('aria-label', selectDurationLabel());
    }

    function isTimeSlotButton(el) {
        if (!el || !isVisible(el)) {
            return false;
        }
        var text = normalizedText(el.innerText || el.textContent || '');
        return /^\d{1,2}:\d{2}\s*(?:am|pm)\s*-\s*\d{1,2}:\d{2}\s*(?:am|pm)$/i.test(text);
    }

    function visibleContinueButton() {
        var root = ameliaContainer() || document;
        var buttons = root.querySelectorAll('button,[role="button"]');
        for (var i = 0; i < buttons.length; i++) {
            if (!isVisible(buttons[i])) {
                continue;
            }
            var text = normalizedText(buttons[i].innerText || buttons[i].textContent || '').toLowerCase();
            if (text === 'continue') {
                return buttons[i];
            }
        }
        return null;
    }

    function gateNode(node) {
        if (!node || node.getAttribute('data-aacps-v2-duration-gated') === '1') {
            return;
        }
        node.setAttribute('data-aacps-v2-duration-gated', '1');
        if (!node.hasAttribute('data-aacps-v2-old-aria-disabled')) {
            node.setAttribute('data-aacps-v2-old-aria-disabled', node.getAttribute('aria-disabled') || '');
        }
        if (!node.hasAttribute('data-aacps-v2-old-inert')) {
            node.setAttribute('data-aacps-v2-old-inert', node.hasAttribute('inert') ? '1' : '0');
        }
        node.setAttribute('aria-disabled', 'true');
        node.setAttribute('inert', '');
        state.gatedNodes.push(node);
    }

    function ungateNode(node) {
        if (!node || node.getAttribute('data-aacps-v2-duration-gated') !== '1') {
            return;
        }
        var old = node.getAttribute('data-aacps-v2-old-aria-disabled');
        if (old) {
            node.setAttribute('aria-disabled', old);
        } else {
            node.removeAttribute('aria-disabled');
        }
        if (node.getAttribute('data-aacps-v2-old-inert') !== '1') {
            node.removeAttribute('inert');
        }
        node.removeAttribute('data-aacps-v2-old-inert');
        node.removeAttribute('data-aacps-v2-old-aria-disabled');
        node.removeAttribute('data-aacps-v2-duration-gated');
    }

    function clearDurationGates() {
        document.querySelectorAll('[data-aacps-v2-duration-gated="1"]').forEach(ungateNode);
        state.gatedNodes = [];
    }

    function syncExplicitDurationGate() {
        var step = activeStepName();
        if (step !== 'date') {
            clearDurationPlaceholder();
            clearDurationGates();
            return;
        }

        var duration = durationBlock();
        if (!duration) {
            clearDurationPlaceholder();
            clearDurationGates();
            return;
        }

        if (state.durationConfirmed) {
            clearDurationPlaceholder();
            clearDurationGates();
            return;
        }

        showDurationPlaceholder();

        // Keep gating idempotent. The capture-phase interaction guard already blocks
        // premature date/time-slot clicks, so there is no need to scan and mutate
        // every individual slot button after each Vue repaint. Visually gate only the
        // calendar container and Continue button, and leave already-gated nodes alone.
        var desired = [];
        var calendar = calendarRoot();
        if (calendar) { desired.push(calendar); }
        var cont = visibleContinueButton();
        if (cont) { desired.push(cont); }

        state.gatedNodes.slice().forEach(function (node) {
            if (!node || !node.isConnected || desired.indexOf(node) === -1) {
                ungateNode(node);
                var idx = state.gatedNodes.indexOf(node);
                if (idx !== -1) { state.gatedNodes.splice(idx, 1); }
            }
        });
        desired.forEach(gateNode);
    }

    function confirmExplicitDuration(minutes) {
        if (minutes <= 0) {
            return false;
        }
        state.durationConfirmed = true;
        state.durationMenuOpen = false;
        state.lastDurationMinutes = minutes;
        // Share the explicit v2 duration with the Shared Extras stock checker.
        // Once Amelia advances to Extras the native Duration control is no
        // longer in the DOM, so the stock preview must retain this value.
        window.AACPS_XTEND_SELECTED_DURATION_MINUTES = minutes;
        try {
            window.dispatchEvent(new CustomEvent('aacps:duration-confirmed', {detail: {minutes: minutes}}));
        } catch (e) {
            // CustomEvent is best-effort; the global value remains available.
        }
        clearDurationPlaceholder();
        clearDurationGates();
        window.setTimeout(scheduleApply, 0);
        window.setTimeout(scheduleApply, 100);
        window.setTimeout(scheduleApply, 260);
        return true;
    }

    function durationOptionMinutesFromTarget(target) {
        var control = durationControl();
        var node = target;
        for (var depth = 0; node && node !== document.body && depth < 7; depth++, node = node.parentElement) {
            if (control && (node === control || control.contains(node))) {
                return 0;
            }
            if (!isVisible(node)) {
                continue;
            }
            var text = normalizedText(node.innerText || node.textContent || '');
            if (!text || text.length > 120 || text.indexOf(' - ') !== -1) {
                continue;
            }
            var minutes = durationMinutesFromText(text);
            if (minutes > 0) {
                return minutes;
            }
        }
        return 0;
    }

    function scheduleApply() {
        if (window.AACPS_XTEND_PAYMENT_QUIET === true || state.applyTimer) {
            return;
        }
        // Coalesce mutation bursts into one light pass instead of continuously
        // cancelling/restarting a timer while Amelia renders the Date step.
        state.applyTimer = window.setTimeout(function () {
            state.applyTimer = null;
            syncExplicitDurationGate();
        }, 45);
    }

    document.addEventListener('click', function (event) {
        if (!event.target || !event.target.closest) {
            return;
        }

        if (activeStepName() !== 'date') {
            scheduleApply();
            return;
        }

        if (state.durationConfirmed && dateCellTarget(event.target)) {
            beginNativeDateScrollSuppression();
            scheduleFastTimeScroll();
        }

        var duration = durationBlock();
        var control = durationControl();
        if (control && (event.target === control || control.contains(event.target))) {
            state.durationMenuOpen = true;
            window.setTimeout(scheduleApply, 0);
            window.setTimeout(scheduleApply, 100);
            window.setTimeout(scheduleApply, 260);
            return;
        }

        if (state.durationMenuOpen) {
            var minutes = durationOptionMinutesFromTarget(event.target);
            if (minutes > 0) {
                // Duration may be changed after returning from Extras. Always
                // publish the newly selected value, even when a duration was
                // already confirmed earlier in this booking flow.
                confirmExplicitDuration(minutes);
                return;
            }
        }

        if (duration && duration.contains(event.target)) {
            state.durationMenuOpen = true;
        }
    }, true);

    function shouldBlockInteraction(target) {
        if (activeStepName() !== 'date' || state.durationConfirmed || !target || !target.closest) {
            return false;
        }
        if (target.closest('[data-aacps-v2-duration-gated="1"]')) {
            return true;
        }
        var calendar = calendarRoot();
        if (calendar && (target === calendar || calendar.contains(target))) {
            return true;
        }
        var node = target.closest('button,[role="button"]');
        if (node && (isTimeSlotButton(node) || node === visibleContinueButton())) {
            return true;
        }
        return false;
    }

    function focusDurationControl() {
        var control = durationControl();
        if (control && control.focus) {
            try {
                control.focus({preventScroll: true});
            } catch (e) {
                control.focus();
            }
        }
    }

    function blockPrematureInteraction(event) {
        if (!shouldBlockInteraction(event.target)) {
            return;
        }
        event.preventDefault();
        event.stopPropagation();
        if (event.stopImmediatePropagation) {
            event.stopImmediatePropagation();
        }
        focusDurationControl();
    }

    ['pointerdown', 'mousedown', 'touchstart', 'click'].forEach(function (eventName) {
        document.addEventListener(eventName, blockPrematureInteraction, true);
    });

    ['wheel', 'touchstart', 'pointerdown'].forEach(function (eventName) {
        document.addEventListener(eventName, function () {
            if (state.fastScrollFrame || state.fastScrollTimer) {
                cancelFastTimeScroll();
            }
        }, {capture: true, passive: true});
    });

    document.addEventListener('keydown', function (event) {
        if (activeStepName() !== 'date' || state.durationConfirmed || (event.key !== 'Enter' && event.key !== ' ')) {
            return;
        }
        var gated = event.target && event.target.closest ? event.target.closest('[data-aacps-v2-duration-gated="1"]') : null;
        if (gated) {
            event.preventDefault();
            event.stopPropagation();
            var control = durationControl();
            if (control && control.focus) {
                try {
                    control.focus({preventScroll: true});
                } catch (e) {
                    control.focus();
                }
            }
        }
    }, true);

    installNativeDateScrollGuard();

    function disconnectObservers() {
        if (state.observer) {
            state.observer.disconnect();
            state.observer = null;
        }
        if (state.rootWaitObserver) {
            state.rootWaitObserver.disconnect();
            state.rootWaitObserver = null;
        }
        if (state.rootWaitTimer) {
            window.clearTimeout(state.rootWaitTimer);
            state.rootWaitTimer = 0;
        }
        state.observedRoot = null;
    }

    function attachObserver() {
        var root = ameliaContainer();
        if (!root) {
            if (!state.rootWaitObserver && document.documentElement) {
                state.rootWaitObserver = new MutationObserver(function () {
                    if (ameliaContainer()) {
                        state.rootWaitObserver.disconnect();
                        state.rootWaitObserver = null;
                        attachObserver();
                    }
                });
                state.rootWaitObserver.observe(document.documentElement, {childList: true, subtree: true});
                if (!state.rootWaitTimer) {
                    state.rootWaitTimer = window.setTimeout(function () {
                        state.rootWaitTimer = 0;
                        if (!ameliaContainer() && state.rootWaitObserver) {
                            state.rootWaitObserver.disconnect();
                            state.rootWaitObserver = null;
                        }
                    }, 8000);
                }
            }
            return;
        }
        if (state.rootWaitTimer) {
            window.clearTimeout(state.rootWaitTimer);
            state.rootWaitTimer = 0;
        }
        if (state.observedRoot === root && state.observer) {
            return;
        }
        if (state.observer) {
            state.observer.disconnect();
        }
        state.observedRoot = root;
        state.observer = new MutationObserver(function () {
            if (window.AACPS_XTEND_PAYMENT_QUIET === true) {
                return;
            }
            var step = activeStepName();

            // On a stable Date step the interaction guard remains authoritative and
            // the duration/calendar containers are persistent. Re-running the gate on
            // every Vue child mutation adds no value and was the source of the 50-80ms
            // setTimeout flood. Run only when the visible step changes. Customer
            // duration clicks already call scheduleApply() directly.
            if (step === state.lastObservedStep) {
                // The heading can switch to Date a paint before Amelia inserts the
                // duration/calendar controls. Permit exactly the missing-UI follow-up
                // without returning to a mutation-driven loop.
                if (step === 'date' && !state.durationConfirmed) {
                    var dateRoot = ameliaContainer() || document;
                    var hasDuration = !!dateRoot.querySelector('.am-advsc__duration');
                    var hasLiveGate = state.gatedNodes.some(function (node) {
                        return node && node.isConnected;
                    });
                    if (hasDuration && !hasLiveGate) {
                        scheduleApply();
                    }
                }
                return;
            }
            state.lastObservedStep = step;
            scheduleApply();
        });
        // Observe only Amelia's own Vue subtree. Watching the entire document
        // during booking mount/restoration caused needless work and delayed the
        // form when returning to a page from browser history.
        state.observer.observe(root, {childList: true, subtree: true});
        state.lastObservedStep = activeStepName();
        scheduleApply();
    }

    function cleanupTransientState() {
        cancelFastTimeScroll();
        state.suppressNativeDateScrollUntil = 0;
        if (state.applyTimer) {
            window.clearTimeout(state.applyTimer);
            state.applyTimer = null;
        }
        clearDurationGates();
        clearDurationPlaceholder();
        state.lastObservedStep = '';
    }

    function initializeDurationFlow() {
        ensureStyles();
        attachObserver();
        syncExplicitDurationGate();
        scheduleApply();
    }

    initializeDurationFlow();
    document.addEventListener('DOMContentLoaded', initializeDurationFlow, {once: true});
    window.setTimeout(initializeDurationFlow, 250);
    window.setTimeout(initializeDurationFlow, 900);

    window.addEventListener('pagehide', function () {
        cleanupTransientState();
        disconnectObservers();
    });
    window.addEventListener('pageshow', function () {
        cleanupTransientState();
        initializeDurationFlow();
        window.setTimeout(scheduleApply, 80);
        window.setTimeout(scheduleApply, 300);
    });
    document.addEventListener('visibilitychange', function () {
        if (!document.hidden) {
            attachObserver();
            scheduleApply();
        }
    });
}());

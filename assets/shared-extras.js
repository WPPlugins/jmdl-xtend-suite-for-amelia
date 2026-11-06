(function () {
    'use strict';

    if (!window.AACPS_SHARED_EXTRAS || !AACPS_SHARED_EXTRAS.ajaxUrl) {
        return;
    }

    var cfg = AACPS_SHARED_EXTRAS;
    var cachedSidebar = null;
    var orderGuardTimers = [];
    var STEP_LABELS = ['court selection', 'extras', 'date & time', 'date and time', 'your information', 'payments'];
    var state = {
        infoData: null,
        stockData: null,
        sentToDate: false,
        redirectingToDate: false,
        sentBackToExtras: false,
        extrasCompleted: false,
        forwardingFromExtras: false,
        stockAppliedKey: '',
        busy: false,
        initialExtrasCleared: false,
        lastServiceKey: '',
        waitingForInfoBounce: false,
        infoBounceTimer: null,
        infoBounceAttempts: 0,
        infoSeenDuringBounce: false,
        backtrackingToExtras: false,
        nativeBackPassThrough: 0,
        nativeContinuePassThrough: 0,
        userBackNavigating: false,
        actualExtrasInitialized: false,
        latestStockResult: null,
        stockDomRetryTimer: null,
        stockClampTimers: {},
        transitionPanel: null,
        transitionOldOpacity: '',
        transitionOldPointerEvents: '',
        transitionTimer: null,
        headingTransitionTimer: null,
        selectedDurationMinutes: 0,
        activeSidebarMarkerTemplate: null,
        activeSidebarMarkerSource: '',
        activeSidebarMarkerLocked: false,
        pendingSidebarMarkerTemplate: null,
        paymentReached: false,
        extrasActiveMarkerTemplate: null,
        extrasToInfoMarkerLocked: false,
        extrasToInfoDateCompletedTemplate: null,
        extrasToInfoMarkerTimer: null,
        courtToDateMarkerLocked: false,
        courtToDateMarkerTimer: null,
        sidebarMarkerFreezeTarget: '',
        sidebarMarkerFreezeTemplates: null,
        sidebarMarkerFreezeReleaseTimer: null,
        sidebarMarkerFreezeSafetyTimer: null,
        lastDomProcessedStep: '',
        paymentFollowupScheduled: false,
        paymentQuiet: false,
        stockRequestPromise: null,
        stockRequestKey: '',
        stockResultKey: '',
        domProcessTimer: 0,
        domProcessCooldown: false,
        domFollowupNeeded: false,
        lastMutationStep: '',
        stableStepMutations: 0
    };

    function setPaymentQuietMode(enabled) {
        state.paymentQuiet = !!enabled;
        window.AACPS_XTEND_PAYMENT_QUIET = state.paymentQuiet;

        if (state.paymentQuiet) {
            // Payments can repaint its loading skeleton dozens of times per second.
            // From this point Shared Extras has no stock/date work left to do, so
            // stop our DOM maintenance completely until the customer explicitly
            // navigates Back or the booking flow is reset. This avoids a feedback
            // loop between Amelia/Vue mutations and Xtend's MutationObserver.
            orderGuardTimers.forEach(function (timer) {
                window.clearTimeout(timer);
            });
            orderGuardTimers = [];
        }
    }

    function paymentQuietActive() {
        return state.paymentQuiet || window.AACPS_XTEND_PAYMENT_QUIET === true;
    }

    function dateFirstEnabledForCurrentService() {
        if (!cfg.dateFirst) {
            return false;
        }
        var ids = Array.isArray(cfg.dateFirstServiceIds) ? cfg.dateFirstServiceIds.map(String) : [];
        // Backward compatibility: older/localized configs without a service map
        // keep the previous global behavior. New builds provide the map.
        if (!ids.length) {
            return true;
        }

        var key = String(state.lastServiceKey || '');
        if (key) {
            return ids.indexOf(key) !== -1;
        }

        // Preselected-service shortcodes (for example preselected-service forms)
        // can mount Amelia directly on Extras without firing SelectService, so
        // lastServiceKey is still empty at the exact moment Date-first must move
        // that native Extras-first screen to Date & Time. In that case use the
        // mounted step structure as a safe provisional signal: Date-first is only
        // needed when this booking flow actually contains both Date & Time and
        // Extras. As soon as Amelia later exposes a service id, the normal scoped
        // service-id check above takes over.
        var sidebar = findSidebarRoot();
        if (!sidebar) {
            return false;
        }
        return !!(findSidebarLabel('Extras') &&
            (findSidebarLabel('Date & Time') || findSidebarLabel('Date and Time')));
    }

    function restoreNativeSidebarOrder() {
        var sidebar = findSidebarRoot();
        if (!sidebar) {
            return;
        }
        sidebar.removeAttribute('data-aacps-date-first-order');
        sidebar.querySelectorAll('[data-aacps-step-order]').forEach(function (item) {
            item.style.removeProperty('order');
            item.removeAttribute('data-aacps-step-order');
        });
    }

    function normalizeText(value) {
        return String(value || '').replace(/\s+/g, ' ').trim().toLowerCase();
    }

    function isVisible(el) {
        if (!el || !el.ownerDocument || !el.getClientRects) {
            return false;
        }
        var style = window.getComputedStyle(el);
        return style.display !== 'none' && style.visibility !== 'hidden' && el.getClientRects().length > 0;
    }

    function scheduleSidebarOrderGuard() {
        if (!dateFirstEnabledForCurrentService()) {
            return;
        }

        orderGuardTimers.forEach(function (timer) {
            window.clearTimeout(timer);
        });
        orderGuardTimers = [];

        // Amelia/Vue can rebuild the sidebar more than once after Back/Continue.
        // Re-apply the visual Date -> Extras order through the full transition so
        // a later virtual-DOM paint cannot restore Amelia's native Extras -> Date.
        [0, 140].forEach(function (delay) {
            orderGuardTimers.push(window.setTimeout(function () {
                reorderSidebarSteps();
            }, delay));
        });
    }

    function postAvailability(data, mode) {
        var body = new URLSearchParams();
        body.append('action', 'aacps_shared_extra_check');
        body.append('nonce', cfg.nonce || '');
        body.append('mode', mode || 'validate');
        body.append('payload', JSON.stringify(data || {}));

        return fetch(cfg.ajaxUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'},
            body: body.toString()
        }).then(function (response) {
            return response.json();
        }).then(function (json) {
            if (!json || !json.success || !json.data) {
                return {available: true, pools: []};
            }
            return json.data;
        }).catch(function () {
            // Front-end checks are UX only. PHP validation remains authoritative.
            return {available: true, pools: []};
        });
    }

    function checkAvailability(data) {
        return postAvailability(data, 'validate');
    }

    function checkStock(data) {
        return postAvailability(data, 'stock');
    }

    function stockPayloadKey(payload) {
        try {
            return JSON.stringify(payload || {});
        } catch (e) {
            return String(payload || '');
        }
    }

    function requestStockPayload(payload) {
        if (!payload) {
            return Promise.resolve(null);
        }
        var key = stockPayloadKey(payload);
        if (!key) {
            return Promise.resolve(null);
        }

        // Reuse an in-flight request for the exact same slot instead of firing
        // several identical admin-ajax calls while Amelia/Vue repaints Extras.
        if (state.stockRequestKey === key && state.stockRequestPromise) {
            return state.stockRequestPromise;
        }
        if (state.stockResultKey === key && state.latestStockResult) {
            return Promise.resolve(state.latestStockResult);
        }

        state.stockRequestKey = key;
        state.stockAppliedKey = '';
        var promise = checkStock(payload).then(function (result) {
            // Ignore an older response if the customer changed the selected slot
            // or duration while this request was in flight.
            if (state.stockRequestKey !== key) {
                return result;
            }
            state.stockRequestPromise = null;
            if (!result || !Array.isArray(result.pools) ||
                (sharedPoolConfigs().length > 0 && result.pools.length === 0)) {
                state.stockRequestKey = '';
                state.stockAppliedKey = '';
                return null;
            }
            state.stockResultKey = key;
            state.latestStockResult = result;
            return result;
        }).catch(function () {
            if (state.stockRequestKey === key) {
                state.stockRequestPromise = null;
                state.stockRequestKey = '';
                state.stockAppliedKey = '';
            }
            return null;
        });
        state.stockRequestPromise = promise;
        return promise;
    }

    function prefetchStockPayload(payload) {
        if (!payload) {
            return;
        }
        requestStockPayload(payload).then(function (result) {
            if (result && activeStepName() === 'extras') {
                if (!applyStockResultToDom(result)) {
                    scheduleStockDomRetry();
                }
            }
        });
    }

    function showError(message) {
        message = message || cfg.genericError || 'Selected extras are no longer available.';
        var old = document.querySelector('.aacps-shared-extra-frontend-error');
        if (old) {
            old.remove();
        }
        var box = document.createElement('div');
        box.className = 'aacps-shared-extra-frontend-error';
        box.setAttribute('role', 'alert');
        box.textContent = message;
        box.style.cssText = 'position:fixed;left:50%;top:24px;transform:translateX(-50%);z-index:999999;max-width:620px;background:#fff3f3;border:1px solid #d63638;color:#1d2327;padding:14px 18px;border-radius:8px;box-shadow:0 4px 18px rgba(0,0,0,.18);font-size:14px;line-height:1.45;';
        document.body.appendChild(box);
        window.setTimeout(function () {
            if (box && box.parentNode) {
                box.parentNode.removeChild(box);
            }
        }, 7000);
    }

    function chainAmeliaHook(name, callback) {
        window.ameliaActions = window.ameliaActions || {};
        var current = typeof window.ameliaActions[name] === 'function' ? window.ameliaActions[name] : null;
        if (current && current.__aacpsSharedExtras) {
            return;
        }

        var wrapper = function (success, error, data) {
            if (current) {
                try {
                    current(success, error, data);
                } catch (e) {
                    if (window.console && console.error) {
                        console.error('Existing Amelia ' + name + ' hook failed:', e);
                    }
                }
            }
            try {
                callback(success, error, data);
            } catch (e2) {
                if (window.console && console.error) {
                    console.error('Xtend Suite ' + name + ' hook failed:', e2);
                }
            }
        };
        wrapper.__aacpsSharedExtras = true;
        window.ameliaActions[name] = wrapper;
    }

    function installBeforeBookingHook() {
        window.ameliaActions = window.ameliaActions || {};
        var current = typeof window.ameliaActions.beforeBooking === 'function' ? window.ameliaActions.beforeBooking : null;
        if (current && current.__aacpsSharedExtrasBeforeBooking) {
            return;
        }

        var wrapper = function (success, error, data) {
            var continueWithXtend = function () {
                checkAvailability(data).then(function (result) {
                    if (result && result.available === false) {
                        showError(result.message);
                        if (typeof error === 'function') {
                            error();
                        }
                        return;
                    }
                    if (typeof success === 'function') {
                        success();
                    }
                });
            };

            if (current) {
                try {
                    current(continueWithXtend, error, data);
                } catch (e) {
                    if (window.console && console.error) {
                        console.error('Existing Amelia beforeBooking hook failed:', e);
                    }
                    if (typeof error === 'function') {
                        error();
                    }
                }
                return;
            }
            continueWithXtend();
        };
        wrapper.__aacpsSharedExtrasBeforeBooking = true;
        wrapper.__aacpsSharedExtras = true;
        window.ameliaActions.beforeBooking = wrapper;
    }

    function serviceKey(data) {
        try {
            if (data && data.service && data.service.id) {
                return String(data.service.id);
            }
            if (data && data.serviceId) {
                return String(data.serviceId);
            }
            if (data && data.service_id) {
                return String(data.service_id);
            }
            if (data && data.booking && data.booking.serviceId) {
                return String(data.booking.serviceId);
            }
        } catch (e) {
            // Keep the current flow state when Amelia emits a partial payload.
        }
        return '';
    }

    function normalizePayloadDateTime(value) {
        value = String(value || '').trim().replace('T', ' ');
        value = value.replace(/([+-]\d{2}:?\d{2}|Z)$/i, '').trim();
        var match = value.match(/^(\d{4})-(\d{2})-(\d{2})\s+(\d{2}):(\d{2})(?::(\d{2}))?/);
        if (!match) {
            return '';
        }
        return match[1] + '-' + match[2] + '-' + match[3] + ' ' + match[4] + ':' + match[5] + ':' + (match[6] || '00');
    }

    function pseudoTimestamp(value) {
        var normalized = normalizePayloadDateTime(value);
        var match = normalized.match(/^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2}):(\d{2})$/);
        if (!match) {
            return NaN;
        }
        return Date.UTC(
            parseInt(match[1], 10), parseInt(match[2], 10) - 1, parseInt(match[3], 10),
            parseInt(match[4], 10), parseInt(match[5], 10), parseInt(match[6], 10)
        );
    }

    function addMinutesToLocalDateTime(value, minutes) {
        var stamp = pseudoTimestamp(value);
        if (!isFinite(stamp)) {
            return '';
        }
        var date = new Date(stamp + (Math.max(0, parseInt(minutes, 10) || 0) * 60000));
        var pad = function (number) { return String(number).padStart(2, '0'); };
        return date.getUTCFullYear() + '-' + pad(date.getUTCMonth() + 1) + '-' + pad(date.getUTCDate()) + ' ' +
            pad(date.getUTCHours()) + ':' + pad(date.getUTCMinutes()) + ':' + pad(date.getUTCSeconds());
    }

    function findPayloadTimeWindow(data) {
        var found = {start: '', end: ''};
        var seen = [];
        var walk = function (node, depth) {
            if (found.start && found.end) {
                return;
            }
            if (!node || typeof node !== 'object' || depth > 8) {
                return;
            }
            if (seen.indexOf(node) !== -1) {
                return;
            }
            seen.push(node);
            var start = normalizePayloadDateTime(node.bookingStart || node.booking_start || '');
            var end = normalizePayloadDateTime(node.bookingEnd || node.booking_end || '');
            if (start && !found.start) {
                found.start = start;
                found.end = end;
            } else if (start && end && !found.end) {
                found.start = start;
                found.end = end;
            }
            Object.keys(node).some(function (key) {
                var value = node[key];
                if (value && typeof value === 'object') {
                    walk(value, depth + 1);
                }
                return found.start && found.end;
            });
        };
        walk(data, 0);
        return found;
    }

    function selectedSidebarLocalStart() {
        var sidebar = findSidebarRoot();
        if (!sidebar) {
            return '';
        }
        var label = findSidebarLabel('Date & Time') || findSidebarLabel('Date and Time');
        var item = stepItemForLabel(label, sidebar);
        if (!item) {
            return '';
        }
        var text = String(item.innerText || item.textContent || '').replace(/\s+/g, ' ').trim();
        var months = {
            january: 1, february: 2, march: 3, april: 4, may: 5, june: 6,
            july: 7, august: 8, september: 9, october: 10, november: 11, december: 12
        };
        var match = text.match(/(January|February|March|April|May|June|July|August|September|October|November|December)\s+(\d{1,2}),\s*(\d{4})\s*(?:-|\|)\s*(\d{1,2})(?::(\d{2}))?\s*(AM|PM)/i);
        if (!match) {
            return '';
        }
        var month = months[match[1].toLowerCase()];
        var day = parseInt(match[2], 10);
        var year = parseInt(match[3], 10);
        var hour = parseInt(match[4], 10) % 12;
        var minute = match[5] ? parseInt(match[5], 10) : 0;
        if (String(match[6]).toUpperCase() === 'PM') {
            hour += 12;
        }
        var pad = function (number) { return String(number).padStart(2, '0'); };
        return year + '-' + pad(month) + '-' + pad(day) + ' ' + pad(hour) + ':' + pad(minute) + ':00';
    }

    function compactSidebarTime(hour24, minute) {
        hour24 = parseInt(hour24, 10) || 0;
        minute = parseInt(minute, 10) || 0;
        var suffix = hour24 >= 12 ? 'PM' : 'AM';
        var hour12 = hour24 % 12;
        if (!hour12) {
            hour12 = 12;
        }
        return String(hour12) + (minute ? ':' + String(minute).padStart(2, '0') : '') + ' ' + suffix;
    }

    function formatSidebarDateTimeRange(start, durationMinutes) {
        var normalized = normalizePayloadDateTime(start);
        var match = normalized.match(/^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2}):(\d{2})$/);
        durationMinutes = Math.max(0, parseInt(durationMinutes, 10) || 0);
        if (!match || durationMinutes <= 0) {
            return '';
        }
        var monthNames = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
        var end = addMinutesToLocalDateTime(normalized, durationMinutes);
        var endMatch = end.match(/^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2}):(\d{2})$/);
        if (!endMatch) {
            return '';
        }
        var dateText = monthNames[parseInt(match[2], 10) - 1] + ' ' + parseInt(match[3], 10) + ', ' + match[1];
        return dateText + ' | ' + compactSidebarTime(match[4], match[5]) + ' - ' + compactSidebarTime(endMatch[4], endMatch[5]);
    }

    function sidebarDateTextNode(item) {
        if (!item || !document.createTreeWalker) {
            return null;
        }
        var walker = document.createTreeWalker(item, NodeFilter.SHOW_TEXT, null);
        var node;
        var pattern = /(January|February|March|April|May|June|July|August|September|October|November|December)\s+\d{1,2},\s*\d{4}\s*(?:-|\|)\s*\d{1,2}(?::\d{2})?\s*(?:AM|PM)/i;
        while ((node = walker.nextNode())) {
            if (pattern.test(String(node.nodeValue || '').replace(/\s+/g, ' ').trim())) {
                return node;
            }
        }
        return null;
    }

    function updateSidebarDateTimeRange() {
        if (!dateFirstEnabledForCurrentService()) {
            return;
        }
        var sidebar = findSidebarRoot();
        if (!sidebar) {
            return;
        }
        var label = findSidebarLabel('Date & Time') || findSidebarLabel('Date and Time');
        var item = stepItemForLabel(label, sidebar);
        if (!item) {
            return;
        }
        var start = selectedSidebarLocalStart();
        var durationMinutes = selectedDurationMinutes();
        var formatted = formatSidebarDateTimeRange(start, durationMinutes);
        if (!formatted) {
            return;
        }
        var textNode = sidebarDateTextNode(item);
        if (!textNode) {
            return;
        }
        var current = String(textNode.nodeValue || '').replace(/\s+/g, ' ').trim();
        if (current !== formatted) {
            textNode.nodeValue = formatted;
        }
    }

    function durationMinutesFromText(value) {
        var text = String(value || '').replace(/,/g, '.').toLowerCase();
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

    function findDurationControl() {
        if (activeStepName() !== 'date') {
            return null;
        }
        var sidebar = findSidebarRoot();
        var root = getFormRoot();
        var candidates = root.querySelectorAll('button,[role="button"]');
        var best = null;
        var bestWidth = 0;
        for (var i = 0; i < candidates.length; i++) {
            var el = candidates[i];
            if (!isVisible(el) || (sidebar && sidebar.contains(el))) {
                continue;
            }
            var text = String(el.innerText || el.textContent || '').trim();
            if (text.indexOf(' - ') !== -1 || durationMinutesFromText(text) <= 0) {
                continue;
            }
            var rect = el.getBoundingClientRect();
            if (rect.width < 140 || rect.height < 30 || rect.height > 100) {
                continue;
            }
            if (rect.width > bestWidth) {
                best = el;
                bestWidth = rect.width;
            }
        }
        return best;
    }

    function selectedDurationMinutes() {
        var control = findDurationControl();
        var visible = control ? durationMinutesFromText(control.innerText || control.textContent || '') : 0;
        if (visible > 0) {
            state.selectedDurationMinutes = visible;
            return visible;
        }
        var shared = parseInt(window.AACPS_XTEND_SELECTED_DURATION_MINUTES || 0, 10) || 0;
        if (shared > 0) {
            state.selectedDurationMinutes = shared;
            return shared;
        }
        return Math.max(0, parseInt(state.selectedDurationMinutes, 10) || 0);
    }

    window.addEventListener('aacps:duration-confirmed', function (event) {
        var minutes = event && event.detail ? parseInt(event.detail.minutes, 10) || 0 : 0;
        if (minutes > 0) {
            // A customer can go Back from Extras, change Duration, then return
            // to Extras. Invalidate every stock cache tied to the previous
            // interval so availability is fetched again for the new window.
            state.selectedDurationMinutes = minutes;
            state.stockAppliedKey = '';
            state.latestStockResult = null;
            window.AACPS_XTEND_SELECTED_DURATION_MINUTES = minutes;
            window.setTimeout(updateSidebarDateTimeRange, 0);
            window.setTimeout(updateSidebarDateTimeRange, 80);
            if (activeStepName() === 'extras') {
                window.setTimeout(function () { applyStockForSelectedTime(true); }, 0);
            }
        }
    });



    function buildStockPayload(data) {
        var times = findPayloadTimeWindow(data || {});
        var localStart = selectedSidebarLocalStart();
        var start = localStart || times.start;
        if (!start) {
            return data || null;
        }

        // Prefer the duration the customer explicitly selected in the visible
        // Date & Time step. Amelia's InitInfoStep payload can still contain the
        // previous/default duration while Vue is transitioning between steps.
        var durationMinutes = selectedDurationMinutes();
        var originalStart = pseudoTimestamp(times.start);
        var originalEnd = pseudoTimestamp(times.end);
        if (durationMinutes <= 0 && isFinite(originalStart) && isFinite(originalEnd) && originalEnd > originalStart) {
            durationMinutes = Math.round((originalEnd - originalStart) / 60000);
        }

        var payload = {
            bookingStart: start,
            serviceId: parseInt(state.lastServiceKey, 10) || 0,
            // selectedSidebarLocalStart() is customer-visible wall-clock time.
            // Mark it so the PHP stock endpoint can convert it to Amelia's UTC
            // database time before calculating overlaps.
            aacpsWallTime: 1,
            aacpsTimeZone: cfg.siteTimeZone || ''
        };
        if (durationMinutes > 0) {
            payload.bookingEnd = addMinutesToLocalDateTime(start, durationMinutes);
        } else if (times.end && !localStart) {
            payload.bookingEnd = times.end;
        }
        return payload;
    }

    function resetDateFirstFlow(key, preserveMarkerHistory) {
        var preservedActiveMarker = preserveMarkerHistory && state.activeSidebarMarkerTemplate ? state.activeSidebarMarkerTemplate.cloneNode(true) : null;
        var preservedExtrasActiveMarker = preserveMarkerHistory && state.extrasActiveMarkerTemplate ? state.extrasActiveMarkerTemplate.cloneNode(true) : null;
        var preservedPendingMarker = preserveMarkerHistory && state.pendingSidebarMarkerTemplate ? state.pendingSidebarMarkerTemplate.cloneNode(true) : null;
        var preservedPaymentReached = preserveMarkerHistory && state.paymentReached;

        state.infoData = null;
        state.stockData = null;
        state.sentToDate = false;
        state.redirectingToDate = false;
        state.sentBackToExtras = false;
        state.extrasCompleted = false;
        state.forwardingFromExtras = false;
        state.stockAppliedKey = '';
        state.stockRequestPromise = null;
        state.stockRequestKey = '';
        state.stockResultKey = '';
        state.busy = false;
        state.initialExtrasCleared = false;
        state.lastServiceKey = key || '';
        state.waitingForInfoBounce = false;
        if (state.infoBounceTimer) {
            window.clearTimeout(state.infoBounceTimer);
            state.infoBounceTimer = null;
        }
        state.infoBounceAttempts = 0;
        state.infoSeenDuringBounce = false;
        state.backtrackingToExtras = false;
        state.nativeBackPassThrough = 0;
        state.nativeContinuePassThrough = 0;
        state.userBackNavigating = false;
        setPaymentQuietMode(false);
        state.actualExtrasInitialized = false;
        state.latestStockResult = null;
        state.selectedDurationMinutes = 0;
        state.activeSidebarMarkerTemplate = preservedActiveMarker;
        state.activeSidebarMarkerSource = preservedActiveMarker ? 'preserved' : '';
        state.activeSidebarMarkerLocked = false;
        state.pendingSidebarMarkerTemplate = preservedPendingMarker;
        state.paymentReached = !!preservedPaymentReached;
        state.extrasActiveMarkerTemplate = preservedExtrasActiveMarker;
        state.extrasToInfoMarkerLocked = false;
        state.extrasToInfoDateCompletedTemplate = null;
        if (state.extrasToInfoMarkerTimer) {
            window.clearTimeout(state.extrasToInfoMarkerTimer);
            state.extrasToInfoMarkerTimer = null;
        }
        state.courtToDateMarkerLocked = false;
        if (state.courtToDateMarkerTimer) {
            window.clearTimeout(state.courtToDateMarkerTimer);
            state.courtToDateMarkerTimer = null;
        }
        endSidebarMarkerFreeze(true);
        window.AACPS_XTEND_SELECTED_DURATION_MINUTES = 0;
        if (state.stockDomRetryTimer) {
            window.clearTimeout(state.stockDomRetryTimer);
            state.stockDomRetryTimer = null;
        }
    }

    function installServiceHook() {
        chainAmeliaHook('SelectService', function (success, error, data) {
            patchConfiguredMaxima(data);
            var key = serviceKey(data);

            // Capture the selected service before deciding whether Date-first is
            // applicable. Shared Extras is configured only for linked services
            // (for example linked resource-selection forms). Unrelated services without the configured workflow must stay on Amelia's native step order.
            if (key && key !== state.lastServiceKey) {
                resetDateFirstFlow(key);
            } else if (!state.lastServiceKey && key) {
                state.lastServiceKey = key;
            }

            if (!dateFirstEnabledForCurrentService()) {
                restoreNativeSidebarOrder();
                return;
            }

            window.setTimeout(processDateFirstFlow, 40);
            window.setTimeout(processDateFirstFlow, 160);
            window.setTimeout(processDateFirstFlow, 320);
        });
    }

    function scheduleInfoToExtrasBounce(data) {
        if (!dateFirstEnabledForCurrentService() || state.extrasCompleted || state.forwardingFromExtras || state.userBackNavigating) {
            return;
        }

        if (data) {
            state.infoData = data;
        }
        if (state.waitingForInfoBounce) {
            return;
        }

        beginHeadingTransitionMask();
        state.waitingForInfoBounce = true;
        state.sentBackToExtras = true;
        state.stockAppliedKey = '';
        state.backtrackingToExtras = true;

        if (state.infoBounceTimer) {
            window.clearTimeout(state.infoBounceTimer);
            state.infoBounceTimer = null;
        }

        // Let Amelia finish its native Date -> Information paint first. Then use
        // Amelia's own Back transitions twice: Information -> Date -> Extras.
        // This reaches the real Extras component and does not depend on whether a
        // completed sidebar card happens to be clickable in a given Amelia build.
        state.infoBounceTimer = window.setTimeout(function () {
            state.infoBounceTimer = null;

            if (activeStepName() === 'extras') {
                state.waitingForInfoBounce = false;
                state.backtrackingToExtras = false;
                endTransitionMask(false);
                endHeadingTransitionMask(false);
                state.stockAppliedKey = '';
                window.setTimeout(applyStockForSelectedTime, 60);
                return;
            }

            if (activeStepName() !== 'info' || !clickHeaderBackButton('Your Information')) {
                state.waitingForInfoBounce = false;
                state.backtrackingToExtras = false;
                endHeadingTransitionMask(true);
                return;
            }

            waitForStep('date', function (atDate) {
                if (!atDate || !clickHeaderBackButton('Date & Time')) {
                    state.waitingForInfoBounce = false;
                    state.backtrackingToExtras = false;
                    endHeadingTransitionMask(true);
                    return;
                }

                waitForStep('extras', function (atExtras) {
                    state.waitingForInfoBounce = false;
                    state.backtrackingToExtras = false;
                    if (atExtras) {
                        endTransitionMask(false);
                        endHeadingTransitionMask(false);
                        state.stockAppliedKey = '';
                        window.setTimeout(processDateFirstFlow, 20);
                        window.setTimeout(function () { applyStockForSelectedTime(false); }, 40);
                    } else {
                        endHeadingTransitionMask(true);
                    }
                });
            });
        }, 90);
    }

    function installInfoHook() {
        chainAmeliaHook('InitInfoStep', function (success, error, data) {
            if (!dateFirstEnabledForCurrentService()) {
                return;
            }

            // Always retain Amelia's fully resolved appointment payload. It gives
            // the stock checker the exact selected bookingStart/bookingEnd values.
            if (data) {
                state.infoData = data;
                state.stockData = buildStockPayload(data);
                // Start the shared-inventory query while Amelia is still making
                // its Date -> Information -> Extras transition. In normal use the
                // result is then ready by the time the Extras cards are visible.
                prefetchStockPayload(state.stockData);
            }

            if (state.extrasCompleted || state.forwardingFromExtras) {
                return;
            }

            // Amelia fires InitInfoStep while its Vue transition is still in
            // progress. Use a verified retry loop instead of a one-shot 0/40 ms
            // click so Date & Time always returns to Extras before Information.
            scheduleInfoToExtrasBounce(data);
        });
    }

    function getFormRoot() {
        return document.body;
    }

    function findMainPanel() {
        var sidebar = findSidebarRoot();
        var titles = ['Court Selection', 'Extras', 'Date & Time', 'Date and Time', 'Your Information', 'Payments'];
        var title = null;
        for (var i = 0; i < titles.length && !title; i++) {
            title = findMainStepTitle(titles[i]);
        }
        if (!title) {
            return null;
        }

        var continueButton = findContinueButton();
        var node = title.parentElement;
        var best = null;
        while (node && node !== document.body) {
            if ((!sidebar || !node.contains(sidebar)) && (!continueButton || node.contains(continueButton))) {
                var rect = node.getBoundingClientRect();
                if (rect.width > 320 && rect.height > 180) {
                    best = node;
                    break;
                }
            }
            node = node.parentElement;
        }
        return best || title.parentElement;
    }

    function beginHeadingTransitionMask() {
        if (!dateFirstEnabledForCurrentService()) {
            return;
        }
        var root = ameliaRoot();
        if (!root) {
            return;
        }
        root.classList.add('aacps-heading-transition');
        if (state.headingTransitionTimer) {
            window.clearTimeout(state.headingTransitionTimer);
        }
        // Safety only. Normal flows remove the class as soon as the intended
        // visible destination (Extras / Date / Information) is confirmed.
        state.headingTransitionTimer = window.setTimeout(function () {
            state.headingTransitionTimer = null;
            var liveRoot = ameliaRoot();
            if (liveRoot) {
                liveRoot.classList.remove('aacps-heading-transition');
            }
        }, 1200);
    }

    function endHeadingTransitionMask(immediate) {
        if (state.headingTransitionTimer) {
            window.clearTimeout(state.headingTransitionTimer);
            state.headingTransitionTimer = null;
        }
        var remove = function () {
            var root = ameliaRoot();
            if (root) {
                root.classList.remove('aacps-heading-transition');
            }
        };
        if (immediate) {
            remove();
            return;
        }
        window.requestAnimationFrame(function () {
            window.requestAnimationFrame(remove);
        });
    }

    function beginTransitionMask() {
        if (!dateFirstEnabledForCurrentService()) {
            return;
        }
        var panel = findMainPanel();
        if (!panel) {
            return;
        }
        if (state.transitionPanel && state.transitionPanel !== panel) {
            endTransitionMask(true);
        }
        if (!state.transitionPanel) {
            state.transitionPanel = panel;
            state.transitionOldOpacity = panel.style.opacity || '';
            state.transitionOldPointerEvents = panel.style.pointerEvents || '';
            panel.style.opacity = '0';
            panel.style.pointerEvents = 'none';
        }
        if (state.transitionTimer) {
            window.clearTimeout(state.transitionTimer);
        }
        state.transitionTimer = window.setTimeout(function () {
            endTransitionMask(true);
        }, 650);
    }

    function endTransitionMask(immediate) {
        if (state.transitionTimer) {
            window.clearTimeout(state.transitionTimer);
            state.transitionTimer = null;
        }
        var panel = state.transitionPanel;
        if (!panel) {
            return;
        }
        var restore = function () {
            if (panel && panel.isConnected) {
                panel.style.opacity = state.transitionOldOpacity;
                panel.style.pointerEvents = state.transitionOldPointerEvents;
            }
            state.transitionPanel = null;
            state.transitionOldOpacity = '';
            state.transitionOldPointerEvents = '';
        };
        if (immediate) {
            restore();
            return;
        }
        window.requestAnimationFrame(function () {
            window.requestAnimationFrame(restore);
        });
    }

    function poolExtraIds(pool) {
        var ids = pool && Array.isArray(pool.extraIds) ? pool.extraIds : [];
        return ids.map(function (id) { return parseInt(id, 10) || 0; }).filter(Boolean);
    }

    function objectLooksLikePoolExtra(obj, pool) {
        if (!obj || typeof obj !== 'object' || !pool) {
            return false;
        }
        var id = parseInt(obj.id || obj.extraId || obj.extra_id || 0, 10) || 0;
        var ids = poolExtraIds(pool);
        if (id && ids.indexOf(id) !== -1) {
            return true;
        }
        var name = normalizeText(obj.name || obj.label || obj.title || '');
        return !!name && name === normalizeText(pool.name) &&
            ('maxQuantity' in obj || 'max_quantity' in obj || 'maximumQuantity' in obj || 'price' in obj);
    }

    function patchMaxInObject(root, pool, max, depth, seen) {
        if (!root || typeof root !== 'object' || depth > 7) {
            return;
        }
        if (root.nodeType || root === window || root === document) {
            return;
        }
        seen = seen || new WeakSet();
        if (seen.has(root)) {
            return;
        }
        seen.add(root);

        if (objectLooksLikePoolExtra(root, pool)) {
            try { root.maxQuantity = max; } catch (e) {}
            if ('max_quantity' in root) { try { root.max_quantity = max; } catch (e2) {} }
            if ('maximumQuantity' in root) { try { root.maximumQuantity = max; } catch (e3) {} }
        }

        Object.keys(root).forEach(function (key) {
            if (key === 'parent' || key === '$parent' || key === 'el' || key === '$el') {
                return;
            }
            var value;
            try { value = root[key]; } catch (e) { return; }
            if (value && typeof value === 'object') {
                patchMaxInObject(value, pool, max, depth + 1, seen);
            }
        });
    }

    function patchConfiguredMaxima(data) {
        sharedPoolConfigs().forEach(function (pool) {
            var total = Math.max(1, parseInt(pool.total, 10) || 1);
            patchMaxInObject(data, pool, total, 0, new WeakSet());
        });
    }

    function patchLiveExtraMaximum(pool, max) {
        var card = findExtraCard(pool.name);
        if (!card) {
            return;
        }
        var node = card;
        for (var depth = 0; depth < 8 && node; depth++) {
            var component = node.__vueParentComponent || node.__vue__ || null;
            if (component) {
                [component.props, component.setupState, component.data, component.ctx, component.proxy].forEach(function (root) {
                    if (root && typeof root === 'object') {
                        patchMaxInObject(root, pool, max, 0, new WeakSet());
                    }
                });
            }
            node = node.parentElement;
        }
    }

    function visibleExactElements(label, root) {
        root = root || getFormRoot();
        var wanted = normalizeText(label);
        var nodes = root.querySelectorAll('button,a,[role="button"],li,div,span,p,h1,h2,h3,h4,h5,strong');
        var result = [];
        for (var i = 0; i < nodes.length; i++) {
            if (!isVisible(nodes[i])) {
                continue;
            }
            if (normalizeText(nodes[i].textContent) === wanted) {
                result.push(nodes[i]);
            }
        }
        return result;
    }

    function countStepLabels(root) {
        var count = 0;
        var unique = {};
        STEP_LABELS.forEach(function (label) {
            var canonical = label === 'date and time' ? 'date & time' : label;
            if (unique[canonical]) {
                return;
            }
            var matches = visibleExactElements(label, root);
            if (matches.length) {
                unique[canonical] = true;
                count++;
            }
        });
        return count;
    }

    function findSidebarRoot() {
        // The sidebar node is stable across Amelia step changes. Re-validating it by
        // scanning every descendant and forcing layout on every call was one of the
        // hottest paths in Date-first mode. A disconnected node means Vue replaced
        // it; otherwise the cached reference is safe to reuse.
        if (cachedSidebar && cachedSidebar.isConnected) {
            return cachedSidebar;
        }
        cachedSidebar = null;
        var extras = visibleExactElements('Extras');
        var best = null;
        var bestArea = Infinity;

        extras.forEach(function (el) {
            var node = el;
            for (var depth = 0; depth < 10 && node && node !== document.body; depth++) {
                if (isVisible(node)) {
                    var labels = countStepLabels(node);
                    if (labels >= 4) {
                        var rect = node.getBoundingClientRect();
                        var area = Math.max(1, rect.width) * Math.max(1, rect.height);
                        // The sidebar is normally the smallest visible ancestor
                        // containing most step labels. This avoids confusing the
                        // main Extras title with the navigation Extras label.
                        if (area < bestArea) {
                            best = node;
                            bestArea = area;
                        }
                    }
                }
                node = node.parentElement;
            }
        });
        cachedSidebar = best;
        return best;
    }

    function findSidebarLabel(label) {
        var sidebar = findSidebarRoot();
        if (!sidebar) {
            return null;
        }
        var matches = visibleExactElements(label, sidebar);
        return matches.length ? matches[0] : null;
    }

    function stepItemForLabel(label, sidebar) {
        if (!label || !sidebar) {
            return null;
        }
        var node = label;
        while (node && node.parentElement && node.parentElement !== sidebar) {
            var parent = node.parentElement;
            var inParent = countStepLabels(parent);
            var inGrand = parent.parentElement ? countStepLabels(parent.parentElement) : 0;
            if (inParent === 1 && inGrand >= 2) {
                return parent;
            }
            node = parent;
        }
        return label.closest('button,a,[role="button"],li') || label.parentElement || label;
    }

    function directChildUnder(container, node) {
        if (!container || !node || !container.contains(node)) {
            return null;
        }
        var current = node;
        while (current && current.parentElement && current.parentElement !== container) {
            current = current.parentElement;
        }
        return current && current.parentElement === container ? current : null;
    }

    function sharedStepPair(sidebar, extrasLabel, dateLabel) {
        var ancestor = extrasLabel ? extrasLabel.parentElement : null;
        while (ancestor && ancestor !== document.body) {
            if (ancestor.contains(dateLabel)) {
                var extrasItem = directChildUnder(ancestor, extrasLabel);
                var dateItem = directChildUnder(ancestor, dateLabel);
                if (extrasItem && dateItem && extrasItem !== dateItem) {
                    return {container: ancestor, extrasItem: extrasItem, dateItem: dateItem};
                }
            }
            if (ancestor === sidebar) {
                break;
            }
            ancestor = ancestor.parentElement;
        }
        return null;
    }

    function reorderSidebarSteps() {
        if (!dateFirstEnabledForCurrentService()) {
            return;
        }

        var sidebar = findSidebarRoot();
        if (!sidebar) {
            return;
        }

        var extrasLabel = findSidebarLabel('Extras');
        var dateLabel = findSidebarLabel('Date & Time') || findSidebarLabel('Date and Time');
        if (!extrasLabel || !dateLabel) {
            return;
        }

        // Find the smallest shared container whose direct children are the real
        // Amelia/Vue step cards. CSS order changes presentation only, so Vue's
        // active/completed state remains attached to the correct native step.
        var pair = sharedStepPair(sidebar, extrasLabel, dateLabel);
        if (!pair || !pair.container) {
            return;
        }

        var container = pair.container;
        var definitions = [
            {labels: ['Court Selection'], order: 10, name: 'court'},
            {labels: ['Date & Time', 'Date and Time'], order: 20, name: 'date'},
            {labels: ['Extras'], order: 30, name: 'extras'},
            {labels: ['Your Information'], order: 40, name: 'info'},
            {labels: ['Payments', 'Payment'], order: 50, name: 'payment'}
        ];
        var items = [];

        definitions.forEach(function (definition) {
            var label = null;
            for (var i = 0; i < definition.labels.length; i++) {
                label = findSidebarLabel(definition.labels[i]);
                if (label) {
                    break;
                }
            }
            if (!label) {
                return;
            }
            var item = directChildUnder(container, label);
            if (item) {
                items.push({item: item, order: definition.order, name: definition.name});
            }
        });

        if (items.length < 4) {
            return;
        }

        var display = window.getComputedStyle(container).display;
        if (display !== 'flex' && display !== 'inline-flex') {
            container.style.display = 'flex';
            container.style.flexDirection = 'column';
        }

        sidebar.setAttribute('data-aacps-date-first-order', '1');
        items.forEach(function (entry) {
            entry.item.setAttribute('data-aacps-step-order', entry.name);
            entry.item.style.order = String(entry.order);
        });
    }


    function findCompactStatusIndicator(item) {
        if (!item || !isVisible(item)) {
            return null;
        }

        var itemRect = item.getBoundingClientRect();
        var nodes = item.querySelectorAll('span,div,i,svg');
        var best = null;
        var bestScore = Infinity;

        for (var i = 0; i < nodes.length; i++) {
            var node = nodes[i];
            // Never treat Xtend's own overlay (or one of its descendants) as
            // Amelia's native sidebar marker. Vue can replace the native check
            // while our overlay survives, especially after Extras -> Back -> Date
            // -> Continue -> Extras. If the overlay is allowed into this search,
            // the newly painted native check can remain visible underneath it.
            if (node.closest && node.closest('.aacps-pre-extras-marker-overlay')) {
                continue;
            }
            if (!isVisible(node)) {
                continue;
            }
            var rect = node.getBoundingClientRect();
            if (rect.width < 18 || rect.height < 18 || rect.width > 48 || rect.height > 48) {
                continue;
            }
            if (Math.abs(rect.width - rect.height) > 8) {
                continue;
            }
            // Status markers live on the right side of each Amelia sidebar card.
            if (rect.right < itemRect.right - 72) {
                continue;
            }

            // Prefer the outer compact wrapper instead of the SVG/check glyph
            // itself so the full native marker can be visually replaced.
            var wrapper = node;
            var parent = node.parentElement;
            while (parent && parent !== item) {
                var parentRect = parent.getBoundingClientRect();
                if (parentRect.width > 52 || parentRect.height > 52 ||
                    parentRect.right < itemRect.right - 72) {
                    break;
                }
                wrapper = parent;
                parent = parent.parentElement;
            }

            var wrapRect = wrapper.getBoundingClientRect();
            var score = Math.abs(itemRect.right - wrapRect.right) +
                Math.abs(wrapRect.width - wrapRect.height);
            if (score < bestScore) {
                best = wrapper;
                bestScore = score;
            }
        }

        return best;
    }

    function rememberActiveSidebarMarker(step, item, force) {
        if (state.activeSidebarMarkerLocked && !force) {
            return;
        }
        if (!item || (step !== 'court' && step !== 'date' && step !== 'info' && step !== 'payment')) {
            return;
        }

        var marker = findCompactStatusIndicator(item);
        if (!marker) {
            return;
        }

        var clone = marker.cloneNode(true);
        clone.removeAttribute('id');
        clone.querySelectorAll('[id]').forEach(function (node) {
            node.removeAttribute('id');
        });
        clone.removeAttribute('data-aacps-native-status-hidden');
        clone.removeAttribute('data-aacps-old-visibility');
        clone.classList.remove('aacps-pre-extras-marker-overlay');

        state.activeSidebarMarkerTemplate = clone;
        state.activeSidebarMarkerSource = step;
    }

    function cloneSidebarMarker(marker) {
        if (!marker) {
            return null;
        }
        var clone = marker.cloneNode(true);
        clone.removeAttribute('id');
        clone.querySelectorAll('[id]').forEach(function (node) {
            node.removeAttribute('id');
        });
        clone.removeAttribute('data-aacps-native-status-hidden');
        clone.removeAttribute('data-aacps-old-visibility');
        clone.classList.remove('aacps-pre-extras-marker-overlay');
        return clone;
    }

    function rememberPendingSidebarMarker(item) {
        if (state.pendingSidebarMarkerTemplate || !item) {
            return;
        }
        var marker = visibleSidebarStatusIndicator(item) || findCompactStatusIndicator(item);
        var clone = cloneSidebarMarker(marker);
        if (clone) {
            state.pendingSidebarMarkerTemplate = clone;
        }
    }

    function applyPostPaymentBackSidebarState(step, sidebar, items) {
        if (!state.paymentReached || step === 'payment' || !sidebar || !items) {
            return false;
        }

        var activeTemplate = state.extrasActiveMarkerTemplate || state.activeSidebarMarkerTemplate;
        var pendingTemplate = state.pendingSidebarMarkerTemplate;
        if (!activeTemplate || !pendingTemplate) {
            return false;
        }

        var order = ['court', 'date', 'extras', 'info', 'payment'];
        var currentIndex = order.indexOf(step);
        if (currentIndex < 0 || !items[step]) {
            return false;
        }

        // After Payments has been reached, Amelia keeps earlier steps marked as
        // completed in its native history even when the customer navigates back.
        // Rebuild only the current/future visible markers from stable templates:
        // current = hollow ring, future = pending. Previous steps keep Amelia's
        // completed checkmarks. This works the same with or without Court Selection.
        clearPreExtrasMarkerOverride();
        maskSidebarStatusItem(items[step], activeTemplate);
        for (var i = currentIndex + 1; i < order.length; i++) {
            var futureItem = items[order[i]];
            if (futureItem) {
                maskSidebarStatusItem(futureItem, pendingTemplate);
            }
        }
        sidebar.setAttribute('data-aacps-marker-mask-mode', 'post-payment-back-' + step);
        return true;
    }

    function sidebarStepItems() {
        var sidebar = findSidebarRoot();
        if (!sidebar) {
            return null;
        }
        var defs = [
            {name: 'court', labels: ['Court Selection']},
            {name: 'date', labels: ['Date & Time', 'Date and Time']},
            {name: 'extras', labels: ['Extras']},
            {name: 'info', labels: ['Your Information']},
            {name: 'payment', labels: ['Payments', 'Payment']}
        ];
        var result = {sidebar: sidebar, items: {}};
        defs.forEach(function (def) {
            var label = null;
            for (var i = 0; i < def.labels.length && !label; i++) {
                label = findSidebarLabel(def.labels[i]);
            }
            if (!label) {
                return;
            }
            result.items[def.name] = sidebar.querySelector('[data-aacps-step-order="' + def.name + '"]') || stepItemForLabel(label, sidebar);
        });
        return result;
    }

    function applySidebarMarkerFreeze() {
        if (!state.sidebarMarkerFreezeTarget || !state.sidebarMarkerFreezeTemplates) {
            return false;
        }
        var map = sidebarStepItems();
        if (!map) {
            return false;
        }
        Object.keys(state.sidebarMarkerFreezeTemplates).forEach(function (name) {
            var item = map.items[name];
            var template = state.sidebarMarkerFreezeTemplates[name];
            if (item && template) {
                maskSidebarStatusItem(item, template);
            }
        });
        map.sidebar.setAttribute('data-aacps-marker-mask-mode', 'freeze-' + state.sidebarMarkerFreezeTarget);
        return true;
    }

    function endSidebarMarkerFreeze(immediate) {
        if (state.sidebarMarkerFreezeReleaseTimer) {
            window.clearTimeout(state.sidebarMarkerFreezeReleaseTimer);
            state.sidebarMarkerFreezeReleaseTimer = null;
        }
        if (state.sidebarMarkerFreezeSafetyTimer) {
            window.clearTimeout(state.sidebarMarkerFreezeSafetyTimer);
            state.sidebarMarkerFreezeSafetyTimer = null;
        }
        state.sidebarMarkerFreezeTarget = '';
        state.sidebarMarkerFreezeTemplates = null;
        clearPreExtrasMarkerOverride();
        if (!immediate) {
            window.setTimeout(function () {
                reorderSidebarSteps();
                syncPreExtrasSidebarMarker();
            }, 0);
        }
    }

    function visibleSidebarStatusIndicator(item) {
        if (!item) {
            return null;
        }

        // Xtend can temporarily replace Amelia's native marker with an overlay
        // to keep the custom Date-first order visually correct. During a Next/Back
        // transition the overlay is what the customer is actually seeing, so a
        // freeze must snapshot that visible marker rather than the hidden native
        // Amelia marker underneath it.
        var overlay = item.querySelector('.aacps-pre-extras-marker-overlay');
        if (overlay) {
            return overlay;
        }

        return findCompactStatusIndicator(item);
    }

    function beginSidebarMarkerFreeze(targetStep) {
        if (!dateFirstEnabledForCurrentService() || !targetStep) {
            return;
        }
        var map = sidebarStepItems();
        if (!map) {
            return;
        }

        // IMPORTANT: capture the markers before clearing any existing Xtend
        // overlay. Previously the freeze removed the overlay first and then
        // cloned Amelia's hidden native state. On Date -> Extras this could
        // preserve Date as current but resurrect Amelia's premature Extras check,
        // producing the visible Date-current / Extras-check flash while the main
        // panel was transitioning. Snapshot the exact visible sidebar first.
        var templates = {};
        Object.keys(map.items).forEach(function (name) {
            var item = map.items[name];
            var marker = item ? visibleSidebarStatusIndicator(item) : null;
            var clone = cloneSidebarMarker(marker);
            if (clone) {
                templates[name] = clone;
            }
        });
        if (!Object.keys(templates).length) {
            return;
        }

        endSidebarMarkerFreeze(true);

        // Date -> Extras needs the current hollow ring after the transition.
        // Preserve it from Date before Amelia can repaint Date as completed.
        if (targetStep === 'extras' && templates.date) {
            state.extrasActiveMarkerTemplate = templates.date.cloneNode(true);
            state.activeSidebarMarkerTemplate = templates.date.cloneNode(true);
            state.activeSidebarMarkerSource = 'date';
        }

        state.sidebarMarkerFreezeTarget = targetStep;
        state.sidebarMarkerFreezeTemplates = templates;
        applySidebarMarkerFreeze();

        // Safety only. Normally the target step releases the snapshot first.
        state.sidebarMarkerFreezeSafetyTimer = window.setTimeout(function () {
            if (state.sidebarMarkerFreezeTarget) {
                endSidebarMarkerFreeze(false);
            }
        }, 2200);
    }

    function syncSidebarMarkerFreeze(step) {
        if (!state.sidebarMarkerFreezeTarget || !state.sidebarMarkerFreezeTemplates) {
            return false;
        }

        applySidebarMarkerFreeze();
        if (step !== state.sidebarMarkerFreezeTarget) {
            return true;
        }

        // Keep the source marker snapshot for two paint frames after the real
        // destination appears. Amelia often repaints its status glyphs one more
        // time after changing the panel; this small hold prevents a one-frame
        // flash on an intermediate native step.
        if (!state.sidebarMarkerFreezeReleaseTimer) {
            state.sidebarMarkerFreezeReleaseTimer = window.setTimeout(function () {
                endSidebarMarkerFreeze(false);
            }, 70);
        }
        return true;
    }

    function primeCourtToDateSidebarTransition() {
        var sidebar = findSidebarRoot();
        if (!sidebar) {
            return;
        }

        var dateLabel = findSidebarLabel('Date & Time') || findSidebarLabel('Date and Time');
        var extrasLabel = findSidebarLabel('Extras');
        var infoLabel = findSidebarLabel('Your Information');
        if (!dateLabel || !extrasLabel || !infoLabel) {
            return;
        }

        var dateItem = sidebar.querySelector('[data-aacps-step-order="date"]') || stepItemForLabel(dateLabel, sidebar);
        var extrasItem = sidebar.querySelector('[data-aacps-step-order="extras"]') || stepItemForLabel(extrasLabel, sidebar);
        var infoItem = sidebar.querySelector('[data-aacps-step-order="info"]') || stepItemForLabel(infoLabel, sidebar);
        var pendingMarker = infoItem ? findCompactStatusIndicator(infoItem) : null;
        if (!dateItem || !extrasItem || !pendingMarker) {
            return;
        }

        // Amelia's native order with Court Selection is Court -> Extras -> Date.
        // The visible Xtend order is Court -> Date -> Extras. Prime Date and
        // Extras with the same pending marker before Amelia processes Continue,
        // then hold that visual state through the transient native Extras mount.
        // This prevents the hollow current-step ring from flashing on Extras
        // before the real Date & Time panel becomes visible.
        state.courtToDateMarkerLocked = true;
        clearPreExtrasMarkerOverride();
        maskSidebarStatusItem(dateItem, pendingMarker);
        maskSidebarStatusItem(extrasItem, pendingMarker);
        sidebar.setAttribute('data-aacps-marker-mask-mode', 'court-to-date-transition');

        if (state.courtToDateMarkerTimer) {
            window.clearTimeout(state.courtToDateMarkerTimer);
        }
        state.courtToDateMarkerTimer = window.setTimeout(function () {
            if (!state.courtToDateMarkerLocked) {
                return;
            }
            state.courtToDateMarkerLocked = false;
            state.courtToDateMarkerTimer = null;
            clearPreExtrasMarkerOverride();
            scheduleSidebarOrderGuard();
        }, 1800);
    }

    function primeExtrasActiveMarkerForTransition() {
        var sidebar = findSidebarRoot();
        if (!sidebar) {
            return;
        }

        var dateLabel = findSidebarLabel('Date & Time') || findSidebarLabel('Date and Time');
        var extrasLabel = findSidebarLabel('Extras');
        if (!dateLabel || !extrasLabel) {
            return;
        }

        var dateItem = sidebar.querySelector('[data-aacps-step-order="date"]') || stepItemForLabel(dateLabel, sidebar);
        var extrasItem = sidebar.querySelector('[data-aacps-step-order="extras"]') || stepItemForLabel(extrasLabel, sidebar);
        if (!dateItem || !extrasItem) {
            return;
        }

        // Capture Date & Time's current-step ring only on the first real Date
        // visit. After the customer goes Extras -> Back -> Date, Amelia can show
        // Date with a completed check even though Date is visually current. If we
        // recapture at that point, the saved Extras-active template becomes a
        // checkmark and the second Date -> Extras visit ends in the wrong state.
        // Keep a dedicated first-good active-ring template and reuse it until the
        // service/flow is reset.
        if (!state.extrasActiveMarkerTemplate) {
            rememberActiveSidebarMarker('date', dateItem, true);
            if (!state.activeSidebarMarkerTemplate) {
                return;
            }
            state.extrasActiveMarkerTemplate = state.activeSidebarMarkerTemplate.cloneNode(true);
        } else {
            state.activeSidebarMarkerTemplate = state.extrasActiveMarkerTemplate.cloneNode(true);
            state.activeSidebarMarkerSource = 'date';
        }
        state.activeSidebarMarkerLocked = true;

        // Prime Extras with the preserved active ring before Amelia starts its
        // own transition. This prevents the native Extras checkmark from briefly
        // flashing between Vue paints on both first and repeated visits.
        clearPreExtrasMarkerOverride();
        maskSidebarStatusItem(extrasItem, state.extrasActiveMarkerTemplate || state.activeSidebarMarkerTemplate);
        sidebar.setAttribute('data-aacps-marker-mask-mode', 'extras-transition');
    }

    function primeExtrasToInfoSidebarTransition() {
        var sidebar = findSidebarRoot();
        if (!sidebar) {
            return;
        }

        var dateLabel = findSidebarLabel('Date & Time') || findSidebarLabel('Date and Time');
        var extrasLabel = findSidebarLabel('Extras');
        if (!dateLabel || !extrasLabel) {
            return;
        }

        var dateItem = sidebar.querySelector('[data-aacps-step-order="date"]') || stepItemForLabel(dateLabel, sidebar);
        var extrasItem = sidebar.querySelector('[data-aacps-step-order="extras"]') || stepItemForLabel(extrasLabel, sidebar);
        var extrasActiveTemplate = state.extrasActiveMarkerTemplate || state.activeSidebarMarkerTemplate;
        if (!dateItem || !extrasItem || !extrasActiveTemplate) {
            return;
        }

        // While Extras is visibly active, Date & Time already owns the completed
        // checkmark we want to keep during Amelia's hidden Extras -> Date -> Info
        // bridge. Preserve that exact native marker before Amelia makes Date the
        // internal current step, otherwise the hollow ring visibly jumps back to
        // Date & Time for a frame before Information appears.
        var dateCompletedMarker = findCompactStatusIndicator(dateItem);
        if (dateCompletedMarker) {
            var clone = dateCompletedMarker.cloneNode(true);
            clone.removeAttribute('id');
            clone.querySelectorAll('[id]').forEach(function (node) {
                node.removeAttribute('id');
            });
            clone.removeAttribute('data-aacps-native-status-hidden');
            clone.removeAttribute('data-aacps-old-visibility');
            clone.classList.remove('aacps-pre-extras-marker-overlay');
            state.extrasToInfoDateCompletedTemplate = clone;
        }

        if (!state.extrasToInfoDateCompletedTemplate) {
            return;
        }

        state.extrasToInfoMarkerLocked = true;
        maskSidebarStatusItem(extrasItem, extrasActiveTemplate);
        maskSidebarStatusItem(dateItem, state.extrasToInfoDateCompletedTemplate);
        sidebar.setAttribute('data-aacps-marker-mask-mode', 'extras-to-info-transition');

        if (state.extrasToInfoMarkerTimer) {
            window.clearTimeout(state.extrasToInfoMarkerTimer);
        }
        state.extrasToInfoMarkerTimer = window.setTimeout(function () {
            if (!state.extrasToInfoMarkerLocked) {
                return;
            }
            // Safety release only. Under normal navigation the Information step
            // clears this lock first. If Amelia aborts the transition, restore its
            // native marker state instead of leaving a synthetic marker behind.
            state.extrasToInfoMarkerLocked = false;
            state.extrasToInfoDateCompletedTemplate = null;
            state.extrasToInfoMarkerTimer = null;
            clearPreExtrasMarkerOverride();
            scheduleSidebarOrderGuard();
        }, 1800);
    }

    function clearPreExtrasMarkerOverride() {
        var sidebar = findSidebarRoot();
        if (!sidebar) {
            return;
        }
        sidebar.removeAttribute('data-aacps-marker-mask-mode');
        var hidden = sidebar.querySelectorAll('[data-aacps-native-status-hidden="1"]');
        for (var i = 0; i < hidden.length; i++) {
            hidden[i].style.removeProperty('visibility');
            var oldVisibility = hidden[i].getAttribute('data-aacps-old-visibility') || '';
            if (oldVisibility) {
                hidden[i].style.visibility = oldVisibility;
            }
            hidden[i].removeAttribute('data-aacps-native-status-hidden');
            hidden[i].removeAttribute('data-aacps-old-visibility');
        }
        var overlays = sidebar.querySelectorAll('.aacps-pre-extras-marker-overlay');
        for (var j = 0; j < overlays.length; j++) {
            overlays[j].remove();
        }
        var positioned = sidebar.querySelectorAll('[data-aacps-marker-positioned="1"]');
        for (var k = 0; k < positioned.length; k++) {
            positioned[k].style.position = positioned[k].getAttribute('data-aacps-old-position') || '';
            positioned[k].removeAttribute('data-aacps-marker-positioned');
            positioned[k].removeAttribute('data-aacps-old-position');
        }
    }

    function maskSidebarStatusItem(item, pendingMarker) {
        if (!item || !pendingMarker) {
            return;
        }

        var existingOverlay = item.querySelector('.aacps-pre-extras-marker-overlay');
        var nativeMarker = findCompactStatusIndicator(item);
        if (!nativeMarker || nativeMarker === pendingMarker) {
            return;
        }

        // Amelia/Vue can repaint only the native status glyph while leaving the
        // sidebar card (and our overlay) in place. Re-hide that replacement
        // immediately instead of returning just because an overlay already exists.
        // This is the case that made Extras become a checkmark on the second
        // Date -> Extras visit after the customer used Back.
        if (existingOverlay) {
            if (nativeMarker.getAttribute('data-aacps-native-status-hidden') !== '1') {
                nativeMarker.setAttribute('data-aacps-native-status-hidden', '1');
                nativeMarker.setAttribute('data-aacps-old-visibility', nativeMarker.style.visibility || '');
                nativeMarker.style.setProperty('visibility', 'hidden', 'important');
            }
            return;
        }

        var itemRect = item.getBoundingClientRect();
        var markerRect = nativeMarker.getBoundingClientRect();
        var clone = pendingMarker.cloneNode(true);
        clone.classList.add('aacps-pre-extras-marker-overlay');
        clone.setAttribute('aria-hidden', 'true');
        clone.removeAttribute('id');
        clone.querySelectorAll('[id]').forEach(function (node) {
            node.removeAttribute('id');
        });

        if (window.getComputedStyle(item).position === 'static') {
            item.setAttribute('data-aacps-marker-positioned', '1');
            item.setAttribute('data-aacps-old-position', item.style.position || '');
            item.style.position = 'relative';
        }

        nativeMarker.setAttribute('data-aacps-native-status-hidden', '1');
        nativeMarker.setAttribute('data-aacps-old-visibility', nativeMarker.style.visibility || '');
        nativeMarker.style.setProperty('visibility', 'hidden', 'important');

        clone.style.position = 'absolute';
        clone.style.left = (markerRect.left - itemRect.left) + 'px';
        clone.style.top = (markerRect.top - itemRect.top) + 'px';
        clone.style.width = markerRect.width + 'px';
        clone.style.height = markerRect.height + 'px';
        clone.style.margin = '0';
        clone.style.transform = 'none';
        clone.style.pointerEvents = 'none';
        clone.style.zIndex = '5';
        item.appendChild(clone);
    }

    function syncPreExtrasSidebarMarker() {
        if (!dateFirstEnabledForCurrentService()) {
            return;
        }

        var step = activeStepName();
        var sidebar = findSidebarRoot();
        if (!sidebar) {
            return;
        }

        var extrasLabel = findSidebarLabel('Extras');
        var dateLabel = findSidebarLabel('Date & Time') || findSidebarLabel('Date and Time');
        if (!extrasLabel || !dateLabel) {
            return;
        }

        var extrasItem = sidebar.querySelector('[data-aacps-step-order="extras"]') || stepItemForLabel(extrasLabel, sidebar);
        var dateItem = sidebar.querySelector('[data-aacps-step-order="date"]') || stepItemForLabel(dateLabel, sidebar);
        if (!extrasItem || !dateItem) {
            return;
        }

        var infoLabel = findSidebarLabel('Your Information');
        var infoItem = infoLabel ? (sidebar.querySelector('[data-aacps-step-order="info"]') || stepItemForLabel(infoLabel, sidebar)) : null;
        var courtLabel = findSidebarLabel('Court Selection');
        var courtItem = courtLabel ? (sidebar.querySelector('[data-aacps-step-order="court"]') || stepItemForLabel(courtLabel, sidebar)) : null;
        var paymentLabel = findSidebarLabel('Payments') || findSidebarLabel('Payment');
        var paymentItem = paymentLabel ? (sidebar.querySelector('[data-aacps-step-order="payment"]') || stepItemForLabel(paymentLabel, sidebar)) : null;

        // Capture one known-good pending marker before Payments is ever active.
        // Amelia may preserve completed checks after a customer reaches Payments,
        // so later Back navigation must not use a formerly-completed Information
        // marker as the template for future/pending steps.
        if (step !== 'payment' && paymentItem) {
            rememberPendingSidebarMarker(paymentItem);
        }

        // During any visible Next/Back navigation, freeze the complete sidebar
        // marker snapshot from the source step until the actual destination is
        // present. Amelia's native order differs from Xtend's Date-first order,
        // so without this guard the hollow ring can jump through hidden Extras
        // or Date steps for a frame.
        if (syncSidebarMarkerFreeze(step)) {
            return;
        }

        // Court Selection -> Date & Time is also a custom-order bridge.
        // Amelia briefly mounts its native Extras step first. Keep Date and Extras
        // pending until the real Date panel is visible so Extras never receives a
        // transient hollow current-step ring during that hidden bridge.
        if (state.courtToDateMarkerLocked) {
            if (step === 'date') {
                state.courtToDateMarkerLocked = false;
                if (state.courtToDateMarkerTimer) {
                    window.clearTimeout(state.courtToDateMarkerTimer);
                    state.courtToDateMarkerTimer = null;
                }
                clearPreExtrasMarkerOverride();
                // Continue below so Date & Time can use Amelia's real current ring.
            } else {
                var courtTransitionPending = infoItem ? findCompactStatusIndicator(infoItem) : null;
                if (courtTransitionPending) {
                    maskSidebarStatusItem(dateItem, courtTransitionPending);
                    maskSidebarStatusItem(extrasItem, courtTransitionPending);
                    sidebar.setAttribute('data-aacps-marker-mask-mode', 'court-to-date-transition');
                }
                return;
            }
        }

        // Extras -> Information is not a direct native Amelia transition in the
        // Date-first workflow. Amelia internally revisits Date & Time first. Keep
        // the custom visible state frozen as Date ✓ + Extras current until the
        // real Information panel is present, so the current hollow ring never
        // flashes back onto Date & Time.
        var extrasActiveTemplate = state.extrasActiveMarkerTemplate || state.activeSidebarMarkerTemplate;
        if (state.extrasToInfoMarkerLocked && extrasActiveTemplate && state.extrasToInfoDateCompletedTemplate) {
            if (step === 'info') {
                state.extrasToInfoMarkerLocked = false;
                state.extrasToInfoDateCompletedTemplate = null;
                if (state.extrasToInfoMarkerTimer) {
                    window.clearTimeout(state.extrasToInfoMarkerTimer);
                    state.extrasToInfoMarkerTimer = null;
                }
                clearPreExtrasMarkerOverride();
                // Continue below so Information's native current marker can be
                // remembered normally after the transition lock is released.
            } else {
                maskSidebarStatusItem(extrasItem, extrasActiveTemplate);
                maskSidebarStatusItem(dateItem, state.extrasToInfoDateCompletedTemplate);
                sidebar.setAttribute('data-aacps-marker-mask-mode', 'extras-to-info-transition');
                return;
            }
        }

        // Once Payments has been reached, Amelia's native history can leave
        // Date/Extras/Information checked even after Back navigation. Normalize
        // the visible current/future states from stable templates before reading
        // any of those stale native markers.
        if (applyPostPaymentBackSidebarState(step, sidebar, {
            court: courtItem,
            date: dateItem,
            extras: extrasItem,
            info: infoItem,
            payment: paymentItem
        })) {
            return;
        }

        // Preserve Amelia's native current-step marker while it is available.
        // The custom Date -> Extras order means Amelia can mark Extras complete
        // internally before the customer has actually continued from Extras.
        // Reusing the current marker captured from Date/Court keeps the sidebar
        // visually honest without inventing a theme-specific marker in CSS.
        if (step === 'court' && courtItem) {
            rememberActiveSidebarMarker(step, courtItem);
        } else if (step === 'date') {
            rememberActiveSidebarMarker(step, dateItem);
        } else if (step === 'info' && infoItem) {
            rememberActiveSidebarMarker(step, infoItem);
        } else if (step === 'payment' && paymentItem) {
            rememberActiveSidebarMarker(step, paymentItem);
        }

        // While Extras itself is the visible/current step, do not show Amelia's
        // premature native checkmark. Extras becomes completed only after the
        // customer presses Continue and reaches Your Information.
        extrasActiveTemplate = state.extrasActiveMarkerTemplate || state.activeSidebarMarkerTemplate;
        if (step === 'extras' && !state.extrasCompleted && extrasActiveTemplate) {
            var activeMode = 'extras-active';
            var markerMode = sidebar.getAttribute('data-aacps-marker-mask-mode') || '';
            var activeOverlays = sidebar.querySelectorAll('.aacps-pre-extras-marker-overlay').length;
            if ((markerMode === activeMode || markerMode === 'extras-transition') && activeOverlays === 1) {
                // Keep the overlay, but re-check Amelia's native marker every
                // time. A Vue patch can replace only that native glyph after Back
                // navigation, which previously exposed the completed checkmark.
                maskSidebarStatusItem(extrasItem, extrasActiveTemplate);
                sidebar.setAttribute('data-aacps-marker-mask-mode', activeMode);
                state.activeSidebarMarkerLocked = false;
                return;
            }

            clearPreExtrasMarkerOverride();
            maskSidebarStatusItem(extrasItem, extrasActiveTemplate);
            sidebar.setAttribute('data-aacps-marker-mask-mode', activeMode);
            state.activeSidebarMarkerLocked = false;
            return;
        }

        // Amelia briefly reports its native Information step while Xtend bridges
        // Date -> Information -> Extras. Keep the already-primed Extras ring in
        // place through that internal step instead of clearing the override. This
        // removes the visible check -> ring -> check flicker on repeated visits.
        if (state.activeSidebarMarkerLocked && !state.extrasCompleted && extrasActiveTemplate) {
            maskSidebarStatusItem(extrasItem, extrasActiveTemplate);
            sidebar.setAttribute('data-aacps-marker-mask-mode', 'extras-transition');
            return;
        }

        // Amelia's native history has Extras before Date. Whenever the customer
        // is visually before Extras, keep future custom-order steps pending even
        // if Amelia internally traversed them. On Court Selection both Date and
        // Extras must look pending; on Date & Time only Extras is still pending.
        var shouldMaskExtras = step === 'court' || step === 'date';
        var shouldMaskDate = step === 'court';
        if (!shouldMaskExtras && !shouldMaskDate) {
            clearPreExtrasMarkerOverride();
            return;
        }

        var pendingMarker = infoItem ? findCompactStatusIndicator(infoItem) : null;
        if (!pendingMarker) {
            return;
        }

        // Rebuild only when the desired mask changes or Amelia/Vue replaced one
        // of our overlays. Avoiding needless remove/re-add cycles also prevents
        // the MutationObserver from creating a visual marker loop.
        var mode = shouldMaskDate ? 'court' : 'date';
        var expectedOverlays = shouldMaskDate ? 2 : 1;
        var currentOverlays = sidebar.querySelectorAll('.aacps-pre-extras-marker-overlay').length;
        if (sidebar.getAttribute('data-aacps-marker-mask-mode') === mode && currentOverlays === expectedOverlays) {
            return;
        }

        clearPreExtrasMarkerOverride();
        if (shouldMaskDate) {
            maskSidebarStatusItem(dateItem, pendingMarker);
        }
        if (shouldMaskExtras) {
            maskSidebarStatusItem(extrasItem, pendingMarker);
        }
        sidebar.setAttribute('data-aacps-marker-mask-mode', mode);
    }

    function activeStepName() {
        // Amelia 9.9 exposes exactly one current heading title. Read that first; it
        // avoids the old full-DOM label scan (and hundreds of getComputedStyle /
        // getClientRects calls) on every Vue mutation. Keep the legacy detector only
        // as a compatibility fallback for older/custom templates.
        var root = ameliaRoot() || getFormRoot();
        var heading = root && root.querySelector ? root.querySelector('.am-fs__main-heading-inner-title') : null;
        if (heading) {
            var headingText = normalizeText(heading.textContent || '');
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

    function findContinueButton() {
        var sidebar = findSidebarRoot();
        var buttons = getFormRoot().querySelectorAll('button,[role="button"]');
        for (var i = 0; i < buttons.length; i++) {
            if (!isVisible(buttons[i]) || (sidebar && sidebar.contains(buttons[i]))) {
                continue;
            }
            var text = normalizeText(buttons[i].innerText || buttons[i].textContent);
            if (text === 'continue') {
                return buttons[i];
            }
        }
        return null;
    }

    function clickContinue() {
        var button = findContinueButton();
        if (!button || button.disabled || button.getAttribute('aria-disabled') === 'true') {
            return false;
        }
        button.click();
        scheduleSidebarOrderGuard();
        return true;
    }

    function clickNativeContinue() {
        var button = findContinueButton();
        if (!button || button.disabled || button.getAttribute('aria-disabled') === 'true') {
            return false;
        }
        try {
            state.nativeContinuePassThrough++;
            button.click();
            scheduleSidebarOrderGuard();
            return true;
        } catch (e) {
            if (state.nativeContinuePassThrough > 0) {
                state.nativeContinuePassThrough--;
            }
            return false;
        }
    }

    function clickSidebarStep(label) {
        var sidebar = findSidebarRoot();
        if (!sidebar) {
            return false;
        }
        var text = findSidebarLabel(label);
        if (!text && normalizeText(label) === 'date & time') {
            text = findSidebarLabel('Date and Time');
        }
        if (!text) {
            return false;
        }

        // Start the click on the actual visible label. A click that starts on a
        // higher wrapper does not pass through child nodes, and Amelia 9.7 can
        // bind the navigation handler on a wrapper between the label and the
        // outer sidebar item. Starting here lets the event bubble through every
        // possible Amelia/Vue navigation ancestor.
        try {
            if (typeof text.click === 'function') {
                text.click();
            } else {
                text.dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true, view: window}));
            }
            scheduleSidebarOrderGuard();
            return true;
        } catch (e) {
            return false;
        }
    }

    function findMainStepTitle(label) {
        var sidebar = findSidebarRoot();
        var labels = [label];
        if (normalizeText(label) === 'date & time') {
            labels.push('Date and Time');
        }
        for (var l = 0; l < labels.length; l++) {
            var matches = visibleExactElements(labels[l]);
            for (var i = 0; i < matches.length; i++) {
                if (!sidebar || !sidebar.contains(matches[i])) {
                    return matches[i];
                }
            }
        }
        return null;
    }

    function findHeaderBackButton(stepLabel) {
        var sidebar = findSidebarRoot();
        var root = getFormRoot();
        var title = findMainStepTitle(stepLabel);
        var buttons = root.querySelectorAll('button,[role="button"],a');
        var preferred = null;
        var geometric = null;
        var bestDistance = Infinity;
        var titleRect = title ? title.getBoundingClientRect() : null;

        for (var i = 0; i < buttons.length; i++) {
            var button = buttons[i];
            if (button.getAttribute('data-aacps-synthetic-back') === '1') {
                continue;
            }
            if (!isVisible(button) || (sidebar && sidebar.contains(button))) {
                continue;
            }

            var marker = normalizeText(
                (button.getAttribute('aria-label') || '') + ' ' +
                (button.getAttribute('title') || '') + ' ' +
                (button.innerText || button.textContent || '')
            );
            if (marker === 'back' || marker === 'previous' || marker === 'prev' ||
                marker.indexOf('go back') !== -1 || marker.indexOf('previous step') !== -1) {
                preferred = button;
                break;
            }

            if (!titleRect) {
                continue;
            }
            var rect = button.getBoundingClientRect();
            if (rect.width > 80 || rect.height > 80 || rect.width < 18 || rect.height < 18) {
                continue;
            }
            var verticalDistance = Math.abs((rect.top + rect.height / 2) - (titleRect.top + titleRect.height / 2));
            var horizontalDistance = titleRect.left - rect.right;
            if (horizontalDistance < -15 || horizontalDistance > 120 || verticalDistance > 55) {
                continue;
            }
            var distance = Math.abs(horizontalDistance) + verticalDistance;
            if (distance < bestDistance) {
                geometric = button;
                bestDistance = distance;
            }
        }

        return preferred || geometric;
    }

    function restoreSuppressedHeaderBackButtons(root) {
        root = root || getFormRoot();
        var suppressed = root.querySelectorAll('[data-aacps-first-step-back-hidden="1"]');
        for (var i = 0; i < suppressed.length; i++) {
            var button = suppressed[i];
            button.style.removeProperty('display');
            button.style.removeProperty('visibility');
            button.style.removeProperty('pointer-events');
            button.removeAttribute('data-aacps-first-step-back-hidden');
        }
    }

    function removeSyntheticHeaderBackButton(root) {
        root = root || getFormRoot();
        var synthetic = root.querySelectorAll('[data-aacps-synthetic-back="1"]');
        for (var i = 0; i < synthetic.length; i++) {
            if (synthetic[i].parentNode) {
                synthetic[i].parentNode.removeChild(synthetic[i]);
            }
        }
    }

    function createSyntheticHeaderBackButton(title) {
        if (!title) {
            return null;
        }

        // Put the fallback control inside Amelia's actual heading container
        // so it follows the same header row as Amelia's native controls.
        var heading = title.closest ? title.closest('.am-fs__main-heading') : null;
        if (!heading) {
            heading = title.parentElement;
        }
        if (!heading) {
            return null;
        }

        var button = document.createElement('button');
        button.type = 'button';
        button.setAttribute('data-aacps-synthetic-back', '1');
        button.setAttribute('aria-label', 'Back');
        button.setAttribute('title', 'Back');
        button.style.cssText = [
            'width:24px',
            'height:24px',
            'min-width:24px',
            'max-width:24px',
            'min-height:24px',
            'max-height:24px',
            'padding:0',
            'margin:0 12px 0 0',
            'display:inline-flex',
            'align-items:center',
            'justify-content:center',
            'background:#fff',
            'border:1px solid #b8bfd3',
            'border-radius:6px',
            'color:#1a2c57',
            'cursor:pointer',
            'box-sizing:border-box',
            'position:relative',
            'z-index:2',
            'flex:0 0 24px',
            'pointer-events:auto',
            'touch-action:manipulation',
            'vertical-align:middle'
        ].join(';');

        var svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
        svg.setAttribute('viewBox', '0 0 24 24');
        svg.setAttribute('width', '14');
        svg.setAttribute('height', '14');
        svg.setAttribute('aria-hidden', 'true');
        svg.setAttribute('focusable', 'false');
        svg.style.pointerEvents = 'none';

        var path = document.createElementNS('http://www.w3.org/2000/svg', 'path');
        path.setAttribute('d', 'M14.5 6.5 9 12l5.5 5.5');
        path.setAttribute('fill', 'none');
        path.setAttribute('stroke', 'currentColor');
        path.setAttribute('stroke-width', '2');
        path.setAttribute('stroke-linecap', 'round');
        path.setAttribute('stroke-linejoin', 'round');
        svg.appendChild(path);
        button.appendChild(svg);

        var headingInner = heading.querySelector('.am-fs__main-heading-inner');
        if (headingInner) {
            heading.insertBefore(button, headingInner);
        } else {
            heading.insertBefore(button, heading.firstChild);
        }

        // Use a direct capture handler so Vue/Amelia cannot swallow the
        // synthetic control before Xtend's custom Back order is applied.
        button.addEventListener('click', function (event) {
            handleDateFirstBack(activeStepName(), event);
        }, true);

        return button;
    }

    function ensureHeaderBackButtonVisual() {
        if (!dateFirstEnabledForCurrentService()) {
            return;
        }

        var root = getFormRoot();
        restoreSuppressedHeaderBackButtons(root);

        var step = activeStepName();
        var titleLabel = step === 'extras' ? 'Extras' :
            (step === 'date' ? 'Date & Time' :
            (step === 'info' ? 'Your Information' :
            (step === 'payment' ? 'Payments' : '')));
        if (!titleLabel) {
            return;
        }

        var title = findMainStepTitle(titleLabel);
        if (!title) {
            return;
        }

        var existingSynthetic = root.querySelector('[data-aacps-synthetic-back="1"]');
        var target = findHeaderBackButton(titleLabel);
        var hasCourtStep = !!findSidebarLabel('Court Selection');

        // When Court Selection is not part of this form, Date & Time is the
        // first customer-visible step. Amelia's native history can still point
        // backward to the transient Extras component, but exposing that native
        // Back control is wrong and sends the customer to Extras. Hide it.
        if (step === 'date' && !hasCourtStep) {
            removeSyntheticHeaderBackButton(root);
            if (target) {
                target.setAttribute('data-aacps-first-step-back-hidden', '1');
                target.style.setProperty('display', 'none', 'important');
                target.style.setProperty('pointer-events', 'none', 'important');
            }
            return;
        }

        // If Amelia already rendered its native Back button, leave it untouched.
        // We only synthesize a control when Amelia omitted the button.
        if (target) {
            removeSyntheticHeaderBackButton(root);
            return;
        }

        var expectedSyntheticParent = title.closest ? title.closest('.am-fs__main-heading') : title.parentElement;
        if (existingSynthetic && expectedSyntheticParent && existingSynthetic.parentElement === expectedSyntheticParent) {
            return;
        }
        removeSyntheticHeaderBackButton(root);

        // Extras is the most common Amelia 9.8 case where the Back button itself
        // disappears after the Date-first internal bounce. The synthetic button
        // is intercepted by handleDateFirstBack(), so navigation still follows
        // the custom visible order instead of Amelia's native Extras -> Date order.
        createSyntheticHeaderBackButton(title);
    }

    function clickHeaderBackButton(stepLabel) {
        var target = findHeaderBackButton(stepLabel);

        // Date & Time can be the first customer-visible step when this form has
        // no Court Selection. In that case dev27 intentionally hides Amelia's
        // native Back control so a customer cannot jump into the transient
        // native Extras step. The Date-first workflow still needs that *same*
        // native control internally while bouncing Information -> Date -> Extras.
        // A programmatic .click() works even while the control is display:none,
        // so keep it hidden from customers but allow this internal helper to use
        // it as the authoritative native navigation path.
        if (!target && normalizeText(stepLabel) === 'date & time') {
            var hiddenNativeDateBack = getFormRoot().querySelector('[data-aacps-first-step-back-hidden="1"]');
            if (hiddenNativeDateBack) {
                target = hiddenNativeDateBack;
            }
        }

        if (!target) {
            return false;
        }
        var needsPassThrough = isVisible(target);
        try {
            // This helper is used only by the internal Date -> Extras bounce.
            // Visible native Back controls pass through our user-facing Back
            // interception exactly once. A first-step Date Back control is kept
            // display:none for customers, so the global visible-button detector
            // will not intercept its programmatic click; do not leave a stale
            // pass-through token behind in that hidden-control case.
            if (needsPassThrough) {
                state.nativeBackPassThrough++;
            }
            target.click();
            scheduleSidebarOrderGuard();
            return true;
        } catch (e) {
            if (needsPassThrough && state.nativeBackPassThrough > 0) {
                state.nativeBackPassThrough--;
            }
            try {
                if (needsPassThrough) {
                    state.nativeBackPassThrough++;
                }
                target.dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true, view: window}));
                scheduleSidebarOrderGuard();
                return true;
            } catch (e2) {
                if (needsPassThrough && state.nativeBackPassThrough > 0) {
                    state.nativeBackPassThrough--;
                }
                return false;
            }
        }
    }

    function extraCounterControls(card) {
        if (!card || !card.querySelectorAll) {
            return [];
        }

        // Amelia 9.8 can wrap the +/- counter with other clickable controls.
        // Only keep compact controls that look like the native Extra counter,
        // then choose the tightest two-control group. This prevents a parent
        // button or unrelated control from being mistaken for the + button.
        var all = Array.prototype.slice.call(card.querySelectorAll('button,[role="button"]')).filter(function (control) {
            if (!isVisible(control)) {
                return false;
            }
            var rect = control.getBoundingClientRect();
            if (rect.width < 16 || rect.height < 16 || rect.width > 90 || rect.height > 90) {
                return false;
            }
            var marker = normalizeText(
                (control.getAttribute('aria-label') || '') + ' ' +
                (control.getAttribute('title') || '') + ' ' +
                (control.innerText || control.textContent || '')
            );
            return marker !== 'continue' && marker !== 'back' && marker !== 'previous';
        });

        if (all.length <= 2) {
            return all.sort(function (a, b) {
                return a.getBoundingClientRect().left - b.getBoundingClientRect().left;
            });
        }

        var best = null;
        var bestArea = Infinity;
        all.forEach(function (control) {
            var node = control.parentElement;
            for (var depth = 0; depth < 5 && node && node !== card.parentElement; depth++) {
                var grouped = all.filter(function (candidate) { return node.contains(candidate); });
                if (grouped.length === 2) {
                    var rect = node.getBoundingClientRect();
                    if (rect.width <= 280 && rect.height <= 130) {
                        var area = Math.max(1, rect.width * rect.height);
                        if (area < bestArea) {
                            bestArea = area;
                            best = grouped.slice().sort(function (a, b) {
                                return a.getBoundingClientRect().left - b.getBoundingClientRect().left;
                            });
                        }
                    }
                }
                if (node === card) {
                    break;
                }
                node = node.parentElement;
            }
        });

        if (best) {
            return best;
        }

        // Last-resort fallback: the counter is the two right-most compact
        // controls in the Extra card.
        return all.sort(function (a, b) {
            return a.getBoundingClientRect().left - b.getBoundingClientRect().left;
        }).slice(-2);
    }

    function counterControlGroup(card, controls) {
        if (!card || !controls || controls.length < 2) {
            return card;
        }
        var node = controls[0].parentElement;
        while (node && node !== card.parentElement) {
            if (node.contains(controls[1])) {
                return node;
            }
            if (node === card) {
                break;
            }
            node = node.parentElement;
        }
        return card;
    }

    function findExtraCard(name) {
        var wanted = normalizeText(name);
        if (!wanted) {
            return null;
        }
        var root = getFormRoot();
        var sidebar = findSidebarRoot();
        var nodes = root.querySelectorAll('div,span,p,h1,h2,h3,h4,strong,label');
        var candidates = [];
        for (var i = 0; i < nodes.length; i++) {
            if (!isVisible(nodes[i]) || (sidebar && sidebar.contains(nodes[i]))) {
                continue;
            }
            var own = normalizeText(nodes[i].innerText || nodes[i].textContent || '');
            if (own === wanted) {
                candidates.push(nodes[i]);
            }
        }

        for (var c = 0; c < candidates.length; c++) {
            var card = candidates[c];
            for (var depth = 0; depth < 10 && card && card !== document.body; depth++) {
                var controls = extraCounterControls(card);
                if (controls.length >= 2 && normalizeText(card.innerText || card.textContent).indexOf(wanted) !== -1) {
                    return card;
                }
                card = card.parentElement;
            }
        }
        return null;
    }

    function counterValue(card) {
        if (!card) {
            return 0;
        }
        var controls = extraCounterControls(card);
        if (controls.length < 2) {
            return 0;
        }

        var group = counterControlGroup(card, controls);
        if (!group) {
            return 0;
        }

        // Prefer explicit native numeric state when Amelia exposes it.
        var numeric = group.querySelector('input[type="number"],[aria-valuenow]');
        if (numeric) {
            var raw = numeric.value != null && numeric.value !== '' ? numeric.value : numeric.getAttribute('aria-valuenow');
            var parsed = parseInt(raw, 10);
            if (!isNaN(parsed)) {
                return Math.max(0, parsed);
            }
        }

        // The visible quantity is normally a plain numeric node between the
        // minus and plus controls. Read that node geometrically so the price or
        // the "Available : N" label can never be mistaken for the quantity.
        var leftRect = controls[0].getBoundingClientRect();
        var rightRect = controls[controls.length - 1].getBoundingClientRect();
        var midpoint = (leftRect.right + rightRect.left) / 2;
        var nodes = group.querySelectorAll('span,div,p,strong,b');
        var bestValue = null;
        var bestDistance = Infinity;
        for (var i = 0; i < nodes.length; i++) {
            var el = nodes[i];
            if (!isVisible(el) || el.contains(controls[0]) || el.contains(controls[controls.length - 1])) {
                continue;
            }
            var text = String(el.innerText || el.textContent || '').trim();
            if (!/^\d+$/.test(text)) {
                continue;
            }
            var rect = el.getBoundingClientRect();
            var center = rect.left + rect.width / 2;
            if (center < leftRect.left - 20 || center > rightRect.right + 20) {
                continue;
            }
            var distance = Math.abs(center - midpoint);
            if (distance < bestDistance) {
                bestDistance = distance;
                bestValue = parseInt(text, 10) || 0;
            }
        }
        if (bestValue !== null) {
            return bestValue;
        }

        // Final fallback is restricted to the tight counter group, not the
        // whole Extra card, so availability text cannot override the value.
        var matches = String(group.innerText || '').match(/\b\d+\b/g);
        if (matches && matches.length) {
            return parseInt(matches[matches.length - 1], 10) || 0;
        }
        return 0;
    }

    function sharedPoolConfigs() {
        return Array.isArray(cfg.pools) ? cfg.pools : [];
    }

    function resetCounterCard(card) {
        if (!card) {
            return;
        }
        var buttons = extraCounterControls(card);
        if (!buttons || buttons.length < 2) {
            return;
        }
        var minus = buttons[0];
        var current = counterValue(card);
        var safety = 0;
        while (current > 0 && !minus.disabled && minus.getAttribute('aria-disabled') !== 'true' && safety < 100) {
            minus.click();
            safety++;
            var next = counterValue(card);
            if (next >= current) {
                break;
            }
            current = next;
        }
    }

    function clearSharedExtraCounters() {
        var pools = sharedPoolConfigs();
        if (pools.length) {
            pools.forEach(function (pool) {
                resetCounterCard(findExtraCard(pool.name));
            });
            return;
        }

        // Fallback for upgrades where the localized pool list is missing.
        var buttons = getFormRoot().querySelectorAll('button,[role="button"]');
        for (var i = 0; i < buttons.length; i++) {
            if (!isVisible(buttons[i])) {
                continue;
            }
            var parent = buttons[i].parentElement;
            if (!parent || parent.querySelectorAll('button,[role="button"]').length < 2) {
                continue;
            }
            var nums = String(parent.innerText || '').match(/\b\d+\b/g);
            var current = nums && nums.length ? (parseInt(nums[nums.length - 1], 10) || 0) : 0;
            var first = parent.querySelector('button,[role="button"]');
            var safety = 0;
            while (current > 0 && first && !first.disabled && safety < 100) {
                first.click();
                safety++;
                nums = String(parent.innerText || '').match(/\b\d+\b/g);
                var next = nums && nums.length ? (parseInt(nums[nums.length - 1], 10) || 0) : 0;
                if (next >= current) {
                    break;
                }
                current = next;
            }
        }
    }

    function clearInitialExtraCounters() {
        if (state.initialExtrasCleared || activeStepName() !== 'extras') {
            return;
        }
        state.initialExtrasCleared = true;
        clearSharedExtraCounters();
    }

    function poolClampKey(pool) {
        if (!pool) {
            return '';
        }
        return String(pool.id || pool.name || 'shared-extra');
    }

    function clearPoolClampTimer(pool) {
        var key = poolClampKey(pool);
        if (!key || !state.stockClampTimers[key]) {
            return;
        }
        window.clearTimeout(state.stockClampTimers[key]);
        delete state.stockClampTimers[key];
    }

    function schedulePoolClamp(pool, remaining, attempt) {
        var key = poolClampKey(pool);
        if (!key) {
            return;
        }
        attempt = typeof attempt === 'number' ? attempt : 0;
        if (attempt > 40 || activeStepName() !== 'extras') {
            clearPoolClampTimer(pool);
            return;
        }
        if (state.stockClampTimers[key]) {
            return;
        }

        state.stockClampTimers[key] = window.setTimeout(function runClamp() {
            delete state.stockClampTimers[key];
            if (activeStepName() !== 'extras') {
                return;
            }

            // Always reacquire the live card. Amelia 9.8 frequently replaces the
            // Extra row after each +/- click, so holding the original DOM node can
            // stop a clamp after only one decrement.
            var liveCard = findExtraCard(pool.name);
            if (!liveCard) {
                schedulePoolClamp(pool, remaining, attempt + 1);
                return;
            }

            var current = counterValue(liveCard);
            if (current <= remaining) {
                // Re-apply once more so the freshly rendered + button receives
                // the authoritative disabled/max state.
                applyPoolStock(pool);
                return;
            }

            var controls = extraCounterControls(liveCard);
            if (controls.length < 2) {
                schedulePoolClamp(pool, remaining, attempt + 1);
                return;
            }

            var minus = controls[0];
            if (minus.disabled || minus.getAttribute('aria-disabled') === 'true') {
                schedulePoolClamp(pool, remaining, attempt + 1);
                return;
            }

            try {
                minus.click();
            } catch (e) {
                try {
                    minus.dispatchEvent(new MouseEvent('click', {bubbles: true, cancelable: true, view: window}));
                } catch (e2) {
                    return;
                }
            }

            // Give Vue enough time to commit the quantity and possibly replace
            // the row, then reacquire it and continue until current <= remaining.
            schedulePoolClamp(pool, remaining, attempt + 1);
        }, attempt === 0 ? 0 : 35);
    }

    function applyPoolStock(pool) {
        var total = Math.max(0, parseInt(pool.total, 10) || 0);
        var used = Math.max(0, parseInt(pool.used, 10) || 0);
        var remaining = Math.max(0, parseInt(pool.remaining, 10) || 0);

        // Amelia 9.8 can keep an older maxQuantity in its reactive service state
        // even after the database/admin value has been synchronized. Patch the
        // live Vue state to the actual remaining stock so a pool of 8 is not
        // artificially capped at the old value (for example 4).
        patchLiveExtraMaximum(pool, remaining);

        var card = findExtraCard(pool.name);
        if (!card) {
            return false;
        }

        var label = card.querySelector('.aacps-shared-extra-remaining');
        if (!label) {
            label = document.createElement('div');
            label.className = 'aacps-shared-extra-remaining';
            card.appendChild(label);
        }
        // Keep Amelia's normal Extra row alignment intact: name stays on the
        // left and price/counter stay on the right, just like non-shared Extras.
        // The availability message is positioned underneath the right-side
        // controls instead of becoming another flex item that pushes the counter
        // toward the middle of the card.
        if (!card.dataset.aacpsStockLayout) {
            var computedPosition = window.getComputedStyle(card).position;
            if (!computedPosition || computedPosition === 'static') {
                card.style.position = 'relative';
            }
            var currentBottomPadding = parseFloat(window.getComputedStyle(card).paddingBottom || '0') || 0;
            if (currentBottomPadding < 38) {
                card.style.paddingBottom = '42px';
            }
            card.dataset.aacpsStockLayout = '1';
        }
        label.style.cssText = 'position:absolute;right:22px;bottom:10px;max-width:70%;margin:0;text-align:right;font-size:12px;font-weight:600;line-height:1.25;color:inherit;pointer-events:none;';
        // Keep the customer-facing stock message intentionally short. The
        // configured pool total and reserved count remain available to the
        // server-side validator, while the form only needs to show what can
        // still be selected for this slot.
        label.textContent = (cfg.availabilityLabel || 'Available :') + ' ' + remaining;

        var buttons = extraCounterControls(card);
        if (buttons.length < 2) {
            return false;
        }
        var minus = buttons[0];
        var plus = buttons[buttons.length - 1];
        plus.dataset.aacpsMax = String(remaining);

        if (!plus.__aacpsLimitBound) {
            plus.addEventListener('click', function (event) {
                var liveCard = findExtraCard(pool.name) || card;
                var liveControls = extraCounterControls(liveCard);
                var livePlus = liveControls.length >= 2 ? liveControls[liveControls.length - 1] : plus;
                var max = parseInt((livePlus.dataset && livePlus.dataset.aacpsMax) || plus.dataset.aacpsMax || '0', 10) || 0;
                if (counterValue(liveCard) >= max) {
                    event.preventDefault();
                    event.stopPropagation();
                    if (event.stopImmediatePropagation) {
                        event.stopImmediatePropagation();
                    }
                    return false;
                }
            }, true);
            plus.__aacpsLimitBound = true;
        }

        var current = counterValue(card);
        if (current > remaining) {
            // The availability AJAX response is authoritative. If Amelia has
            // restored an older selected quantity (for example 8 while only 2
            // remain), actively walk the native minus control down to the
            // remaining stock. The clamp reacquires the Vue row after every
            // render so it cannot stop on a stale DOM node.
            schedulePoolClamp(pool, remaining, 0);
        } else {
            clearPoolClampTimer(pool);
        }

        if (remaining <= 0 || current >= remaining) {
            plus.setAttribute('aria-disabled', 'true');
            try { plus.disabled = true; } catch (e) {}
            plus.style.opacity = '0.45';
            plus.style.pointerEvents = 'none';
            plus.dataset.aacpsBlocked = '1';
        } else {
            plus.removeAttribute('aria-disabled');
            try { plus.disabled = false; } catch (e2) {}
            plus.style.opacity = '';
            plus.style.pointerEvents = '';
            delete plus.dataset.aacpsBlocked;
        }
        return true;
    }

    function stockPoolForPlusControl(control) {
        if (!control || activeStepName() !== 'extras' || !state.latestStockResult || !Array.isArray(state.latestStockResult.pools)) {
            return null;
        }
        for (var i = 0; i < state.latestStockResult.pools.length; i++) {
            var pool = state.latestStockResult.pools[i];
            var card = findExtraCard(pool.name);
            if (!card || !card.contains(control)) {
                continue;
            }
            var controls = extraCounterControls(card);
            if (controls.length >= 2 && controls[controls.length - 1] === control) {
                return {pool: pool, card: card};
            }
        }
        return null;
    }

    function enforceLatestStockOnPlusClick(event, control) {
        var match = stockPoolForPlusControl(control);
        if (!match) {
            return false;
        }
        var remaining = Math.max(0, parseInt(match.pool.remaining, 10) || 0);
        if (counterValue(match.card) >= remaining) {
            event.preventDefault();
            event.stopPropagation();
            if (event.stopImmediatePropagation) {
                event.stopImmediatePropagation();
            }
            applyPoolStock(match.pool);
            return true;
        }
        // Vue may replace the counter controls after incrementing. Re-apply the
        // authoritative limit to the newly-rendered controls immediately.
        window.setTimeout(function () { applyPoolStock(match.pool); }, 0);
        window.setTimeout(function () { applyPoolStock(match.pool); }, 60);
        return false;
    }

    function applyStockResultToDom(result) {
        if (!result || !Array.isArray(result.pools) || activeStepName() !== 'extras') {
            return false;
        }
        var applied = 0;
        result.pools.forEach(function (pool) {
            if (applyPoolStock(pool)) {
                applied++;
            }
        });
        var complete = result.pools.length === 0 || applied === result.pools.length;
        if (complete && state.stockResultKey) {
            state.stockAppliedKey = state.stockResultKey;
        }
        return complete;
    }

    function scheduleStockDomRetry() {
        if (state.stockDomRetryTimer) {
            window.clearTimeout(state.stockDomRetryTimer);
        }
        state.stockDomRetryTimer = window.setTimeout(function () {
            state.stockDomRetryTimer = null;
            if (activeStepName() === 'extras' && state.latestStockResult) {
                applyStockResultToDom(state.latestStockResult);
            }
        }, 120);
    }

    function applyStockForSelectedTime(force) {
        if (activeStepName() !== 'extras') {
            return;
        }
        // Rebuild from the live sidebar/duration every time Extras opens. A
        // previously cached payload can refer to an older date after Back/change.
        var stockPayload = buildStockPayload(state.infoData) || state.stockData || state.infoData;
        if (!stockPayload) {
            return;
        }
        var key = stockPayloadKey(stockPayload);
        if (state.stockResultKey === key && state.latestStockResult) {
            if (!applyStockResultToDom(state.latestStockResult)) {
                scheduleStockDomRetry();
            }
            return;
        }

        // `force` is kept for call-site compatibility, but an identical in-flight
        // or already-completed request is intentionally reused. Slot/duration
        // changes clear the stock keys before reaching this function.
        requestStockPayload(stockPayload).then(function (result) {
            if (!result || !Array.isArray(result.pools) || activeStepName() !== 'extras') {
                return;
            }
            if (!applyStockResultToDom(result)) {
                // Vue can paint the Extra cards just after the step title. Reuse
                // the fetched result and retry the DOM only; never refetch stock.
                scheduleStockDomRetry();
            }
        });
    }

    function processDateFirstFlow() {
        if (!dateFirstEnabledForCurrentService()) {
            return;
        }

        reorderSidebarSteps();
        updateSidebarDateTimeRange();

        if (state.busy) {
            return;
        }
        var step = activeStepName();
        if (step === 'payment') {
            state.paymentReached = true;
        }
        syncPreExtrasSidebarMarker();

        // During a user-requested Back transition we deliberately traverse
        // Amelia's native history/forward path. Do not let the automatic
        // Date-first bounce fight that navigation.
        if (state.userBackNavigating) {
            return;
        }

        // Amelia natively opens Extras after Service. Make this visit transient:
        // clear temporary quantities and move straight to Date & Time.
        if (step === 'extras' && !state.sentToDate && !state.sentBackToExtras) {
            // This is Amelia's native pre-Date Extras visit. Keep the startup
            // bridge identical to the stable dev33 behavior: do not add the
            // heading-only mask here because mutating the root/header during
            // Amelia's first-step mount can leave Extras as the visible first
            // step on Amelia 9.8. The heading mask is only needed after the
            // customer has actually selected Date & Time.
            beginTransitionMask();
            clearInitialExtraCounters();
            state.busy = true;
            state.redirectingToDate = true;
            var usedSidebar = clickSidebarStep('Date & Time');
            window.setTimeout(function () {
                // Some Amelia builds do not allow clicking an incomplete sidebar
                // step. Continue is the safe fallback because Extras are optional.
                if (activeStepName() === 'extras') {
                    clickContinue();
                }
                state.busy = false;
            }, usedSidebar ? 120 : 30);
            return;
        }

        if (step === 'date' && state.redirectingToDate && !state.sentToDate) {
            state.sentToDate = true;
            state.redirectingToDate = false;
            endTransitionMask(false);
            endHeadingTransitionMask(false);
            return;
        }

        if (step === 'info' && state.extrasCompleted) {
            endTransitionMask(false);
            endHeadingTransitionMask(false);
        }

        // DOM fallback for Amelia builds/themes where another script replaces
        // window.ameliaActions after our InitInfoStep hook was installed. If the
        // native Date Continue lands on Information, immediately return to Extras.
        if (step === 'info' && !state.extrasCompleted && !state.forwardingFromExtras) {
            // DOM safety net for themes/builds where the hook is installed late.
            // The retry loop verifies that Extras actually opens instead of
            // assuming one synthetic click succeeded.
            if (!state.waitingForInfoBounce) {
                scheduleInfoToExtrasBounce(state.infoData);
            }
            return;
        }

        // After the selected Date & Time is continued, InitInfoStep stores the
        // appointment payload and redirects back to Extras for real selection.
        if (step === 'extras' && state.sentBackToExtras && !state.extrasCompleted) {
            sharedPoolConfigs().forEach(function (pool) {
                patchLiveExtraMaximum(pool, Math.max(1, parseInt(pool.total, 10) || 1));
            });
            endTransitionMask(false);
            endHeadingTransitionMask(false);
            if (!state.actualExtrasInitialized) {
                // The first native Extras visit is only a transit step before
                // Date & Time. Clear any quantity Amelia carried over so the real
                // post-date Extras step starts at 0 instead of a stale value.
                clearSharedExtraCounters();
                state.actualExtrasInitialized = true;
            }
            applyStockForSelectedTime(false);
            // One DOM-only fallback is enough because the stock request is now
            // prefetched and deduplicated. Mutation handling will also reapply the
            // cached result when Amelia replaces an Extra row.
            window.setTimeout(function () {
                if (activeStepName() === 'extras' && state.latestStockResult) {
                    applyStockResultToDom(state.latestStockResult);
                }
            }, 180);
            return;
        }

        // Amelia's internal order still points Extras -> Date & Time. After the
        // customer finishes Extras, pass through the already-selected Date step
        // and continue to Information without asking for the slot again.
        if (step === 'date' && state.forwardingFromExtras) {
            state.busy = true;
            window.setTimeout(function () {
                clickContinue();
                state.forwardingFromExtras = false;
                state.extrasCompleted = true;
                state.busy = false;
            }, 120);
        }
    }

    function looksLikeHeaderBackButton(target) {
        if (!target || !isVisible(target)) {
            return false;
        }
        var sidebar = findSidebarRoot();
        if (sidebar && sidebar.contains(target)) {
            return false;
        }

        var marker = normalizeText(
            (target.getAttribute('aria-label') || '') + ' ' +
            (target.getAttribute('title') || '') + ' ' +
            (target.innerText || target.textContent || '')
        );
        if (marker === 'back' || marker === 'previous' || marker === 'prev' ||
            marker.indexOf('go back') !== -1 || marker.indexOf('previous step') !== -1) {
            return true;
        }

        var step = activeStepName();
        var titleLabel = step === 'extras' ? 'Extras' :
            (step === 'date' ? 'Date & Time' :
            (step === 'info' ? 'Your Information' :
            (step === 'payment' ? 'Payments' : '')));
        if (!titleLabel) {
            return false;
        }
        var title = findMainStepTitle(titleLabel);
        if (!title) {
            return false;
        }

        var rect = target.getBoundingClientRect();
        var titleRect = title.getBoundingClientRect();
        if (rect.width > 80 || rect.height > 80 || rect.width < 18 || rect.height < 18) {
            return false;
        }
        var verticalDistance = Math.abs((rect.top + rect.height / 2) - (titleRect.top + titleRect.height / 2));
        var horizontalDistance = titleRect.left - rect.right;
        return horizontalDistance >= -15 && horizontalDistance <= 120 && verticalDistance <= 55;
    }

    function waitForStep(expected, callback, attempts) {
        attempts = typeof attempts === 'number' ? attempts : 30;
        var count = 0;
        var timer = window.setInterval(function () {
            count++;
            if (activeStepName() === expected) {
                window.clearInterval(timer);
                reorderSidebarSteps();
                callback(true);
                return;
            }
            if (count >= attempts) {
                window.clearInterval(timer);
                callback(false);
            }
        }, 50);
    }

    function finishUserBack(destination) {
        state.userBackNavigating = false;
        if (state.sidebarMarkerFreezeTarget === destination && !state.sidebarMarkerFreezeReleaseTimer) {
            state.sidebarMarkerFreezeReleaseTimer = window.setTimeout(function () {
                endSidebarMarkerFreeze(false);
            }, 70);
        }
        endTransitionMask(false);
        endHeadingTransitionMask(false);
        reorderSidebarSteps();
        syncPreExtrasSidebarMarker();
        scheduleSidebarOrderGuard();
        if (state.paymentReached && destination !== 'payment') {
            // Amelia may repaint the completed markers once more after returning
            // from Payments. Re-run the post-Payment marker normalizer after that
            // repaint so the visible current step is always hollow and future
            // steps are pending, even before the customer presses Back again.
            window.setTimeout(syncPreExtrasSidebarMarker, 90);
            window.setTimeout(syncPreExtrasSidebarMarker, 220);
        }
        if (destination === 'extras') {
            state.stockAppliedKey = '';
            window.setTimeout(applyStockForSelectedTime, 80);
            window.setTimeout(applyStockForSelectedTime, 220);
        }
    }

    function handleDateFirstBack(step, event) {
        if (!dateFirstEnabledForCurrentService()) {
            return false;
        }

        if (event) {
            event.preventDefault();
            event.stopPropagation();
            if (event.stopImmediatePropagation) {
                event.stopImmediatePropagation();
            }
        }

        if (state.userBackNavigating) {
            return true;
        }
        state.userBackNavigating = true;

        if (step === 'payment') {
            // Date-first changes Amelia's internal history, so its native Payments
            // Back can point at an internal bridge step instead of the customer-
            // visible Information step. Navigate directly to the already-completed
            // Information sidebar item first. Keep the full Payments marker snapshot
            // frozen until Information is truly active so Date/Extras stay checked.
            setPaymentQuietMode(false);
            beginSidebarMarkerFreeze('info');
            state.extrasCompleted = true;
            state.forwardingFromExtras = false;
            state.sentBackToExtras = true;

            function paymentBackNativeFallback() {
                if (!clickHeaderBackButton('Payments')) {
                    state.userBackNavigating = false;
                    endSidebarMarkerFreeze(true);
                    ensureHeaderBackButtonVisual();
                    return;
                }
                waitForStep('info', function (atInfo) {
                    if (atInfo) {
                        finishUserBack('info');
                        return;
                    }
                    // One last direct retry after Amelia has finished the native
                    // repaint. Never fake a successful Back if the panel did not move.
                    if (clickSidebarStep('Your Information')) {
                        waitForStep('info', function (didReachInfo) {
                            if (didReachInfo) {
                                finishUserBack('info');
                            } else {
                                state.userBackNavigating = false;
                                endSidebarMarkerFreeze(true);
                            }
                        }, 12);
                    } else {
                        state.userBackNavigating = false;
                        endSidebarMarkerFreeze(true);
                    }
                }, 12);
            }

            if (clickSidebarStep('Your Information')) {
                waitForStep('info', function (atInfo) {
                    if (atInfo) {
                        finishUserBack('info');
                    } else {
                        paymentBackNativeFallback();
                    }
                }, 12);
                return true;
            }

            paymentBackNativeFallback();
            return true;
        }

        if (step === 'info') {
            beginSidebarMarkerFreeze('extras');
            // Hide only the heading while Amelia internally traverses
            // Information -> Date -> Extras. This prevents the native Date & Time
            // title from flashing for a frame during the custom Back sequence.
            beginHeadingTransitionMask();
            // Amelia's native order is Extras -> Date -> Information.
            // To honor the custom visual order, normally traverse native Back twice:
            // Information -> Date -> Extras. After Payments has already been reached,
            // however, Amelia can keep a different internal history and the native
            // Information Back may point to Payments instead of Date. In that case,
            // prefer the already-completed Extras sidebar step and only fall back to
            // the native two-step traversal if Amelia refuses that direct jump.
            state.extrasCompleted = false;
            state.forwardingFromExtras = false;
            state.sentBackToExtras = true;
            state.stockAppliedKey = '';

            function nativeInfoBackToExtras() {
                if (!clickHeaderBackButton('Your Information')) {
                    state.userBackNavigating = false;
                    endHeadingTransitionMask(true);
                    return;
                }
                waitForStep('date', function (atDate) {
                    if (!atDate) {
                        finishUserBack('extras');
                        return;
                    }
                    if (!clickHeaderBackButton('Date & Time')) {
                        finishUserBack('extras');
                        return;
                    }
                    waitForStep('extras', function () {
                        finishUserBack('extras');
                    });
                });
            }

            if (state.paymentReached && clickSidebarStep('Extras')) {
                waitForStep('extras', function (atExtras) {
                    if (atExtras) {
                        finishUserBack('extras');
                        return;
                    }
                    nativeInfoBackToExtras();
                }, 12);
                return true;
            }

            nativeInfoBackToExtras();
            return true;
        }

        if (step === 'extras') {
            beginSidebarMarkerFreeze('date');
            state.extrasToInfoMarkerLocked = false;
            state.extrasToInfoDateCompletedTemplate = null;
            if (state.extrasToInfoMarkerTimer) {
                window.clearTimeout(state.extrasToInfoMarkerTimer);
                state.extrasToInfoMarkerTimer = null;
            }
            // Visible order is Date & Time -> Extras. With Court Selection in
            // the form, Amelia's native order is Court -> Extras -> Date, so
            // the most reliable way to go *back visually* from the post-Date
            // Extras screen is to let Amelia advance its native Extras step to
            // Date with a one-shot Continue pass-through. Direct sidebar clicks
            // can be ignored on that native step even though Date looks completed.
            // Forms without Court Selection keep the proven direct Date jump first.
            state.extrasCompleted = false;
            state.forwardingFromExtras = false;
            state.sentBackToExtras = true;
            state.stockAppliedKey = '';

            var hasCourtStep = !!findSidebarLabel('Court Selection');
            if (hasCourtStep) {
                if (clickNativeContinue()) {
                    waitForStep('date', function (atDate) {
                        if (atDate) {
                            finishUserBack('date');
                            return;
                        }
                        // Fallback for Amelia builds that suppress the native
                        // Continue transition after the internal Date bounce.
                        clickSidebarStep('Date & Time');
                        waitForStep('date', function () {
                            finishUserBack('date');
                        }, 12);
                    }, 12);
                    return true;
                }

                clickSidebarStep('Date & Time');
                waitForStep('date', function () {
                    finishUserBack('date');
                }, 12);
                return true;
            }

            clickSidebarStep('Date & Time');
            waitForStep('date', function (atDate) {
                if (atDate) {
                    finishUserBack('date');
                    return;
                }
                if (!clickNativeContinue()) {
                    finishUserBack('date');
                    return;
                }
                waitForStep('date', function () {
                    finishUserBack('date');
                }, 12);
            }, 8);
            return true;
        }

        if (step === 'date') {
            // If this form has no Court Selection sidebar step, Date & Time is
            // the first visible step. Never let Amelia's hidden native history
            // send the customer backward to the transient Extras component.
            if (!findSidebarLabel('Court Selection')) {
                state.userBackNavigating = false;
                ensureHeaderBackButtonVisual();
                return true;
            }

            // The custom visible previous step is Court Selection. Prefer a direct
            // sidebar jump so Amelia never renders its native intermediate Extras
            // step. If that build refuses direct navigation, hide only the main
            // panel during the short native Date -> Extras -> Court traversal.
            beginSidebarMarkerFreeze('court');
            var service = state.lastServiceKey || '';
            resetDateFirstFlow(service, true);
            // resetDateFirstFlow clears transient UI state; re-freeze the visible
            // Date markers immediately before Amelia traverses back to Court.
            beginSidebarMarkerFreeze('court');
            state.userBackNavigating = true;

            if (clickSidebarStep('Court Selection')) {
                waitForStep('court', function (atCourt) {
                    if (atCourt) {
                        finishUserBack('court');
                        return;
                    }
                    beginHeadingTransitionMask();
                    beginTransitionMask();
                    if (!clickHeaderBackButton('Date & Time')) {
                        finishUserBack('court');
                        return;
                    }
                    waitForStep('extras', function (atExtras) {
                        if (!atExtras) {
                            finishUserBack('court');
                            return;
                        }
                        if (!clickHeaderBackButton('Extras')) {
                            finishUserBack('court');
                            return;
                        }
                        waitForStep('court', function () {
                            finishUserBack('court');
                        });
                    }, 12);
                }, 6);
                return true;
            }

            beginHeadingTransitionMask();
            beginTransitionMask();
            if (!clickHeaderBackButton('Date & Time')) {
                finishUserBack('court');
                return true;
            }
            waitForStep('extras', function (atExtras) {
                if (!atExtras) {
                    finishUserBack('court');
                    return;
                }
                if (!clickHeaderBackButton('Extras')) {
                    finishUserBack('court');
                    return;
                }
                waitForStep('court', function () {
                    finishUserBack('court');
                });
            }, 12);
            return true;
        }

        state.userBackNavigating = false;
        return false;
    }

    document.addEventListener('click', function (event) {
        if (!dateFirstEnabledForCurrentService()) {
            return;
        }
        var anyTarget = event.target && event.target.closest ? event.target.closest('button,[role="button"],a') : null;
        if (looksLikeHeaderBackButton(anyTarget)) {
            var backStep = activeStepName();

            // Internal programmatic native Back clicks carry one pass-through
            // token. Let Amelia receive those without recursively re-entering the
            // custom handler. Real customer Back clicks (including Payments) are
            // handled by the Date-first navigation below.
            setPaymentQuietMode(false);
            if (state.nativeBackPassThrough > 0) {
                state.nativeBackPassThrough--;
                scheduleSidebarOrderGuard();
                return;
            }

            // Custom visible Back order:
            // Payments -> Information -> Extras -> Date & Time -> Court Selection.
            if (handleDateFirstBack(backStep, event)) {
                return;
            }
            scheduleSidebarOrderGuard();
        }

        var step = activeStepName();
        var clickedControl = event.target && event.target.closest ? event.target.closest('button,[role="button"]') : null;

        if (step === 'extras' && clickedControl && enforceLatestStockOnPlusClick(event, clickedControl)) {
            return;
        }


        var target = clickedControl;
        if (!target || normalizeText(target.innerText || target.textContent) !== 'continue') {
            return;
        }

        if (state.nativeContinuePassThrough > 0) {
            state.nativeContinuePassThrough--;
            scheduleSidebarOrderGuard();
            return;
        }

        if (step === 'court') {
            // Amelia natively advances Court -> Extras -> Date while Xtend shows
            // Court -> Date -> Extras. Freeze Date/Extras as pending before the
            // native Continue handler runs so the hidden Extras bridge cannot
            // flash a hollow current-step ring in the sidebar.
            beginSidebarMarkerFreeze('date');
            // Do not hide the form while the court selection is still visible.
            // The transient native Extras screen is masked only after it actually
            // renders, which avoids the full-form blank screen on Amelia 9.8.
            return;
        }

        if (step === 'date' && !state.extrasCompleted && !state.forwardingFromExtras) {
            beginSidebarMarkerFreeze('extras');
            beginHeadingTransitionMask();
            state.stockData = buildStockPayload(state.infoData);
            state.latestStockResult = null;
            beginTransitionMask();
            // Let Amelia process the selected slot normally. Start a delayed
            // watchdog as well, so even if InitInfoStep is replaced by another
            // script after load, the native Date -> Information transition is
            // still redirected to Extras.
            state.sentToDate = true;
            state.stockAppliedKey = '';
            window.setTimeout(function () {
                if (!state.extrasCompleted && !state.forwardingFromExtras && activeStepName() !== 'extras') {
                    scheduleInfoToExtrasBounce(state.infoData);
                }
            }, 90);
            return;
        }

        if (step === 'extras' && state.sentBackToExtras && !state.extrasCompleted) {
            beginSidebarMarkerFreeze('info');
            // Native Amelia goes Extras -> Date -> Information. Keep the heading
            // masked across the internal Date pass as well, so the customer never
            // sees the native Date & Time title between Extras and Information.
            beginHeadingTransitionMask();
            // Native Amelia goes Extras -> Date -> Information. Keep the main
            // panel hidden during that internal pass so Date & Time does not
            // flash after the customer finishes Extras.
            beginTransitionMask();
            state.forwardingFromExtras = true;
            return;
        }

        if (step === 'info') {
            // Do not freeze/rewrite sidebar markers while Amelia mounts Payments.
            // Amelia already owns the completed/current glyphs here, and keeping
            // Xtend's DOM observer active during the payment skeleton can create a
            // mutation -> requestAnimationFrame -> mutation feedback loop. Enter a
            // hard quiet mode before Amelia's native Continue handler runs.
            endSidebarMarkerFreeze(true);
            setPaymentQuietMode(true);
            state.paymentReached = true;
        }
    }, true);

    function installHooks() {
        installBeforeBookingHook();
        installServiceHook();
        installInfoHook();
        processDateFirstFlow();
    }

    var scheduled = false;
    var observer = null;
    var rootWaitObserver = null;
    var rootWaitTimer = 0;
    var observedRoot = null;

    function ameliaRoot() {
        return document.querySelector('.amelia-v2-booking #amelia-container') || document.querySelector('#amelia-container');
    }

    function cleanupTransientUi() {
        endTransitionMask(true);
        endHeadingTransitionMask(true);
        endSidebarMarkerFreeze(true);
        state.activeSidebarMarkerLocked = false;
        state.courtToDateMarkerLocked = false;
        if (state.courtToDateMarkerTimer) {
            window.clearTimeout(state.courtToDateMarkerTimer);
            state.courtToDateMarkerTimer = null;
        }
        if (state.infoBounceTimer) {
            window.clearTimeout(state.infoBounceTimer);
            state.infoBounceTimer = null;
        }
        if (state.stockDomRetryTimer) {
            window.clearTimeout(state.stockDomRetryTimer);
            state.stockDomRetryTimer = null;
        }
        orderGuardTimers.forEach(function (timer) {
            window.clearTimeout(timer);
        });
        orderGuardTimers = [];
        state.lastDomProcessedStep = '';
        state.paymentFollowupScheduled = false;
        if (state.domProcessTimer) {
            window.clearTimeout(state.domProcessTimer);
            state.domProcessTimer = 0;
        }
        state.domProcessCooldown = false;
        state.domFollowupNeeded = false;
        state.lastMutationStep = '';
        state.stableStepMutations = 0;
        setPaymentQuietMode(false);
    }

    function scheduleDomProcess(delay) {
        if (paymentQuietActive()) {
            return;
        }
        if (state.domProcessCooldown) {
            state.domFollowupNeeded = true;
            return;
        }
        if (state.domProcessTimer) {
            return;
        }

        state.domProcessTimer = window.setTimeout(function () {
            state.domProcessTimer = 0;
            if (paymentQuietActive() || !ameliaRoot()) {
                return;
            }

            var stepBefore = activeStepName();
            var stepChanged = stepBefore !== state.lastDomProcessedStep;
            var transitionActive = !!(
                state.busy ||
                state.redirectingToDate ||
                state.waitingForInfoBounce ||
                state.backtrackingToExtras ||
                state.forwardingFromExtras ||
                state.userBackNavigating
            );
            var stockNeedsPaint = stepBefore === 'extras' &&
                state.latestStockResult &&
                state.stockResultKey &&
                state.stockAppliedKey !== state.stockResultKey;

            // Dev83: once Amelia has settled on the same visible step, ignore its
            // internal Vue child-list churn. The Date-first bridge is driven by
            // Amelia hooks and customer clicks; repeatedly rescanning/repainting the
            // same Date or Extras step only creates a MutationObserver feedback loop.
            if (!stepChanged && !transitionActive && !stockNeedsPaint) {
                state.stableStepMutations++;
                return;
            }

            state.domProcessCooldown = true;
            state.domFollowupNeeded = false;
            state.stableStepMutations = 0;

            // Payments is intentionally quiet; Amelia owns the skeleton/render.
            if (!(stepBefore === 'payment' && state.paymentReached && state.lastDomProcessedStep === 'payment')) {
                processDateFirstFlow();
                ensureHeaderBackButtonVisual();
                state.lastDomProcessedStep = activeStepName() || stepBefore || '';

                if (activeStepName() === 'extras' && state.latestStockResult &&
                    state.stockAppliedKey !== state.stockResultKey) {
                    if (!applyStockResultToDom(state.latestStockResult)) {
                        scheduleStockDomRetry();
                    }
                }

                // Only real step transitions need a delayed sidebar repair.
                if (stepChanged) {
                    window.setTimeout(function () {
                        if (!paymentQuietActive()) {
                            reorderSidebarSteps();
                            syncPreExtrasSidebarMarker();
                            ensureHeaderBackButtonVisual();
                        }
                    }, 90);
                }
            }

            window.setTimeout(function () {
                state.domProcessCooldown = false;
                if (state.domFollowupNeeded && !paymentQuietActive()) {
                    state.domFollowupNeeded = false;
                    scheduleDomProcess(30);
                }
            }, 90);
        }, typeof delay === 'number' ? delay : 45);
    }

    function disconnectDomObservers() {
        if (observer) {
            observer.disconnect();
            observer = null;
        }
        if (rootWaitObserver) {
            rootWaitObserver.disconnect();
            rootWaitObserver = null;
        }
        if (rootWaitTimer) {
            window.clearTimeout(rootWaitTimer);
            rootWaitTimer = 0;
        }
        observedRoot = null;
    }

    function attachRootObserver() {
        var root = ameliaRoot();
        if (!root) {
            if (!rootWaitObserver && document.documentElement) {
                rootWaitObserver = new MutationObserver(function () {
                    var found = ameliaRoot();
                    if (found) {
                        rootWaitObserver.disconnect();
                        rootWaitObserver = null;
                        attachRootObserver();
                    }
                });
                rootWaitObserver.observe(document.documentElement, {childList: true, subtree: true});
                if (!rootWaitTimer) {
                    rootWaitTimer = window.setTimeout(function () {
                        rootWaitTimer = 0;
                        if (!ameliaRoot() && rootWaitObserver) {
                            rootWaitObserver.disconnect();
                            rootWaitObserver = null;
                        }
                    }, 8000);
                }
            }
            return;
        }

        if (rootWaitTimer) {
            window.clearTimeout(rootWaitTimer);
            rootWaitTimer = 0;
        }
        if (observedRoot === root && observer) {
            return;
        }
        if (observer) {
            observer.disconnect();
        }
        observedRoot = root;
        observer = new MutationObserver(function () {
            if (paymentQuietActive()) {
                return;
            }

            // Dev84: the observer is only a transition detector. Reading Amelia's
            // current heading is O(1) and does not force layout. Do not inspect every
            // mutated node or run the full Date-first repair path for stable Vue
            // repaints. Extras gets one exception while a fetched stock result still
            // needs to be painted into newly-created cards.
            var step = activeStepName();
            var transitionActive = !!(
                state.busy || state.redirectingToDate || state.waitingForInfoBounce ||
                state.backtrackingToExtras || state.forwardingFromExtras ||
                state.userBackNavigating
            );
            var stockNeedsPaint = step === 'extras' && state.latestStockResult &&
                state.stockResultKey && state.stockAppliedKey !== state.stockResultKey;

            if (step && step !== state.lastMutationStep) {
                state.lastMutationStep = step;
                scheduleDomProcess(0);
                return;
            }
            if (transitionActive || stockNeedsPaint) {
                scheduleDomProcess(20);
            }
        });
        // Child-list changes are enough for Amelia's Vue step renders and are
        // dramatically cheaper than observing class/disabled attributes across
        // the entire page while the booking component mounts.
        observer.observe(root, {childList: true, subtree: true});
        scheduleDomProcess();
    }

    function initializeFrontend() {
        installHooks();
        attachRootObserver();
    }

    initializeFrontend();
    document.addEventListener('DOMContentLoaded', initializeFrontend, {once: true});
    window.setTimeout(initializeFrontend, 180);
    window.setTimeout(initializeFrontend, 700);

    // A browser Back/Forward cache can preserve inline opacity/pointer-event
    // values from a transition. Always restore the panel before the page is
    // snapshotted, then reconnect only to the fresh Amelia root when restored.
    window.addEventListener('pagehide', function () {
        cleanupTransientUi();
        disconnectDomObservers();
    });
    window.addEventListener('pageshow', function () {
        cleanupTransientUi();
        initializeFrontend();
        window.setTimeout(scheduleDomProcess, 60);
        window.setTimeout(scheduleDomProcess, 300);
    });
    document.addEventListener('visibilitychange', function () {
        if (!document.hidden) {
            cleanupTransientUi();
            attachRootObserver();
            scheduleDomProcess();
        }
    });
})();

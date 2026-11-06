(function () {
    'use strict';

    var config = window.AACPS_RESEND_PENDING || {};
    var debug = window.AACPSResendPendingDebug = {
        version: config.version || '',
        enabled: !!config.enabled,
        loaded: true,
        roots: 0,
        pendingRoots: 0,
        documents: 0,
        shadowRoots: 0,
        editControls: 0,
        pendingCards: 0,
        detailButtons: 0,
        rowMenuButtons: 0,
        buttons: 0,
        lastAppointmentId: 0,
        lastRequestedId: 0,
        lastResolvedAppointmentId: 0,
        lastResolvedFrom: '',
        lastCandidateCount: 0,
        lastResolutionAttempts: [],
        lastContextDetected: {},
        nativeLookupAttempted: false,
        nativeLookupPath: '',
        nativeLookupAppointments: 0,
        nativeLookupPending: 0,
        nativeLookupMatches: 0,
        nativeLookupError: '',
        visibleIdLabels: 0,
        lastIdStrategy: '',
        lastIdCandidate: 0,
        lastScan: 0,
        lastReason: '',
        baselineEmailLogId: 0,
        newestMatchedLogId: 0,
        lastSendEngine: '',
        ameliaNotificationLogs: 0,
        ameliaNotificationLogsSent: 0,
        xtendEmailLogsUpdated: 0
    };

    if (!config.enabled || !config.ajaxUrl || !config.workflowNonce || !window.fetch) {
        debug.lastReason = 'Feature disabled or required browser configuration is unavailable.';
        return;
    }

    var scanTimer = null;
    var periodicTimer = null;
    var observers = [];
    var observedRoots = [];
    var boundDocuments = [];
    var lastRowContext = null;
    var cachedShadowRoots = [];
    var lastShadowDiscovery = 0;

    function normalizeText(value) {
        return String(value || '').replace(/\s+/g, ' ').trim();
    }

    function lowerText(value) {
        return normalizeText(value).toLowerCase();
    }

    function isVisible(element) {
        if (!element || element.nodeType !== 1 || !element.isConnected) {
            return false;
        }
        var doc = element.ownerDocument || document;
        var view = doc.defaultView || window;
        try {
            var style = view.getComputedStyle(element);
            if (!style || style.display === 'none' || style.visibility === 'hidden') {
                return false;
            }
            var rect = element.getBoundingClientRect();
            return !!(rect.width || rect.height || element.getClientRects().length);
        } catch (error) {
            return true;
        }
    }

    function closestControl(element) {
        if (!element || element.nodeType !== 1) {
            return null;
        }
        if (element.matches && element.matches('button, a, [role="button"]')) {
            return element;
        }
        return element.closest ? element.closest('button, a, [role="button"]') : null;
    }

    function controlLabel(element) {
        return lowerText(element && (element.innerText || element.textContent || element.getAttribute && element.getAttribute('aria-label') || ''));
    }

    function containsLabel(element, label) {
        var text = controlLabel(element);
        return text === label || text.indexOf(label) !== -1;
    }

    function getRootDocument(root) {
        if (!root) {
            return document;
        }
        if (root.nodeType === 9) {
            return root;
        }
        return root.ownerDocument || document;
    }

    function uniquePush(list, item) {
        if (item && list.indexOf(item) === -1) {
            list.push(item);
        }
    }

    function collectRoots() {
        var documents = [];
        var roots = [];

        function visitDocument(doc) {
            if (!doc || documents.indexOf(doc) !== -1) {
                return;
            }
            documents.push(doc);
            uniquePush(roots, doc);

            var frames = [];
            try {
                frames = doc.querySelectorAll('iframe, frame');
            } catch (error) {
                frames = [];
            }
            for (var i = 0; i < frames.length; i++) {
                try {
                    if (frames[i].contentDocument) {
                        visitDocument(frames[i].contentDocument);
                    }
                } catch (error) {
                    // Cross-origin frames are intentionally ignored.
                }
            }
        }

        visitDocument(document);

        // Shadow DOM is uncommon in Amelia, so discovering it on every React
        // mutation is unnecessarily expensive. Refresh this cache at most once
        // every ten seconds, then scan the known roots cheaply in between.
        if (!lastShadowDiscovery || Date.now() - lastShadowDiscovery > 10000) {
            cachedShadowRoots = [];
            for (var d = 0; d < documents.length; d++) {
                var elements = [];
                try {
                    elements = documents[d].querySelectorAll('*');
                } catch (error) {
                    elements = [];
                }
                for (var e = 0; e < elements.length; e++) {
                    if (elements[e].shadowRoot) {
                        uniquePush(cachedShadowRoots, elements[e].shadowRoot);
                    }
                }
            }
            lastShadowDiscovery = Date.now();
        }

        for (var s = cachedShadowRoots.length - 1; s >= 0; s--) {
            if (!cachedShadowRoots[s].host || !cachedShadowRoots[s].host.isConnected) {
                cachedShadowRoots.splice(s, 1);
                continue;
            }
            uniquePush(roots, cachedShadowRoots[s]);
        }

        debug.documents = documents.length;
        debug.roots = roots.length;
        debug.shadowRoots = cachedShadowRoots.length;
        return { documents: documents, roots: roots };
    }

    function elementTextWithoutPluginControls(element) {
        if (!element) {
            return '';
        }

        // Our own button contains the word "Pending". Once an appointment
        // changes from Pending to Approved, using element.textContent directly
        // would make the already-inserted button keep the whole card looking
        // Pending forever. Strip our injected controls before evaluating the
        // native Amelia status text.
        try {
            if (element.querySelectorAll && element.cloneNode) {
                var clone = element.cloneNode(true);
                var injected = clone.querySelectorAll('.aacps-resend-pending-button, .aacps-resend-pending-status');
                for (var i = 0; i < injected.length; i++) {
                    if (injected[i] && injected[i].parentNode) {
                        injected[i].parentNode.removeChild(injected[i]);
                    }
                }
                return lowerText(clone.textContent);
            }
        } catch (error) {
            // Fall back to the live text when cloning is not available.
        }
        return lowerText(element.textContent);
    }

    function elementContainsPending(element) {
        return /\bpending\b/.test(elementTextWithoutPluginControls(element));
    }

    function normalizeAppointmentStatus(value) {
        var text = lowerText(value);
        if (text === 'pending') {
            return 'pending';
        }
        if (text === 'approved') {
            return 'approved';
        }
        if (text === 'canceled' || text === 'cancelled') {
            return 'canceled';
        }
        if (text === 'rejected') {
            return 'rejected';
        }
        return '';
    }

    function nearestVisibleAppointmentStatus(edit) {
        if (!edit || !edit.getBoundingClientRect) {
            return '';
        }

        var doc = edit.ownerDocument || document;
        var editRect = edit.getBoundingClientRect();
        var wanted = ['pending', 'approved', 'canceled', 'cancelled', 'rejected'];
        var bestStatus = '';
        var bestScore = Infinity;

        // Amelia keeps the appointment status control close to Edit appointment.
        // Search visible exact status labels and choose the geometrically nearest
        // one. This prevents Pending rows in the dimmed bookings table behind the
        // drawer from being mistaken for the status of the open appointment.
        for (var w = 0; w < wanted.length; w++) {
            var matches = findTextElements(doc, wanted[w]);
            for (var i = 0; i < matches.length; i++) {
                var element = matches[i];
                if (!element || !isVisible(element) || !element.getBoundingClientRect) {
                    continue;
                }
                if (element.closest && element.closest('.aacps-resend-pending-button, .aacps-resend-pending-status')) {
                    continue;
                }

                var status = normalizeAppointmentStatus(element.textContent || '');
                if (!status) {
                    continue;
                }

                var rect = element.getBoundingClientRect();
                var editCenterX = editRect.left + editRect.width / 2;
                var editCenterY = editRect.top + editRect.height / 2;
                var statusCenterX = rect.left + rect.width / 2;
                var statusCenterY = rect.top + rect.height / 2;
                var dx = Math.abs(statusCenterX - editCenterX);
                var dy = Math.abs(statusCenterY - editCenterY);

                // The native status action is part of the same appointment card.
                // A generous bound supports responsive layouts while excluding
                // booking-list status pills far behind the open side drawer.
                if (dx > 650 || dy > 320) {
                    continue;
                }

                var score = dy + dx * 0.35;
                if (score < bestScore) {
                    bestScore = score;
                    bestStatus = status;
                }
            }
        }

        return bestStatus;
    }

    function extractIdFromText(text) {
        var match = normalizeText(text).match(/\bID\s*:\s*(\d+)\b/i);
        return match && match[1] ? (parseInt(match[1], 10) || 0) : 0;
    }

    function extractFirstStandaloneInteger(container) {
        if (!container || !container.querySelectorAll) {
            return 0;
        }
        var candidates = container.querySelectorAll('td, th, [role="cell"], [role="gridcell"], div, span');
        for (var i = 0; i < candidates.length; i++) {
            var text = normalizeText(candidates[i].textContent);
            if (/^\d+$/.test(text)) {
                var value = parseInt(text, 10) || 0;
                if (value > 0) {
                    return value;
                }
            }
        }
        return 0;
    }

    function extractAppointmentId(container) {
        if (!container) {
            return 0;
        }

        var id = extractIdFromText(container.textContent || '');
        if (id) {
            return id;
        }

        var attrs = ['data-appointment-id', 'data-appointmentid', 'data-id'];
        var node = container;
        var hops = 0;
        while (node && node.nodeType === 1 && hops < 5) {
            for (var i = 0; i < attrs.length; i++) {
                var raw = node.getAttribute && node.getAttribute(attrs[i]);
                if (raw && /^\d+$/.test(String(raw))) {
                    return parseInt(raw, 10) || 0;
                }
            }
            node = node.parentElement;
            hops++;
        }

        return 0;
    }

    function findTextElements(root, wanted) {
        var result = [];
        var doc = getRootDocument(root);
        var view = doc.defaultView || window;
        var NodeFilterRef = view.NodeFilter || window.NodeFilter;
        if (!doc.createTreeWalker || !NodeFilterRef) {
            return result;
        }

        var walker;
        try {
            walker = doc.createTreeWalker(root, NodeFilterRef.SHOW_TEXT, null);
        } catch (error) {
            return result;
        }

        var wantedLower = String(wanted || '').toLowerCase();
        var node;
        while ((node = walker.nextNode())) {
            var text = lowerText(node.nodeValue);
            if (!text || text.indexOf(wantedLower) === -1) {
                continue;
            }
            var parent = node.parentElement;
            if (parent && isVisible(parent)) {
                uniquePush(result, parent);
            }
        }
        return result;
    }

    function findEditControls(root) {
        var result = [];
        var controls = [];
        try {
            controls = root.querySelectorAll ? root.querySelectorAll('button, a, [role="button"]') : [];
        } catch (error) {
            controls = [];
        }

        for (var i = 0; i < controls.length; i++) {
            if (isVisible(controls[i]) && containsLabel(controls[i], 'edit appointment')) {
                uniquePush(result, controls[i]);
            }
        }

        if (!result.length) {
            var textElements = findTextElements(root, 'edit appointment');
            for (var j = 0; j < textElements.length; j++) {
                var control = closestControl(textElements[j]) || textElements[j];
                if (isVisible(control)) {
                    uniquePush(result, control);
                }
            }
        }

        return result;
    }

    function commonElementAncestor(first, second) {
        if (!first || !second) {
            return null;
        }
        var seen = [];
        var node = first.nodeType === 1 ? first : first.parentElement;
        var hops = 0;
        while (node && node.nodeType === 1 && hops < 24) {
            seen.push(node);
            node = node.parentElement;
            hops++;
        }

        node = second.nodeType === 1 ? second : second.parentElement;
        hops = 0;
        while (node && node.nodeType === 1 && hops < 24) {
            if (seen.indexOf(node) !== -1) {
                return node;
            }
            node = node.parentElement;
            hops++;
        }
        return null;
    }

    function nearestVisibleIdAbove(edit) {
        if (!edit || !edit.getBoundingClientRect) {
            return null;
        }

        var doc = edit.ownerDocument || document;
        var editRect = edit.getBoundingClientRect();
        var idElements = findTextElements(doc, 'id:');
        var best = null;
        var bestScore = Infinity;
        var visibleIds = 0;

        for (var i = 0; i < idElements.length; i++) {
            var element = idElements[i];
            var idValue = extractIdFromText(element.textContent || '');
            if (!idValue || !isVisible(element) || !element.getBoundingClientRect) {
                continue;
            }
            visibleIds++;
            var rect = element.getBoundingClientRect();

            // The appointment ID in Amelia 9.7 sits above the Edit appointment
            // action. Customer IDs are rendered in a separate card below that
            // action, so never allow an ID below the Edit appointment control to
            // win simply because it is geometrically closer.
            if (rect.top > editRect.top + 8) {
                continue;
            }

            var verticalGap = Math.max(0, editRect.top - rect.bottom);
            var horizontalGap = Math.abs((rect.left + rect.width / 2) - (editRect.left + editRect.width / 2));
            var score = verticalGap + Math.min(horizontalGap, 600) * 0.12;

            if (score < bestScore) {
                bestScore = score;
                best = { id: idValue, element: element, rect: rect, score: score };
            }
        }

        debug.visibleIdLabels = visibleIds;
        debug.lastIdStrategy = best ? 'nearest_visible_id_above_edit' : '';
        debug.lastIdCandidate = best ? best.id : 0;
        return best;
    }

    function nearestPendingAppointmentCard(edit) {
        var nativeStatus = nearestVisibleAppointmentStatus(edit);

        // When Amelia exposes a nearby native status, trust it before looking at
        // ancestor text. The drawer overlays the bookings table, so a broad DOM
        // ancestor can contain unrelated Pending rows even while this appointment
        // itself is Approved.
        if (nativeStatus && nativeStatus !== 'pending') {
            return null;
        }

        // Amelia 9.7 renders the appointment and customer IDs in separate cards.
        // The old fallback used absolute distance and could therefore choose the
        // customer ID below the button (for example ID 175) instead of the
        // appointment ID above it (for example ID 393). Resolve the visible ID
        // above Edit appointment first, then build the appointment surface from
        // the common ancestor of that ID and the action control.
        var idMatch = nearestVisibleIdAbove(edit);
        if (idMatch && idMatch.id) {
            var surface = commonElementAncestor(edit, idMatch.element);
            if (surface && elementContainsPending(surface)) {
                return { card: surface, appointmentId: idMatch.id };
            }

            // Even when Amelia inserts a wrapper between the header and action
            // row, the ID above the Edit appointment control is still the safest
            // displayed identifier. Keep a Pending ancestor for context when one
            // is available.
            var pendingNode = edit;
            var pendingHops = 0;
            while (pendingNode && pendingNode.nodeType === 1 && pendingHops < 26) {
                if (elementContainsPending(pendingNode)) {
                    return { card: pendingNode, appointmentId: idMatch.id };
                }
                pendingNode = pendingNode.parentElement;
                pendingHops++;
            }
        }

        // Legacy fallback for older Amelia layouts that keep the appointment ID
        // inside the same card as the action controls.
        var node = edit;
        var bestPending = null;
        var hops = 0;

        while (node && node.nodeType === 1 && hops < 26) {
            var text = lowerText(node.textContent);
            if (text.indexOf('edit appointment') !== -1 && elementContainsPending(node)) {
                bestPending = node;
                var id = extractAppointmentId(node);
                if (id) {
                    debug.lastIdStrategy = 'legacy_card_id';
                    debug.lastIdCandidate = id;
                    return { card: node, appointmentId: id };
                }
            }
            node = node.parentElement;
            hops++;
        }

        return null;
    }

    function collectResendContext(button) {
        var card = button && button._aacpsAppointmentCard ? button._aacpsAppointmentCard : null;
        if (!card) {
            var node = button;
            var hops = 0;
            while (node && node.nodeType === 1 && hops < 20) {
                var text = lowerText(node.textContent);
                if (text.indexOf('edit appointment') !== -1 && elementContainsPending(node) && extractAppointmentId(node)) {
                    card = node;
                    break;
                }
                node = node.parentElement;
                hops++;
            }
        }

        var cardText = normalizeText(card && card.textContent || '');
        var dateMatch = cardText.match(/\b(January|February|March|April|May|June|July|August|September|October|November|December)\s+\d{1,2},\s+\d{4}\b/i);
        var timeMatch = cardText.match(/\b(\d{1,2}:\d{2}\s*(?:AM|PM))\s*(?:-|–|—)\s*\d{1,2}:\d{2}\s*(?:AM|PM)\b/i);
        if (!timeMatch) {
            timeMatch = cardText.match(/\b(\d{1,2}:\d{2}\s*(?:AM|PM))\b/i);
        }

        var serviceName = '';
        if (card && card.querySelectorAll) {
            var headings = card.querySelectorAll('h1, h2, h3, h4, h5, h6');
            for (var h = 0; h < headings.length; h++) {
                var headingText = normalizeText(headings[h].textContent);
                var headingLower = headingText.toLowerCase();
                if (!headingText || headingText.length > 140 || /^(appointment details|pending|edit appointment|note)$/i.test(headingText)) {
                    continue;
                }
                if (headingLower.indexOf('id:') === 0 || headingLower.indexOf('@') !== -1) {
                    continue;
                }
                serviceName = headingText;
                break;
            }
        }

        var customerEmail = '';
        var scope = card || button;
        var level = 0;
        while (scope && scope.nodeType === 1 && level < 10) {
            var scopeText = normalizeText(scope.textContent || '');
            var emailMatch = scopeText.match(/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i);
            if (emailMatch) {
                customerEmail = emailMatch[0];
                break;
            }
            scope = scope.parentElement;
            level++;
        }

        return {
            date_text: dateMatch ? dateMatch[0] : '',
            start_time: timeMatch ? timeMatch[1] : '',
            customer_email: customerEmail,
            service_name: serviceName
        };
    }

    function parseDrawerDate(dateText) {
        var match = normalizeText(dateText).match(/^(January|February|March|April|May|June|July|August|September|October|November|December)\s+(\d{1,2}),\s+(\d{4})$/i);
        if (!match) {
            return '';
        }
        var months = {
            january: '01', february: '02', march: '03', april: '04', may: '05', june: '06',
            july: '07', august: '08', september: '09', october: '10', november: '11', december: '12'
        };
        var month = months[String(match[1]).toLowerCase()] || '';
        var day = String(parseInt(match[2], 10) || 0).padStart(2, '0');
        return month && day !== '00' ? (match[3] + '-' + month + '-' + day) : '';
    }

    function parseDrawerTime(timeText) {
        var match = normalizeText(timeText).match(/^(\d{1,2}):(\d{2})\s*(AM|PM)$/i);
        if (!match) {
            return '';
        }
        var hour = parseInt(match[1], 10) || 0;
        var minute = parseInt(match[2], 10) || 0;
        var period = String(match[3]).toUpperCase();
        if (hour < 1 || hour > 12 || minute < 0 || minute > 59) {
            return '';
        }
        if (period === 'AM' && hour === 12) {
            hour = 0;
        } else if (period === 'PM' && hour !== 12) {
            hour += 12;
        }
        return String(hour).padStart(2, '0') + ':' + String(minute).padStart(2, '0');
    }

    function collectAppointmentsFromPayload(payload) {
        var out = [];
        var seen = {};
        var root = payload && payload.data && payload.data.appointments !== undefined
            ? payload.data.appointments
            : (payload && payload.appointments !== undefined ? payload.appointments : null);

        function walk(value, depth) {
            if (!value || depth > 8) {
                return;
            }
            if (Array.isArray(value)) {
                for (var i = 0; i < value.length; i++) {
                    walk(value[i], depth + 1);
                }
                return;
            }
            if (typeof value !== 'object') {
                return;
            }

            var id = parseInt(value.id || 0, 10) || 0;
            var start = normalizeText(value.bookingStart || value.booking_start || '');
            if (id && start) {
                if (!seen[id]) {
                    seen[id] = true;
                    out.push(value);
                }
                return;
            }

            Object.keys(value).forEach(function (key) {
                if (key === 'customer' || key === 'provider' || key === 'service' || key === 'location' || key === 'payments') {
                    return;
                }
                walk(value[key], depth + 1);
            });
        }

        walk(root, 0);
        return out;
    }

    function appointmentHasPending(appt) {
        if (!appt || typeof appt !== 'object') {
            return false;
        }
        if (lowerText(appt.status) === 'pending') {
            return true;
        }
        var bookings = Array.isArray(appt.bookings) ? appt.bookings : [];
        for (var i = 0; i < bookings.length; i++) {
            if (lowerText(bookings[i] && bookings[i].status) === 'pending') {
                return true;
            }
        }
        return false;
    }

    function appointmentEmails(appt) {
        var emails = [];
        var bookings = appt && Array.isArray(appt.bookings) ? appt.bookings : [];
        for (var i = 0; i < bookings.length; i++) {
            var email = normalizeText(bookings[i] && bookings[i].customer && bookings[i].customer.email || '').toLowerCase();
            if (email && emails.indexOf(email) === -1) {
                emails.push(email);
            }
        }
        return emails;
    }

    function appointmentServiceName(appt) {
        return normalizeText(appt && appt.service && appt.service.name || '').toLowerCase();
    }

    function callAmeliaList(path, dateIso, page) {
        var query = new URLSearchParams();
        query.set('action', 'wpamelia_api');
        query.set('call', path);
        query.set('dates', dateIso + ',' + dateIso);
        query.set('page', String(page || 1));
        query.set('asArray', '1');
        if (config.ameliaNonce) {
            query.set('ameliaNonce', config.ameliaNonce);
        }
        var endpoint = config.ajaxUrl + (config.ajaxUrl.indexOf('?') === -1 ? '?' : '&') + query.toString();

        return window.fetch(endpoint, {
            method: 'GET',
            credentials: 'same-origin',
            headers: {
                'Accept': 'application/json, text/plain, */*',
                'X-Requested-With': 'XMLHttpRequest'
            }
        }).then(function (response) {
            return response.text().then(function (text) {
                var payload = null;
                try {
                    payload = text ? JSON.parse(text) : null;
                } catch (error) {
                    payload = null;
                }
                var message = payload && payload.message ? String(payload.message) : '';
                var hasError = payload && (payload.error || payload.success === false || (payload.data && payload.data.error));
                if (!response.ok || !payload || hasError || /error|forbidden|unauthor/i.test(message)) {
                    var failure = new Error(message || 'Amelia appointment lookup failed');
                    failure.httpStatus = response.status;
                    throw failure;
                }
                return payload;
            });
        });
    }

    function resolveWithAmeliaList(drawerContext) {
        var dateIso = parseDrawerDate(drawerContext && drawerContext.date_text || '');
        var time24 = parseDrawerTime(drawerContext && drawerContext.start_time || '');
        var expectedEmail = normalizeText(drawerContext && drawerContext.customer_email || '').toLowerCase();
        var expectedService = normalizeText(drawerContext && drawerContext.service_name || '').toLowerCase();

        debug.nativeLookupAttempted = false;
        debug.nativeLookupPath = '';
        debug.nativeLookupAppointments = 0;
        debug.nativeLookupPending = 0;
        debug.nativeLookupMatches = 0;
        debug.nativeLookupError = '';

        if (!dateIso || !time24) {
            return Promise.resolve({ appointmentId: 0, source: '', candidateCount: 0 });
        }

        debug.nativeLookupAttempted = true;

        function runPath(path) {
            debug.nativeLookupPath = path;
            return callAmeliaList(path, dateIso, 1).then(function (payload) {
                var appointments = collectAppointmentsFromPayload(payload);
                debug.nativeLookupAppointments = appointments.length;

                var pending = appointments.filter(appointmentHasPending);
                debug.nativeLookupPending = pending.length;

                var exactTime = pending.filter(function (appt) {
                    var start = normalizeText(appt.bookingStart || appt.booking_start || '');
                    return start.indexOf(dateIso + ' ' + time24) === 0;
                });

                var candidates = exactTime;
                if (expectedEmail && candidates.length > 1) {
                    var emailMatches = candidates.filter(function (appt) {
                        var emails = appointmentEmails(appt);
                        return emails.length && emails.indexOf(expectedEmail) !== -1;
                    });
                    if (emailMatches.length) {
                        candidates = emailMatches;
                    }
                }

                if (expectedService && candidates.length > 1) {
                    var serviceMatches = candidates.filter(function (appt) {
                        var service = appointmentServiceName(appt);
                        return service && service === expectedService;
                    });
                    if (serviceMatches.length) {
                        candidates = serviceMatches;
                    }
                }

                // When Amelia returned customer/service details, a mismatch is
                // meaningful even if only one appointment shares the time.
                if (expectedEmail && candidates.length === 1) {
                    var oneEmails = appointmentEmails(candidates[0]);
                    if (oneEmails.length && oneEmails.indexOf(expectedEmail) === -1) {
                        candidates = [];
                    }
                }
                if (expectedService && candidates.length === 1) {
                    var oneService = appointmentServiceName(candidates[0]);
                    if (oneService && oneService !== expectedService) {
                        candidates = [];
                    }
                }

                debug.nativeLookupMatches = candidates.length;
                return {
                    appointmentId: candidates.length === 1 ? (parseInt(candidates[0].id || 0, 10) || 0) : 0,
                    source: candidates.length === 1 ? 'amelia_native_list' : '',
                    candidateCount: candidates.length
                };
            });
        }

        return runPath('/appointments').catch(function (firstError) {
            return runPath('/api/v1/appointments').catch(function (secondError) {
                debug.nativeLookupError = (secondError && secondError.message) || (firstError && firstError.message) || 'Lookup failed';
                return { appointmentId: 0, source: '', candidateCount: 0 };
            });
        });
    }

    function postPlugin(action, fields) {
        var body = new URLSearchParams();
        body.set('action', action);
        body.set('nonce', config.workflowNonce);
        Object.keys(fields || {}).forEach(function (key) {
            body.set(key, String(fields[key] == null ? '' : fields[key]));
        });

        return window.fetch(config.ajaxUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
                'Accept': 'application/json'
            },
            body: body.toString()
        }).then(function (response) {
            return response.json().catch(function () {
                return null;
            }).then(function (payload) {
                if (!response.ok || !payload || payload.success !== true) {
                    var message = payload && payload.data && payload.data.message ? payload.data.message : config.failed;
                    var failure = new Error(message || 'Request failed');
                    failure.data = payload && payload.data ? payload.data : {};
                    throw failure;
                }
                return payload.data || {};
            });
        });
    }

    function setMessage(button, message, type) {
        var parent = button.parentElement || button;
        var status = parent.querySelector && parent.querySelector('.aacps-resend-pending-status');
        if (!status) {
            status = (button.ownerDocument || document).createElement('span');
            status.className = 'aacps-resend-pending-status';
            parent.appendChild(status);
        }
        status.textContent = message || '';
        status.setAttribute('data-status', type || 'info');
    }

    function handleClick(button, appointmentId) {
        if (button.disabled) {
            return;
        }
        if (!window.confirm(config.confirm || 'Resend Pending email?')) {
            return;
        }

        var original = button.textContent;
        button.disabled = true;
        button.textContent = config.sendingLabel || 'Sending…';
        setMessage(button, '', 'info');

        var prepared = null;
        debug.lastRequestedId = appointmentId;
        debug.lastResolvedAppointmentId = 0;
        debug.lastResolvedFrom = '';
        debug.lastCandidateCount = 0;
        debug.lastResolutionAttempts = [];
        debug.baselineEmailLogId = 0;
        debug.newestMatchedLogId = 0;
        debug.lastSendEngine = '';
        debug.ameliaNotificationLogs = 0;
        debug.ameliaNotificationLogsSent = 0;
        debug.xtendEmailLogsUpdated = 0;
        var drawerContext = collectResendContext(button);
        debug.lastContextDetected = {
            date: !!drawerContext.date_text,
            time: !!drawerContext.start_time,
            email: !!drawerContext.customer_email,
            service: !!drawerContext.service_name
        };
        resolveWithAmeliaList(drawerContext)
            .then(function (nativeResolution) {
                debug.lastCandidateCount = nativeResolution && nativeResolution.candidateCount ? nativeResolution.candidateCount : 0;
                if (nativeResolution && nativeResolution.appointmentId) {
                    debug.lastResolvedAppointmentId = nativeResolution.appointmentId;
                    debug.lastResolvedFrom = nativeResolution.source || 'amelia_native_list';
                }
                return postPlugin('aacps_prepare_pending_resend', {
                    appointment_id: appointmentId,
                    resolved_appointment_id: nativeResolution && nativeResolution.appointmentId ? nativeResolution.appointmentId : 0,
                    date_text: drawerContext.date_text,
                    start_time: drawerContext.start_time,
                    customer_email: drawerContext.customer_email,
                    service_name: drawerContext.service_name
                });
            })
            .then(function (data) {
                prepared = data;
                debug.lastResolvedAppointmentId = data.appointmentId || appointmentId;
                debug.lastResolvedFrom = data.resolvedFrom || 'appointment';
                debug.lastCandidateCount = 1;
                debug.lastResolutionAttempts = [];
                debug.baselineEmailLogId = parseInt(data.baselineEmailLogId || 0, 10) || 0;
                return postPlugin('aacps_execute_pending_resend', {
                    appointment_id: data.appointmentId || appointmentId,
                    customer_email: drawerContext.customer_email
                });
            })
            .then(function (sendResult) {
                debug.lastSendEngine = sendResult && sendResult.engine ? String(sendResult.engine) : '';
                debug.ameliaNotificationLogs = parseInt(sendResult && sendResult.ameliaNotificationLogs || 0, 10) || 0;
                debug.ameliaNotificationLogsSent = parseInt(sendResult && sendResult.ameliaNotificationLogsSent || 0, 10) || 0;
                debug.xtendEmailLogsUpdated = parseInt(sendResult && sendResult.xtendEmailLogsUpdated || 0, 10) || 0;
                return new Promise(function (resolve) { window.setTimeout(resolve, 250); });
            })
            .then(function () {
                return postPlugin('aacps_verify_pending_resend', {
                    appointment_id: prepared && prepared.appointmentId ? prepared.appointmentId : appointmentId,
                    started_at: prepared && prepared.startedAt ? prepared.startedAt : Math.floor(Date.now() / 1000)
                });
            })
            .then(function (result) {
                debug.baselineEmailLogId = parseInt(result.baselineEmailLogId || debug.baselineEmailLogId || 0, 10) || 0;
                debug.newestMatchedLogId = parseInt(result.newestMatchedLogId || 0, 10) || 0;
                if (!result.stillPending) {
                    setMessage(button, config.notPending || 'Appointment is no longer Pending.', 'error');
                    return;
                }
                if (!result.emailLoggingEnabled) {
                    setMessage(button, config.loggingDisabled || 'Request completed.', 'warning');
                    return;
                }
                if (result.emailLogged) {
                    setMessage(button, config.success || 'Pending email submitted.', 'success');
                    return;
                }
                setMessage(button, config.notLogged || 'Amelia did not generate a new Pending email. Check the Amelia Pending notification settings.', 'warning');
            })
            .catch(function (error) {
                if (error && error.data) {
                    debug.lastCandidateCount = parseInt(error.data.candidateCount || 0, 10) || 0;
                    debug.lastResolutionAttempts = Array.isArray(error.data.resolutionAttempts) ? error.data.resolutionAttempts : [];
                    debug.lastContextDetected = error.data.contextDetected || debug.lastContextDetected || {};
                }
                if (prepared) {
                    postPlugin('aacps_verify_pending_resend', {
                        appointment_id: prepared.appointmentId || appointmentId,
                        started_at: prepared.startedAt || Math.floor(Date.now() / 1000)
                    }).catch(function () { return null; });
                }
                setMessage(button, (error && error.message) ? error.message : (config.failed || 'Request failed.'), 'error');
            })
            .finally(function () {
                button.disabled = false;
                button.textContent = original || config.label || 'Resend Pending Email';
            });
    }

    function makeButtonLike(reference, appointmentId, extraClass) {
        var doc = reference.ownerDocument || document;
        var button = doc.createElement(reference.tagName && reference.tagName.toLowerCase() === 'a' ? 'a' : 'button');
        if (button.tagName.toLowerCase() === 'button') {
            button.type = 'button';
        } else {
            button.href = '#';
        }
        button.className = (reference.className ? String(reference.className) + ' ' : '') + 'aacps-resend-pending-button ' + (extraClass || '');
        button.textContent = config.label || 'Resend Pending Email';
        button.setAttribute('data-appointment-id', String(appointmentId));
        button.setAttribute('data-aacps-action', 'resend-pending');
        button.addEventListener('click', function (event) {
            event.preventDefault();
            event.stopPropagation();
            handleClick(button, appointmentId);
        });
        return button;
    }

    function injectDetailButton(edit, card, appointmentId) {
        if (!edit || !card || !appointmentId) {
            return false;
        }
        var existing = card.querySelector && card.querySelector('.aacps-resend-pending-button[data-appointment-id="' + appointmentId + '"]');
        if (existing) {
            return true;
        }

        var button = makeButtonLike(edit, appointmentId, 'aacps-resend-pending-detail');
        button._aacpsAppointmentCard = card;
        button._aacpsEditControl = edit;
        var parent = edit.parentElement || card;
        if (edit.nextSibling) {
            parent.insertBefore(button, edit.nextSibling);
        } else {
            parent.appendChild(button);
        }
        debug.lastAppointmentId = appointmentId;
        return true;
    }

    function removeStaleDetailButtons(root) {
        if (!root || !root.querySelectorAll) {
            return 0;
        }

        var removed = 0;
        var buttons = root.querySelectorAll('.aacps-resend-pending-detail');
        for (var i = 0; i < buttons.length; i++) {
            var button = buttons[i];
            var card = button._aacpsAppointmentCard || null;

            if (!card || !card.isConnected) {
                var node = button.parentElement;
                var hops = 0;
                while (node && node.nodeType === 1 && hops < 24) {
                    var text = lowerText(node.textContent);
                    if (text.indexOf('edit appointment') !== -1) {
                        card = node;
                        break;
                    }
                    node = node.parentElement;
                    hops++;
                }
            }

            // Remove the control as soon as Amelia's nearby native status is no
            // longer Pending. This is intentionally based on the status control
            // beside Edit appointment, not broad drawer/page text, because the
            // dimmed bookings table behind the drawer can contain other Pending
            // rows that are unrelated to the open appointment.
            var editControl = button._aacpsEditControl || null;
            if (!editControl || !editControl.isConnected) {
                var parent = button.parentElement;
                if (parent && parent.querySelectorAll) {
                    var nearbyControls = parent.querySelectorAll('button, a, [role="button"]');
                    for (var n = 0; n < nearbyControls.length; n++) {
                        if (containsLabel(nearbyControls[n], 'edit appointment')) {
                            editControl = nearbyControls[n];
                            break;
                        }
                    }
                }
            }

            var nativeStatus = editControl ? nearestVisibleAppointmentStatus(editControl) : '';
            var shouldRemove = nativeStatus ? nativeStatus !== 'pending' : (card && !elementContainsPending(card));

            if (shouldRemove) {
                var statusMessage = button.parentElement && button.parentElement.querySelector('.aacps-resend-pending-status');
                if (statusMessage && statusMessage.parentNode) {
                    statusMessage.parentNode.removeChild(statusMessage);
                }
                if (button.parentNode) {
                    button.parentNode.removeChild(button);
                    removed++;
                }
            }
        }
        return removed;
    }

    function scanDetailButtons(roots) {
        var editCount = 0;
        var pendingCards = 0;
        var inserted = 0;
        var removed = 0;

        for (var c = 0; c < roots.length; c++) {
            removed += removeStaleDetailButtons(roots[c]);
        }

        for (var r = 0; r < roots.length; r++) {
            var edits = findEditControls(roots[r]);
            editCount += edits.length;
            for (var i = 0; i < edits.length; i++) {
                var match = nearestPendingAppointmentCard(edits[i]);
                if (!match || !match.appointmentId) {
                    continue;
                }
                pendingCards++;
                if (injectDetailButton(edits[i], match.card, match.appointmentId)) {
                    inserted++;
                }
            }
        }

        debug.editControls = editCount;
        debug.pendingCards = pendingCards;
        debug.pendingRoots = pendingCards;
        debug.detailButtons = inserted;
        debug.staleDetailButtonsRemoved = removed;
    }

    function findRowFromTarget(target) {
        var control = closestControl(target) || target;
        var node = control;
        var best = null;
        var hops = 0;

        while (node && node.nodeType === 1 && hops < 14) {
            var text = lowerText(node.textContent);
            if (elementContainsPending(node)) {
                var standalone = extractFirstStandaloneInteger(node);
                if (standalone) {
                    best = { row: node, appointmentId: standalone };
                    break;
                }
                var id = extractAppointmentId(node);
                if (id) {
                    best = { row: node, appointmentId: id };
                    break;
                }
            }
            node = node.parentElement;
            hops++;
        }
        return best;
    }

    function capturePossibleRowMenuClick(event) {
        var target = event.target && event.target.nodeType === 1 ? event.target : null;
        if (!target) {
            return;
        }
        var control = closestControl(target) || target;
        var label = controlLabel(control);
        var aria = lowerText(control.getAttribute && control.getAttribute('aria-label'));
        var title = lowerText(control.getAttribute && control.getAttribute('title'));
        var looksLikeMore = label === '...' || label === '⋯' || label === '…' || aria.indexOf('more') !== -1 || title.indexOf('more') !== -1;

        if (!looksLikeMore) {
            return;
        }

        var context = findRowFromTarget(control);
        if (context && context.appointmentId) {
            lastRowContext = {
                appointmentId: context.appointmentId,
                timestamp: Date.now(),
                document: control.ownerDocument || document
            };
            debug.lastAppointmentId = context.appointmentId;
            scheduleScan();
        }
    }

    function findActionMenus(doc) {
        var menus = [];
        var roots = [doc];
        var potential = [];
        try {
            potential = doc.querySelectorAll('[role="menu"], [class*="dropdown"], [class*="popover"], [class*="menu"], [class*="Menu"]');
        } catch (error) {
            potential = [];
        }
        for (var i = 0; i < potential.length; i++) {
            var text = lowerText(potential[i].textContent);
            if (isVisible(potential[i]) && text.indexOf('edit appointment') !== -1 && text.indexOf('delete appointment') !== -1) {
                uniquePush(menus, potential[i]);
            }
        }

        if (!menus.length) {
            var edits = findTextElements(doc, 'edit appointment');
            for (var j = 0; j < edits.length; j++) {
                var node = edits[j];
                var hops = 0;
                while (node && node.nodeType === 1 && hops < 8) {
                    var menuText = lowerText(node.textContent);
                    if (menuText.indexOf('edit appointment') !== -1 && menuText.indexOf('delete appointment') !== -1 && isVisible(node)) {
                        uniquePush(menus, node);
                        break;
                    }
                    node = node.parentElement;
                    hops++;
                }
            }
        }
        return menus;
    }

    function injectRowMenuButtons(documents) {
        var inserted = 0;
        if (!lastRowContext || Date.now() - lastRowContext.timestamp > 10000) {
            debug.rowMenuButtons = document.querySelectorAll('.aacps-resend-pending-menu').length;
            return;
        }

        for (var d = 0; d < documents.length; d++) {
            var menus = findActionMenus(documents[d]);
            for (var m = 0; m < menus.length; m++) {
                if (menus[m].querySelector('.aacps-resend-pending-menu')) {
                    continue;
                }
                var editControls = findEditControls(menus[m]);
                if (!editControls.length) {
                    continue;
                }
                var edit = editControls[0];
                var button = makeButtonLike(edit, lastRowContext.appointmentId, 'aacps-resend-pending-menu');
                var parent = edit.parentElement || menus[m];
                if (edit.nextSibling) {
                    parent.insertBefore(button, edit.nextSibling);
                } else {
                    parent.appendChild(button);
                }
                inserted++;
            }
        }

        debug.rowMenuButtons = document.querySelectorAll('.aacps-resend-pending-menu').length;
    }

    function observeRoot(root) {
        if (!root || observedRoots.indexOf(root) !== -1 || !window.MutationObserver) {
            return;
        }
        observedRoots.push(root);
        try {
            var observer = new MutationObserver(scheduleScan);
            observer.observe(root, { childList: true, subtree: true });
            observers.push(observer);
        } catch (error) {
            // Some document fragments cannot be observed; periodic scanning remains.
        }
    }

    function bindDocument(doc) {
        if (!doc || boundDocuments.indexOf(doc) !== -1) {
            return;
        }
        boundDocuments.push(doc);
        try {
            doc.addEventListener('click', capturePossibleRowMenuClick, true);
        } catch (error) {
            // Ignore inaccessible/cross-origin documents.
        }
    }

    function scan() {
        scanTimer = null;
        var collected = collectRoots();
        for (var i = 0; i < collected.roots.length; i++) {
            observeRoot(collected.roots[i]);
        }
        for (var j = 0; j < collected.documents.length; j++) {
            bindDocument(collected.documents[j]);
        }

        scanDetailButtons(collected.roots);
        injectRowMenuButtons(collected.documents);

        var totalButtons = 0;
        for (var d = 0; d < collected.documents.length; d++) {
            try {
                totalButtons += collected.documents[d].querySelectorAll('.aacps-resend-pending-button').length;
            } catch (error) {
                // Ignore.
            }
        }
        debug.version = config.version || debug.version;
        debug.buttons = totalButtons;
        debug.lastScan = Date.now();
        debug.lastReason = totalButtons ? 'Resend Pending Email control detected.' : (debug.editControls ? 'Edit Appointment was detected but no Pending appointment ID could be matched.' : 'No visible Edit Appointment control is currently open.');
    }

    function scheduleScan() {
        if (scanTimer) {
            window.clearTimeout(scanTimer);
        }
        scanTimer = window.setTimeout(scan, 160);
    }

    function start() {
        scan();
        // Amelia is a React SPA and can render drawer/menu content after the
        // document mutation that triggered navigation. A low-frequency fallback
        // keeps the enhancement reliable without the expensive whole-DOM scan
        // used in 1.8.7.
        periodicTimer = window.setInterval(scan, 1200);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', start, { once: true });
    } else {
        start();
    }
}());

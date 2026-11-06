(function () {
    'use strict';

    var cfg = window.AACPS_BOOKING_CREATED_TIME || {};
    if (!cfg.enabled || !cfg.ajaxUrl || !cfg.nonce) {
        return;
    }

    var cache = new Map();
    var requested = new Set();
    var queuedIds = new Set();
    var scanTimer = null;
    var requestTimer = null;
    // Header dragging can reorder Amelia's headers without reordering Vue's row
    // children. Keep Vue's native DOM untouched and temporarily project the
    // existing cells into the matching visual columns with CSS order/grid tracks.
    var tableStates = new WeakMap();
    var rowSnapshots = new WeakMap();
    var visualRows = new WeakMap();
    var nativeStyleSnapshots = new WeakMap();
    var createdFilter = {
        active: false,
        loading: false,
        ids: new Set(),
        total: 0,
        truncated: false,
        from: '',
        to: '',
        requestToken: 0,
        seekTimer: null,
        seekActive: false,
        seekPhase: '',
        seekSteps: 0,
        seekWaitingFromPage: 0,
        seekWaitingUntil: 0,
        seekWaitingSignature: '',
        seekTargetPage: 0,
        seekFallbackStage: 0,
        seekVisitedPages: new Set(),
        seekVisitedSignatures: new Set(),
        seekStartedAt: 0,
        seekExhausted: false,
        nativeMode: false,
        nativeLoading: false,
        nativePreviousAppointments: null,
        nativeStore: null
    };

    var debug = window.AACPSBookingCreatedTimeDebug = {
        version: cfg.version || '',
        loaded: true,
        enabled: true,
        modernTables: 0,
        legacyTables: 0,
        matchingTables: 0,
        rows: 0,
        ids: [],
        requested: [],
        responseCount: 0,
        rendered: 0,
        columnMismatchRows: 0,
        visualReorderedRows: 0,
        columnRefreshScheduled: false, // Kept for older console diagnostics; always false.
        filterSeek: {},
        lastError: ''
    };

    function normalize(value) {
        return String(value || '').replace(/\s+/g, ' ').trim().toLowerCase();
    }

    function visible(el) {
        if (!el || !el.isConnected) return false;
        var style = window.getComputedStyle(el);
        return style.display !== 'none' && style.visibility !== 'hidden';
    }

    function actuallyVisible(el) {
        if (!visible(el)) return false;
        var rect = el.getBoundingClientRect ? el.getBoundingClientRect() : null;
        return !!(rect && rect.width > 0 && rect.height > 0);
    }

    function directChildren(parent, selector) {
        if (!parent) return [];
        return Array.prototype.filter.call(parent.children || [], function (child) {
            return child.matches && child.matches(selector);
        });
    }

    function findModernColumnIndexes(tableRoot) {
        var headerRow = tableRoot.querySelector('.am-table__header__row');
        if (!headerRow) return null;

        var headers = directChildren(headerRow, '.am-table__header__cell');
        if (!headers.length) return null;

        var idIndex = -1;
        var createdIndex = -1;
        for (var i = 0; i < headers.length; i++) {
            var label = normalize(headers[i].textContent);
            if (label === 'id') idIndex = i;
            if (label === 'created on' || label === 'created') createdIndex = i;
        }

        return idIndex >= 0 && createdIndex >= 0
            ? { id: idIndex, created: createdIndex }
            : null;
    }

    function findLegacyColumnIndexes(tableRoot) {
        var headerRows = tableRoot.querySelectorAll('.el-table__header-wrapper thead tr, thead tr');
        for (var r = 0; r < headerRows.length; r++) {
            var headers = directChildren(headerRows[r], 'th');
            if (!headers.length) continue;

            var idIndex = -1;
            var createdIndex = -1;
            for (var i = 0; i < headers.length; i++) {
                var label = normalize(headers[i].textContent);
                if (label === 'id') idIndex = i;
                if (label === 'created on' || label === 'created') createdIndex = i;
            }

            if (idIndex >= 0 && createdIndex >= 0) {
                return { id: idIndex, created: createdIndex };
            }
        }
        return null;
    }

    function appointmentIdFromCell(cell) {
        if (!cell) return 0;
        var match = String(cell.textContent || '').match(/\b(\d+)\b/);
        return match ? parseInt(match[1], 10) || 0 : 0;
    }

    function forcePlainCreatedStyle(element, forceTextColor) {
        if (!element || !element.style) return;
        if (!nativeStyleSnapshots.has(element)) {
            // Record only the properties we change: Vue can update a cell's
            // width/position during a drag, and reverting its whole style
            // attribute would discard those unrelated native changes.
            var saved = {};
            ['background', 'background-color', 'background-image', 'box-shadow', 'color']
                .forEach(function (property) {
                    saved[property] = {
                        value: element.style.getPropertyValue(property),
                        priority: element.style.getPropertyPriority(property)
                    };
                });
            nativeStyleSnapshots.set(element, saved);
        }
        element.style.setProperty('background', 'transparent', 'important');
        element.style.setProperty('background-color', 'transparent', 'important');
        element.style.setProperty('background-image', 'none', 'important');
        element.style.setProperty('box-shadow', 'none', 'important');
        if (forceTextColor) element.style.setProperty('color', '#000', 'important');
    }

    function restoreNativeStyle(element) {
        if (!element || !nativeStyleSnapshots.has(element)) return;
        var saved = nativeStyleSnapshots.get(element);
        ['background', 'background-color', 'background-image', 'box-shadow', 'color']
            .forEach(function (property) {
                var original = saved[property];
                if (original.value) {
                    element.style.setProperty(property, original.value, original.priority);
                } else {
                    element.style.removeProperty(property);
                }
            });
        nativeStyleSnapshots.delete(element);
    }

    // Do not delete native Vue children. Earlier versions used
    // target.textContent = '', which removed Vue-owned nodes and allowed a
    // column drag to reuse the wrong content (for example Customer -> Created).
    function nativeCellText(cell, modern) {
        if (!cell) return '';
        var target = modern
            ? (cell.querySelector('.am-table__body__cell__content') || cell)
            : (cell.querySelector('.cell > .am-flex') || cell.querySelector('.cell') || cell);
        var copy = target.cloneNode(true);
        copy.querySelectorAll('.aacps-booking-created-display').forEach(function (node) {
            node.remove();
        });
        return String(copy.textContent || '').replace(/\s+/g, ' ').trim();
    }

    function looksLikeNativeDate(cell, modern) {
        var value = nativeCellText(cell, modern);
        if (!value) return true; // A native loading placeholder is also safe.
        return /\b(?:19|20)\d{2}\b/.test(value)
            || /\b\d{1,2}[\/.-]\d{1,2}[\/.-]\d{2,4}\b/.test(value);
    }

    function cleanCreatedCell(cell, modern) {
        if (!cell) return;
        var target = modern
            ? (cell.querySelector('.am-table__body__cell__content') || cell)
            : (cell.querySelector('.cell > .am-flex') || cell.querySelector('.cell') || cell);
        target.querySelectorAll('.aacps-booking-created-display').forEach(function (node) {
            node.remove();
        });
        target.classList.remove('aacps-booking-created-cell-content');
        cell.classList.remove('aacps-booking-created-cell', 'aacps-booking-created-pending');
        delete cell.dataset.aacpsAppointmentId;
        restoreNativeStyle(cell);
        if (target !== cell) restoreNativeStyle(target);
    }

    function markedCreatedCell(cells, appointmentId, modern) {
        var result = null;
        cells.forEach(function (cell) {
            if (!cell.classList.contains('aacps-booking-created-cell')
                && !cell.classList.contains('aacps-booking-created-pending')) return;
            if (cell.dataset.aacpsAppointmentId !== String(appointmentId)) {
                cleanCreatedCell(cell, modern); // Recycled Vue row, not this booking.
                return;
            }
            if (!result) result = cell;
        });
        return result;
    }

    function headerLabels(root, modern) {
        var header = modern
            ? root.querySelector('.am-table__header__row')
            : root.querySelector('.el-table__header-wrapper thead tr, thead tr');
        return header ? directChildren(header, modern ? '.am-table__header__cell' : 'th')
            .map(function (cell) { return normalize(cell.textContent); }) : [];
    }

    function columnReorderPlan(state, labels) {
        if (!state || !state.headers || !state.headers.length
            || state.headers.length !== labels.length
            || state.headers.join('|') === labels.join('|')) return null;

        var used = new Set();
        var targets = state.headers.map(function (label) {
            // Match duplicate or unlabeled columns by occurrence, not just name.
            for (var i = 0; i < labels.length; i++) {
                if (!used.has(i) && labels[i] === label) {
                    used.add(i);
                    return i;
                }
            }
            return -1;
        });
        if (targets.some(function (target) { return target < 0; })) return null;
        var oldCreatedIndex = state.headers.indexOf('created on');
        if (oldCreatedIndex < 0) oldCreatedIndex = state.headers.indexOf('created');
        return {
            targets: targets,
            oldCreatedIndex: oldCreatedIndex,
            signature: labels.join('|')
        };
    }

    function rememberRow(row, cells, labels, modern) {
        rowSnapshots.set(row, {
            signature: labels.join('|'),
            values: cells.map(function (cell) { return normalize(nativeCellText(cell, modern)); })
        });
    }

    // A Vue update can rewrite existing cell content instead of moving nodes.
    // Distinguish that case from the old order using the last aligned values.
    // Do not use Created On / Date as evidence: the two may contain the same day.
    function rowContentDirection(row, cells, plan, state, modern) {
        var snapshot = rowSnapshots.get(row);
        if (!snapshot || snapshot.signature !== state.headers.join('|')) return '';
        var oldMatches = 0;
        var newMatches = 0;
        for (var i = 0; i < plan.targets.length; i++) {
            var target = plan.targets[i];
            var label = state.headers[i];
            var expected = snapshot.values[i];
            if (i === target || !expected || expected.length < 3
                || label === 'created on' || label === 'created'
                || label === 'date' || label === 'id') continue;
            var oldActual = normalize(nativeCellText(cells[i], modern));
            var newActual = normalize(nativeCellText(cells[target], modern));
            if (oldActual === newActual) continue;
            if (oldActual === expected) oldMatches += 1;
            if (newActual === expected) newMatches += 1;
        }
        if (oldMatches > newMatches) return 'old';
        if (newMatches > oldMatches) return 'new';
        return '';
    }

    function restoreVisualRow(row) {
        var previous = visualRows.get(row);
        if (!previous) return;
        previous.cells.forEach(function (item) {
            if (!item.cell || !item.cell.style) return;
            ['order', 'grid-column-start'].forEach(function (property) {
                var old = item[property];
                if (old.value) item.cell.style.setProperty(property, old.value, old.priority);
                else item.cell.style.removeProperty(property);
            });
        });
        visualRows.delete(row);
    }

    function presentReorderedRow(row, cells, plan) {
        var display = window.getComputedStyle(row).display;
        var grid = display === 'grid' || display === 'inline-grid';
        var flex = display === 'flex' || display === 'inline-flex';
        // Native <tr> / table-row layout cannot use CSS order. Do not mutate
        // Vue-owned cell nodes or force a new layout on unsupported versions.
        if ((!grid && !flex) || cells.length !== plan.targets.length) return false;
        var existing = visualRows.get(row);
        if (existing && existing.signature === plan.signature
            && existing.cells.length === cells.length
            && existing.cells.every(function (item, i) {
                return item.cell === cells[i]
                    && item.cell.style.getPropertyValue('order') === String(plan.targets[i])
                    && (!grid || item.cell.style.getPropertyValue('grid-column-start')
                        === String(plan.targets[i] + 1));
            })) {
            return true;
        }
        restoreVisualRow(row);
        var items = cells.map(function (cell, i) {
            var style = cell.style;
            var item = {cell: cell};
            ['order', 'grid-column-start'].forEach(function (property) {
                item[property] = {
                    value: style.getPropertyValue(property),
                    priority: style.getPropertyPriority(property)
                };
            });
            style.setProperty('order', String(plan.targets[i]), 'important');
            if (grid) style.setProperty('grid-column-start', String(plan.targets[i] + 1), 'important');
            return item;
        });
        visualRows.set(row, {signature: plan.signature, cells: items});
        return true;
    }

    function rowUsesOldOrder(row, cells, indexes, marked, plan, state, modern, preferOld) {
        if (!plan || plan.oldCreatedIndex < 0
            || cells.length !== plan.targets.length
            || plan.oldCreatedIndex === indexes.created) return false;
        var oldCell = cells[plan.oldCreatedIndex];
        var currentCell = cells[indexes.created];
        var oldDate = looksLikeNativeDate(oldCell, modern);
        var currentDate = looksLikeNativeDate(currentCell, modern);
        var direction = rowContentDirection(row, cells, plan, state, modern);
        if (direction === 'new' && currentDate) return false;
        if (direction === 'old' && oldDate) return true;
        if (marked === oldCell && oldDate) return true;
        if (marked === currentCell && currentDate) return false;
        if (oldDate && !currentDate) return true;
        if (!oldDate && currentDate) return false;
        if (oldDate && currentDate) return !!preferOld;
        return false;
    }

    function collectTable(root, modern, missing, seenIds) {
        if (!visible(root)) return;
        var indexes = modern ? findModernColumnIndexes(root) : findLegacyColumnIndexes(root);
        if (!indexes) return;
        debug.matchingTables += 1;
        var labels = headerLabels(root, modern);
        var state = tableStates.get(root);
        var plan = columnReorderPlan(state, labels);
        var rows = root.querySelectorAll(modern
            ? '.am-table__body__row:not(.am-table__body__row--parent)'
            : '.el-table__body-wrapper tbody tr, tbody tr.el-table__row, tbody tr');
        var selector = modern ? '.am-table__body__cell' : 'td';
        var entries = [];
        var preferOld = false;

        rows.forEach(function (row) {
            if (!visible(row)) return;
            var cells = directChildren(row, selector);
            if (cells.length <= Math.max(indexes.id, indexes.created)) return;
            var appointmentId = appointmentIdFromCell(cells[indexes.id]);
            if (!appointmentId && plan && state) {
                var oldIdIndex = state.headers.indexOf('id');
                if (oldIdIndex >= 0) appointmentId = appointmentIdFromCell(cells[oldIdIndex]);
            }
            if (!appointmentId) return;
            var marked = markedCreatedCell(cells, appointmentId, modern);
            if (plan && marked === cells[plan.oldCreatedIndex]
                && marked !== cells[indexes.created]
                && looksLikeNativeDate(marked, modern)) preferOld = true;
            entries.push({row: row, cells: cells, id: appointmentId, marked: marked});
        });

        var mismatched = false;
        entries.forEach(function (entry) {
            var row = entry.row;
            var cells = entry.cells;
            var appointmentId = entry.id;
            var marked = entry.marked;
            var oldOrder = rowUsesOldOrder(row, cells, indexes, marked, plan, state, modern, preferOld);
            var createdCell = oldOrder ? cells[plan.oldCreatedIndex] : cells[indexes.created];
            if (oldOrder) {
                mismatched = true;
                debug.columnMismatchRows += 1;
                if (presentReorderedRow(row, cells, plan)) debug.visualReorderedRows += 1;
            } else {
                restoreVisualRow(row);
            }

            // A Vue content patch may reuse the old corrected-date cell as
            // Customer or Date. Remove our overlay before rendering the new one.
            if (marked && marked !== createdCell) cleanCreatedCell(marked, modern);
            if (createdCell && looksLikeNativeDate(createdCell, modern)) {
                if (cache.has(String(appointmentId))) {
                    renderTime(createdCell, appointmentId, modern);
                } else {
                    createdCell.classList.add('aacps-booking-created-pending');
                    createdCell.dataset.aacpsAppointmentId = String(appointmentId);
                    if (!requested.has(String(appointmentId))) missing.push(appointmentId);
                }
            } else {
                mismatched = true;
                debug.columnMismatchRows += 1;
                // Never place a timestamp over an unrecognized native value.
                if (createdCell) cleanCreatedCell(createdCell, modern);
            }
            seenIds.add(String(appointmentId));
            debug.rows += 1;
            if (!oldOrder && looksLikeNativeDate(createdCell, modern)) {
                rememberRow(row, cells, labels, modern);
            }
        });

        if (!mismatched && entries.length) {
            // All displayed rows now match the header; retire the temporary
            // projection and accept the updated native order as our baseline.
            tableStates.set(root, {headers: labels});
        } else if (!state && entries.length) {
            // On an initial render retain the header order so the very first
            // drag can be repaired without a page reload.
            tableStates.set(root, {headers: labels});
        }
    }

    function collectModernTable(root, missing, seenIds) {
        collectTable(root, true, missing, seenIds);
    }

    function collectLegacyTable(root, missing, seenIds) {
        collectTable(root, false, missing, seenIds);
    }

    function renderTime(cell, appointmentId, modern) {
        if (!cell || !appointmentId || !cache.has(String(appointmentId))) return;

        var value = cache.get(String(appointmentId));
        var target;
        if (modern) {
            target = cell.querySelector('.am-table__body__cell__content') || cell;
        } else {
            target = cell.querySelector('.cell > .am-flex') || cell.querySelector('.cell') || cell;
        }

        // Mark the cell as processed before doing anything else. The server-side
        // admin body class + CSS hides unresolved Created On cells, so adding
        // this class is what reveals the cell after we have a result (or a safe
        // fallback). This prevents Amelia's native UTC-derived date from
        // flashing for a frame during refresh.
        cell.classList.add('aacps-booking-created-cell');
        cell.classList.remove('aacps-booking-created-pending');
        cell.dataset.aacpsAppointmentId = String(appointmentId);
        target.classList.add('aacps-booking-created-cell-content');
        forcePlainCreatedStyle(cell, true);
        if (target !== cell) {
            forcePlainCreatedStyle(target, true);
        }

        var existingDisplay = target.querySelector('.aacps-booking-created-display');
        if (!value || !value.time || !value.date) {
            // Display-only lookup failed or Amelia has no usable created value.
            // Reveal Amelia's original value rather than leaving this column
            // blank forever. No booking/database record is changed.
            if (existingDisplay) existingDisplay.remove();
            // When the lookup fails, show the untouched native Created On text.
            target.classList.remove('aacps-booking-created-cell-content');
            return;
        }

        var display = existingDisplay;
        if (!display) {
            // Overlay the corrected read-only timestamp, but leave every
            // original Amelia/Vue child in place for sorting and reordering.
            display = document.createElement('span');
            display.className = 'aacps-booking-created-display';
            display.dataset.appointmentId = String(appointmentId);

            var dateText = document.createElement('span');
            dateText.className = 'aacps-booking-created-date';

            var timeText = document.createElement('span');
            timeText.className = 'aacps-booking-created-time';

            display.appendChild(dateText);
            display.appendChild(timeText);
            target.appendChild(display);
        }

        display.dataset.appointmentId = String(appointmentId);
        var dateNode = display.querySelector('.aacps-booking-created-date');
        var timeNode = display.querySelector('.aacps-booking-created-time');

        forcePlainCreatedStyle(display, true);
        forcePlainCreatedStyle(dateNode, true);
        forcePlainCreatedStyle(timeNode, true);

        if (dateNode && dateNode.textContent !== String(value.date)) {
            dateNode.textContent = String(value.date);
        }
        if (timeNode && timeNode.textContent !== String(value.time)) {
            timeNode.textContent = String(value.time);
        }
        if (value.full && display.title !== value.full) {
            display.title = value.full;
        }

        debug.rendered += 1;
    }

    function setCreatedFilterStatus(message, isError) {
        var node = document.querySelector('.aacps-created-filter-status');
        if (!node) return;
        var nextMessage = message || '';
        if (node.textContent !== nextMessage) node.textContent = nextMessage;
        node.classList.toggle('is-error', !!isError);
    }

    function updateCreatedFilterStatus(visibleCount) {
        if (!createdFilter.active) {
            setCreatedFilterStatus('', false);
            return;
        }
        if (createdFilter.nativeLoading) {
            setCreatedFilterStatus(cfg.filterLoading || 'Filtering…', false);
            return;
        }

        var totalText = String(createdFilter.total || 0) + (createdFilter.truncated ? '+' : '');
        var message = totalText + ' ' + (cfg.filterMatches || 'matches');
        if (createdFilter.seekActive && (!visibleCount || visibleCount < 1)) {
            message += ' · ' + (cfg.filterLocating || 'locating matching page…');
        } else if (typeof visibleCount === 'number') {
            message += ' · ' + visibleCount + ' ' + (cfg.filterOnPage || 'shown on this page');
        }
        setCreatedFilterStatus(message, false);
    }


    function findAmeliaBookingsStore() {
        if (
            createdFilter.nativeStore
            && createdFilter.nativeStore.$id === 'bookingsAppointments'
            && createdFilter.nativeStore.params
            && typeof createdFilter.nativeStore.fetchAppointments === 'function'
        ) {
            return createdFilter.nativeStore;
        }

        var root = document.querySelector('#amelia-redesign');
        var app = root && root.__vue_app__ ? root.__vue_app__ : null;
        if (!app) return null;

        var pinia = app.config && app.config.globalProperties
            ? app.config.globalProperties.$pinia
            : null;

        if (!pinia && app._context && app._context.provides && typeof Reflect !== 'undefined') {
            try {
                Reflect.ownKeys(app._context.provides).some(function (key) {
                    var candidate = app._context.provides[key];
                    if (candidate && candidate._s && typeof candidate._s.get === 'function') {
                        pinia = candidate;
                        return true;
                    }
                    return false;
                });
            } catch (e) {}
        }

        if (!pinia || !pinia._s || typeof pinia._s.get !== 'function') return null;
        var store = pinia._s.get('bookingsAppointments');
        if (!store || !store.params || typeof store.fetchAppointments !== 'function') return null;

        createdFilter.nativeStore = store;
        return store;
    }

    function nativeCreatedFilterParam() {
        var ids = Array.from(createdFilter.ids || []).map(function (id) {
            return parseInt(id, 10) || 0;
        }).filter(function (id) {
            return id > 0;
        });

        // Amelia 9.9's apiRequest helper converts every JavaScript array in
        // request params to a comma-separated string before Axios serializes it.
        // The /bookings/appointments controller does NOT normalize its
        // `appointments` parameter back to an array. With more than one ID,
        // `appointments=[410,409]` therefore becomes `appointments=410,409`,
        // and the repository receives one scalar value; MySQL then effectively
        // matches only the leading ID. This is why a Created On range could say
        // "2 matches" while Amelia rendered only one row.
        //
        // A plain indexed object bypasses Amelia's Array.isArray(...).join(',')
        // conversion. Axios serializes it as appointments[0]=410&appointments[1]=409,
        // which PHP/PSR parses as the real array expected by the repository.
        // Keep the same shape for one/zero matches so the native path is stable.
        if (!ids.length) ids = [0];
        var indexed = {};
        ids.forEach(function (id, index) {
            indexed[index] = id;
        });
        return indexed;
    }

    function waitForNativeStoreRefresh(store, token, callback) {
        var startedAt = Date.now();
        var sawLoading = false;
        var finished = false;

        function done(result) {
            if (finished) return;
            finished = true;
            callback(result);
        }

        function check() {
            if (token !== createdFilter.requestToken) {
                done(false);
                return;
            }

            var isLoading = !!store.isLoading;
            if (isLoading) sawLoading = true;

            // Vue batches the synchronous params changes below, and Amelia's
            // own deep watcher performs the fetch. Wait until that native fetch
            // has actually completed. Very fast/cached responses can finish
            // before the first poll, so allow a short settle window as well.
            if ((sawLoading && !isLoading) || (!isLoading && Date.now() - startedAt >= 350)) {
                done(true);
                return;
            }

            if (Date.now() - startedAt >= 7000) {
                done(!isLoading);
                return;
            }

            window.setTimeout(check, 60);
        }

        window.setTimeout(check, 30);
    }

    function syncCreatedFilterToNativeStore(resetPage) {
        var store = findAmeliaBookingsStore();
        if (!store) return Promise.resolve(false);

        return new Promise(function (resolve) {
            try {
                if (createdFilter.nativePreviousAppointments === null) {
                    createdFilter.nativePreviousAppointments = Array.isArray(store.params.appointments)
                        ? store.params.appointments.slice()
                        : [];
                }

                createdFilter.nativeMode = true;
                createdFilter.nativeLoading = true;
                createdFilter.seekExhausted = false;
                cancelCreatedFilterPageSeek(false);

                // IMPORTANT: do not call fetchAppointments() ourselves here.
                // Amelia's Bookings page has a deep watcher on `params` which
                // performs the fetch automatically. Mutating both fields in the
                // same tick gives us the exact same flow as its default filters
                // and avoids duplicate/aborted requests.
                store.params.appointments = nativeCreatedFilterParam();
                if (resetPage !== false) store.params.page = 1;

                var token = createdFilter.requestToken;
                waitForNativeStoreRefresh(store, token, function (result) {
                    if (token !== createdFilter.requestToken) {
                        resolve(false);
                        return;
                    }
                    createdFilter.nativeLoading = false;
                    scheduleScan(0);
                    resolve(result);
                });
            } catch (error) {
                createdFilter.nativeLoading = false;
                createdFilter.nativeMode = false;
                debug.lastError = error && error.message ? error.message : String(error || 'Native Created On filter failed');
                resolve(false);
            }
        });
    }

    function clearCreatedFilterFromNativeStore() {
        var store = findAmeliaBookingsStore();
        if (!store || !createdFilter.nativeMode) {
            createdFilter.nativeMode = false;
            createdFilter.nativeLoading = false;
            createdFilter.nativePreviousAppointments = null;
            return Promise.resolve(false);
        }

        return new Promise(function (resolve) {
            try {
                var restoreAppointments = Array.isArray(createdFilter.nativePreviousAppointments)
                    ? createdFilter.nativePreviousAppointments.slice()
                    : [];
                var token = createdFilter.requestToken;

                createdFilter.nativeLoading = true;
                createdFilter.nativeMode = false;
                createdFilter.nativePreviousAppointments = null;
                cancelCreatedFilterPageSeek(false);

                store.params.appointments = restoreAppointments;
                store.params.page = 1;

                waitForNativeStoreRefresh(store, token, function (result) {
                    if (token === createdFilter.requestToken) {
                        createdFilter.nativeLoading = false;
                        scheduleScan(0);
                    }
                    resolve(result);
                });
            } catch (error) {
                createdFilter.nativeLoading = false;
                debug.lastError = error && error.message ? error.message : String(error || 'Native Created On filter clear failed');
                resolve(false);
            }
        });
    }

    function cancelCreatedFilterPageSeek(markExhausted) {
        if (createdFilter.seekTimer) {
            window.clearTimeout(createdFilter.seekTimer);
            createdFilter.seekTimer = null;
        }
        createdFilter.seekActive = false;
        createdFilter.seekPhase = '';
        createdFilter.seekSteps = 0;
        createdFilter.seekWaitingFromPage = 0;
        createdFilter.seekWaitingUntil = 0;
        createdFilter.seekWaitingSignature = '';
        createdFilter.seekTargetPage = 0;
        createdFilter.seekFallbackStage = 0;
        createdFilter.seekVisitedPages = new Set();
        createdFilter.seekVisitedSignatures = new Set();
        createdFilter.seekStartedAt = 0;
        if (markExhausted === true) createdFilter.seekExhausted = true;
    }

    function visibleCreatedPagination() {
        var roots = document.querySelectorAll('.am-pagination, .el-pagination');
        for (var i = 0; i < roots.length; i++) {
            if (actuallyVisible(roots[i])) return roots[i];
        }
        return null;
    }

    function paginationCurrentPage(root) {
        if (!root) return 0;
        var active = root.querySelector(
            '.el-pager li.is-active, .el-pager .number.is-active, .el-pager li.active, '
            + '.el-pager .is-active, .el-pager [aria-current="page"], [aria-current="page"]'
        );
        var activeText = active ? String(active.textContent || active.getAttribute('aria-label') || '') : '';
        var activeMatch = activeText.match(/\d+/);
        var value = activeMatch ? parseInt(activeMatch[0], 10) : 0;
        if (value > 0) return value;

        var jumper = root.querySelector('.el-pagination__jump input, .el-pagination__editor input, input[type="number"]');
        value = jumper ? parseInt(jumper.value, 10) : 0;
        return value > 0 ? value : 0;
    }

    function paginationPageCount(root) {
        if (!root) return 0;
        var text = String(root.textContent || '').replace(/\s+/g, ' ');
        var totalMatch = text.match(/\bTotal\s+(\d+)\b/i);
        var sizeMatch = text.match(/\b(\d+)\s*\/\s*page\b/i);
        if (totalMatch && sizeMatch) {
            var total = parseInt(totalMatch[1], 10) || 0;
            var size = parseInt(sizeMatch[1], 10) || 0;
            if (total > 0 && size > 0) return Math.max(1, Math.ceil(total / size));
        }

        var max = 0;
        root.querySelectorAll('.el-pager li, .el-pager button, [aria-label^="page " i]').forEach(function (item) {
            var value = parseInt(String(item.textContent || '').trim(), 10) || 0;
            if (value > max) max = value;
        });
        return max;
    }

    function currentCreatedPageIds() {
        var ids = [];
        document.querySelectorAll('.am-table').forEach(function (root) {
            if (!actuallyVisible(root)) return;
            var indexes = findModernColumnIndexes(root);
            if (!indexes) return;
            root.querySelectorAll('.am-table__body__row:not(.am-table__body__row--parent)').forEach(function (row) {
                var cells = directChildren(row, '.am-table__body__cell');
                if (cells.length <= indexes.id) return;
                var id = appointmentIdFromCell(cells[indexes.id]);
                if (id) ids.push(String(id));
            });
        });
        document.querySelectorAll('.el-table').forEach(function (root) {
            if (!actuallyVisible(root)) return;
            var indexes = findLegacyColumnIndexes(root);
            if (!indexes) return;
            root.querySelectorAll('.el-table__body-wrapper tbody tr, tbody tr.el-table__row, tbody tr').forEach(function (row) {
                var cells = directChildren(row, 'td');
                if (cells.length <= indexes.id) return;
                var id = appointmentIdFromCell(cells[indexes.id]);
                if (id) ids.push(String(id));
            });
        });
        return Array.from(new Set(ids));
    }

    function createdTableIsLoading() {
        var loading = document.querySelectorAll(
            '.am-table .am-skeleton, .am-table [class*="skeleton"], '
            + '.el-table .el-skeleton, .el-table [class*="skeleton"]'
        );
        for (var i = 0; i < loading.length; i++) {
            if (actuallyVisible(loading[i])) return true;
        }
        return false;
    }

    function paginationFirstPageButton(root) {
        if (!root) return null;
        var items = root.querySelectorAll('.el-pager li, .el-pager button, [aria-label^="page " i]');
        for (var i = 0; i < items.length; i++) {
            if (String(items[i].textContent || '').trim() === '1') return items[i];
        }
        return null;
    }

    function paginationNextButton(root) {
        if (!root) return null;
        return root.querySelector('button.btn-next, .btn-next, button[aria-label*="next page" i], [role="button"][aria-label*="next page" i]');
    }

    function paginationPageButton(root, page) {
        if (!root || !page) return null;
        var target = String(page);
        var candidates = root.querySelectorAll(
            '.el-pager li.number, .el-pager li, .el-pager button, '
            + '[aria-label^="page " i], [aria-label^="Page " i], [role="button"]'
        );
        for (var i = 0; i < candidates.length; i++) {
            var item = candidates[i];
            var text = String(item.textContent || '').trim();
            var aria = String(item.getAttribute && item.getAttribute('aria-label') || '').trim();
            if (text === target || new RegExp('^page\\s+' + target + '$', 'i').test(aria)) {
                return item;
            }
        }
        return null;
    }

    function paginationJumperInput(root) {
        if (!root) return null;
        return root.querySelector(
            '.el-pagination__jump input, .el-pagination__editor input, '
            + '.el-input__inner[type="number"], input[type="number"][aria-label*="page" i]'
        );
    }

    function dispatchPaginationGesture(control) {
        if (!control || paginationControlDisabled(control)) return false;
        try {
            if (control.scrollIntoView) control.scrollIntoView({ block: 'nearest', inline: 'nearest' });
        } catch (e) {}

        var eventOptions = { bubbles: true, cancelable: true, view: window };
        try {
            if (window.PointerEvent) control.dispatchEvent(new PointerEvent('pointerdown', eventOptions));
        } catch (e) {}
        try { control.dispatchEvent(new MouseEvent('mousedown', eventOptions)); } catch (e) {}
        try {
            if (window.PointerEvent) control.dispatchEvent(new PointerEvent('pointerup', eventOptions));
        } catch (e) {}
        try { control.dispatchEvent(new MouseEvent('mouseup', eventOptions)); } catch (e) {}
        try { control.dispatchEvent(new MouseEvent('click', eventOptions)); } catch (e) {
            try { control.click(); } catch (ignore) { return false; }
        }
        return true;
    }

    function setNativeInputValue(input, value) {
        if (!input) return;
        var descriptor = Object.getOwnPropertyDescriptor(window.HTMLInputElement.prototype, 'value');
        if (descriptor && descriptor.set) descriptor.set.call(input, String(value));
        else input.value = String(value);
    }

    function usePaginationJumper(root, page) {
        var input = paginationJumperInput(root);
        if (!input || input.disabled) return false;
        try { input.focus(); } catch (e) {}
        setNativeInputValue(input, page);
        try { input.dispatchEvent(new InputEvent('input', { bubbles: true, inputType: 'insertText', data: String(page) })); }
        catch (e) { input.dispatchEvent(new Event('input', { bubbles: true })); }
        input.dispatchEvent(new Event('change', { bubbles: true }));
        try { input.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', code: 'Enter', keyCode: 13, which: 13, bubbles: true })); } catch (e) {}
        try { input.dispatchEvent(new KeyboardEvent('keyup', { key: 'Enter', code: 'Enter', keyCode: 13, which: 13, bubbles: true })); } catch (e) {}
        try { input.blur(); } catch (e) {}
        return true;
    }

    function paginationControlDisabled(control) {
        if (!control) return true;
        return !!control.disabled
            || control.getAttribute('aria-disabled') === 'true'
            || control.classList.contains('is-disabled')
            || control.classList.contains('disabled');
    }

    function navigateCreatedFilterPage(root, targetPage, currentPage, signature, fallbackStage) {
        if (!root || !targetPage || targetPage === currentPage) return false;

        var used = false;
        if (!fallbackStage) {
            var pageButton = paginationPageButton(root, targetPage);
            if (pageButton) used = dispatchPaginationGesture(pageButton);
        }

        if (!used) {
            used = usePaginationJumper(root, targetPage);
            fallbackStage = 1;
        }

        if (!used) {
            var next = targetPage > currentPage ? paginationNextButton(root) : paginationFirstPageButton(root);
            if (next) used = dispatchPaginationGesture(next);
            fallbackStage = 2;
        }

        if (!used) return false;

        createdFilter.seekSteps += 1;
        createdFilter.seekWaitingFromPage = currentPage || 0;
        createdFilter.seekWaitingSignature = signature || '';
        createdFilter.seekTargetPage = targetPage;
        createdFilter.seekFallbackStage = fallbackStage || 0;
        createdFilter.seekWaitingUntil = Date.now() + 1800;
        scheduleScan(180);
        return true;
    }

    function scheduleCreatedFilterPageSeek(visibleCount) {
        if (!createdFilter.active || createdFilter.loading || createdFilter.total < 1 || visibleCount > 0) {
            if (visibleCount > 0) {
                createdFilter.seekExhausted = false;
                cancelCreatedFilterPageSeek(false);
            }
            return;
        }

        if (createdFilter.seekExhausted) {
            updateCreatedFilterStatus(0);
            return;
        }

        if (!createdFilter.seekActive) {
            createdFilter.seekActive = true;
            createdFilter.seekSteps = 0;
            createdFilter.seekWaitingFromPage = 0;
            createdFilter.seekWaitingUntil = 0;
            createdFilter.seekWaitingSignature = '';
            createdFilter.seekTargetPage = 0;
            createdFilter.seekFallbackStage = 0;
            createdFilter.seekVisitedPages = new Set();
            createdFilter.seekVisitedSignatures = new Set();
            createdFilter.seekStartedAt = Date.now();
        }

        updateCreatedFilterStatus(visibleCount);
        if (createdFilter.seekTimer) return;

        createdFilter.seekTimer = window.setTimeout(function () {
            createdFilter.seekTimer = null;
            if (!createdFilter.active || createdFilter.loading || createdFilter.total < 1) {
                cancelCreatedFilterPageSeek(false);
                return;
            }

            if (createdFilter.seekSteps >= 40 || (createdFilter.seekStartedAt && Date.now() - createdFilter.seekStartedAt > 15000)) {
                cancelCreatedFilterPageSeek(true);
                updateCreatedFilterStatus(0);
                return;
            }

            var root = visibleCreatedPagination();
            if (!root) {
                cancelCreatedFilterPageSeek(true);
                updateCreatedFilterStatus(0);
                return;
            }

            var pageIds = currentCreatedPageIds();
            var signature = pageIds.join(',');

            if (createdTableIsLoading()) {
                scheduleCreatedFilterPageSeek(0);
                return;
            }

            if (pageIds.some(function (id) { return createdFilter.ids.has(String(id)); })) {
                createdFilter.seekExhausted = false;
                cancelCreatedFilterPageSeek(false);
                scheduleScan(0);
                return;
            }

            var currentPage = paginationCurrentPage(root);
            var pageCount = paginationPageCount(root);
            debug.filterSeek = {
                active: true,
                currentPage: currentPage,
                pageCount: pageCount,
                currentIds: pageIds.slice(),
                matchingIds: Array.from(createdFilter.ids).slice(0, 50),
                targetPage: createdFilter.seekTargetPage || 0,
                fallbackStage: createdFilter.seekFallbackStage || 0,
                waiting: !!createdFilter.seekWaitingUntil,
                loading: createdTableIsLoading()
            };

            // If Amelia has not rendered rows yet, wait briefly rather than
            // deciding that the page is empty. This also covers the short gap
            // after Element Plus updates the pager before the XHR rows arrive.
            if (pageIds.length === 0 && createdFilter.seekWaitingUntil && Date.now() < createdFilter.seekWaitingUntil) {
                scheduleCreatedFilterPageSeek(0);
                return;
            }

            if (createdFilter.seekWaitingUntil) {
                var pageChanged = currentPage > 0 && createdFilter.seekWaitingFromPage > 0
                    && currentPage !== createdFilter.seekWaitingFromPage;
                var rowsChanged = createdFilter.seekWaitingSignature
                    && signature && signature !== createdFilter.seekWaitingSignature;
                var targetReached = createdFilter.seekTargetPage > 0 && currentPage === createdFilter.seekTargetPage;

                if ((pageChanged || rowsChanged) && pageIds.length > 0) {
                    createdFilter.seekWaitingFromPage = 0;
                    createdFilter.seekWaitingUntil = 0;
                    createdFilter.seekWaitingSignature = '';
                    createdFilter.seekTargetPage = 0;
                    createdFilter.seekFallbackStage = 0;
                    scheduleCreatedFilterPageSeek(0);
                    return;
                }

                if (Date.now() < createdFilter.seekWaitingUntil) {
                    scheduleCreatedFilterPageSeek(0);
                    return;
                }

                // Some Amelia/Element Plus builds visually update the pager but
                // do not load rows from a programmatic page-button click. Retry
                // the SAME page through the native "Go to" editor before moving
                // on. This mirrors the control that reliably triggers Amelia's
                // page-change handler without cycling the arrows.
                if (createdFilter.seekTargetPage > 0 && createdFilter.seekFallbackStage < 1) {
                    var retryTarget = createdFilter.seekTargetPage;
                    createdFilter.seekWaitingUntil = 0;
                    if (navigateCreatedFilterPage(root, retryTarget, currentPage || createdFilter.seekWaitingFromPage, signature, 1)) {
                        return;
                    }
                }

                // If the pager says the target page is active but the original
                // rows never changed, force the native jumper once more. Do not
                // mark that page visited until the row signature changes.
                if (targetReached && createdFilter.seekTargetPage > 0 && createdFilter.seekFallbackStage < 2) {
                    var targetAgain = createdFilter.seekTargetPage;
                    createdFilter.seekWaitingUntil = 0;
                    if (usePaginationJumper(root, targetAgain)) {
                        createdFilter.seekFallbackStage = 2;
                        createdFilter.seekWaitingUntil = Date.now() + 1800;
                        scheduleCreatedFilterPageSeek(0);
                        return;
                    }
                }

                createdFilter.seekWaitingFromPage = 0;
                createdFilter.seekWaitingUntil = 0;
                createdFilter.seekWaitingSignature = '';
                createdFilter.seekTargetPage = 0;
                createdFilter.seekFallbackStage = 0;
            }

            if (currentPage > 0) createdFilter.seekVisitedPages.add(currentPage);
            if (signature) createdFilter.seekVisitedSignatures.add(signature);

            if (!pageCount) {
                // Element Plus always exposes page numbers in Amelia's pager,
                // but if a custom theme hides them we cannot safely seek.
                cancelCreatedFilterPageSeek(true);
                updateCreatedFilterStatus(0);
                return;
            }

            if (createdFilter.seekVisitedPages.size >= pageCount) {
                cancelCreatedFilterPageSeek(true);
                updateCreatedFilterStatus(0);
                return;
            }

            var targetPage = currentPage > 0 ? currentPage + 1 : 1;
            if (targetPage > pageCount) targetPage = 1;

            var guard = 0;
            while (createdFilter.seekVisitedPages.has(targetPage) && guard < pageCount) {
                targetPage += 1;
                if (targetPage > pageCount) targetPage = 1;
                guard += 1;
            }

            if (createdFilter.seekVisitedPages.has(targetPage)) {
                cancelCreatedFilterPageSeek(true);
                updateCreatedFilterStatus(0);
                return;
            }

            if (!navigateCreatedFilterPage(root, targetPage, currentPage, signature, 0)) {
                cancelCreatedFilterPageSeek(true);
                updateCreatedFilterStatus(0);
            }
        }, 220);
    }

    function clearCreatedFilterRows() {
        document.querySelectorAll('.aacps-created-filter-hidden').forEach(function (row) {
            row.classList.remove('aacps-created-filter-hidden');
        });
    }

    function filterModernRows(tableRoot) {
        var indexes = findModernColumnIndexes(tableRoot);
        if (!indexes) return 0;
        var visibleCount = 0;
        tableRoot.querySelectorAll('.am-table__body__row:not(.am-table__body__row--parent)').forEach(function (row) {
            var cells = directChildren(row, '.am-table__body__cell');
            if (cells.length <= indexes.id) return;
            var appointmentId = appointmentIdFromCell(cells[indexes.id]);
            if (!appointmentId) return;
            var show = !createdFilter.active || createdFilter.ids.has(String(appointmentId));
            row.classList.toggle('aacps-created-filter-hidden', !show);
            if (show && visible(row)) visibleCount += 1;
        });
        return visibleCount;
    }

    function filterLegacyRows(tableRoot) {
        var indexes = findLegacyColumnIndexes(tableRoot);
        if (!indexes) return 0;
        var visibleCount = 0;
        tableRoot.querySelectorAll('.el-table__body-wrapper tbody tr, tbody tr.el-table__row, tbody tr').forEach(function (row) {
            var cells = directChildren(row, 'td');
            if (cells.length <= indexes.id) return;
            var appointmentId = appointmentIdFromCell(cells[indexes.id]);
            if (!appointmentId) return;
            var show = !createdFilter.active || createdFilter.ids.has(String(appointmentId));
            row.classList.toggle('aacps-created-filter-hidden', !show);
            if (show && visible(row)) visibleCount += 1;
        });
        return visibleCount;
    }

    function applyCreatedFilterToRows() {
        if (!createdFilter.active) {
            clearCreatedFilterRows();
            updateCreatedFilterStatus();
            return;
        }

        // Amelia 9.x already exposes a native `appointments` filter in the
        // Bookings Pinia store. When available, the Created On filter feeds its
        // matching appointment IDs into that native filter and lets Amelia load
        // page 1, pagination, sorting, and the rest of the filters normally.
        // No row hiding or page seeking is needed in this mode.
        if (createdFilter.nativeMode) {
            clearCreatedFilterRows();
            var nativeVisibleCount = currentCreatedPageIds().filter(function (id) {
                return createdFilter.ids.has(String(id));
            }).length;
            updateCreatedFilterStatus(nativeVisibleCount);
            return;
        }

        var visibleCount = 0;
        document.querySelectorAll('.am-table').forEach(function (root) {
            if (visible(root)) visibleCount += filterModernRows(root);
        });
        document.querySelectorAll('.el-table').forEach(function (root) {
            if (visible(root)) visibleCount += filterLegacyRows(root);
        });
        updateCreatedFilterStatus(visibleCount);
        scheduleCreatedFilterPageSeek(visibleCount);
    }

    function createdFilterHost() {
        var modernTable = Array.prototype.find.call(document.querySelectorAll('.am-table'), visible);
        if (modernTable && modernTable.parentElement) return modernTable;
        var legacyTable = Array.prototype.find.call(document.querySelectorAll('.el-table'), visible);
        if (legacyTable && legacyTable.parentElement) return legacyTable;

        // Amelia replaces the whole table with its empty-state component when
        // a native filter has zero matches. The Created On control used to be
        // mounted immediately before the table, so that replacement also
        // removed our filter and left no table host to mount it again. Keep the
        // control available by using Amelia's visible empty-state block as the
        // alternate result-area anchor. When results return, the same parent is
        // reused and the control naturally remains immediately above the list.
        var emptyState = Array.prototype.find.call(
            document.querySelectorAll('.amd-page-empty-state, [class*="page-empty-state"]'),
            visible
        );
        if (emptyState && emptyState.parentElement) return emptyState;

        return null;
    }

    function createdFilterDateLabel(value) {
        if (!value) return '';
        var parts = String(value).split('-');
        if (parts.length !== 3) return value;
        var date = new Date(Number(parts[0]), Number(parts[1]) - 1, Number(parts[2]));
        if (isNaN(date.getTime())) return value;
        return date.toLocaleDateString(undefined, { month: 'short', day: 'numeric', year: 'numeric' });
    }

    function createdFilterIsoDate(date) {
        if (!(date instanceof Date) || isNaN(date.getTime())) return '';
        var y = date.getFullYear();
        var m = String(date.getMonth() + 1).padStart(2, '0');
        var d = String(date.getDate()).padStart(2, '0');
        return y + '-' + m + '-' + d;
    }

    function createdFilterParseIso(value) {
        var parts = String(value || '').split('-');
        if (parts.length !== 3) return null;
        var date = new Date(Number(parts[0]), Number(parts[1]) - 1, Number(parts[2]));
        return isNaN(date.getTime()) ? null : date;
    }

    function createdFilterSameDay(a, b) {
        return a && b && a.getFullYear() === b.getFullYear() && a.getMonth() === b.getMonth() && a.getDate() === b.getDate();
    }

    // Match Amelia's existing appointment-date control without depending on
    // its internal Vue component or changing Amelia's filtering behavior.
    // The native date control can be recreated during admin view changes, so
    // keep a connected reference and re-check it only when necessary.
    var nativeCreatedRange = null;
    var nativeCreatedIcon = null;
    var lastNativeCreatedProbe = 0;

    function findAmeliaDateRangeControl(trigger) {
        var startText = normalize(cfg.filterFrom || 'Start date');
        var endText = normalize(cfg.filterTo || 'End date');
        var triggerBox = trigger.getBoundingClientRect();
        var best = null;
        var bestScore = Infinity;

        function consider(node) {
            if (!node || !node.isConnected || node.closest('.aacps-created-filter')) return;
            var box = node.getBoundingClientRect();
            if (box.width < 200 || box.width > 700 || box.height < 30 || box.height > 90) return;
            // Only the native date control above/near our Created On row.
            if (box.top > triggerBox.top + 15 || box.bottom < triggerBox.top - 500) return;
            var content = normalize(node.textContent);
            node.querySelectorAll('input[placeholder]').forEach(function (input) {
                content += ' ' + normalize(input.placeholder);
            });
            if (content.indexOf(startText) < 0 || content.indexOf(endText) < 0) return;
            var score = Math.abs(triggerBox.top - box.top) + box.width / 20;
            if (score < bestScore) { best = node; bestScore = score; }
        }

        document.querySelectorAll('button, [role="button"], .el-date-editor, [class*="date-range"], [class*="dateRange"]').forEach(consider);

        // Some Amelia builds use two placeholder inputs inside a plain div.
        if (!best) {
            document.querySelectorAll('input[placeholder]').forEach(function (input) {
                if (normalize(input.placeholder) !== startText || input.closest('.aacps-created-filter')) return;
                var node = input.parentElement;
                for (var i = 0; node && i < 5; i++, node = node.parentElement) {
                    consider(node);
                }
            });
        }
        return best;
    }

    function matchNativeCreatedRange(trigger) {
        var now = Date.now();
        if (!nativeCreatedRange || !nativeCreatedRange.isConnected) {
            if (now - lastNativeCreatedProbe < 1000) return;
            lastNativeCreatedProbe = now;
            nativeCreatedRange = findAmeliaDateRangeControl(trigger);
            nativeCreatedIcon = null;
        }
        if (!nativeCreatedRange) return;
        // Keep the custom filter at its configured 360px width;
        // only reuse the native Amelia date-filter icon below.
        if (nativeCreatedIcon) return;

        // Reuse Amelia's actual SVG/icon when its date-range control has one.
        var iconHolder = trigger.querySelector('.aacps-created-range-icon');
        if (!iconHolder) return;
        var nativeBox = nativeCreatedRange.getBoundingClientRect();
        var possibilities = nativeCreatedRange.querySelectorAll('svg, i[class*="calendar"], span[class*="calendar"]');
        for (var i = 0; i < possibilities.length; i++) {
            var icon = possibilities[i];
            var iconBox = icon.getBoundingClientRect();
            if (iconBox.width < 12 || iconBox.width > 45 || iconBox.height < 12 || iconBox.height > 45) continue;
            if (iconBox.left < nativeBox.left - 2 || iconBox.left > nativeBox.left + 70) continue;
            var copy = icon.cloneNode(true);
            copy.removeAttribute('id');
            copy.setAttribute('aria-hidden', 'true');
            iconHolder.replaceChildren(copy);
            iconHolder.classList.add('aacps-created-range-native-icon');
            nativeCreatedIcon = icon;
            break;
        }
    }

    function ensureCreatedFilterUi() {
        var existing = document.querySelector('.aacps-created-filter');
        var host = createdFilterHost();
        if (!host || !host.parentElement) return;
        if (existing && existing.isConnected) {
            var existingTrigger = existing.querySelector('.aacps-created-range-trigger');
            if (existingTrigger) matchNativeCreatedRange(existingTrigger);
            return;
        }

        var wrapper = document.createElement('div');
        wrapper.className = 'aacps-created-filter';
        wrapper.innerHTML = ''
            + '<button type="button" class="aacps-created-range-trigger" aria-haspopup="dialog" aria-expanded="false">'
            + '  <span class="aacps-created-range-icon" aria-hidden="true"><svg viewBox="0 0 28 28" width="26" height="26" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="5" width="19" height="18" rx="2.2"></rect><path d="M8 3v5M17 3v5M3 11h19"></path><circle cx="20" cy="21" r="3.5" fill="white"></circle><path d="m22.6 23.6 2.6 2.6"></path></svg></span>'
            + '  <span class="aacps-created-range-text">'
            + '    <span class="aacps-created-range-label"></span>'
            + '    <span class="aacps-created-range-from"></span>'
            + '    <span class="aacps-created-range-separator" aria-hidden="true">-</span>'
            + '    <span class="aacps-created-range-to"></span>'
            + '  </span>'
            + '</button>'
            + '<div class="aacps-created-range-popover" role="dialog" aria-label="' + (cfg.filterLabel || 'Created On') + ' date range" hidden>'
            + '  <div class="aacps-created-range-toolbar">'
            + '    <button type="button" class="aacps-created-cal-prev-year" aria-label="Previous year">&#171;</button>'
            + '    <button type="button" class="aacps-created-cal-prev" aria-label="Previous month">&#8249;</button>'
            + '    <div class="aacps-created-range-heading" aria-hidden="true"></div>'
            + '    <button type="button" class="aacps-created-cal-next" aria-label="Next month">&#8250;</button>'
            + '    <button type="button" class="aacps-created-cal-next-year" aria-label="Next year">&#187;</button>'
            + '  </div>'
            + '  <div class="aacps-created-calendars"></div>'
            + '  <div class="aacps-created-range-actions">'
            + '    <button type="button" class="aacps-created-range-clear">' + (cfg.filterClear || 'Clear') + '</button>'
            + '  </div>'
            + '</div>'
            + '<span class="aacps-created-filter-status" aria-live="polite"></span>';

        host.parentElement.insertBefore(wrapper, host);

        var trigger = wrapper.querySelector('.aacps-created-range-trigger');
        matchNativeCreatedRange(trigger);
        var triggerLabel = wrapper.querySelector('.aacps-created-range-label');
        var triggerFrom = wrapper.querySelector('.aacps-created-range-from');
        var triggerTo = wrapper.querySelector('.aacps-created-range-to');
        var popover = wrapper.querySelector('.aacps-created-range-popover');
        var calendars = wrapper.querySelector('.aacps-created-calendars');
        var prev = wrapper.querySelector('.aacps-created-cal-prev');
        var next = wrapper.querySelector('.aacps-created-cal-next');
        var prevYear = wrapper.querySelector('.aacps-created-cal-prev-year');
        var nextYear = wrapper.querySelector('.aacps-created-cal-next-year');
        var clear = wrapper.querySelector('.aacps-created-range-clear');
        var selectedFrom = createdFilter.from || '';
        var selectedTo = createdFilter.to || '';
        var anchor = createdFilterParseIso(selectedFrom) || new Date();
        var viewMonth = new Date(anchor.getFullYear(), anchor.getMonth(), 1);

        function updateTrigger() {
            var fromLabel = selectedFrom ? createdFilterDateLabel(selectedFrom) : (cfg.filterFrom || 'Start date');
            var toLabel = selectedTo ? createdFilterDateLabel(selectedTo) : (cfg.filterTo || 'End date');

            triggerLabel.textContent = cfg.filterDisplayLabel || 'Created on:';
            triggerFrom.textContent = fromLabel;
            triggerTo.textContent = toLabel;
            trigger.setAttribute('aria-label', (cfg.filterLabel || 'Created On') + ': ' + fromLabel + ' - ' + toLabel);

            if (selectedFrom || selectedTo) {
                trigger.classList.add('has-value');
            } else {
                trigger.classList.remove('has-value');
            }
        }

        // Mirror Amelia's native range picker: first click sets the start;
        // releasing the mouse does NOT finish the range. Hovering previews
        // any later/earlier day, and the next click commits the end. Holding
        // the first click and dragging to the end remains a supported shortcut.
        var drag = null;
        var ignoreClickUntil = 0;

        function orderedRange(first, last) {
            return first <= last ? [first, last] : [last, first];
        }

        function paintRange(first, last) {
            var distinct = !!(first && last && first !== last);
            var bounds = distinct ? orderedRange(first, last) : null;
            var firstDay = bounds ? bounds[0] : first;
            var lastDay = bounds ? bounds[1] : '';
            calendars.querySelectorAll('.aacps-created-calendar-day').forEach(function (button) {
                var date = button.dataset.date;
                button.classList.toggle('is-start', !!firstDay && date === firstDay);
                button.classList.toggle('is-end', !!lastDay && date === lastDay);
                button.classList.toggle('is-range', !!bounds && date > firstDay && date < lastDay);
                button.classList.toggle('is-range-bound', !!bounds && (date === firstDay || date === lastDay));
                button.setAttribute('aria-selected', firstDay && (date === firstDay || date === lastDay || (bounds && date > firstDay && date < lastDay)) ? 'true' : 'false');
            });
        }

        function finishSelection(first, last, didDrag) {
            // With a pending anchor, a second click finishes the range even
            // when the first mouse button was already released. A gesture
            // dragged across different days also finishes immediately.
            if (didDrag && first !== last) {
                var bounds = orderedRange(first, last);
                selectedFrom = bounds[0];
                selectedTo = bounds[1];
            } else if (!selectedFrom || selectedTo) {
                selectedFrom = first;
                selectedTo = '';
            } else {
                var chosen = orderedRange(selectedFrom, last || first);
                selectedFrom = chosen[0];
                selectedTo = chosen[1];
            }
            updateTrigger();
            renderCalendars();
            if (selectedFrom && selectedTo) {
                loadCreatedFilter(selectedFrom, selectedTo);
                popover.hidden = true;
                trigger.setAttribute('aria-expanded', 'false');
            }
        }

        function renderMonth(monthDate) {
            var panel = document.createElement('div');
            panel.className = 'aacps-created-calendar';
            var title = document.createElement('div');
            title.className = 'aacps-created-calendar-title';
            title.textContent = monthDate.getFullYear() + ' ' + monthDate.toLocaleDateString(undefined, { month: 'long' });
            panel.appendChild(title);

            var weekdays = document.createElement('div');
            weekdays.className = 'aacps-created-calendar-weekdays';
            ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'].forEach(function (name) {
                var w = document.createElement('span');
                w.textContent = name;
                weekdays.appendChild(w);
            });
            panel.appendChild(weekdays);

            var grid = document.createElement('div');
            grid.className = 'aacps-created-calendar-grid';
            var first = new Date(monthDate.getFullYear(), monthDate.getMonth(), 1);
            var mondayIndex = (first.getDay() + 6) % 7;
            var startDate = new Date(first.getFullYear(), first.getMonth(), 1 - mondayIndex);
            var todayIso = createdFilterIsoDate(new Date());

            for (var i = 0; i < 42; i++) {
                var day = new Date(startDate.getFullYear(), startDate.getMonth(), startDate.getDate() + i);
                var button = document.createElement('button');
                button.type = 'button';
                button.className = 'aacps-created-calendar-day';
                button.dataset.date = createdFilterIsoDate(day);
                var numeral = document.createElement('span');
                numeral.className = 'aacps-created-calendar-day-number';
                numeral.textContent = String(day.getDate());
                button.appendChild(numeral);
                if (button.dataset.date === todayIso) button.classList.add('is-today');
                button.setAttribute('aria-label', day.toLocaleDateString(undefined, { weekday: 'long', month: 'long', day: 'numeric', year: 'numeric' }));
                if (day.getMonth() !== monthDate.getMonth()) button.classList.add('is-outside');
                button.addEventListener('click', function (event) {
                    // Pointer events already handled real mouse/touch clicks.
                    // Keep click handling for keyboard and older browsers.
                    if (Date.now() < ignoreClickUntil && event.detail > 0) return;
                    finishSelection(this.dataset.date, this.dataset.date, false);
                });
                grid.appendChild(button);
            }
            panel.appendChild(grid);
            return panel;
        }

        function renderCalendars() {
            calendars.innerHTML = '';
            calendars.appendChild(renderMonth(viewMonth));
            calendars.appendChild(renderMonth(new Date(viewMonth.getFullYear(), viewMonth.getMonth() + 1, 1)));
            paintRange(selectedFrom, selectedTo);
        }

        // Keep the range preview alive after the initial mouse release,
        // matching the native Amelia date picker instead of requiring a hold.
        calendars.addEventListener('pointerover', function (event) {
            if (drag || !selectedFrom || selectedTo) return;
            var day = event.target.closest && event.target.closest('.aacps-created-calendar-day');
            if (day && calendars.contains(day)) paintRange(selectedFrom, day.dataset.date);
        });
        calendars.addEventListener('focusin', function (event) {
            if (drag || !selectedFrom || selectedTo) return;
            var day = event.target.closest && event.target.closest('.aacps-created-calendar-day');
            if (day && calendars.contains(day)) paintRange(selectedFrom, day.dataset.date);
        });
        calendars.addEventListener('pointerleave', function () {
            if (!drag && selectedFrom && !selectedTo) paintRange(selectedFrom, null);
        });

        function dayAtPointer(event) {
            var target = document.elementFromPoint(event.clientX, event.clientY);
            if (!target || !target.closest) return null;
            var day = target.closest('.aacps-created-calendar-day');
            return day && calendars.contains(day) ? day.dataset.date : null;
        }

        function stopDragListeners() {
            document.removeEventListener('pointermove', dragMove, true);
            document.removeEventListener('pointerup', dragEnd, true);
            document.removeEventListener('pointercancel', dragCancel, true);
            window.removeEventListener('blur', dragCancel);
            calendars.classList.remove('is-dragging');
        }

        function dragMove(event) {
            if (!drag || event.pointerId !== drag.pointerId) return;
            var day = dayAtPointer(event);
            if (!day || day === drag.last) return;
            drag.last = day;
            if (day !== drag.start) drag.moved = true;
            paintRange(drag.start, day);
        }

        function dragEnd(event) {
            if (!drag || event.pointerId !== drag.pointerId) return;
            var gesture = drag;
            var end = dayAtPointer(event) || gesture.last;
            drag = null;
            stopDragListeners();
            // Browsers fire a synthetic click after pointerup. Consume it so
            // it cannot start a second, unintended range after a drag/tap.
            ignoreClickUntil = Date.now() + 650;
            finishSelection(gesture.start, end, gesture.moved || end !== gesture.start);
        }

        function dragCancel() {
            if (!drag) return;
            drag = null;
            stopDragListeners();
            paintRange(selectedFrom, selectedTo);
        }

        calendars.addEventListener('pointerdown', function (event) {
            if (drag || event.button !== 0 || (event.isPrimary === false)) return;
            var day = event.target.closest && event.target.closest('.aacps-created-calendar-day');
            if (!day || !calendars.contains(day)) return;
            // When the first click has already selected an anchor, the next
            // press may either click an end date or continue dragging from it.
            var anchor = selectedFrom && !selectedTo ? selectedFrom : day.dataset.date;
            drag = { pointerId: event.pointerId, start: anchor, last: day.dataset.date, moved: false };
            calendars.classList.add('is-dragging');
            paintRange(anchor, day.dataset.date);
            document.addEventListener('pointermove', dragMove, true);
            document.addEventListener('pointerup', dragEnd, true);
            document.addEventListener('pointercancel', dragCancel, true);
            window.addEventListener('blur', dragCancel);
        });

        trigger.addEventListener('click', function (event) {
            event.stopPropagation();
            var willOpen = popover.hidden;
            popover.hidden = !willOpen;
            trigger.setAttribute('aria-expanded', willOpen ? 'true' : 'false');
            if (willOpen) {
                var base = createdFilterParseIso(selectedFrom) || new Date();
                viewMonth = new Date(base.getFullYear(), base.getMonth(), 1);
                renderCalendars();
            }
        });

        prev.addEventListener('click', function () {
            viewMonth = new Date(viewMonth.getFullYear(), viewMonth.getMonth() - 1, 1);
            renderCalendars();
        });
        next.addEventListener('click', function () {
            viewMonth = new Date(viewMonth.getFullYear(), viewMonth.getMonth() + 1, 1);
            renderCalendars();
        });
        prevYear.addEventListener('click', function () {
            viewMonth = new Date(viewMonth.getFullYear() - 1, viewMonth.getMonth(), 1);
            renderCalendars();
        });
        nextYear.addEventListener('click', function () {
            viewMonth = new Date(viewMonth.getFullYear() + 1, viewMonth.getMonth(), 1);
            renderCalendars();
        });
        clear.addEventListener('click', function () {
            dragCancel();
            createdFilter.requestToken += 1;
            clearCreatedFilterFromNativeStore();
            cancelCreatedFilterPageSeek();
            createdFilter.active = false;
            createdFilter.loading = false;
            createdFilter.ids = new Set();
            createdFilter.total = 0;
            createdFilter.truncated = false;
            createdFilter.seekExhausted = false;
            createdFilter.from = '';
            createdFilter.to = '';
            selectedFrom = '';
            selectedTo = '';
            clearCreatedFilterRows();
            updateTrigger();
            renderCalendars();
            updateCreatedFilterStatus();
            popover.hidden = true;
            trigger.setAttribute('aria-expanded', 'false');
        });

        document.addEventListener('click', function (event) {
            if (!wrapper.contains(event.target)) {
                dragCancel();
                popover.hidden = true;
                trigger.setAttribute('aria-expanded', 'false');
            }
        });

        updateTrigger();
        updateCreatedFilterStatus();
    }

    function loadCreatedFilter(from, to) {
        from = String(from || '').trim();
        to = String(to || '').trim();
        if (!from && !to) {
            createdFilter.requestToken += 1;
            clearCreatedFilterFromNativeStore();
            cancelCreatedFilterPageSeek();
            createdFilter.active = false;
            createdFilter.ids = new Set();
            createdFilter.total = 0;
            createdFilter.truncated = false;
            createdFilter.seekExhausted = false;
            createdFilter.from = '';
            createdFilter.to = '';
            clearCreatedFilterRows();
            updateCreatedFilterStatus();
            return;
        }

        if (from && to && from > to) {
            setCreatedFilterStatus('Created On start date must be before or equal to the end date.', true);
            return;
        }

        var token = ++createdFilter.requestToken;
        cancelCreatedFilterPageSeek(false);
        createdFilter.seekExhausted = false;
        createdFilter.loading = true;
        setCreatedFilterStatus(cfg.filterLoading || 'Filtering…', false);

        var body = new URLSearchParams();
        body.append('action', 'aacps_get_booking_created_filter_ids');
        body.append('nonce', cfg.filterNonce || cfg.nonce);
        body.append('from', from);
        body.append('to', to);

        fetch(cfg.ajaxUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
            body: body.toString()
        })
            .then(function (response) {
                if (!response.ok) throw new Error('HTTP ' + response.status);
                return response.json();
            })
            .then(function (response) {
                if (token !== createdFilter.requestToken) return;
                if (!response || !response.success || !response.data) {
                    throw new Error(response && response.data && response.data.message ? response.data.message : 'Filter failed');
                }

                createdFilter.loading = false;
                createdFilter.active = true;
                createdFilter.from = from;
                createdFilter.to = to;
                createdFilter.total = parseInt(response.data.total || 0, 10) || 0;
                createdFilter.truncated = !!response.data.truncated;
                createdFilter.ids = new Set((response.data.ids || []).map(function (id) { return String(id); }));
                createdFilter.seekExhausted = false;
                createdFilter.seekActive = false;
                createdFilter.seekSteps = 0;
                createdFilter.seekWaitingFromPage = 0;
                createdFilter.seekWaitingUntil = 0;
                createdFilter.seekWaitingSignature = '';
                createdFilter.seekTargetPage = 0;
                createdFilter.seekFallbackStage = 0;
                createdFilter.seekVisitedPages = new Set();
                createdFilter.seekVisitedSignatures = new Set();
                createdFilter.seekStartedAt = 0;

                // Use Amelia's own Bookings filter pipeline whenever possible.
                // Its store already supports an `appointments` ID filter, so
                // this behaves like the native Date filter: reset to page 1,
                // fetch the filtered result set, and let Amelia own pagination.
                setCreatedFilterStatus(cfg.filterLoading || 'Filtering…', false);
                syncCreatedFilterToNativeStore(true).then(function (applied) {
                    if (token !== createdFilter.requestToken) return;
                    if (!applied) createdFilter.nativeMode = false;
                    applyCreatedFilterToRows();
                });
            })
            .catch(function (error) {
                if (token !== createdFilter.requestToken) return;
                createdFilter.loading = false;
                cancelCreatedFilterPageSeek();
                setCreatedFilterStatus((error && error.message) || cfg.filterError || 'Created On filter could not be loaded.', true);
            });
    }

    function collectRows() {
        var missing = [];
        var seenIds = new Set();

        debug.modernTables = document.querySelectorAll('.am-table').length;
        debug.legacyTables = document.querySelectorAll('.el-table').length;
        debug.matchingTables = 0;
        debug.rows = 0;
        debug.rendered = 0;
        debug.columnMismatchRows = 0;
        debug.visualReorderedRows = 0;

        document.querySelectorAll('.am-table').forEach(function (root) {
            collectModernTable(root, missing, seenIds);
        });

        // Keep compatibility with the older Amelia admin table implementation.
        document.querySelectorAll('.el-table').forEach(function (root) {
            collectLegacyTable(root, missing, seenIds);
        });

        debug.ids = Array.from(seenIds);

        ensureCreatedFilterUi();
        applyCreatedFilterToRows();

        if (missing.length) {
            queueRequest(missing);
        }
    }

    function queueRequest(ids) {
        ids.forEach(function (id) {
            if (id) queuedIds.add(String(id));
        });
        if (requestTimer) window.clearTimeout(requestTimer);
        requestTimer = window.setTimeout(sendRequest, 20);
    }

    function sendRequest() {
        requestTimer = null;
        var ids = Array.from(queuedIds).slice(0, 200);
        queuedIds.clear();
        if (!ids.length) return;

        ids.forEach(function (id) { requested.add(String(id)); });
        debug.requested = ids.slice();
        debug.lastError = '';

        var body = new URLSearchParams();
        body.append('action', 'aacps_get_booking_created_times');
        body.append('nonce', cfg.nonce);
        ids.forEach(function (id) { body.append('appointment_ids[]', id); });

        fetch(cfg.ajaxUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
            body: body.toString()
        })
            .then(function (response) {
                if (!response.ok) {
                    throw new Error('HTTP ' + response.status);
                }
                return response.json();
            })
            .then(function (response) {
                var times = response && response.success && response.data && response.data.times
                    ? response.data.times
                    : {};

                debug.responseCount = Object.keys(times).length;

                ids.forEach(function (id) {
                    var key = String(id);
                    cache.set(key, times[key] || null);
                });
                scheduleScan(0);
            })
            .catch(function (error) {
                debug.lastError = error && error.message ? error.message : 'Request failed';
                // Fail open for this display-only enhancement: cache a null
                // result so collectRows() marks the Created On cells as
                // processed and reveals Amelia's original value. This avoids a
                // permanently blank column if admin-ajax.php is unavailable.
                ids.forEach(function (id) {
                    cache.set(String(id), null);
                });
                scheduleScan(0);
            });
    }

    function scheduleScan(delay) {
        if (scanTimer) window.clearTimeout(scanTimer);
        scanTimer = window.setTimeout(function () {
            scanTimer = null;
            collectRows();
        }, typeof delay === 'number' ? delay : 100);
    }

    var observer = new MutationObserver(function (mutations) {
        var relevant = mutations.some(function (mutation) {
            if (mutation.type === 'childList') {
                return mutation.addedNodes.length || mutation.removedNodes.length;
            }
            // Vue may rewrite text inside a reused native cell without
            // replacing its node. Recheck only edits inside booking tables.
            return mutation.type === 'characterData'
                && mutation.target.parentElement
                && mutation.target.parentElement.closest
                && mutation.target.parentElement.closest('.am-table__body__row, .el-table__body-wrapper');
        });
        if (!relevant) return;
        var headerChanged = mutations.some(function (mutation) {
            return mutation.type === 'childList' && mutation.target
                && mutation.target.matches
                && (mutation.target.matches('.am-table__header__row')
                    || mutation.target.matches('.el-table__header-wrapper thead tr'));
        });
        // After a column drop, align the rows on the very next task instead
        // of waiting for Amelia's data view to be rebuilt or refreshing.
        scheduleScan(headerChanged ? 0 : 90);
    });

    function start() {
        observer.observe(document.body, { childList: true, characterData: true, subtree: true });
        scheduleScan(0);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', start, { once: true });
    } else {
        start();
    }
})();

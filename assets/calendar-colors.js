(function ($) {
  'use strict';
  if (!window.AACPSC) return;

  var statuses = {};
  var requested = {};
  var painted = 0;
  var syncTimer = null;
  var refreshTimer = null;
  var request = null;
  var observer = null;
  var selectors = [
    '[data-event-id]',
    '[data-appointment-id]',
    '.fc-event',
    '.am-calendar__event',
    '.am-calendar-event',
    '.el-calendar-day__event'
  ];
  var selectorText = selectors.join(',');

  function colourFor(text) {
    text = String(text || '').toLowerCase();
    if (/cancel|reject/.test(text)) return 'cancelled';
    if (/pending/.test(text)) return 'pending';
    if (/paid/.test(text)) return 'paid';
    if (/approved/.test(text)) return 'approved';
    return '';
  }

  function idFor(el) {
    var keys = ['eventId', 'appointmentId', 'id'];
    for (var i = 0; i < keys.length; i++) {
      if (!el.dataset || !el.dataset[keys[i]]) continue;
      var value = String(el.dataset[keys[i]]);
      if (/^blocktime-/i.test(value)) return '';
      var direct = value.match(/(?:appointment|event)[_-]?(\d+)$/i) || value.match(/^(\d+)$/);
      if (direct) return direct[1];
    }

    var all = (el.outerHTML || '') + ' ' + (el.getAttribute('href') || '');
    var match = all.match(/(?:appointment|event)[_-]?id[=\"':\/]+(\d+)/i) || all.match(/\bappointment\D{0,8}(\d+)\b/i) || all.match(/\bdata-id=[\"']?(\d+)/i);
    return match ? match[1] : '';
  }

  function targetFor(el) {
    return el.closest('.fc-event, .am-calendar__event, .am-calendar-event, .el-calendar-day__event, [data-event-id], [data-appointment-id]') || el;
  }

  function paintElement(el) {
    var id = idFor(el);
    var status = (id && statuses[id]) || colourFor(el.textContent + ' ' + (el.className || '') + ' ' + (el.getAttribute('title') || ''));
    if (!status || !AACPSC.colors[status]) return false;

    var target = targetFor(el);
    if (target.dataset.aacpscStatus === status && target.classList.contains('aacpsc-status-coloured')) {
      return true;
    }

    target.classList.add('aacpsc-status-coloured');
    target.dataset.aacpscStatus = status;
    target.style.setProperty('--aacpsc-color', AACPSC.colors[status]);
    return true;
  }

  function candidateElements(root) {
    root = root || document;
    if (!root.querySelectorAll) return [];
    return root.querySelectorAll(selectorText);
  }

  function paint(root) {
    var count = 0;
    var nodes = candidateElements(root);
    for (var i = 0; i < nodes.length; i++) {
      if (paintElement(nodes[i])) count++;
    }
    painted = count;
  }

  function visibleAppointmentIds() {
    var ids = [];
    var seen = {};
    var nodes = candidateElements(document);
    for (var i = 0; i < nodes.length; i++) {
      var id = idFor(nodes[i]);
      if (id && !seen[id]) {
        seen[id] = true;
        ids.push(id);
      }
    }
    return ids.slice(0, 1000);
  }

  function clearRequested(ids) {
    for (var i = 0; i < ids.length; i++) delete requested[ids[i]];
  }

  function fetchStatuses(ids, force) {
    ids = ids || [];
    if (!ids.length) return;

    var wanted = [];
    for (var i = 0; i < ids.length; i++) {
      var id = String(ids[i]);
      if (!force && (Object.prototype.hasOwnProperty.call(statuses, id) || requested[id])) continue;
      wanted.push(id);
      if (wanted.length >= 500) break;
    }
    if (!wanted.length) {
      paint();
      return;
    }

    /* A month view can contain hundreds of bookings. One ID-limited request is
       still cheap, but cap each request so a malformed DOM can never trigger a
       large database query. */
    for (var w = 0; w < wanted.length; w++) requested[wanted[w]] = true;

    if (request && request.readyState !== 4) {
      /* Do not stack status requests while Amelia is still rendering. The next
         debounced sync will pick up anything that was not requested yet. */
      clearRequested(wanted);
      return;
    }

    request = $.ajax({
      url: AACPSC.ajaxUrl,
      method: 'POST',
      dataType: 'json',
      timeout: 15000,
      data: {
        action: 'aacps_calendar_events',
        nonce: AACPSC.nonce,
        ids: wanted
      }
    }).done(function (res) {
      if (res && res.success && res.data) {
        var incoming = res.data.events || {};
        for (var key in incoming) {
          if (Object.prototype.hasOwnProperty.call(incoming, key)) statuses[String(key)] = incoming[key];
        }
        paint();
      }
    }).always(function () {
      clearRequested(wanted);
      request = null;
      scheduleSync(250);
    });
  }

  function sync(force) {
    var ids = visibleAppointmentIds();
    if (!ids.length) return; // Critical: never request all Amelia history.
    paint();
    fetchStatuses(ids, !!force);
  }

  function scheduleSync(delay, force) {
    clearTimeout(syncTimer);
    syncTimer = setTimeout(function () { sync(!!force); }, typeof delay === 'number' ? delay : 180);
  }

  function observe() {
    if (!window.MutationObserver) return;
    observer = new MutationObserver(function (mutations) {
      var relevant = false;
      for (var i = 0; i < mutations.length && !relevant; i++) {
        if (mutations[i].addedNodes && mutations[i].addedNodes.length) relevant = true;
      }
      if (relevant) scheduleSync(220, false);
    });
    observer.observe(document.body, { childList: true, subtree: true });
  }

  function startRefresh() {
    refreshTimer = setInterval(function () {
      /* Refresh only IDs that are visible now. This catches status changes made
         in another tab/admin without querying historical appointments. */
      sync(true);
    }, 60000);
  }

  window.AACPSC = window.AACPSC || {};
  window.AACPSC.debug = function () {
    var ids = visibleAppointmentIds();
    var r = {
      loadedItems: Object.keys(statuses).length,
      visibleIds: ids.length,
      candidates: candidateElements(document).length,
      painted: painted,
      requestActive: !!(request && request.readyState !== 4),
      version: (AACPSC.version || '')
    };
    console.log('AACPSC Calendar Debug:', r, statuses);
    return r;
  };

  function bindHexInputs() {
    $('.aacpsc-color-picker').each(function () {
      var picker = this;
      var input = document.getElementById(picker.dataset.hexInput || '');
      if (!input) return;
      picker.addEventListener('input', function () { input.value = picker.value.toLowerCase(); });
      input.addEventListener('input', function () {
        if (/^#[a-f0-9]{6}$/i.test(input.value)) picker.value = input.value;
      });
    });
  }

  $(function () {
    bindHexInputs();
    if (!AACPSC.paintEnabled) return;

    observe();
    /* Amelia's Vue calendar renders after DOM ready. Wait briefly, then sync.
       If no appointment IDs exist yet, sync exits locally with zero AJAX. */
    scheduleSync(350, false);
    startRefresh();
  });
})(jQuery);

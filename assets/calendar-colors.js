(function ($) {
  'use strict';
  if (!window.AACPSC) return;

  var statuses = {};
  var missingUntil = {};
  var failureUntil = 0;
  var compactEnabled = !!AACPSC.compactEnabled;
  if (compactEnabled) document.body.classList.add('aacps-compact-layout');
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
    if (target.dataset.aacpscStatus === status &&
        target.classList.contains('aacpsc-status-coloured') &&
        target.classList.contains('aacps-status-coloured')) {
      return true;
    }

    /* Keep the current Xtend naming and the earlier Calendar Colors naming in
       sync. This makes the painter compatible with sites that upgrade/downgrade
       Amelia or previously used the standalone Calendar Colors integration. */
    target.classList.add('aacpsc-status-coloured');
    target.classList.add('aacps-status-coloured');
    target.dataset.aacpscStatus = status;
    target.dataset.aacpsStatus = status;
    target.style.setProperty('--aacpsc-color', AACPSC.colors[status]);
    target.style.setProperty('--aacps-color', AACPSC.colors[status]);
    return true;
  }

  function candidateElements(root) {
    root = root || document;
    if (!root.querySelectorAll) return [];
    return root.querySelectorAll(selectorText);
  }

  /* Amelia's custom event slot does not necessarily expose named title/time
     classes. Find a complete range only within the actual event content,
     never in a popover, calendar axis, or other admin UI. */
  var clock = '\\d{1,2}:\\d{2}(?:\\s*[AaPp]\\.?[Mm]\\.?)?';
  var rangePattern = new RegExp('^\\s*(' + clock + ')\\s*[-–—]\\s*(' + clock + ')\\s*$');
  var startPattern = new RegExp('^\\s*' + clock + '\\s*$');

  function labelText(el) {
    return String(el.textContent || '').replace(/\s+/g, ' ').trim();
  }

  function rangeStart(el) {
    var match = labelText(el).match(rangePattern);
    return match ? match[1].trim() : '';
  }

  function previousLabel(time, boundary) {
    var node = time;
    while (node && node !== boundary) {
      var prev = node.previousElementSibling;
      if (prev) {
        var label = labelText(prev);
        if (!label || rangePattern.test(label) || startPattern.test(label) ||
            /color-placeholder|(?:^|[-_])dot(?:$|[-_])/.test(String(prev.className || ''))) return null;
        return prev;
      }
      node = node.parentElement;
    }
    return null;
  }

  function customLabels(card) {
    var content = card.querySelector('.amd-calendar-event__content, .am-calendar-event__content');
    if (!content) return null;
    var nodes = content.querySelectorAll('div, span, p, small, time, label');
    for (var i = nodes.length - 1; i >= 0; i--) {
      var time = nodes[i];
      var start = rangeStart(time);
      if (!start) continue;
      var title = previousLabel(time, content);
      if (title) return { time: time, title: title, start: start };
    }
    return null;
  }

  function compactEvents(root) {
    if (!compactEnabled) return;
    var nodes = (root || document).querySelectorAll('.fc-timegrid-event');
    for (var i = 0; i < nodes.length; i++) {
      var card = nodes[i];
      /* Native Amelia card is smaller than the FullCalendar positioning
         surface. Keep these layers separate even if the label is already
         compact or the current locale uses an unfamiliar time format. */
      var surface = card.querySelector('.amd-calendar-event, .am-calendar-event');
      if (surface && surface.querySelector('.amd-calendar-event__content, .am-calendar-event__content')) {
        card.classList.add('aacps-custom-card-surface');
      } else {
        card.classList.remove('aacps-custom-card-surface');
      }
      var time = card.querySelector('.fc-event-time, .am-calendar-event__time, .amd-calendar-event__time');
      var title = card.querySelector('.fc-event-title, .am-calendar-event__title, .amd-calendar-event__title');
      var start = time && rangeStart(time);
      if (!start || !title || title.contains(time) || time.contains(title)) {
        var custom = customLabels(card);
        time = custom && custom.time;
        title = custom && custom.title;
        start = custom && custom.start;
      }

      /* Vue may reuse the same card when the calendar is navigated. Clear
         markers on old nodes, without changing any native text or handlers. */
      var old = card.querySelectorAll('[data-aacps-start], .aacps-compact-time, .aacps-compact-title');
      for (var j = 0; j < old.length; j++) {
        if (old[j] !== title || !start) {
          old[j].removeAttribute('data-aacps-start');
          old[j].classList.remove('aacps-compact-title');
        }
        if (old[j] !== time || !start) old[j].classList.remove('aacps-compact-time');
      }
      if (!start || !title || !time) {
        card.classList.remove('aacps-compact-event');
        continue;
      }
      /* Avoid duplicating start times on native compact cards. */
      var alreadyPrefixed = labelText(title).toLowerCase().indexOf(start.toLowerCase() + ' ') === 0;
      if (alreadyPrefixed) {
        title.removeAttribute('data-aacps-start');
      } else if (title.getAttribute('data-aacps-start') !== start) {
        title.setAttribute('data-aacps-start', start);
      }
      title.classList.add('aacps-compact-title');
      card.classList.add('aacps-compact-event');
      time.classList.add('aacps-compact-time');
    }
  }

  var tooltipCard = null;
  var adjustedTooltip = null;
  var tooltipShift = 0;
  var tooltipFrame = null;

  function clearCompactTooltip() {
    if (adjustedTooltip) {
      adjustedTooltip.classList.remove('aacps-compact-tooltip');
      adjustedTooltip.style.removeProperty('--aacps-tooltip-shift');
    }
    adjustedTooltip = null;
    tooltipShift = 0;
  }

  /* If Popper has already anchored to the inner card, keep its native position.
     When it anchors below the full event, preserve its gap but move it up by
     the difference between the visual card and the positioning surface. */
  function compactTooltipOffset(placement, anchor, visible, popupTop) {
    if (!/^bottom(?:-|$)/.test(placement)) return 0;
    var delta = anchor.bottom - visible.bottom;
    if (delta < 2 || popupTop < anchor.bottom - 4) return 0;
    return -Math.round(delta);
  }

  function positionCompactTooltip() {
    tooltipFrame = null;
    if (!tooltipCard || !tooltipCard.isConnected ||
        !tooltipCard.classList.contains('aacps-compact-event') ||
        !tooltipCard.classList.contains('aacps-custom-card-surface')) {
      clearCompactTooltip();
      return;
    }
    var surface = tooltipCard.querySelector('.amd-calendar-event, .am-calendar-event');
    var ids = (tooltipCard.getAttribute('aria-describedby') || '').trim().split(/\s+/);
    var popup = null;
    for (var i = 0; i < ids.length; i++) {
      var described = document.getElementById(ids[i]);
      if (!described) continue;
      var candidate = described.closest('[data-popper-placement]');
      if (candidate && candidate.getClientRects().length &&
          candidate.getAttribute('aria-hidden') !== 'true' &&
          getComputedStyle(candidate).display !== 'none' &&
          getComputedStyle(candidate).visibility !== 'hidden') {
        popup = candidate;
        break;
      }
    }
    if (!surface || !popup || !surface.getClientRects().length) {
      clearCompactTooltip();
      return;
    }
    if (adjustedTooltip !== popup) clearCompactTooltip();
    var unshiftedTop = popup.getBoundingClientRect().top - tooltipShift;
    var offset = compactTooltipOffset(popup.getAttribute('data-popper-placement') || '',
      tooltipCard.getBoundingClientRect(), surface.getBoundingClientRect(), unshiftedTop);
    if (!offset) {
      clearCompactTooltip();
      return;
    }
    if (adjustedTooltip === popup && tooltipShift === offset) return;
    adjustedTooltip = popup;
    tooltipShift = offset;
    popup.style.setProperty('--aacps-tooltip-shift', offset + 'px');
    popup.classList.add('aacps-compact-tooltip');
  }

  function queueCompactTooltip() {
    if (tooltipFrame === null) tooltipFrame = window.requestAnimationFrame(positionCompactTooltip);
  }

  function trackCompactTooltip(event) {
    var target = event.target;
    if (!target || !target.closest) return;
    var card = target.closest('.fc-timegrid-event');
    if (!card && adjustedTooltip && adjustedTooltip.contains(target)) return;
    if (card !== tooltipCard) {
      clearCompactTooltip();
      tooltipCard = card;
      if (card) {
        queueCompactTooltip();
        /* Popper may mount after the pointer event. */
        setTimeout(queueCompactTooltip, 60);
        setTimeout(queueCompactTooltip, 180);
      }
    }
  }

  function bindCompactTooltip() {
    if (!compactEnabled) return;
    document.addEventListener('pointerover', trackCompactTooltip, true);
    document.addEventListener('focusin', trackCompactTooltip, true);
    window.addEventListener('resize', queueCompactTooltip);
    window.addEventListener('scroll', queueCompactTooltip, true);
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
    if (!ids.length || Date.now() < failureUntil) return;

    var wanted = [];
    for (var i = 0; i < ids.length; i++) {
      var id = String(ids[i]);
      if (requested[id] || (!force && Object.prototype.hasOwnProperty.call(statuses, id)) || (missingUntil[id] && Date.now() < missingUntil[id])) continue;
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
        for (var m = 0; m < wanted.length; m++) {
          if (!Object.prototype.hasOwnProperty.call(incoming, wanted[m])) missingUntil[wanted[m]] = Date.now() + 300000;
          else delete missingUntil[wanted[m]];
        }
        paint();
      } else {
        failureUntil = Date.now() + 60000;
      }
    }).fail(function () {
      failureUntil = Date.now() + 60000;
    }).always(function () {
      clearRequested(wanted);
      request = null;
      scheduleSync(250);
    });
  }

  function sync(force) {
    if (compactEnabled) {
      compactEvents(document);
      if (tooltipCard) queueCompactTooltip();
    }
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
      if (tooltipCard) queueCompactTooltip();
      var relevant = false;
      for (var i = 0; i < mutations.length && !relevant; i++) {
        if (mutations[i].type === 'characterData' && mutations[i].target.parentElement &&
            mutations[i].target.parentElement.closest('.fc-timegrid-event')) relevant = true;
        if (mutations[i].addedNodes && mutations[i].addedNodes.length) relevant = true;
      }
      if (relevant) scheduleSync(220, false);
    });
    observer.observe(document.body, { childList: true, subtree: true, characterData: true,
      attributes: true, attributeFilter: ['aria-describedby', 'data-popper-placement', 'aria-hidden'] });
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
      compactEnabled: compactEnabled,
      compactCards: document.querySelectorAll('.fc-timegrid-event.aacps-compact-event').length,
      customSurfaces: document.querySelectorAll('.fc-timegrid-event.aacps-custom-card-surface').length,
      tooltipOffset: tooltipShift,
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

    bindCompactTooltip();
    observe();
    /* Amelia's Vue calendar renders after DOM ready. Wait briefly, then sync.
       If no appointment IDs exist yet, sync exits locally with zero AJAX. */
    scheduleSync(350, false);
    startRefresh();
  });
})(jQuery);

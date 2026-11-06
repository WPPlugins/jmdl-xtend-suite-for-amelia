(function () {
    'use strict';

    if (!window.AACPS_MODAL_HTML || !window.AACPS_MODAL_HTML.enabled) {
        return;
    }

    var ALLOWED_TAGS = {
        A: true,
        BR: true,
        STRONG: true,
        B: true,
        EM: true,
        I: true,
        U: true,
        SMALL: true,
        SPAN: true
    };

    var REMOVE_ENTIRELY = {
        SCRIPT: true,
        STYLE: true,
        IFRAME: true,
        OBJECT: true,
        EMBED: true,
        SVG: true,
        MATH: true,
        IMG: true,
        VIDEO: true,
        AUDIO: true,
        FORM: true,
        INPUT: true,
        BUTTON: true,
        TEXTAREA: true,
        SELECT: true,
        OPTION: true,
        LINK: true,
        META: true
    };

    var SKIP_PARENTS = {
        SCRIPT: true,
        STYLE: true,
        PRE: true,
        CODE: true,
        TEXTAREA: true,
        INPUT: true,
        SELECT: true,
        OPTION: true,
        BUTTON: true,
        A: true
    };

    var observer = null;
    var timer = null;

    function looksLikeHtml(value) {
        if (!value || value.length < 7) {
            return false;
        }

        return /<(?:a|br|strong|b|em|i|u|small|span)\b[^>]*>/i.test(value)
            || /&lt;(?:a|br|strong|b|em|i|u|small|span)\b/i.test(value);
    }

    function decodeEntities(value) {
        if (value.indexOf('&lt;') === -1 && value.indexOf('&gt;') === -1) {
            return value;
        }

        var textarea = document.createElement('textarea');
        textarea.innerHTML = value;
        return textarea.value;
    }

    function safeUrl(value) {
        value = String(value || '').trim();
        if (!value) {
            return '';
        }

        // Allow normal web links, same-site relative links, anchors, email and telephone links.
        if (/^(?:https?:|mailto:|tel:)/i.test(value) || value.charAt(0) === '/' || value.charAt(0) === '#') {
            try {
                var resolved = new URL(value, window.location.origin);
                if (['http:', 'https:', 'mailto:', 'tel:'].indexOf(resolved.protocol) !== -1 || value.charAt(0) === '#') {
                    return value;
                }
            } catch (error) {
                return '';
            }
        }

        return '';
    }

    function unwrap(element) {
        var parent = element.parentNode;
        if (!parent) {
            return;
        }
        while (element.firstChild) {
            parent.insertBefore(element.firstChild, element);
        }
        parent.removeChild(element);
    }

    function sanitizeElement(element) {
        var tag = element.tagName;

        // Sanitize children first, using a static copy because nodes can move.
        Array.prototype.slice.call(element.children).forEach(sanitizeElement);

        if (REMOVE_ENTIRELY[tag]) {
            element.remove();
            return;
        }

        if (!ALLOWED_TAGS[tag]) {
            unwrap(element);
            return;
        }

        Array.prototype.slice.call(element.attributes).forEach(function (attribute) {
            var name = attribute.name.toLowerCase();
            if (tag === 'A' && ['href', 'target', 'title', 'rel', 'class'].indexOf(name) !== -1) {
                return;
            }
            if (tag === 'SPAN' && name === 'class') {
                return;
            }
            element.removeAttribute(attribute.name);
        });

        if (tag === 'A') {
            var href = safeUrl(element.getAttribute('href'));
            if (!href) {
                element.removeAttribute('href');
            } else {
                element.setAttribute('href', href);
            }

            var target = element.getAttribute('target');
            if (target !== '_blank' && target !== '_self') {
                element.removeAttribute('target');
                target = '';
            }

            if (target === '_blank') {
                element.setAttribute('rel', 'noopener noreferrer');
            } else {
                element.removeAttribute('rel');
            }

            var className = element.getAttribute('class') || '';
            element.setAttribute('class', className.indexOf('custom-link') !== -1 ? 'custom-link aacps-safe-link' : 'aacps-safe-link');
        }

        if (tag === 'SPAN') {
            element.removeAttribute('class');
        }
    }

    function buildSafeFragment(rawValue) {
        var source = decodeEntities(String(rawValue || ''));
        if (!looksLikeHtml(source)) {
            return null;
        }

        // Preserve line breaks from Amelia's plain-text rendering while allowing
        // only the small inline allowlist above.
        source = source.replace(/\r\n?/g, '\n').replace(/\n/g, '<br>');

        var template = document.createElement('template');
        template.innerHTML = source;
        Array.prototype.slice.call(template.content.children).forEach(sanitizeElement);

        if (!template.content.querySelector('a, br, strong, b, em, i, u, small, span')) {
            return null;
        }

        var wrapper = document.createElement('span');
        wrapper.className = 'aacps-rendered-html';
        wrapper.setAttribute('data-aacps-html-rendered', '1');
        wrapper.appendChild(template.content.cloneNode(true));
        return wrapper;
    }


    function isAppointmentModal(modal) {
        if (!modal || !modal.isConnected) {
            return false;
        }

        var text = (modal.textContent || '').toLowerCase();
        return text.indexOf('appointment details') !== -1
            || (text.indexOf('edit appointment') !== -1 && text.indexOf('custom fields') !== -1)
            || (text.indexOf('custom fields') !== -1 && text.indexOf('payments') !== -1 && text.indexOf('total people') !== -1);
    }

    function collectTextNodes(modal) {
        var nodes = [];
        var walker = document.createTreeWalker(modal, NodeFilter.SHOW_TEXT, {
            acceptNode: function (node) {
                if (!looksLikeHtml(node.nodeValue)) {
                    return NodeFilter.FILTER_REJECT;
                }

                var parent = node.parentElement;
                if (!parent || SKIP_PARENTS[parent.tagName] || parent.closest('[data-aacps-html-rendered="1"]')) {
                    return NodeFilter.FILTER_REJECT;
                }

                return NodeFilter.FILTER_ACCEPT;
            }
        });

        var current;
        while ((current = walker.nextNode())) {
            nodes.push(current);
        }
        return nodes;
    }

    function processModal(modal) {
        if (!isAppointmentModal(modal)) {
            return;
        }

        collectTextNodes(modal).forEach(function (textNode) {
            var fragment = buildSafeFragment(textNode.nodeValue);
            if (fragment && textNode.parentNode) {
                textNode.parentNode.replaceChild(fragment, textNode);
            }
        });
    }

    function scan() {
        timer = null;
        var candidates = document.querySelectorAll('[role="dialog"], .el-dialog, .am-dialog, .am-side-dialog, [class*="appointment-details"], [class*="AppointmentDetails"], [class*="modal"], [class*="dialog"]');
        Array.prototype.forEach.call(candidates, processModal);
    }

    function scheduleScan() {
        if (timer) {
            window.clearTimeout(timer);
        }
        timer = window.setTimeout(scan, 80);
    }

    function start() {
        scheduleScan();
        observer = new MutationObserver(scheduleScan);
        observer.observe(document.documentElement, {
            childList: true,
            subtree: true,
            characterData: true
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', start, { once: true });
    } else {
        start();
    }
}());

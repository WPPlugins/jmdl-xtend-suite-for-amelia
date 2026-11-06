(function () {
    'use strict';

    var config = window.AACPS_ADMIN || {};

    function textOf(element) {
        return (element && element.textContent ? element.textContent : '')
            .replace(/\s+/g, ' ')
            .trim()
            .toLowerCase();
    }

    function isApprovalOption(element) {
        if (!element) {
            return false;
        }

        var candidate = element.closest(
            '[role="option"], li, [class*="select-option"], [class*="dropdown-item"], [class*="menu-item"]'
        );

        if (!candidate || textOf(candidate) !== 'approved') {
            return false;
        }

        var context = candidate.closest(
            '[role="listbox"], [class*="dropdown"], [class*="popover"], [class*="select-menu"], [class*="menu"]'
        );

        return !!context || candidate.getAttribute('role') === 'option';
    }

    if (config.warningEnabled) {
        document.addEventListener('click', function (event) {
            if (!isApprovalOption(event.target)) {
                return;
            }

            var candidate = event.target.closest(
                '[role="option"], li, [class*="select-option"], [class*="dropdown-item"], [class*="menu-item"]'
            );

            if (!candidate || candidate.dataset.aacpsConfirmed === '1') {
                return;
            }

            event.preventDefault();
            event.stopPropagation();
            event.stopImmediatePropagation();

            if (window.confirm(config.message)) {
                candidate.dataset.aacpsConfirmed = '1';
                window.setTimeout(function () {
                    candidate.click();
                    window.setTimeout(function () {
                        delete candidate.dataset.aacpsConfirmed;
                    }, 500);
                }, 0);
            }
        }, true);
    }

    if (!config.autoRefresh) {
        return;
    }

    var reloadQueued = false;
    var workflowPromise = null;
    var originalFetch = window.fetch ? window.fetch.bind(window) : null;
    var lastAmeliaNonce = '';
    var lastAmeliaAjaxUrl = config.ajaxUrl || '';

    function wait(milliseconds) {
        return new Promise(function (resolve) {
            window.setTimeout(resolve, milliseconds);
        });
    }

    function decoded(value) {
        try {
            return decodeURIComponent(String(value || '').replace(/\+/g, ' '));
        } catch (error) {
            return String(value || '');
        }
    }

    function requestText(body) {
        if (!body) {
            return '';
        }
        if (typeof body === 'string') {
            return body;
        }
        if (window.URLSearchParams && body instanceof URLSearchParams) {
            return body.toString();
        }
        if (window.FormData && body instanceof FormData) {
            var formParts = [];
            body.forEach(function (value, key) {
                formParts.push(encodeURIComponent(key) + '=' + encodeURIComponent(String(value)));
            });
            return formParts.join('&');
        }
        try {
            return JSON.stringify(body);
        } catch (error) {
            return String(body);
        }
    }

    function headerValue(headers, name) {
        if (!headers) {
            return '';
        }
        if (typeof headers.get === 'function') {
            return headers.get(name) || headers.get(name.toLowerCase()) || '';
        }
        if (Array.isArray(headers)) {
            for (var i = 0; i < headers.length; i++) {
                if (headers[i] && String(headers[i][0]).toLowerCase() === name.toLowerCase()) {
                    return headers[i][1] || '';
                }
            }
            return '';
        }
        var keys = Object.keys(headers);
        for (var j = 0; j < keys.length; j++) {
            if (keys[j].toLowerCase() === name.toLowerCase()) {
                return headers[keys[j]] || '';
            }
        }
        return '';
    }

    function captureNonceFromText(value) {
        var text = decoded(value || '');
        if (!text) {
            return;
        }

        var patterns = [
            /(?:^|[?&\s"'])ameliaNonce["']?\s*(?:=|:)\s*["']?([^&#\s"',}]+)/i,
            /(?:^|[?&\s"'])wpAmeliaNonce["']?\s*(?:=|:)\s*["']?([^&#\s"',}]+)/i
        ];

        for (var i = 0; i < patterns.length; i++) {
            var match = text.match(patterns[i]);
            if (match && match[1]) {
                lastAmeliaNonce = decoded(match[1]);
                return;
            }
        }
    }

    function captureAmeliaContext(url, body, headers) {
        var value = String(url || '');
        if (value) {
            captureNonceFromText(value);
            try {
                var parsed = new URL(value, window.location.href);
                if (parsed.pathname && /admin-ajax\.php$/i.test(parsed.pathname)) {
                    lastAmeliaAjaxUrl = parsed.origin + parsed.pathname;
                }
                var nonce = parsed.searchParams.get('ameliaNonce');
                if (nonce) {
                    lastAmeliaNonce = nonce;
                }
            } catch (error) {
                // Continue with text parsing.
            }
        }

        captureNonceFromText(requestText(body));

        var headerNonce = headerValue(headers, 'ameliaNonce')
            || headerValue(headers, 'X-Amelia-Nonce')
            || headerValue(headers, 'X-WP-Nonce');
        if (headerNonce) {
            lastAmeliaNonce = String(headerNonce);
        }
    }

    function resolveAmeliaNonce() {
        if (lastAmeliaNonce) {
            return lastAmeliaNonce;
        }

        if (typeof window.wpAmeliaNonce === 'string' && window.wpAmeliaNonce) {
            lastAmeliaNonce = window.wpAmeliaNonce;
            return lastAmeliaNonce;
        }

        var globals = [
            window.wpAmeliaSettings,
            window.ameliaSettings,
            window.wpAmelia,
            window.Amelia
        ];

        for (var i = 0; i < globals.length; i++) {
            var item = globals[i];
            if (!item || typeof item !== 'object') {
                continue;
            }
            var nonce = item.ameliaNonce || item.wpAmeliaNonce || item.wpNonce || item.nonce || item.ajaxNonce;
            if (nonce) {
                lastAmeliaNonce = String(nonce);
                return lastAmeliaNonce;
            }
        }

        lastAmeliaNonce = config.ameliaNonce || '';
        return lastAmeliaNonce;
    }

    function isPost(method) {
        return String(method || 'GET').toUpperCase() === 'POST';
    }

    function looksLikePaymentWrite(method, url, body) {
        if (!isPost(method)) {
            return false;
        }
        var haystack = decoded(String(url || '') + ' ' + requestText(body));
        return /(?:\/|\b)payments(?:\/|\b)/i.test(haystack)
            && !/\/payments\/(?:amount|link|refund|delete|transaction)(?:\/|\b)/i.test(haystack);
    }

    function looksLikeSyncWrite(method, url, body) {
        if (!isPost(method)) {
            return false;
        }
        var haystack = decoded(String(url || '') + ' ' + requestText(body));
        return /(?:\/|\b)payments(?:\/|\b)|\/appointments\/status\/|\/appointments\/\d+/i.test(haystack);
    }

    function extractPaymentId(url, body) {
        var haystack = decoded(String(url || '') + ' ' + requestText(body));
        var match = haystack.match(/\/payments\/(\d+)(?:[/?&#\s]|$)/i);
        if (match && match[1]) {
            return parseInt(match[1], 10) || 0;
        }

        var idPatterns = [
            /[?&]paymentId=(\d+)/i,
            /[?&]payment_id=(\d+)/i,
            /["'](?:paymentId|payment_id|id)["']\s*:\s*(\d+)/i
        ];
        for (var i = 0; i < idPatterns.length; i++) {
            var idMatch = haystack.match(idPatterns[i]);
            if (idMatch && idMatch[1]) {
                return parseInt(idMatch[1], 10) || 0;
            }
        }
        return 0;
    }

    function queueReload(delay) {
        if (reloadQueued) {
            return;
        }
        reloadQueued = true;
        window.setTimeout(function () {
            window.location.reload();
        }, typeof delay === 'number' ? delay : 700);
    }

    function parseJsonResponse(response) {
        if (!response || !response.ok) {
            return Promise.reject(new Error('Request failed'));
        }
        return response.json();
    }

    function reportNativeResult(item, ok, endpoint, httpStatus, responseText, errorMessage) {
        if (!originalFetch || !config.ajaxUrl || !config.workflowNonce) {
            return Promise.resolve();
        }

        var body = new URLSearchParams();
        body.set('action', 'aacps_report_native_approval');
        body.set('nonce', config.workflowNonce);
        body.set('appointment_id', String(item && item.appointmentId ? item.appointmentId : 0));
        body.set('booking_id', String(item && item.bookingId ? item.bookingId : 0));
        body.set('payment_id', String(item && item.paymentId ? item.paymentId : 0));
        body.set('ok', ok ? '1' : '0');
        body.set('endpoint', endpoint || '');
        body.set('http_status', String(httpStatus || 0));
        body.set('response', String(responseText || '').slice(0, 1500));
        body.set('error', String(errorMessage || '').slice(0, 500));

        return originalFetch(config.ajaxUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'
            },
            body: body.toString()
        }).catch(function () {
            return null;
        });
    }

    function callAmeliaApprovalEndpoint(item, callPath) {
        var nonce = resolveAmeliaNonce();
        var ajaxUrl = lastAmeliaAjaxUrl || config.ajaxUrl;
        var query = new URLSearchParams();
        query.set('action', 'wpamelia_api');
        query.set('call', callPath);
        if (nonce) {
            query.set('ameliaNonce', nonce);
        }

        var endpoint = ajaxUrl + (ajaxUrl.indexOf('?') === -1 ? '?' : '&') + query.toString();

        return originalFetch(endpoint, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Accept': 'application/json, text/plain, */*',
                'Content-Type': 'application/json;charset=UTF-8',
                'X-Requested-With': 'XMLHttpRequest'
            },
            body: JSON.stringify({
                status: 'approved',
                packageCustomerId: item.packageCustomerId || null
            })
        }).then(function (response) {
            return response.text().then(function (text) {
                var payload = null;
                try {
                    payload = text ? JSON.parse(text) : null;
                } catch (error) {
                    payload = null;
                }

                var message = payload && payload.message ? String(payload.message) : '';
                var hasError = payload && (
                    payload.error
                    || (payload.data && payload.data.error)
                    || payload.success === false
                );
                var looksSuccessful = response.ok && !hasError && (
                    /successfully updated appointment status/i.test(message)
                    || (payload && payload.data && payload.data.appointment)
                    || (payload && payload.message && !/error|forbidden|unauthor/i.test(message))
                );

                if (!looksSuccessful) {
                    var failure = new Error('Amelia approval request failed');
                    failure.endpoint = callPath;
                    failure.httpStatus = response.status;
                    failure.responseText = text;
                    throw failure;
                }

                return {
                    endpoint: callPath,
                    httpStatus: response.status,
                    responseText: text,
                    payload: payload
                };
            });
        });
    }

    function callAmeliaApproval(item) {
        if (!originalFetch || !item || !item.appointmentId) {
            return Promise.resolve();
        }

        var internalPath = '/appointments/status/' + encodeURIComponent(item.appointmentId);
        var apiPath = '/api/v1/appointments/status/' + encodeURIComponent(item.appointmentId);

        return callAmeliaApprovalEndpoint(item, internalPath)
            .catch(function (firstError) {
                return callAmeliaApprovalEndpoint(item, apiPath)
                    .catch(function (secondError) {
                        secondError.firstError = firstError;
                        throw secondError;
                    });
            })
            .then(function (result) {
                return reportNativeResult(
                    item,
                    true,
                    result.endpoint,
                    result.httpStatus,
                    result.responseText,
                    ''
                ).then(function () {
                    return result;
                });
            })
            .catch(function (error) {
                var first = error.firstError || null;
                var responseText = error.responseText || (first && first.responseText) || '';
                var endpoint = error.endpoint || (first && first.endpoint) || '';
                var httpStatus = error.httpStatus || (first && first.httpStatus) || 0;

                return reportNativeResult(
                    item,
                    false,
                    endpoint,
                    httpStatus,
                    responseText,
                    error && error.message ? error.message : 'Unknown error'
                ).then(function () {
                    throw error;
                });
            });
    }

    function runApprovals(approvals) {
        return (approvals || []).reduce(function (chain, item) {
            return chain.then(function () {
                return callAmeliaApproval(item);
            });
        }, Promise.resolve());
    }

    function requestApprovalPreparation(paymentId) {
        var body = new URLSearchParams();
        body.set('action', 'aacps_prepare_payment_approval');
        body.set('nonce', config.workflowNonce);
        body.set('payment_id', String(paymentId || 0));

        return originalFetch(config.ajaxUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'
            },
            body: body.toString()
        }).then(parseJsonResponse);
    }

    function requestQueuedApprovals() {
        var body = new URLSearchParams();
        body.set('action', 'aacps_get_pending_approvals');
        body.set('nonce', config.workflowNonce);

        return originalFetch(config.ajaxUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'
            },
            body: body.toString()
        }).then(parseJsonResponse);
    }

    function approvalsFromResult(result) {
        return result && result.success && result.data && Array.isArray(result.data.approvals)
            ? result.data.approvals
            : [];
    }

    function prepareWithRetry(paymentId, attempt) {
        return requestApprovalPreparation(paymentId).then(function (result) {
            var approvals = approvalsFromResult(result);
            var retry = result && result.success && result.data && result.data.retry;

            if (!approvals.length && retry && attempt < 12) {
                return wait(250).then(function () {
                    return prepareWithRetry(paymentId, attempt + 1);
                });
            }

            return approvals;
        });
    }

    function queuedWithRetry(attempt) {
        return requestQueuedApprovals().then(function (result) {
            var approvals = approvalsFromResult(result);
            if (!approvals.length && attempt < 8) {
                return wait(250).then(function () {
                    return queuedWithRetry(attempt + 1);
                });
            }
            return approvals;
        });
    }

    function processOfficialApprovals(paymentId) {
        if (!config.useOfficialApprovalWorkflow || !originalFetch || !config.ajaxUrl || !config.workflowNonce) {
            return Promise.resolve(false);
        }

        if (workflowPromise) {
            return workflowPromise;
        }

        var approvalRequest = paymentId
            ? prepareWithRetry(paymentId, 0)
            : queuedWithRetry(0);

        workflowPromise = approvalRequest
            .then(function (approvals) {
                if (!approvals.length) {
                    return false;
                }
                return runApprovals(approvals).then(function () {
                    return true;
                });
            })
            .catch(function (error) {
                if (window.console && console.error) {
                    console.error('AACPS native Amelia approval failed:', error);
                }
                return false;
            })
            .then(function (success) {
                workflowPromise = null;
                return success;
            });

        return workflowPromise;
    }

    function afterSuccessfulWrite(isPayment, paymentId) {
        if (isPayment) {
            processOfficialApprovals(paymentId).then(function (success) {
                queueReload(success ? 500 : 1200);
            });
            return;
        }
        queueReload(700);
    }

    if (window.fetch) {
        window.fetch = function (input, init) {
            var method = init && init.method ? init.method : (input && input.method ? input.method : 'GET');
            var url = typeof input === 'string' ? input : (input && input.url ? input.url : '');
            var body = init && init.body ? init.body : '';
            var headers = init && init.headers ? init.headers : (input && input.headers ? input.headers : null);
            var paymentWrite = looksLikePaymentWrite(method, url, body);
            var syncWrite = looksLikeSyncWrite(method, url, body);
            var paymentId = paymentWrite ? extractPaymentId(url, body) : 0;

            captureAmeliaContext(url, body, headers);

            return originalFetch.apply(window, arguments).then(function (response) {
                if (syncWrite && response && response.ok) {
                    afterSuccessfulWrite(paymentWrite, paymentId);
                }
                return response;
            });
        };
    }

    if (window.XMLHttpRequest) {
        var originalOpen = XMLHttpRequest.prototype.open;
        var originalSend = XMLHttpRequest.prototype.send;
        var originalSetRequestHeader = XMLHttpRequest.prototype.setRequestHeader;

        XMLHttpRequest.prototype.open = function (method, url) {
            this._aacpsMethod = method;
            this._aacpsUrl = url;
            this._aacpsHeaders = {};
            captureAmeliaContext(url, '', null);
            return originalOpen.apply(this, arguments);
        };

        XMLHttpRequest.prototype.setRequestHeader = function (name, value) {
            this._aacpsHeaders = this._aacpsHeaders || {};
            this._aacpsHeaders[name] = value;
            captureAmeliaContext('', '', this._aacpsHeaders);
            return originalSetRequestHeader.apply(this, arguments);
        };

        XMLHttpRequest.prototype.send = function (body) {
            var xhr = this;
            var paymentWrite = looksLikePaymentWrite(xhr._aacpsMethod, xhr._aacpsUrl, body);
            var syncWrite = looksLikeSyncWrite(xhr._aacpsMethod, xhr._aacpsUrl, body);
            var paymentId = paymentWrite ? extractPaymentId(xhr._aacpsUrl, body) : 0;

            captureAmeliaContext(xhr._aacpsUrl, body, xhr._aacpsHeaders || null);

            if (syncWrite) {
                xhr.addEventListener('load', function () {
                    if (xhr.status >= 200 && xhr.status < 400) {
                        afterSuccessfulWrite(paymentWrite, paymentId);
                    }
                }, { once: true });
            }

            return originalSend.apply(this, arguments);
        };
    }
}());

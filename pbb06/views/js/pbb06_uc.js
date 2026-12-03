/**
 * pbb06 - CyberSource Unified Checkout on the PrestaShop 1.7 payment step.
 *
 * Flow: customer selects the option, ticks the terms and clicks "Place order"
 *   -> PrestaShop submits #pbb06-uc-form (intercepted here)
 *   -> POST session controller -> capture context JWT + client library URL
 *   -> load library (SRI) -> VAS.UnifiedCheckout(jwt) -> createCheckout({autoProcessing})
 *   -> checkout.mount('#pbb06-uc-buttons') resolves with the result
 *   -> server processing with 3-D Secure only: POST authsetup controller -> hidden device data
 *      iframe -> POST result controller -> if the card bank asks: challenge (OTP) iframe
 *   -> POST result controller -> redirect to order confirmation
 *
 * No credentials ever reach the browser.
 */
(function () {
    'use strict';

    var FORM_ID = 'pbb06-uc-form';
    var CANCEL_REASONS = ['COMPLETE_TRANSACTION_CANCELED', 'COMPLETE_TRANSACTION_CANCELLED'];
    var DEVICE_DATA_TIMEOUT = 10000; // CyberSource: collection can take up to 10 seconds
    var CHALLENGE_TIMEOUT = 600000;
    var CHALLENGE_DONE = 'pbb06-challenge-done'; // sent by challenge_return.php
    var RESULT_ATTEMPTS = 3;
    var FRAME_SANDBOX = 'allow-forms allow-scripts allow-same-origin allow-pointer-lock allow-popups';
    var FRAME_ALLOW = 'payment *; publickey-credentials-get *; publickey-credentials-create *';
    var busy = false;
    var libraryPromise = null;
    var unsentResult = null; // paid by Unified Checkout, but our server has not answered yet

    function getForm() {
        return document.getElementById(FORM_ID);
    }

    function setStatus(form, text, type) {
        var el = form.querySelector('.pbb06-uc-status');
        if (!el) {
            return;
        }
        el.className = 'pbb06-uc-status alert alert-' + (type || 'info');
        el.textContent = text || '';
        el.style.display = text ? '' : 'none';
    }

    function showRetry(form, show) {
        var btn = form.querySelector('.pbb06-uc-retry');
        if (btn) {
            btn.style.display = show ? '' : 'none';
        }
    }

    function confirmButtons() {
        return document.querySelectorAll('#payment-confirmation button, #payment-confirmation [type="submit"]');
    }

    function setConfirmEnabled(enabled) {
        var buttons = confirmButtons();
        for (var i = 0; i < buttons.length; i++) {
            buttons[i].disabled = !enabled;
            if (enabled) {
                buttons[i].classList.remove('disabled');
            }
        }
    }

    function post(url, data) {
        var body = Object.keys(data).map(function (k) {
            return encodeURIComponent(k) + '=' + encodeURIComponent(data[k]);
        }).join('&');
        return fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
                'X-Requested-With': 'XMLHttpRequest',
                'Accept': 'application/json'
            },
            body: body
        }).then(function (response) {
            return response.json().catch(function () {
                return { ok: false };
            });
        });
    }

    function loadLibrary(src, integrity) {
        if (window.VAS && typeof window.VAS.UnifiedCheckout === 'function') {
            return Promise.resolve();
        }
        if (libraryPromise) {
            return libraryPromise;
        }
        libraryPromise = new Promise(function (resolve, reject) {
            var script = document.createElement('script');
            script.src = src;
            if (integrity) {
                script.integrity = integrity;
                script.crossOrigin = 'anonymous';
            }
            script.onload = function () { resolve(); };
            script.onerror = function () {
                libraryPromise = null;
                reject(new Error('Unified Checkout library failed to load'));
            };
            document.head.appendChild(script);
        });
        return libraryPromise;
    }

    function fail(form, message, canRetry) {
        busy = false;
        setStatus(form, message, 'danger');
        showRetry(form, canRetry !== false);
        setConfirmEnabled(true);
    }

    function serverError(message, retry) {
        var e = new Error(message || '');
        e.pbb06Server = true;
        e.retry = retry;
        return e;
    }

    /* ---------- 3-D Secure ---------- */

    /** POSTs a JWT into an iframe. */
    function postToFrame(frame, url, jwt) {
        var form = document.createElement('form');
        form.method = 'POST';
        form.action = url;
        form.target = frame.name;
        form.style.display = 'none';
        var input = document.createElement('input');
        input.type = 'hidden';
        input.name = 'JWT';
        input.value = jwt;
        form.appendChild(input);
        document.body.appendChild(form);
        form.submit();
        document.body.removeChild(form);
    }

    function createFrame(name, width, height) {
        var frame = document.createElement('iframe');
        frame.name = name;
        frame.setAttribute('sandbox', FRAME_SANDBOX);
        frame.setAttribute('allow', FRAME_ALLOW);
        frame.width = width;
        frame.height = height;
        return frame;
    }

    function remove(el) {
        if (el && el.parentNode) {
            el.parentNode.removeChild(el);
        }
    }

    /** Hidden iframe of the card bank. Always resolves: after the answer, or after 10 seconds. */
    function collectDeviceData(setup) {
        return new Promise(function (resolve) {
            var origin = new URL(setup.url).origin;
            var frame = createFrame('pbb06DeviceData', 10, 10);
            frame.style.display = 'none';
            var timer;
            function done() {
                clearTimeout(timer);
                window.removeEventListener('message', onMessage);
                remove(frame);
                resolve();
            }
            function onMessage(event) {
                if (event.origin !== origin) {
                    return;
                }
                var message = event.data;
                if (typeof message === 'string') {
                    try {
                        message = JSON.parse(message);
                    } catch (e) {
                        return;
                    }
                }
                if (message && message.MessageType === 'profile.completed') {
                    done();
                }
            }
            window.addEventListener('message', onMessage);
            timer = setTimeout(done, DEVICE_DATA_TIMEOUT);
            document.body.appendChild(frame);
            postToFrame(frame, setup.url, setup.jwt);
        });
    }

    function browserData() {
        var width = window.innerWidth;
        var height = window.innerHeight;
        var java = false;
        try {
            java = !!(navigator.javaEnabled && navigator.javaEnabled());
        } catch (e) {
            java = false;
        }
        return {
            window_size: width >= 540 && height >= 680 ? '03' : (width >= 410 ? '02' : '01'),
            language: String(navigator.language || '').substring(0, 8),
            color_depth: window.screen.colorDepth,
            screen_height: window.screen.height,
            screen_width: window.screen.width,
            time_difference: new Date().getTimezoneOffset(),
            java: java ? '1' : '0'
        };
    }

    /** Card bank window (OTP). Rejects when the customer cancels. The result is checked by the server. */
    function showChallenge(form, challenge) {
        return new Promise(function (resolve, reject) {
            var overlay = document.createElement('div');
            overlay.className = 'pbb06-3ds';
            overlay.setAttribute('role', 'dialog');
            overlay.setAttribute('aria-modal', 'true');
            overlay.setAttribute('aria-label', form.dataset.msgChallenge);
            var box = document.createElement('div');
            box.className = 'pbb06-3ds-box';
            var bar = document.createElement('div');
            bar.className = 'pbb06-3ds-bar';
            var text = document.createElement('span');
            text.textContent = form.dataset.msgChallenge;
            var cancel = document.createElement('button');
            cancel.type = 'button';
            cancel.className = 'btn btn-link';
            cancel.textContent = form.dataset.msgCancel;
            var frame = createFrame(
                'pbb06Challenge',
                challenge.width || Math.max(250, window.innerWidth - 16),
                challenge.height || Math.max(400, window.innerHeight - 80)
            );
            var timer;
            function close() {
                clearTimeout(timer);
                window.removeEventListener('message', onMessage);
                remove(overlay);
            }
            function onMessage(event) {
                if (event.origin === window.location.origin && event.data === CHALLENGE_DONE) {
                    close();
                    resolve();
                }
            }
            cancel.onclick = function () {
                close();
                var e = new Error('3DS cancelled');
                e.pbb06Cancelled = true;
                reject(e);
            };
            window.addEventListener('message', onMessage);
            timer = setTimeout(function () {
                close();
                resolve(); // the server finds out that it was not completed
            }, CHALLENGE_TIMEOUT);
            bar.appendChild(text);
            bar.appendChild(cancel);
            box.appendChild(bar);
            box.appendChild(frame);
            overlay.appendChild(box);
            document.body.appendChild(overlay);
            postToFrame(frame, challenge.url, challenge.jwt);
        });
    }

    function payWith3ds(form, result) {
        var data = form.dataset;
        function submit(extra) {
            var fields = { ajax: 1, token: data.token, result: result };
            Object.keys(extra).forEach(function (key) {
                fields[key] = extra[key];
            });
            return post(data.resultUrl, fields);
        }
        setStatus(form, data.msgVerifying, 'info');
        return post(data.authsetupUrl, { ajax: 1, token: data.token, result: result })
            .then(function (setup) {
                if (!setup || !setup.ok) {
                    throw serverError(setup && setup.message, true);
                }
                return collectDeviceData(setup).then(function () {
                    var extra = browserData();
                    extra.reference_id = setup.referenceId;
                    return submit(extra);
                });
            })
            .then(function (response) {
                if (!response || !response.challenge) {
                    return response;
                }
                setStatus(form, data.msgChallenge, 'info');
                return showChallenge(form, response.challenge).then(function () {
                    setStatus(form, data.msgProcessing, 'info');
                    return submit({ step: 'challenge_done' });
                });
            });
    }

    /** A lost answer must never lead to a second payment: send the same result again. */
    function submitResult(form, result, attempt) {
        var data = form.dataset;
        unsentResult = result;
        return post(data.resultUrl, { ajax: 1, token: data.token, result: result })
            .catch(function () {
                return null;
            })
            .then(function (response) {
                if (response && (response.redirect || response.message)) {
                    unsentResult = null;
                    return response;
                }
                if (attempt >= RESULT_ATTEMPTS) {
                    return { ok: false, retry: true, message: data.msgUnconfirmed };
                }
                return new Promise(function (resolve) {
                    setTimeout(resolve, 2000);
                }).then(function () {
                    return submitResult(form, result, attempt + 1);
                });
            });
    }

    function start(form) {
        if (busy) {
            return;
        }
        busy = true;
        var data = form.dataset;
        var mountEl = form.querySelector('.pbb06-uc-buttons');
        var threeDS = false;
        mountEl.innerHTML = '';
        showRetry(form, false);
        setStatus(form, data.msgLoading, 'info');

        if (unsentResult) {
            setStatus(form, data.msgProcessing, 'info');
            submitResult(form, unsentResult, 1)
                .then(function (response) {
                    if (response.redirect) {
                        window.location.href = response.redirect;
                        return;
                    }
                    fail(form, response.message || data.msgError, response.retry);
                });
            return;
        }

        post(data.sessionUrl, { ajax: 1, token: data.token })
            .then(function (session) {
                if (!session || !session.ok) {
                    throw serverError(session && session.message, true);
                }
                threeDS = !!session.threeDS;
                if (session.redirect) {
                    // An earlier payment turned out to be successful
                    return { pbb06Redirect: session.redirect };
                }
                return loadLibrary(session.clientLibrary, session.clientLibraryIntegrity)
                    .then(function () {
                        if (!window.VAS || typeof window.VAS.UnifiedCheckout !== 'function') {
                            throw new Error('Unified Checkout library not available');
                        }
                        return window.VAS.UnifiedCheckout(session.captureContext);
                    })
                    .then(function (client) {
                        return client.createCheckout({ autoProcessing: !!session.autoProcessing });
                    })
                    .then(function (checkout) {
                        setStatus(form, data.msgChoose, 'info');
                        return checkout.mount('#' + mountEl.id);
                    });
            })
            .then(function (result) {
                if (result && result.pbb06Redirect) {
                    return { redirect: result.pbb06Redirect };
                }
                setStatus(form, data.msgProcessing, 'info');
                mountEl.innerHTML = '';
                result = typeof result === 'string' ? result : JSON.stringify(result);
                if (threeDS) {
                    return payWith3ds(form, result);
                }
                return submitResult(form, result, 1);
            })
            .then(function (response) {
                if (response && response.redirect) {
                    window.location.href = response.redirect;
                    return;
                }
                throw serverError(response && response.message, response ? response.retry : true);
            })
            .catch(function (error) {
                mountEl.innerHTML = '';
                // The UC guide spells this reason both ways (CANCELED / CANCELLED)
                if (error && (error.pbb06Cancelled || (error.name === 'UnifiedCheckoutError'
                    && CANCEL_REASONS.indexOf(error.reason) !== -1))) {
                    fail(form, data.msgCancelled, true);
                } else if (error && error.pbb06Server) {
                    fail(form, error.message || data.msgError, error.retry);
                } else {
                    if (window.console && error) {
                        console.warn('pbb06 Unified Checkout:', error.reason || error.message || error);
                    }
                    fail(form, data.msgError, true);
                }
            });
    }

    function onSubmit(event) {
        var form = event.target;
        if (!form || form.id !== FORM_ID) {
            return;
        }
        event.preventDefault();
        if (event.stopImmediatePropagation) {
            event.stopImmediatePropagation();
        }
        start(form);
        return false;
    }

    function init() {
        var form = getForm();
        if (form && !form.getAttribute('data-pbb06-ready')) {
            form.setAttribute('data-pbb06-ready', '1');
            setStatus(form, form.dataset.msgIntro, 'info');
        }
    }

    // PrestaShop triggers the payment form with jQuery's .submit(), which only runs jQuery
    // handlers; native submits are caught by the capture listener.
    if (window.jQuery) {
        window.jQuery(document).on('submit', '#' + FORM_ID, function (e) {
            onSubmit(e);
            return false;
        });
    }
    document.addEventListener('submit', onSubmit, true);

    document.addEventListener('click', function (e) {
        var target = e.target;
        if (target && target.classList && target.classList.contains('pbb06-uc-retry')) {
            var form = getForm();
            if (form) {
                start(form);
            }
        }
    });

    // The payment step can be re-rendered by PrestaShop's checkout JS.
    if (window.prestashop && typeof window.prestashop.on === 'function') {
        window.prestashop.on('updatedPaymentForm', init);
        window.prestashop.on('changedCheckoutStep', init);
    }
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
}());

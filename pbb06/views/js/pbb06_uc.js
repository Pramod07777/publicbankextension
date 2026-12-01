/**
 * pbb06 - CyberSource Unified Checkout on the PrestaShop 1.7 payment step.
 *
 * Flow: customer selects the option, ticks the terms and clicks "Place order"
 *   -> PrestaShop submits #pbb06-uc-form (intercepted here)
 *   -> POST session controller -> capture context JWT + client library URL
 *   -> load library (SRI) -> VAS.UnifiedCheckout(jwt) -> createCheckout({autoProcessing})
 *   -> checkout.mount('#pbb06-uc-buttons') resolves with the result
 *   -> POST result controller -> redirect to order confirmation
 *
 * No credentials ever reach the browser.
 */
(function () {
    'use strict';

    var FORM_ID = 'pbb06-uc-form';
    var CANCEL_REASONS = ['COMPLETE_TRANSACTION_CANCELED', 'COMPLETE_TRANSACTION_CANCELLED'];
    var busy = false;
    var libraryPromise = null;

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

    function start(form) {
        if (busy) {
            return;
        }
        busy = true;
        var data = form.dataset;
        var mountEl = form.querySelector('.pbb06-uc-buttons');
        mountEl.innerHTML = '';
        showRetry(form, false);
        setStatus(form, data.msgLoading, 'info');

        post(data.sessionUrl, { ajax: 1, token: data.token })
            .then(function (session) {
                if (!session || !session.ok) {
                    throw serverError(session && session.message, true);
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
                setStatus(form, data.msgProcessing, 'info');
                mountEl.innerHTML = '';
                return post(data.resultUrl, {
                    ajax: 1,
                    token: data.token,
                    result: typeof result === 'string' ? result : JSON.stringify(result)
                });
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
                if (error && error.name === 'UnifiedCheckoutError'
                    && CANCEL_REASONS.indexOf(error.reason) !== -1) {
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

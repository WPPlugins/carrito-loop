(() => {
    'use strict';
    const config = window.carritoloopCheckout;
    const phoneSelector = '#billing_phone, #billing-phone, #shipping-phone, input[autocomplete="tel"], input[type="tel"]';
    const emailSelector = '#billing_email, #email, input[autocomplete="email"], input[type="email"]';
    const form = () => document.querySelector('form.checkout, form.wc-block-checkout__form, .wp-block-woocommerce-checkout');
    const value = selector => {
        const root = form();
        if (!root) return '';
        const inputs = Array.from(root.querySelectorAll(selector));
        const field = inputs.find(input => input.getClientRects().length && input.value) ||
            inputs.find(input => input.getClientRects().length);
        return field ? field.value : '';
    };
    const box = document.createElement('input');
    box.type = 'checkbox';
    box.autocomplete = 'off';
    const wrap = document.createElement('div');
    const label = document.createElement('label');
    label.append(box, document.createTextNode(' ' + config.text));
    const status = document.createElement('span');
    status.setAttribute('role', 'status');
    wrap.append(label, status);
    let witness = config.testigo;
    let accepted = '';
    let pending = Promise.resolve();
    let timer;
    let previous = '';
    const pageStart = performance.now();
    let lastStamp = config.lastStamp || 0;

    // Tomar la hora al tocar, antes de esperar el transporte. Las pestañas del
    // mismo checkout comparten el máximo y lo conservan al recargar la página.
    function stampAtTouch() {
        const touch = config.serverTime + Math.floor(performance.now() - pageStart);
        const key = 'carritoloop-last-touch';
        const next = () => {
            let previousStamp = lastStamp;
            try {
                previousStamp = Math.max(previousStamp, Number(localStorage.getItem(key)) || 0);
            } catch { /* El navegador puede restringir el almacenamiento. */ }
            lastStamp = Math.max(touch, previousStamp + 1);
            try {
                localStorage.setItem(key, String(lastStamp));
            } catch { /* Solo memoria. */ }
            return lastStamp;
        };
        return navigator.locks ? navigator.locks.request(key, next) : Promise.resolve(next());
    }

    function send(action = '', number = '', force = false) {
        const phone = value(phoneSelector);
        const rawEmail = value(emailSelector);
        const email = /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(rawEmail) ? rawEmail : '';
        const data = new URLSearchParams({
            nonce: config.nonce, session: config.session, text: config.text, version: config.version,
            email, phone: action ? number : (box.checked && accepted === phone ? phone : ''),
            hasPhone: phone.trim() ? '1' : '0', actionType: action
        });
        if (action === 'otorgado') data.set('testigo', witness);
        if (!action && !email && !phone) return;
        if (!action && !force && previous === data.toString()) return;
        previous = data.toString();
        const stamp = action ? stampAtTouch() : null;
        pending = pending.then(async () => {
            if (stamp) data.set('stamp', String(await stamp));
            const response = await fetch(config.url, {method: 'POST', credentials: 'same-origin',
                body: data, keepalive: true});
            if (!response.ok) throw new Error();
            const result = await response.json();
            if (!result.success) throw new Error();
            if (result.data && result.data.testigo) witness = result.data.testigo;
            if (action) status.textContent = '';
        }).catch(() => {
            previous = '';
            if (action) {
                status.textContent = config.error;
                if (action === 'otorgado' && accepted === number) {
                    box.checked = false;
                    accepted = '';
                }
            }
        });
    }

    function sync() {
        const root = form();
        if (!root) return;
        if (!root.contains(wrap)) {
            const anchor = root.querySelector('#payment, .wc-block-checkout__actions, .wc-block-components-checkout-place-order-button');
            if (anchor) anchor.before(wrap);
            else root.append(wrap);
        }
        const phone = value(phoneSelector);
        if (accepted && phone !== accepted && root.querySelector(phoneSelector)) {
            const old = accepted;
            accepted = '';
            box.checked = false;
            send('revocado', old);
        }
        box.disabled = !/^[+()\d.\s-]{5,100}$/.test(phone) || phone.replace(/\D/g, '').length < 6;
    }

    box.addEventListener('change', event => {
        if (!event.isTrusted) return;
        const number = box.checked ? value(phoneSelector) : accepted;
        accepted = box.checked ? number : '';
        send(box.checked ? 'otorgado' : 'revocado', number);
    });
    function debounce(force = false) {
        clearTimeout(timer);
        timer = setTimeout(() => send('', '', force), 650);
    }
    document.addEventListener('input', event => {
        if (event.target.matches(phoneSelector + ', ' + emailSelector)) {
            sync();
            debounce();
        }
    });
    window.addEventListener('pagehide', () => { clearTimeout(timer); send(); });
    new MutationObserver(sync).observe(document.body, {childList: true, subtree: true});
    if (window.jQuery) window.jQuery(document.body).on('updated_checkout', () => debounce(true));
    if (window.wp && wp.data && window.wc && wc.wcBlocksData) {
        const store = wc.wcBlocksData.CART_STORE_KEY;
        if (store) {
            let lastCart = '';
            wp.data.subscribe(() => {
                const selectors = wp.data.select(store);
                if (!selectors || !selectors.getCartData) return;
                const cart = selectors.getCartData();
                if (!cart) return;
                const key = JSON.stringify([cart.items, cart.totals]);
                if (key !== lastCart) { lastCart = key; debounce(true); }
            }, store);
        }
    }
    sync();
    debounce();
})();

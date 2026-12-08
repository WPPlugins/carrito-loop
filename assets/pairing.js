// Handoff values stay in the fragment until this first-party settings script reads them.
(function () {
    'use strict';
    const fields = new URLSearchParams(location.hash.slice(1));
    const has = name => fields.has('carritoloop_' + name);
    if (!has('state') && !has('codigo')) return;
    history.replaceState(null, '', location.pathname + location.search);
    function value(name) {
        const all = fields.getAll('carritoloop_' + name);
        return all.length === 1 ? all[0] : '';
    }
    document.addEventListener('DOMContentLoaded', function () {
        const finish = document.getElementById('carritoloop-pair-finish');
        const start = document.getElementById('carritoloop-pair-start');
        if (!start || !finish) return;
        if (has('codigo')) {
            const names = ['codigo', 'reto', 'retorno'];
            if (!names.every(name => /^[A-Za-z0-9_-]{43}$/.test(value(name)))) return;
            names.forEach(name => { finish.elements['carritoloop_' + name].value = value(name); });
            finish.submit();
            return;
        }
        const state = value('state');
        const account = value('cuenta');
        const shop = value('comercio');
        if (!/^[A-Za-z0-9_-]{43}$/.test(state) || !account || account.length > 320 || !shop || shop.length > 1024) return;
        start.elements.carritoloop_state.value = state;
        start.elements.carritoloop_cuenta.value = account;
        start.elements.carritoloop_comercio.value = shop;
        document.getElementById('carritoloop-account').textContent = ' → ' + account + ' (' + shop + ')';
        const button = document.getElementById('carritoloop-pair-button');
        button.textContent = button.dataset.approve;
    });
}());

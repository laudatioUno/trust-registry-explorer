/* UID-Popup (Explorer und Inspect): lädt das HTML-Fragment von uid_info.php in den Dialog #uidDialog. */
(function () {
    'use strict';
    var dlg = document.getElementById('uidDialog');
    var body = document.getElementById('uidDialogBody');
    var cfg = window.UID_CONFIG || {};
    if (!dlg || !body || typeof dlg.showModal !== 'function') { return; }
    var seq = 0;

    function show(uid, env) {
        var mine = ++seq;
        body.textContent = (cfg.i18n && cfg.i18n.loading) || '';
        if (!dlg.open) { dlg.showModal(); }
        var url = (cfg.endpoint || 'uid_info.php') + '?uid=' + encodeURIComponent(uid) + '&env=' + encodeURIComponent(env || '');
        fetch(url, { credentials: 'same-origin' })
            .then(function (r) { return r.text().then(function (t) { return { ok: r.ok, text: t }; }); })
            .then(function (res) {
                if (mine !== seq) { return; }
                // Das Fragment kommt von uid_info.php und ist dort vollständig escaped.
                body.innerHTML = res.text;
            })
            .catch(function () {
                if (mine === seq) { body.textContent = (cfg.i18n && cfg.i18n.error) || ''; }
            });
    }

    document.addEventListener('click', function (e) {
        var t = e.target instanceof Element ? e.target : null;
        if (!t) { return; }
        var btn = t.closest('[data-uid-info]');
        if (btn) {
            e.preventDefault();
            show(btn.getAttribute('data-uid-info') || '', btn.getAttribute('data-uid-env') || '');
            return;
        }
        if (t.closest('[data-uid-close]') || t === dlg) { dlg.close(); }
    });
}());

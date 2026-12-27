/* Suche in Alltagssprache: Satz an ai_search.php, bei Erfolg zur gelieferten Explorer-URL wechseln. */
(function () {
    'use strict';
    var form = document.getElementById('aiSearchForm');
    var msg = document.getElementById('aiSearchMsg');
    var cfg = window.AI_SEARCH_CONFIG || {};
    var t = cfg.i18n || {};
    if (!form || !msg) { return; }

    function say(text, isError) {
        msg.textContent = text || '';
        msg.className = 'ai-search-msg' + (isError ? ' is-error' : '');
    }

    form.addEventListener('submit', function (e) {
        e.preventDefault();
        var text = (form.elements.text.value || '').trim();
        if (text === '') { say(t.text, true); return; }
        var body = new URLSearchParams();
        body.set('text', text);
        body.set('env', form.elements.env.value);
        body.set('api', form.elements.api.value);
        var btn = form.querySelector('button');
        btn.disabled = true;
        say(t.working, false);
        fetch(cfg.endpoint || 'ai_search.php', { method: 'POST', body: body, credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
            .then(function (r) { return r.json(); })
            .then(function (res) {
                if (res && res.ok && typeof res.url === 'string' && res.url.indexOf('index.php?') === 0) {
                    window.location.href = res.url;
                    return;
                }
                var key = res && res.error;
                var detail = res && typeof res.detail === 'string' && res.detail !== '' ? ' (' + res.detail + ')' : '';
                say((t[key] || t.failed) + detail, true);
                btn.disabled = false;
            })
            .catch(function () { say(t.failed, true); btn.disabled = false; });
    });
}());

/* Acesso remoto pelo chamado: pede, espera a pessoa aceitar e abre o RustDesk sozinho.
   Quadro no canto da tela, para continuar respondendo o chamado enquanto espera. */
(function () {
    'use strict';
    var open = document.getElementById('ac-remote-open');
    if (!open) { return; }
    var url = open.dataset.url, ticket = open.dataset.ticket, KEY = 'ac-remote-' + ticket;
    var box = null, timer = 0, cur = null, turn = 0;

    function el(tag, cls, text) {
        var n = document.createElement(tag);
        if (cls) { n.className = cls; }
        if (text) { n.textContent = text; }
        return n;
    }
    function icon(name) { return el('i', 'ti ti-' + name); }
    function button(cls, ico, text, fn) {
        var b = el('button', 'ac-btn ' + cls);
        b.type = 'button';
        b.append(icon(ico), ' ' + text);
        b.addEventListener('click', fn);
        return b;
    }
    function save() { try { if (cur) { sessionStorage.setItem(KEY, JSON.stringify(cur)); } else { sessionStorage.removeItem(KEY); } } catch (e) { /* sem armazenamento */ } }
    function api(fields, query) {
        var opt = { credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' }, cache: 'no-store' };
        if (fields) {
            var body = new FormData(), meta = document.querySelector('meta[property="glpi:csrf_token"]');
            Object.keys(fields).forEach(function (k) { body.append(k, fields[k]); });
            opt.method = 'POST'; opt.body = body; opt.headers['X-Glpi-Csrf-Token'] = meta ? meta.content : '';
        }
        return fetch(url + (query || ''), opt).then(function (r) { return r.json(); }).catch(function () { return { ok: false, offline: true, error: 'Sem comunicação com o GLPI. Tente de novo.' }; });
    }
    function close() {
        turn++; clearTimeout(timer); timer = 0; cur = null; save();
        if (box) { box.remove(); box = null; }
        open.disabled = false;
    }
    /* tom, icone, titulo, texto, botoes, conteudo extra */
    function show(tone, ico, title, text, buttons, extra) {
        if (!box) { box = el('div', 'ac-remote'); box.setAttribute('role', 'dialog'); box.setAttribute('aria-label', 'Acesso remoto'); document.body.appendChild(box); }
        box.className = 'ac-remote is-' + tone;
        var head = el('div', 'ac-remote-head'), mark = el('span', 'ac-remote-ico'), txt = el('div', 'ac-remote-txt');
        mark.appendChild(ico ? icon(ico) : el('span', 'spinner-border spinner-border-sm'));
        txt.setAttribute('aria-live', 'polite');
        txt.append(el('b', '', title), el('p', '', text || ''));
        head.append(mark, txt);
        if (tone !== 'wait') {
            var x = el('button', 'ac-remote-x'); x.type = 'button'; x.title = 'Fechar'; x.appendChild(icon('x')); x.addEventListener('click', close);
            head.appendChild(x);
        }
        box.replaceChildren(head);
        if (extra) { box.appendChild(extra); }
        if (buttons && buttons.length) { var foot = el('div', 'ac-remote-foot'); buttons.forEach(function (b) { foot.appendChild(b); }); box.appendChild(foot); }
    }
    function fail(msg, again) {
        clearTimeout(timer);
        show('bad', 'alert-circle', 'Acesso não liberado', msg, [again ? button('is-primary', 'refresh', 'Pedir de novo', again) : button('', 'arrow-left', 'Escolher computador', function () { pick(); })]);
    }
    function askTi(pc, act, msg) {
        var form = el('form', 'ac-remote-ti'), input = el('input');
        input.type = 'password'; input.autocomplete = 'off'; input.placeholder = 'Senha do T.I.'; input.setAttribute('aria-label', 'Senha do T.I.');
        var go = el('button', 'ac-btn is-primary', 'Continuar');
        form.append(input, go);
        form.addEventListener('submit', function (e) { e.preventDefault(); if (input.value) { act(input.value); } });
        show('ask', 'lock', pc.host + ' é protegido', msg, null, form);
        input.focus();
    }

    // ---- escolher o computador
    function row(pc) {
        var b = el('button', 'ac-remote-pc' + (pc.online ? '' : ' is-off'));
        b.type = 'button'; b.disabled = !pc.online;
        var t = el('span');
        t.append(el('b', '', pc.person || pc.host), el('small', '', [pc.person ? pc.host : '', pc.note, pc.online ? '' : 'Desligado'].filter(Boolean).join(' · ')));
        b.append(el('i', 'ac-remote-dot'), t);
        if (pc.protected) { b.appendChild(icon('lock')); }
        b.addEventListener('click', function () { request(pc); });
        return b;
    }
    function norm(s) { return s.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase(); }
    function list(d) {
        var wrap = el('div', 'ac-remote-list'), mine = el('div'), found = el('div'), q = el('input');
        d.mine.forEach(function (pc) { mine.appendChild(row(pc)); });
        q.type = 'search'; q.placeholder = 'Outro computador: nome da pessoa ou da máquina'; q.setAttribute('aria-label', 'Procurar outro computador');
        q.addEventListener('input', function () {
            var v = norm(q.value.trim());
            found.replaceChildren();
            if (v.length < 2) { return; }
            var hit = d.others.filter(function (pc) { return norm(pc.person + ' ' + pc.host).indexOf(v) >= 0; }).slice(0, 8);
            hit.forEach(function (pc) { found.appendChild(row(pc)); });
            if (!hit.length) { found.appendChild(el('p', 'ac-remote-none', 'Nenhum computador encontrado.')); }
        });
        wrap.append(mine, q, found);
        var on = d.mine.some(function (pc) { return pc.online; });
        show('pick', 'screen-share', 'Acesso remoto', d.mine.length ? (on ? 'Escolha o computador:' : 'O computador de ' + (d.person || 'quem abriu') + ' está desligado ou sem internet.') : 'Não achei o computador de ' + (d.person || 'quem abriu') + '. Procure pelo nome:', null, wrap);
        if (!on) { q.focus(); }
    }
    function pick(auto) {
        var my = ++turn;
        show('load', '', 'Acesso remoto', 'Procurando o computador…');
        api(null, '?id=' + ticket).then(function (r) {
            if (my !== turn) { return; }
            if (!r.ok) { fail(r.error); return; }
            var pc = auto && r.remote.mine.filter(function (p) { return p.id === r.remote.auto; })[0];
            if (pc) { request(pc); } else { list(r.remote); }
        });
    }

    // ---- pedir, esperar e abrir
    function request(pc, password) {
        var my = ++turn;
        clearTimeout(timer);
        show('load', '', 'Pedindo acesso…', pc.host);
        var again = function () { request(pc); };
        api({ do: 'request', client: pc.id, ti_password: password || '' }).then(function (r) {
            if (my !== turn) { return; }
            if (!r.ok) {
                if (r.password_required) { askTi(pc, function (p) { request(pc, p); }, r.error); } else { fail(r.error, r.offline ? again : null); }
                return;
            }
            cur = { pc: pc, seq: r.remote.seq, at: Date.now(), done: false };
            save();
            follow(r.remote);
        });
    }
    function waiting(s) {
        var who = cur.pc.person || 'o usuário';
        show('wait', '', s.consent ? 'Aguardando ' + who + ' aceitar' : 'Aguardando o computador liberar',
            (s.consent ? 'O pedido aparece na tela de ' + cur.pc.host + ' em até 30 segundos.' : cur.pc.host + ' não pede autorização: libera em até 30 segundos.') + ' O RustDesk abre sozinho.',
            [button('', 'x', 'Cancelar pedido', cancel)]);
    }
    function poll() {
        var my = turn;
        api(null, '?client=' + cur.pc.id).then(function (r) {
            if (my !== turn || !cur) { return; }
            if (!r.ok) { if (r.offline) { timer = setTimeout(poll, 4000); } else { cur = null; save(); fail(r.error); } return; }
            follow(r.remote);
        });
    }
    function follow(s) {
        if (s.seq === cur.seq && s.mine_request && s.status === 'pending') {
            if (!box || !box.classList.contains('is-wait')) { waiting(s); }
            timer = setTimeout(poll, 2000);
            return;
        }
        if (s.seq === cur.seq && s.mine_request && s.status === 'accepted') {
            if (cur.done) { connected(); } else { connect(); }
            return;
        }
        var pc = cur.pc, was = cur.done;
        cur = null; save();
        if (was) { close(); return; }
        fail(s.message || 'O pedido foi encerrado.', function () { request(pc); });
    }
    function connect(password) {
        var my = ++turn;
        show('load', '', 'Acesso liberado', 'Abrindo o RustDesk…');
        api({ do: 'connect', client: cur.pc.id, ti_password: password || '' }).then(function (r) {
            if (my !== turn || !cur) { return; }
            if (!r.ok) {
                if (r.password_required) { askTi(cur.pc, connect, r.error); } else { fail(r.error, function () { if (cur) { connect(); } }); }
                return;
            }
            cur.done = true; save();
            window.location.href = r.remote.connect_url;
            connected();
        });
    }
    function connected() {
        show('ok', 'circle-check', 'Acesso liberado', 'O RustDesk abre com a tela de ' + cur.pc.host + '. Se o navegador perguntar, marque para sempre permitir.',
            [button('', 'external-link', 'Abrir de novo', function () { connect(); }), button('is-danger-soft', 'plug-connected-x', 'Encerrar acesso', cancel)]);
    }
    function cancel() {
        var id = cur ? cur.pc.id : 0;
        turn++; clearTimeout(timer);
        show('load', '', 'Encerrando…', '');
        api({ do: 'close', client: id }).then(function (r) { if (r.ok) { close(); } else { fail(r.error, cancel); } });
    }

    open.addEventListener('click', function () { if (cur) { if (cur.done) { connected(); } else { poll(); } } else { pick(true); } });
    // A tela recarrega ao responder o chamado: continua de onde estava
    try { cur = JSON.parse(sessionStorage.getItem(KEY) || 'null'); } catch (e) { cur = null; }
    if (cur && Date.now() - cur.at > 4 * 3600 * 1000) { cur = null; save(); }
    if (cur) { poll(); }
})();

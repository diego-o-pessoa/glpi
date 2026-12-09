/*
 * Central de Atendimento (programa Ativa Atendimento): lista com filtros na
 * lateral (Chamados e Meus chamados), status, atendente, ordem e busca. O
 * chamado abre dentro da janela (iframe com a tela ticket.view.php).
 */
(function () {
    'use strict';
    var D = window.AC_DESK || { rows: [], urls: {} };
    var rows = D.rows || [];
    var state = { f: 'all:open', st: '', tech: '', sort: 'new', q: '' };
    try { var saved = JSON.parse(localStorage.getItem('ac-desk') || 'null'); if (saved) { state.f = saved.f || state.f; state.sort = saved.sort || 'new'; } } catch (e) {}

    var $ = function (id) { return document.getElementById(id); };
    var tbody = $('ad-rows'), empty = $('ad-empty'), title = $('ad-title'), foot = $('ad-foot');
    var listView = $('ad-list'), frameView = $('ad-frame-view'), frame = $('ad-frame'), frameTitle = $('ad-frame-title');

    function esc(s) { return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }

    /* Filtro da lateral: "all:..." = todos os chamados, "me:..." = meus. */
    function inFilter(r, f) {
        var p = f.split(':'), scope = p[0], k = p[1], v = p.slice(2).join(':');
        if (scope === 'me') {
            if (k === 'watch') { return r.watching && r.open; }
            if (!r.mine) { return false; }
        }
        switch (k) {
            case 'all': return true;
            case 'new': return r.sit === 'waiting_tech';
            case 'open': return r.open;
            case 'wuser': return r.open && r.st === 'waiting_user';
            case 'done': return !r.open;
            case 'late': return r.open && r.sla_key === 'late';
            case 'soon': return r.open && r.sla_key === 'soon';
            case 'prio': return r.open && String(r.prio) === v;
            case 'cat': return r.open && r.cat === v;
        }
        return true;
    }

    function matches(r) {
        if (!inFilter(r, state.f)) { return false; }
        if (state.st && r.st !== state.st) { return false; }
        if (state.tech && (r.techs || '').split(', ').indexOf(state.tech) === -1) { return false; }
        if (state.q) {
            var hay = ('#' + r.id + ' ' + r.id + ' ' + r.name + ' ' + r.requester + ' ' + r.techs + ' ' + r.category + ' ' + r.module).toLowerCase();
            if (hay.indexOf(state.q) === -1) { return false; }
        }
        return true;
    }

    var slaRank = { late: 0, soon: 1, ok: 2, '': 3 };
    function sorter(a, b) {
        if (state.sort === 'old') { return a.ts - b.ts; }
        if (state.sort === 'prio') { return (b.prio - a.prio) || (b.ts - a.ts); }
        if (state.sort === 'sla') { return ((slaRank[a.sla_key] || 3) - (slaRank[b.sla_key] || 3)) || (a.ts - b.ts); }
        return b.ts - a.ts;
    }

    function row(r) {
        var date = (r.date || '').split(' ');
        return '<tr data-id="' + r.id + '" class="' + (r.open && r.sla_key ? 'is-' + r.sla_key : '') + '">' +
            '<td class="ad-id">#' + r.id + '</td>' +
            '<td class="ad-name">' + esc(r.name) + (r.module ? '<small>' + esc(r.module) + '</small>' : '') + '</td>' +
            '<td><span class="ad-st is-' + esc(r.st_tone) + '">' + esc(r.st_label) + '</span></td>' +
            '<td>' + (esc(r.requester) || '<span class="ad-mut">—</span>') + '</td>' +
            '<td class="ad-mut">' + esc(r.category) + '</td>' +
            '<td class="ad-nowrap" title="' + esc(r.age) + '">' + esc(date[0] || '') + '<br><span class="ad-mut">' + esc(date[1] || '') + '</span></td>' +
            '<td>' + esc(r.sit_label) + '</td>' +
            '<td>' + (r.sla ? '<span class="ad-pill is-' + esc(r.sla.tone) + '">' + esc(r.sla.label) + '</span>' : '<span class="ad-mut">—</span>') + '</td>' +
            '<td><span class="ad-prio"><i class="ad-dot is-p' + r.prio + '"></i>' + esc(r.prio_label) + '</span></td>' +
            '<td>' + (esc(r.techs) || '<span class="ad-mut">Não definido</span>') + '</td></tr>';
    }

    function counts() {
        document.querySelectorAll('.ad-it[data-f]').forEach(function (b) {
            var f = b.getAttribute('data-f'), n = 0;
            if (/:(done|all)$/.test(f)) { b.querySelector('b').textContent = ''; }
            rows.forEach(function (r) { if (inFilter(r, f)) { n++; } });
            var badge = b.querySelector('b');
            badge.textContent = (/:(done)$/.test(f) || n === 0) ? '' : n;
            badge.classList.toggle('is-red', /:late$/.test(f) && n > 0);
        });
    }

    function techs() {
        var sel = $('ad-tech'), seen = {}, list = [];
        rows.forEach(function (r) { (r.techs || '').split(', ').forEach(function (t) { if (t && !seen[t]) { seen[t] = 1; list.push(t); } }); });
        list.sort(function (a, b) { return a.localeCompare(b); });
        sel.innerHTML = '<option value="">Atendente: Todos</option>' + list.map(function (t) { return '<option' + (t === state.tech ? ' selected' : '') + '>' + esc(t) + '</option>'; }).join('');
    }

    function render() {
        var list = rows.filter(matches).sort(sorter);
        tbody.innerHTML = list.map(row).join('');
        tbody.parentNode.hidden = list.length === 0;
        empty.hidden = list.length > 0;
        var on = document.querySelector('.ad-it[data-f="' + state.f.replace(/"/g, '') + '"]');
        document.querySelectorAll('.ad-it').forEach(function (b) { b.classList.toggle('is-on', b === on); });
        title.textContent = on ? on.getAttribute('data-t') : 'Chamados';
        document.querySelectorAll('.ad-chip').forEach(function (c) { c.classList.toggle('is-on', c.getAttribute('data-st') === state.st); });
        foot.textContent = list.length + (list.length === 1 ? ' chamado' : ' chamados') + ' · faixa à esquerda = SLA (verde no prazo, amarelo vence logo, vermelho estourou). Finalizados: os 200 mais recentes.';
        if (!frameView.hidden) { return; }
        document.title = title.textContent + ' – Ativa Atendimento';
        try { localStorage.setItem('ac-desk', JSON.stringify({ f: state.f, sort: state.sort })); } catch (e) {}
    }

    /* Abre um chamado (ou outra tela) dentro da janela. */
    function open(url, label, hash) {
        frame.src = url;
        frameTitle.textContent = label;
        listView.hidden = true;
        frameView.hidden = false;
        document.title = label + ' – Ativa Atendimento';
        if (hash) { history.replaceState(null, '', '#' + hash); }
    }
    function openTicket(id) {
        var r = rows.filter(function (x) { return String(x.id) === String(id); })[0];
        open(D.urls.ticket + id, '#' + id + (r ? ' · ' + r.name : ''), 't=' + id);
    }
    function back() {
        frameView.hidden = true;
        listView.hidden = false;
        frame.src = 'about:blank';
        history.replaceState(null, '', location.pathname + location.search);
        refresh();
    }

    var last = Date.now();
    function stamp() { $('ad-sync').textContent = 'Atualizado às ' + new Date(last).toLocaleTimeString('pt-BR', { hour: '2-digit', minute: '2-digit' }); }
    function refresh() {
        return fetch(D.urls.json, { credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } })
            .then(function (r) { if (!r.ok) { throw new Error(r.status); } return r.json(); })
            .then(function (data) { rows = data || []; last = Date.now(); stamp(); counts(); techs(); render(); })
            .catch(function () { $('ad-sync').textContent = 'Sem conexão com o GLPI'; });
    }

    tbody.addEventListener('click', function (e) {
        var tr = e.target.closest('tr[data-id]');
        if (tr) { openTicket(tr.getAttribute('data-id')); }
    });
    document.querySelectorAll('.ad-it[data-f]').forEach(function (b) {
        b.addEventListener('click', function () { state.f = b.getAttribute('data-f'); if (!frameView.hidden) { back(); } render(); });
    });
    document.querySelectorAll('[data-open]').forEach(function (b) {
        b.addEventListener('click', function () { open(b.getAttribute('data-open'), b.getAttribute('data-title') || '', ''); });
    });
    document.querySelectorAll('.ad-grp[data-grp]').forEach(function (g) {
        var body = document.querySelector('[data-grp-body="' + g.getAttribute('data-grp') + '"]');
        g.addEventListener('click', function () { g.classList.toggle('is-closed'); body.classList.toggle('is-closed'); });
    });
    $('ad-chips').addEventListener('click', function (e) {
        var c = e.target.closest('.ad-chip');
        if (c) { state.st = c.getAttribute('data-st'); render(); }
    });
    $('ad-tech').addEventListener('change', function () { state.tech = this.value; render(); });
    $('ad-sort').value = state.sort;
    $('ad-sort').addEventListener('change', function () { state.sort = this.value; render(); });
    $('ad-q').addEventListener('input', function () {
        state.q = this.value.trim().toLowerCase();
        if (!frameView.hidden) { back(); }
        render();
    });
    $('ad-q').addEventListener('keydown', function (e) {
        // Enter com um numero abre o chamado direto.
        var m = /^#?(\d+)$/.exec(this.value.trim());
        if (e.key === 'Enter' && m) { openTicket(m[1]); }
    });
    $('ad-back').addEventListener('click', back);
    $('ad-frame-reload').addEventListener('click', function () { try { frame.contentWindow.location.reload(); } catch (e) { frame.src = frame.src; } });
    $('ad-refresh').addEventListener('click', refresh);
    document.addEventListener('keydown', function (e) {
        if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k') { e.preventDefault(); $('ad-q').focus(); $('ad-q').select(); }
        if (e.key === 'Escape' && !frameView.hidden && document.activeElement === document.body) { back(); }
        if (e.key === 'F5' && frameView.hidden) { e.preventDefault(); refresh(); }
    });
    /* O titulo da janela acompanha a pagina aberta dentro dela. */
    frame.addEventListener('load', function () {
        try { var t = frame.contentDocument.title; if (t && frame.src !== 'about:blank') { document.title = t.replace(/\s*-\s*GLPI.*$/, '') + ' – Ativa Atendimento'; } } catch (e) {}
    });
    /* "desk.php#t=123" abre o chamado (usado pelas notificacoes do programa). */
    window.acDeskOpen = openTicket;
    function fromHash() { var m = /t=(\d+)/.exec(location.hash); if (m) { openTicket(m[1]); } }
    window.addEventListener('hashchange', fromHash);

    counts(); techs(); render(); stamp(); fromHash();
    setInterval(function () { if (!document.hidden) { refresh(); } }, 60000);
})();

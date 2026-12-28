// Importar do TomTicket: conferir, ajustar e trazer um chamado de cada vez.
(function () {
    'use strict';
    var boot = window.ttkBoot, root = document.getElementById('ttk');
    if (!root || !boot) { return; }
    var $ = function (id) { return document.getElementById('ttk-' + id); };
    var rows = [], tab = 'all', openId = '', busy = false, details = {}, askedSame = {};
    var names = {}, team = {};
    boot.people.forEach(function (p) { names[p[0]] = p[1]; });
    boot.team.forEach(function (id) { team[id] = true; });
    var cats = {};
    boot.categories.forEach(function (c) { c.items.forEach(function (i) { cats[i.id] = [c.name, i.name]; }); });

    function esc(s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); }
    function norm(s) { return String(s || '').toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, ''); }
    function csrf() { var t = document.querySelector('meta[property="glpi:csrf_token"]'); return t ? t.content : ''; }
    function call(query, body) {
        var data = null;
        if (body) {
            data = new FormData();
            Object.keys(body).forEach(function (k) { [].concat(body[k]).forEach(function (v) { data.append(Array.isArray(body[k]) ? k + '[]' : k, v); }); });
        }
        return fetch(boot.url + query, { method: body ? 'POST' : 'GET', credentials: 'same-origin', body: data, headers: { 'X-Requested-With': 'XMLHttpRequest', 'X-Glpi-Csrf-Token': csrf() } })
            .then(function (r) { return r.text(); }).then(function (t) {
                var d;
                try { d = JSON.parse(t); } catch (e) { throw new Error('O GLPI não respondeu direito. Atualize a página e tente de novo.'); }
                if (!d.ok) { throw new Error(d.error || 'Não deu certo.'); }
                return d;
            });
    }
    function fit() { root.style.setProperty('--ttk-h', Math.max(400, window.innerHeight - (root.getBoundingClientRect().top + window.scrollY) - 14) + 'px'); }
    function show(which) {
        ['setup', 'wait', 'work'].forEach(function (x) { $(x).hidden = x !== which; });
        $('search').hidden = $('reload').hidden = which !== 'work';
        if (which !== 'work') { $('fix').hidden = true; }
        if ($('conf')) { $('conf').hidden = which === 'setup' || !boot.token; }
        fit();
    }
    function wait(icon, title, text, button) {
        $('wait').innerHTML = '<div class="ttk-empty"><i class="ti ' + icon + '"></i><b>' + esc(title) + '</b><span>' + esc(text) + '</span>' + (button ? '<button type="button" class="ac-btn is-primary">' + esc(button) + '</button>' : '') + '</div>';
        var b = $('wait').querySelector('button');
        if (b) { b.onclick = load; }
        show('wait');
    }

    // ---------------------------------------------------------------- Conexao
    function fail(box, e) {
        var d = box.querySelector('.ttk-err') || box.appendChild(document.createElement('div'));
        d.className = 'ttk-err'; d.setAttribute('role', 'alert'); d.textContent = e.message;
    }
    function setupToken() {
        var box = $('setup');
        if (!boot.config) { wait('ti-plug-off', 'TomTicket ainda não conectado', 'Peça para quem administra o GLPI abrir esta tela e informar o token.'); return; }
        box.innerHTML = '<form><h2>Conectar ao TomTicket</h2><p>No TomTicket, entre como administrador em Administração, Configurações da Conta, Integrações e Automação, API. Crie um token e cole aqui. Ele fica criptografado no GLPI.</p>'
            + '<input class="ttk-in" type="password" autocomplete="off" aria-label="Token da API" placeholder="Token da API" required>'
            + '<div class="ttk-acts">' + (boot.ready ? '<button type="button" class="ac-btn" data-x>Cancelar</button>' : '') + '<button class="ac-btn is-primary">Conectar</button></div></form>';
        var form = box.querySelector('form'), go = form.querySelector('.is-primary');
        form.onsubmit = function (e) {
            e.preventDefault(); go.disabled = true; go.textContent = 'Testando…';
            call('', { tt_action: 'token', token: form.querySelector('input').value }).then(function (d) { boot.token = true; setupDeps(d); })
                .catch(function (err) { go.disabled = false; go.textContent = 'Conectar'; fail(form, err); });
        };
        if (form.querySelector('[data-x]')) { form.querySelector('[data-x]').onclick = load; }
        show('setup'); form.querySelector('input').focus();
    }
    function setupDeps(d) {
        var box = $('setup'), guess = /(^|[^a-z])(t\.?\s?i\.?|tecnologia|informatica|suporte)([^a-z]|$)/;
        box.innerHTML = '<form><h2>Qual departamento é do T.I.?</h2><p>Só os chamados dos departamentos marcados aparecem para importar.</p><div class="ttk-deps">'
            + d.departments.map(function (x) {
                var on = d.chosen.length ? d.chosen.indexOf(x.id) >= 0 : guess.test(norm(x.name));
                return '<label><input type="checkbox" value="' + esc(x.id) + '"' + (on ? ' checked' : '') + '> ' + esc(x.name) + '</label>';
            }).join('') + '</div><div class="ttk-acts"><button type="button" class="ac-btn" data-t>Trocar token</button><button class="ac-btn is-primary">Ver os chamados</button></div></form>';
        var form = box.querySelector('form'), go = form.querySelector('.is-primary');
        if (!d.departments.length) { fail(form, new Error('Este token não enxerga nenhum departamento.')); go.disabled = true; }
        form.querySelector('[data-t]').onclick = setupToken;
        form.onsubmit = function (e) {
            e.preventDefault(); go.disabled = true;
            var ids = [].map.call(form.querySelectorAll('input:checked'), function (i) { return i.value; });
            var body = { tt_action: 'departments' };
            if (ids.length) { body.ids = ids; }
            call('', body).then(function () {
                boot.ready = true;
                boot.chosen = d.departments.filter(function (x) { return ids.indexOf(x.id) >= 0; }).map(function (x) { return x.name; });
                load();
            }).catch(function (err) { go.disabled = false; fail(form, err); });
        };
        show('setup');
    }

    // ---------------------------------------------------------------- Lista
    function load() {
        if (!boot.token) { setupToken(); return; }
        if (!boot.ready) {
            if (!boot.config) { setupToken(); return; }
            wait('ti-loader-2 ttk-spin', 'Buscando os departamentos', '');
            call('?departments=1').then(setupDeps).catch(function (e) { setupToken(); if (boot.config) { fail($('setup').querySelector('form'), e); } });
            return;
        }
        wait('ti-loader-2 ttk-spin', 'Buscando os chamados no TomTicket', 'Só os em aberto do departamento do T.I.');
        call('?data=1').then(function (d) {
            var before = {};
            rows.forEach(function (r) { before[r.id] = r; });
            rows = d.tickets.map(function (r) {
                var old = before[r.id];
                // Atualizar nao desfaz o que a pessoa ja ajustou
                if (old && old.edited && !r.done) { ['requester', 'tech', 'category', 'module', 'priority', 'status', 'kind'].forEach(function (k) { r[k] = old[k]; }); r.edited = true; r.on = old.on; r.reqOk = old.reqOk; }
                else { r.on = !r.done && !r.same && ready(r); }
                r.q = norm([r.protocol, r.subject, r.customer, r.operator, r.tt_cat].join(' '));
                return r;
            });
            details = {};
            $('sub').textContent = boot.chosen.join(', ');
            if (!rows.length) { wait('ti-checks', 'Nenhum chamado em aberto', 'O departamento ' + boot.chosen.join(', ') + ' não tem chamados em aberto no TomTicket.', 'Buscar de novo'); return; }
            if (!find(openId)) { openId = (rows.filter(function (r) { return !r.done; })[0] || rows[0]).id; }
            $('fix').hidden = !d.numbers_wait;
            show('work'); draw(); detail();
        }).catch(function (e) { wait('ti-plug-off', 'Não consegui buscar os chamados', e.message, 'Tentar de novo'); });
    }
    function find(id) { return rows.filter(function (r) { return r.id === id; })[0]; }
    function ready(r) { return r.requester > 0 && r.category > 0; }
    function alerts(r) {
        if (r.done) { return []; }
        // O que a pessoa ja resolveu some
        return r.warn.filter(function (w) {
            if (/^Confira o solicitante/.test(w)) { return !r.reqOk; }
            if (/solicitante/i.test(w)) { return !r.requester; }
            if (/^Atendente/.test(w)) { return !r.tech; }
            if (/categoria/.test(w)) { return !r.category || (!r.catOk && /^Confira/.test(w)); }
            return true;
        });
    }
    var TABS = {
        all: ['Para importar', function (r) { return !r.done; }],
        look: ['Com aviso', function (r) { return !r.done && alerts(r).length > 0; }],
        done: ['Importados', function (r) { return !!r.done; }]
    };
    function visible() { var q = norm($('q').value.trim()); return rows.filter(function (r) { return TABS[tab][1](r) && (!q || r.q.indexOf(q) >= 0); }); }
    function dot(r) { var s = boot.statuses[r.status]; return '<span class="ac-tkl-st"><i class="ac-tk-dot is-' + s[1] + '"></i>' + esc(s[0]) + '</span>'; }
    function flag(r) {
        if (r.done) { return '<span class="ttk-flag is-ok"><i class="ti ti-circle-check"></i><span>' + esc(r.done.title) + '</span></span>'; }
        if (r.going) { return '<span class="ttk-flag"><i class="ti ti-loader-2 ttk-spin"></i><span>Importando</span></span>'; }
        if (r.error) { return '<span class="ttk-flag is-bad"><i class="ti ti-alert-circle"></i><span>' + esc(r.error) + '</span></span>'; }
        var a = alerts(r);
        return a.length ? '<span class="ttk-flag' + (ready(r) ? '' : ' is-bad') + '" title="' + esc(a.join('\n')) + '"><i class="ti ti-alert-triangle"></i><span>' + esc(a[0]) + '</span></span>' : '';
    }
    function draw() {
        var list = visible(), box = $('rows'), top = box.scrollTop;
        $('tabs').innerHTML = Object.keys(TABS).map(function (k) { return '<button type="button" data-t="' + k + '" class="' + (k === tab ? 'is-on' : '') + '">' + TABS[k][0] + ' <em>' + rows.filter(TABS[k][1]).length + '</em></button>'; }).join('');
        box.innerHTML = list.map(function (r) {
            var c = cats[r.category];
            return '<div class="ttk-row' + (r.id === openId ? ' is-open' : '') + '" data-id="' + esc(r.id) + '" tabindex="0">'
                + (r.done ? '' : '<label class="ac-chk"><input type="checkbox"' + (r.on ? ' checked' : '') + (busy ? ' disabled' : '') + ' aria-label="Importar o protocolo ' + r.protocol + '"></label>')
                + '<div><b><em>' + r.protocol + '</em><span title="' + esc(r.subject) + '">' + esc(r.subject) + '</span></b>'
                + '<small>' + esc(names[r.requester] || r.customer || 'Sem solicitante') + ' · ' + esc(c ? c[0] + ' › ' + c[1] : r.tt_cat || 'Sem categoria') + '</small>'
                + '<div class="ttk-meta">' + dot(r) + flag(r) + '</div></div></div>';
        }).join('') || '<div class="ttk-empty"><i class="ti ti-search"></i><b>Nada aqui</b><span>' + (tab === 'done' ? 'Os chamados importados aparecem nesta aba.' : 'Nenhum chamado com esse filtro.') + '</span></div>';
        box.scrollTop = top;
        count();
    }
    function chosen() { return rows.filter(function (r) { return r.on && !r.done; }); }
    function count() {
        var n = chosen().length, list = visible().filter(function (r) { return !r.done; }), on = list.filter(function (r) { return r.on; }).length;
        if (!busy) {
            $('go').querySelector('span').textContent = n ? 'Importar ' + n + (n === 1 ? ' chamado' : ' chamados') : 'Importar';
            $('go').disabled = !n;
            $('count').textContent = n ? 'Sem e-mail para ninguém.' : 'Marque os chamados que quer trazer.';
        }
        $('all').checked = list.length > 0 && on === list.length;
        $('all').indeterminate = on > 0 && on < list.length;
        $('all').disabled = busy || !list.length;
    }

    // ---------------------------------------------------------------- Detalhes
    function options(list, value, first) {
        return (first ? '<option value="0">' + first + '</option>' : '') + list.map(function (o) { return '<option value="' + esc(o[0]) + '"' + (String(o[0]) === String(value) ? ' selected' : '') + '>' + esc(o[1]) + '</option>'; }).join('');
    }
    function field(name, label, html, from, need) {
        // div e nao label: o clique no combo com busca (select2) dentro de um label abre tambem a lista do navegador
        return '<div class="ttk-field ' + (need ? 'is-need' : '') + (name === 'category' ? ' is-wide' : '') + '"><small>' + label + '</small><select class="form-select" name="' + name + '" aria-label="' + label + '">' + html + '</select>' + (from ? '<small class="ttk-from" title="' + esc(from) + '">No TomTicket: ' + esc(from) + '</small>' : '') + '</div>';
    }
    function detail() {
        var r = find(openId), box = $('detail');
        if (!r) { box.innerHTML = '<div class="ttk-empty"><i class="ti ti-hand-click"></i><b>Escolha um chamado</b><span>Os detalhes aparecem aqui.</span></div>'; return; }
        var a = alerts(r), c = cats[r.category], html = '<div class="ttk-dhead"><h2>' + esc(r.subject) + '</h2><p>Protocolo ' + r.protocol + ' · aberto em ' + esc(r.date) + ' · ' + esc([r.tt_sit, r.tt_status].filter(Boolean).join(' · ')) + '</p></div><div class="ttk-dbody">';
        if (r.done) {
            html += '<div class="ttk-warn is-ok"><i class="ti ti-circle-check"></i><div>Importado: <a href="' + esc(r.done.url) + '">' + esc(r.done.title) + '</a></div></div>'
                + (r.lost && r.lost.length ? '<div class="ttk-warn"><i class="ti ti-paperclip"></i><div>Não vieram: ' + esc(r.lost.join('; ')) + '. Ficou anotado em nota privada no chamado.</div></div>' : '');
        } else {
            if (r.error) { html += '<div class="ttk-warn is-bad"><i class="ti ti-alert-circle"></i><div>' + esc(r.error) + '</div></div>'; }
            if (a.length) { html += '<div class="ttk-warn"><i class="ti ti-alert-triangle"></i><ul>' + a.map(function (w) { return '<li>' + esc(w) + '</li>'; }).join('') + '</ul></div>'; }
            var everyone = boot.people, techs = boot.people.filter(function (p) { return team[p[0]] || p[0] === r.tech; });
            var fixed = boot.kind_map[r.category];
            html += '<h3>Como entra no GLPI</h3><div class="ttk-fields">'
                + field('requester', 'Solicitante', options(everyone, r.requester, 'Escolha a pessoa'), [r.customer, r.mail].filter(Boolean).join(' · '), !r.requester)
                + field('tech', 'Responsável', options(techs.length ? techs : everyone, r.tech, 'Sem responsável'), r.operator || 'sem atendente')
                + field('category', 'Categoria', '<option value="0">Escolha a categoria</option>' + boot.categories.map(function (g) { return '<optgroup label="' + esc(g.name) + '">' + options(g.items.map(function (i) { return [i.id, g.name + ' › ' + i.name]; }), r.category) + '</optgroup>'; }).join(''), r.tt_cat || 'sem categoria', !r.category)
                + same(r)
                + (c && c[0] === 'Protheus' ? field('module', 'Módulo', '<option value="">Sem módulo</option>' + options(boot.modules.map(function (m) { return [m, m]; }), r.module)) : '')
                + field('status', 'Status', options(Object.keys(boot.statuses).map(function (k) { return [k, boot.statuses[k][0]]; }), r.status), r.tt_status || r.tt_sit)
                + field('priority', 'Prioridade', options([5, 4, 3, 2].map(function (p) { return [p, boot.priorities[p]]; }), r.priority))
                + field('kind', 'Tipo', options(Object.keys(boot.kinds).filter(function (k) { return k !== 'project' || r.kind === 'project'; }).map(function (k) { return [k, boot.kinds[k]]; }), r.kind)).replace('name="kind"', 'name="kind"' + (fixed ? ' disabled title="Definido pela categoria"' : ''))
                + '</div>';
        }
        var d = details[r.id];
        html += '<h3>Conversa</h3><div id="ttk-talk">' + (d ? talk(d) : '<div class="ttk-empty"><i class="ti ti-loader-2 ttk-spin"></i></div>') + '</div></div>';
        if (box._jq) { box._jq.forEach(function (s) { try { s.select2('destroy'); } catch (e) { /* ja saiu */ } }); }
        var y = box.dataset.id === r.id && box.querySelector('.ttk-dbody') ? box.querySelector('.ttk-dbody').scrollTop : 0;
        box.innerHTML = html; box.dataset.id = r.id; box._jq = [];
        box.querySelector('.ttk-dbody').scrollTop = y;
        [].forEach.call(box.querySelectorAll('.ttk-fields select'), function (s) {
            if (busy) { s.disabled = true; }
            if (window.jQuery && jQuery.fn.select2 && ['requester', 'tech', 'category'].indexOf(s.name) >= 0) {
                var j = jQuery(s).select2({ width: '100%', dropdownParent: jQuery(root), matcher: match });
                j.on('change', function () { change(r, s.name, s.value); });
                box._jq.push(j);
            } else { s.onchange = function () { change(r, s.name, s.value); }; }
        });
        var b = box.querySelector('.ttk-same button');
        if (b) { b.onclick = function () { others(r).forEach(function (o) { setCat(o, r.category); o.edited = true; if (!o.same) { o.on = ready(o); } }); askedSame[r.tt_cat_id] = false; draw(); detail(); }; }
        if (!d && !busy) { ask(r); }
    }
    // Busca do combo sem acento e por qualquer parte do nome
    function match(params, data) {
        var q = norm(params.term || '').trim();
        if (!q) { return data; }
        if (data.children) {
            var hit = data.children.filter(function (c) { return norm(c.text).indexOf(q) >= 0; });
            return hit.length ? jQuery.extend({}, data, { children: hit }) : null;
        }
        return norm(data.text).indexOf(q) >= 0 ? data : null;
    }
    function others(r) { return rows.filter(function (o) { return o !== r && !o.done && r.tt_cat_id && o.tt_cat_id === r.tt_cat_id && o.category !== r.category; }); }
    function same(r) {
        var n = askedSame[r.tt_cat_id] && r.category ? others(r).length : 0;
        return n ? '<div class="ttk-same"><span>Usar esta categoria também em mais ' + n + (n === 1 ? ' chamado' : ' chamados') + ' de "' + esc(r.tt_cat) + '"?</span><button type="button">Usar em todos</button></div>' : '';
    }
    function setCat(r, id) {
        r.category = id; r.catOk = true;
        if (boot.kind_map[id]) { r.kind = boot.kind_map[id]; } else if (r.kind === 'improvement' || r.kind === 'project') { r.kind = 'service'; }
        if (!cats[id] || cats[id][0] !== 'Protheus') { r.module = ''; }
    }
    // Mesmo solicitante no TomTicket = mesma pessoa: a escolha vale para os outros chamados dela
    function samePerson(r) {
        r.reqOk = true;
        rows.forEach(function (o) {
            if (o === r || o.done || !r.who || o.who !== r.who || (o.reqOk && o.requester)) { return; }
            var was = ready(o);
            o.requester = r.requester; o.edited = true; o.error = '';
            if (!ready(o)) { o.on = false; } else if (!was && !o.same) { o.on = true; }
        });
    }
    function change(r, name, value) {
        var was = ready(r);
        if (name === 'category') { setCat(r, +value); askedSame[r.tt_cat_id] = true; }
        else { r[name] = ['requester', 'tech', 'priority'].indexOf(name) >= 0 ? +value : value; }
        if (name === 'requester') { samePerson(r); }
        r.edited = true; r.error = '';
        if (!ready(r)) { r.on = false; } else if (!was && !r.same) { r.on = true; }
        draw(); detail();
    }
    function ask(r) {
        call('?detail=' + encodeURIComponent(r.id)).then(function (d) {
            details[r.id] = d;
            // Modulo escrito num campo do TomTicket ("Faturamento" = "05-Faturamento")
            if (d.module && !r.module && !r.edited && cats[r.category] && cats[r.category][0] === 'Protheus') { r.module = d.module; if (openId === r.id) { detail(); } }
        }).catch(function (e) { details[r.id] = { error: e.message }; })
            .then(function () { if (openId === r.id && $('talk')) { $('talk').innerHTML = talk(details[r.id]); } });
    }
    function size(b) { return b > 1048576 ? (b / 1048576).toFixed(1).replace('.', ',') + ' MB' : b > 0 ? Math.max(1, Math.round(b / 1024)) + ' KB' : ''; }
    function talk(d) {
        if (d.error) { return '<div class="ttk-warn is-bad"><i class="ti ti-alert-circle"></i><div>' + esc(d.error) + '</div></div>'; }
        return (d.fields.length ? '<dl class="ttk-extra">' + d.fields.map(function (f) { return '<dt>' + esc(f[0]) + '</dt><dd>' + esc(f[1]) + '</dd>'; }).join('') + '</dl>' : '')
            // O texto ja vem limpo do servidor (RichText::getSafeHtml)
            + d.talk.map(function (m) {
                return '<article class="ttk-msg is-' + m.side + '"><header><b>' + esc(m.who) + '</b><span>' + esc(m.date) + '</span></header>' + m.html
                    + (m.files.length ? '<div class="ttk-files">' + m.files.map(function (f) {
                        var t = '<i class="ti ti-paperclip"></i> ' + esc(f.name) + (f.size ? ' · ' + size(f.size) : '');
                        return f.url ? '<a href="' + esc(f.url) + '" target="_blank" rel="noopener noreferrer">' + t + '</a>' : '<span>' + t + '</span>';
                    }).join('') + '</div>' : '') + '</article>';
            }).join('');
    }

    // ---------------------------------------------------------------- Importar
    function run() {
        var list = chosen(), bad = list.filter(function (r) { return !ready(r); });
        if (bad.length) { openId = bad[0].id; draw(); detail(); return; }
        if (!list.length) { return; }
        var calls = list.filter(function (r) { return r.kind !== 'improvement'; }), imps = list.length - calls.length;
        var parts = [];
        if (calls.length) { parts.push(calls.length + (calls.length === 1 ? ' chamado' : ' chamados')); }
        if (imps) { parts.push(imps + (imps === 1 ? ' melhoria' : ' melhorias')); }
        review('Importar ' + parts.join(' e '), 'Importar', calls, imps, function () { start(list); });
    }
    // Janela com os numeros de antes e depois; so grava no botao dela
    function review(title, button, calls, imps, yes) {
        var body = { tt_action: 'numbers' }, by = {};
        if (calls.length) { body.ids = calls.map(function (r) { by[r.id] = r; return r.id; }); body.dates = calls.map(function (r) { return r.opened; }); }
        $('go').disabled = true;
        call('', body).then(function (d) {
            var moved = d.numbers.filter(function (n) { return n.old; }).length;
            $('dt').textContent = title;
            $('ds').textContent = calls.length || imps ? 'Ninguém recebe e-mail.' : 'Nenhum link muda.';
            $('db').innerHTML = '<div class="ac-rfz-result is-blue"><i class="ti ti-info-circle"></i><span>'
                + (moved ? '<b>' + moved + (moved === 1 ? ' chamado que já está no GLPI vai mudar de número' : ' chamados que já estão no GLPI vão mudar de número') + '</b>, para seguir a data de abertura. O número antigo fica na etiqueta "era #" e na busca.' : 'Nenhum chamado que já está no GLPI muda de número.')
                + (imps ? ' As melhorias recebem o próximo número da lista de Melhorias.' : '') + '</span></div>'
                + (d.numbers.length ? '<div class="ttk-nums"><table><thead><tr><th>Nº novo</th><th>Chamado</th><th>Aberto em</th><th>Hoje</th></tr></thead><tbody>'
                    + d.numbers.map(function (n) {
                        var r = by[n.key];
                        return '<tr><td><b>#' + n.new + '</b></td><td title="' + esc(r ? r.subject : n.name) + '">' + esc(r ? r.subject : n.name) + '</td><td>' + esc(n.date) + '</td><td>' + (r ? '<span class="ac-ttk-tag">TomTicket ' + r.protocol + '</span>' : '#' + n.old) + '</td></tr>';
                    }).join('') + '</tbody></table></div>' : '');
            var dlg = $('dlg');
            $('dgo').textContent = button;
            $('dgo').onclick = function () { dlg.close(); yes(); };
            dlg.showModal();
        }).catch(function (e) { $('count').textContent = e.message; $('go').disabled = !chosen().length; });
    }
    // Numeros na ordem da abertura, uma vez so, no fim
    function renumber() {
        return call('', { tt_action: 'renumber' }).then(function (d) {
            rows.forEach(function (r) { if (d.done[r.id]) { r.done = d.done[r.id]; } });
            $('fix').hidden = true;
            return d.changed ? ' ' + d.changed + (d.changed === 1 ? ' chamado do GLPI mudou de número.' : ' chamados do GLPI mudaram de número.') : '';
        });
    }
    function start(list) {
        busy = true; $('go').disabled = $('reload').disabled = true; $('q').disabled = true;
        var i = 0, ok = 0, failed = 0;
        // Do mais antigo para o mais novo, um por vez: os numeros seguem a ordem de abertura
        (function next() {
            if (i >= list.length) {
                $('go').querySelector('span').textContent = 'Acertando os números';
                (ok ? renumber() : Promise.resolve('')).catch(function (e) { $('fix').hidden = false; fit(); return ' Os números não foram trocados: ' + e.message; }).then(function (text) {
                    busy = false; $('reload').disabled = false; $('q').disabled = false;
                    draw(); detail();
                    $('count').textContent = ok + (ok === 1 ? ' importado' : ' importados') + (failed ? ', ' + failed + ' com erro (veja o motivo na linha)' : '') + '.' + text;
                });
                return;
            }
            var r = list[i++];
            r.going = true; r.error = '';
            $('go').querySelector('span').textContent = 'Importando ' + i + ' de ' + list.length;
            $('count').textContent = 'Deixe esta tela aberta até terminar.';
            draw();
            var body = { tt_action: 'import', id: r.id };
            ['requester', 'tech', 'category', 'module', 'priority', 'status', 'kind'].forEach(function (k) { body[k] = r[k]; });
            call('', body).then(function (d) { r.done = d.ticket; r.lost = d.ticket.notes; ok++; }).catch(function (e) { r.error = e.message; failed++; })
                .then(function () { r.going = false; r.on = false; if (r.id === openId) { draw(); detail(); } next(); });
        }());
    }

    // ---------------------------------------------------------------- Eventos
    $('tabs').addEventListener('click', function (e) { var b = e.target.closest('[data-t]'); if (b) { tab = b.dataset.t; draw(); } });
    $('rows').addEventListener('click', function (e) {
        var row = e.target.closest('.ttk-row');
        if (!row) { return; }
        var r = find(row.dataset.id);
        if (e.target.closest('.ac-chk')) {
            if (e.target.tagName !== 'INPUT') { return; }
            r.on = e.target.checked;
            if (r.on && !ready(r)) { r.on = false; openId = r.id; draw(); detail(); return; }
            count(); return;
        }
        openId = r.id; draw(); detail();
    });
    $('rows').addEventListener('keydown', function (e) { if (e.key === 'Enter' && e.target.classList.contains('ttk-row')) { openId = e.target.dataset.id; draw(); detail(); } });
    $('all').addEventListener('change', function () { var on = this.checked; visible().forEach(function (r) { if (!r.done) { r.on = on && ready(r); } }); draw(); });
    $('q').addEventListener('input', draw);
    $('go').addEventListener('click', run);
    $('reload').addEventListener('click', load);
    [].forEach.call($('dlg').querySelectorAll('[data-x]'), function (b) { b.addEventListener('click', function () { $('dlg').close(); }); });
    $('dlg').addEventListener('close', function () { count(); });
    $('fix').querySelector('button').addEventListener('click', function () {
        if (busy) { return; }
        review('Acertar os números', 'Trocar os números', [], 0, function () {
            renumber().then(function (text) { draw(); detail(); $('count').textContent = text.trim() || 'Números na ordem de abertura.'; }).catch(function (e) { $('count').textContent = e.message; });
        });
    });
    if ($('conf')) {
        $('conf').addEventListener('click', function () {
            if (busy) { return; }
            wait('ti-loader-2 ttk-spin', 'Buscando os departamentos', '');
            call('?departments=1').then(setupDeps).catch(function (e) { setupToken(); fail($('setup').querySelector('form'), e); });
        });
    }
    window.addEventListener('resize', fit);
    window.addEventListener('beforeunload', function (e) { if (busy) { e.preventDefault(); e.returnValue = ''; } });
    load();
}());

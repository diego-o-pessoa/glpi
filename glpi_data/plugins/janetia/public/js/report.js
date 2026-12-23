/* Janet IA: Status Report por perguntas (sem chat) */
(function () {
    'use strict';
    var boot = JSON.parse(document.getElementById('sr-boot').textContent);
    var $ = function (id) { return document.getElementById(id); };
    var esc = function (s) { return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); };
    var pl = function (n, one, many) { return n + ' ' + (n === 1 ? one : many); };
    var dec = function (n) { return String(n).replace('.', ','); };
    var views = ['home', 'ask', 'work', 'doc'];
    var ans, ctx, ctxKey, at, trail, report, pollTimer, busy = false;

    function show(v) { views.forEach(function (x) { $('sr-' + x).hidden = x !== v; }); if (v !== 'doc') { clearTimeout(pollTimer); } window.scrollTo(0, 0); }
    function csrf() { var t = document.querySelector('meta[property="glpi:csrf_token"]'); return t ? t.content : ''; }
    function call(url, body) {
        return fetch(boot.url + url, { method: body ? 'POST' : 'GET', credentials: 'same-origin', body: body, headers: { 'X-Requested-With': 'XMLHttpRequest', 'X-Glpi-Csrf-Token': csrf() } })
            .then(function (r) { return r.text(); }).then(function (t) {
                var d;
                try { d = JSON.parse(t); } catch (e) { throw new Error('Não consegui falar com o GLPI. Atualize a página e tente de novo.'); }
                if (!d.ok) { throw new Error(d.error || 'Não deu certo.'); }
                return d;
            });
    }
    function address(id) { history.pushState({ r: id || 0 }, '', boot.url + (id ? '?r=' + id : '')); }

    // ---------------------------------------------------------------- inicio
    function recent(list) {
        boot.recent = list;
        $('sr-recent').hidden = !list.length;
        $('sr-recent').innerHTML = '<h3>Seus últimos relatórios</h3>' + list.map(function (r) {
            return '<div class="sr-rec"><button type="button" data-open="' + r.id + '"><i class="ti ti-file-analytics"></i><b>' + esc(r.title) + '</b><span>' + esc(r.topics) + '</span><time>' + esc(r.when) + '</time></button>'
                + '<button type="button" class="sr-icon" data-del="' + r.id + '" title="Apagar" aria-label="Apagar relatório"><i class="ti ti-trash"></i></button></div>';
        }).join('');
    }
    function home(push) {
        show('home');
        if (push) { address(0); }
        call('?recent=1').then(function (d) { recent(d.recent); }).catch(function () {});
    }
    $('sr-recent').addEventListener('click', function (e) {
        var o = e.target.closest('[data-open]'), d = e.target.closest('[data-del]');
        if (o) { openReport(+o.dataset.open, true); }
        if (d && window.confirm('Apagar este relatório?')) { remove(+d.dataset.del); }
    });
    function remove(id) {
        var f = new FormData();
        f.append('report_action', 'delete'); f.append('id', id);
        return call('', f).then(function (d) { recent(d.recent); }).catch(function (e) { window.alert(e.message); });
    }

    // ------------------------------------------------------------- perguntas
    var hi = function (n, one, many, late) { return '<b' + (late && n ? ' class="is-late"' : '') + '>' + pl(n, one, many) + '</b>'; };
    function anything() { return ans.improvements || ans.projects.length > 0 || ans.tickets; }
    // Cada pergunta: when = aparece?; as sem nada no periodo sao puladas sozinhas
    var STEPS = [
        { id: 'period', q: function () { return 'Qual período você quer ver?'; }, opts: function () { return Object.keys(boot.periods).map(function (k) { return { v: k, t: boot.periods[k], i: k === 'custom' ? 'calendar' : '' }; }); },
            pick: function (v) { if (v === 'custom') { dates(); return false; } ans.period = v; ans.label_period = boot.periods[v]; },
            chip: function () { return ans.label_period; } },
        { id: 'who', when: function () { return boot.team; }, q: function () { return 'É da equipe toda ou de uma pessoa?'; },
            opts: function () { return [{ v: 0, t: 'Equipe toda', i: 'users' }, { v: -1, t: 'Só o meu', i: 'user' }].concat(boot.people.map(function (p) { return { v: p.id, t: p.name }; })); },
            pick: function (v, t) { ans.who = v; ans.label_who = t; }, chip: function () { return ans.label_who; } },
        { id: 'improvements', load: true, when: function () { var i = ctx.improvements; return !!i && i.open + i.done + i.new + i.waiting > 0; }, yes: ['Melhorias', 'Sem melhorias'],
            q: function () { return 'Quer incluir as melhorias?'; },
            hint: function () { var i = ctx.improvements; return hi(i.open, 'em aberto', 'em aberto') + (i.late ? ', ' + hi(i.late, 'atrasada', 'atrasadas', true) : '') + ' e ' + hi(i.done, 'entregue', 'entregues') + ' no período.'; } },
        { id: 'has_projects', load: true, when: function () { return ctx.projects.length > 0; }, yes: ['Projetos', 'Sem projetos'], chipless: true,
            q: function () { return 'E os projetos?'; },
            hint: function () {
                var c = ctx.projects.filter(function (p) { return p.closed; }).length, o = ctx.projects.length - c;
                return hi(o, 'em aberto', 'em aberto') + (c ? ' e ' + hi(c, 'encerrado', 'encerrados') + ' nos últimos ' + boot.days + ' dias.' : '.');
            } },
        { id: 'projects', load: true, when: function () { return ans.has_projects && ctx.projects.length > 1; }, q: function () { return 'Quais projetos entram?'; }, custom: projectPicker,
            chip: function () { return ans.projects.length === ctx.projects.length ? 'Todos os projetos' : pl(ans.projects.length, 'projeto', 'projetos'); } },
        { id: 'tickets', load: true, when: function () { var t = ctx.tickets; return t.open + t.done + t.new > 0; }, yes: ['Chamados', 'Sem chamados'],
            q: function () { return 'Quer incluir os chamados?'; },
            hint: function () { var t = ctx.tickets; return hi(t.new, 'aberto', 'abertos') + ' e ' + hi(t.done, 'resolvido', 'resolvidos') + ' no período, ' + hi(t.open, 'em aberto', 'em aberto') + ' agora' + (t.late ? ' (' + hi(t.late, 'fora do prazo', 'fora do prazo', true) + ')' : '') + '.'; } },
        { id: 'audience', load: true, when: anything, q: function () { return 'Quem vai ler este relatório?'; },
            opts: function () { return Object.keys(boot.audiences).map(function (k) { return { v: k, t: boot.audiences[k][0], d: boot.audiences[k][1], i: { gestao: 'briefcase', equipe: 'users-group', eu: 'user-check' }[k] }; }); },
            pick: function (v) { ans.audience = v; }, chip: function () { return 'Para ' + boot.audiences[ans.audience][0].toLowerCase().replace('t.i.', 'T.I.').replace('equipe', 'a equipe').replace('só eu', 'mim').replace('diretoria', 'a diretoria'); } },
        { id: 'focus', load: true, when: anything, q: function () { return 'O que mais importa ver?'; }, custom: focusPicker, chip: function () { return ''; } }
    ];

    function start() {
        ans = { period: '', who: 0, improvements: false, has_projects: false, projects: [], tickets: false, audience: boot.last.audience, focus: boot.last.focus.slice(), ask: '' };
        ctx = null; ctxKey = ''; trail = [];
        show('ask');
        go(0);
    }
    function loadContext() {
        var key = [ans.period, ans.from, ans.to, ans.who].join('|');
        if (ctx && key === ctxKey) { return Promise.resolve(); }
        return call('?context=1&' + new URLSearchParams({ period: ans.period, from: ans.from || '', to: ans.to || '', who: who() })).then(function (d) { ctx = d.context; ctxKey = key; });
    }
    function who() { return ans.who === -1 ? boot.me : ans.who; }
    function go(i, back) {
        if (i >= STEPS.length) { return finish(); }
        var s = STEPS[i], ready = s.load ? loadContext() : Promise.resolve();
        if (s.load && !ctx) { stage('<div class="sr-orb is-busy"><i class="ti ti-sparkles"></i></div><h2 class="sr-q">Olhando o GLPI…</h2>'); }
        ready.then(function () {
            if (s.when && !s.when()) {
                if (s.yes) { ans[s.id] = false; }
                if (s.id === 'projects') { ans.projects = ans.has_projects ? ctx.projects.map(function (p) { return p.id; }) : []; }
                return back ? prev(i) : go(i + 1);
            }
            at = i;
            if (!back) { trail.push(i); }
            paint(s, back);
        }).catch(fail);
    }
    function prev() {
        trail.pop();
        if (!trail.length) { return home(); }
        at = trail[trail.length - 1];
        paint(STEPS[at], true);
    }
    function fail(e) { stage('<div class="sr-orb"><i class="ti ti-alert-triangle"></i></div><h2 class="sr-q">Não deu certo</h2><p class="sr-hint">' + esc(e.message) + '</p><div class="sr-opts"><button type="button" class="sr-opt is-main" data-retry><i class="ti ti-refresh"></i> Tentar de novo</button></div>'); }
    function words(t) { return t.split(' ').map(function (w, k) { return '<span class="w" style="animation-delay:' + k * 45 + 'ms">' + esc(w) + ' </span>'; }).join(''); }
    var stageTimer;
    function stage(html, back, done) {
        var el = $('sr-stage');
        clearTimeout(stageTimer);
        el.classList.toggle('is-back', !!back);
        el.classList.add('is-out');
        stageTimer = setTimeout(function () { el.innerHTML = html; el.classList.remove('is-out', 'is-back'); busy = false; if (done) { done(el); } }, el.innerHTML ? 160 : 0);
    }
    function paint(s, back) {
        var shown = STEPS.filter(function (x) { return !x.when || (x.load && !ctx) || (x.id === 'projects' && !ans.has_projects ? false : x.when()); }).length;
        $('sr-bar').style.width = Math.min(96, Math.round((trail.length - .5) * 100 / Math.max(shown, trail.length))) + '%';
        chips();
        var delay = 180, html = (s.custom ? '' : '<div class="sr-orb"><i class="ti ti-sparkles"></i></div>') + '<h2 class="sr-q">' + words(s.q()) + '</h2>' + (s.custom ? '' : '<p class="sr-hint">' + (s.hint ? s.hint() : '') + '</p>');
        if (s.custom) { return stage(html + s.custom(), back, s.custom.ready); }
        var opts = s.opts ? s.opts() : [{ v: 1, t: 'Sim', i: 'check', main: true }, { v: 0, t: 'Não', i: 'x' }];
        html += '<div class="sr-opts">' + opts.map(function (o, k) {
            return '<button type="button" class="sr-opt' + (o.main ? ' is-main' : '') + (o.d ? ' is-card' : '') + (s.yes ? ' is-big' : '') + '" style="animation-delay:' + (delay + k * 45) + 'ms" data-v="' + esc(o.v) + '">' + (o.i ? '<i class="ti ti-' + o.i + '"></i> ' : '') + '<span>' + esc(o.t) + (o.d ? '<small>' + esc(o.d) + '</small>' : '') + '</span></button>';
        }).join('') + '</div>';
        stage(html, back);
    }
    function chips() {
        $('sr-chips').innerHTML = trail.slice(0, -1).map(function (i) {
            var s = STEPS[i], no = s.yes && !ans[s.id];
            if (s.chipless && !no && trail.indexOf(i + 1) >= 0 && trail.indexOf(i + 1) < trail.length - 1) { return ''; }
            return '<button type="button" class="sr-chip' + (no ? ' is-no' : '') + '" data-step="' + i + '" title="Mudar esta resposta">' + esc(s.yes ? s.yes[no ? 1 : 0] : s.chip()) + '</button>';
        }).join('');
    }
    function answer(v, text) {
        if (busy) { return; }
        var s = STEPS[at];
        if (s.yes) { ans[s.id] = v === '1'; if (s.id === 'has_projects' && v !== '1') { ans.projects = []; } }
        else if (s.pick && s.pick(s.id === 'who' ? +v : v, text) === false) { return; }
        busy = true;
        go(at + 1);
    }
    function dates() {
        document.querySelector('#sr-stage .sr-opts').outerHTML = '<form class="sr-dates" id="sr-dates"><label>De<input type="date" name="from" required max="' + boot.today + '" value="' + (ans.from || boot.month) + '"></label>'
            + '<label>Até<input type="date" name="to" required max="' + boot.today + '" value="' + (ans.to || boot.today) + '"></label><button class="sr-opt is-main"><i class="ti ti-arrow-right"></i> Continuar</button></form>';
        $('sr-dates').addEventListener('submit', function (e) {
            e.preventDefault();
            var a = this.from.value, b = this.to.value, br = function (d) { return d.split('-').reverse().join('/'); };
            if (a > b) { var x = a; a = b; b = x; }
            ans.period = 'custom'; ans.from = a; ans.to = b; ans.label_period = br(a) + ' a ' + br(b);
            busy = true;
            go(at + 1);
        });
    }

    // Lista dos projetos: em aberto ja vem marcados
    function projectPicker() {
        var on = ans.projects.length ? ans.projects : ctx.projects.filter(function (p) { return !p.closed; }).map(function (p) { return p.id; });
        if (!on.length) { on = ctx.projects.map(function (p) { return p.id; }); }
        var row = function (p) {
            var info = p.closed ? esc(p.state) + ' em ' + p.closed_txt + (p.days_left ? ' · some da lista em ' + pl(p.days_left, 'dia', 'dias') : ' · último dia na lista') : esc(p.state) + (p.due_txt ? ' · ' + (p.late ? 'venceu em ' : 'prazo ') + p.due_txt : ' · sem prazo') + (p.manager ? ' · ' + esc(p.manager) : '');
            return '<label class="sr-proj" data-n="' + esc((p.number + ' ' + p.name + ' ' + p.manager).toLowerCase()) + '"><input type="checkbox" value="' + p.id + '"' + (on.indexOf(p.id) >= 0 ? ' checked' : '') + '><span style="min-width:0"><b title="' + esc(p.name) + '">' + esc(p.name) + '</b><small' + (p.late ? ' class="is-late"' : '') + '>' + info + '</small></span>'
                + '<span class="sr-track"><i class="' + (p.closed ? 'is-ok' : p.late ? 'is-bad' : '') + '" style="width:' + p.percent + '%"></i></span><em>' + p.percent + '%</em></label>';
        };
        var o = ctx.projects.filter(function (p) { return !p.closed; }), c = ctx.projects.filter(function (p) { return p.closed; });
        return '<div class="sr-pick"><div class="sr-pick-top">' + (ctx.projects.length > 6 ? '<input type="search" id="sr-pq" placeholder="Procurar projeto" aria-label="Procurar projeto">' : '<span style="flex:1"></span>') + '<button type="button" data-all="1">Marcar todos</button><button type="button" data-all="0">Desmarcar</button></div>'
            + '<div class="sr-list">' + (o.length ? '<h4>Em aberto</h4>' + o.map(row).join('') : '') + (c.length ? '<h4>Encerrados nos últimos ' + boot.days + ' dias</h4>' + c.map(row).join('') : '') + '</div>'
            + '<div class="sr-pick-go"><button type="button" class="sr-opt is-main" id="sr-pgo"></button></div></div>';
    }
    projectPicker.ready = function (el) {
        var boxes = [].slice.call(el.querySelectorAll('.sr-proj input'));
        var count = function () {
            var n = boxes.filter(function (b) { return b.checked; }).length;
            $('sr-pgo').innerHTML = '<i class="ti ti-arrow-right"></i> ' + (n ? 'Continuar com ' + pl(n, 'projeto', 'projetos') : 'Escolha um projeto');
            $('sr-pgo').disabled = !n;
        };
        count();
        el.querySelector('.sr-list').addEventListener('change', count);
        el.querySelectorAll('[data-all]').forEach(function (b) { b.addEventListener('click', function () { boxes.forEach(function (x) { if (!x.closest('.sr-proj').hidden) { x.checked = b.dataset.all === '1'; } }); count(); }); });
        if ($('sr-pq')) { $('sr-pq').addEventListener('input', function () { var q = this.value.trim().toLowerCase(); boxes.forEach(function (x) { var r = x.closest('.sr-proj'); r.hidden = r.dataset.n.indexOf(q) < 0; }); }); }
        $('sr-pgo').addEventListener('click', function () { if (busy) { return; } busy = true; ans.projects = boxes.filter(function (b) { return b.checked; }).map(function (b) { return +b.value; }); go(at + 1); });
    };

    // O que mais importa: marca quantos quiser e, se quiser, escreve o pedido
    function focusPicker() {
        var c = ctx, n = { prazos: (ans.improvements && c.improvements ? c.improvements.late : 0) + (ans.tickets ? c.tickets.late : 0) + c.projects.filter(function (p) { return p.late && ans.projects.indexOf(p.id) >= 0; }).length,
            entregas: (ans.improvements && c.improvements ? c.improvements.done : 0) + (ans.tickets ? c.tickets.done : 0) };
        var on = ans.focus.length ? ans.focus : ['geral'];
        return '<div class="sr-focus"><div class="sr-tiles">' + Object.keys(boot.focus).filter(function (k) { return (k !== 'equipe' || boot.team && ans.who === 0) && (k !== 'qualidade' || ans.tickets); }).map(function (k, i) {
            return '<label class="sr-tile" style="animation-delay:' + (120 + i * 45) + 'ms"><input type="checkbox" value="' + k + '"' + (on.indexOf(k) >= 0 ? ' checked' : '') + '><i class="ti ti-' + boot.focus[k][1] + '"></i><span>' + esc(boot.focus[k][0]) + (n[k] ? '<small' + (k === 'prazos' ? ' class="is-late"' : '') + '>' + pl(n[k], k === 'prazos' ? 'atrasado' : 'entrega', k === 'prazos' ? 'atrasados' : 'entregas') + '</small>' : '') + '</span></label>';
        }).join('') + '</div>' + (boot.ai ? '<label class="sr-wish"><i class="ti ti-pencil"></i><input type="text" id="sr-wish" maxlength="500" value="' + esc(ans.ask) + '" placeholder="Quer algo específico? Ex.: foque no Protheus e no que depende de decisão" aria-label="Pedido específico (opcional)"></label>' : '')
            + '<div class="sr-pick-go"><button type="button" class="sr-opt is-main is-go" id="sr-make"><i class="ti ti-sparkles"></i> Criar relatório</button></div></div>';
    }
    focusPicker.ready = function (el) {
        var make = function () {
            if (busy) { return; }
            busy = true;
            ans.focus = [].map.call(el.querySelectorAll('.sr-tile input:checked'), function (x) { return x.value; });
            ans.ask = $('sr-wish') ? $('sr-wish').value.trim() : '';
            finish();
        };
        $('sr-make').addEventListener('click', make);
        if ($('sr-wish')) { $('sr-wish').addEventListener('keydown', function (e) { if (e.key === 'Enter') { make(); } }); }
    };

    $('sr-start').addEventListener('click', start);
    $('sr-back').addEventListener('click', function () { if (!busy) { prev(); } });
    $('sr-close').addEventListener('click', function () { home(); });
    $('sr-chips').addEventListener('click', function (e) {
        var c = e.target.closest('[data-step]');
        if (!c || busy) { return; }
        trail = trail.slice(0, trail.indexOf(+c.dataset.step) + 1);
        at = +c.dataset.step;
        paint(STEPS[at], true);
    });
    $('sr-stage').addEventListener('click', function (e) {
        var o = e.target.closest('[data-v]');
        if (o) { answer(o.dataset.v, o.textContent.trim()); }
        if (e.target.closest('[data-retry]')) { if (at >= STEPS.length - 1 && ctx) { finish(); } else { go(trail.length ? at + 1 : 0); } }
        if (e.target.closest('[data-again]')) { start(); }
    });
    // Teclado: S/N nas perguntas de sim ou nao, Esc volta
    document.addEventListener('keydown', function (e) {
        if ($('sr-ask').hidden || e.ctrlKey || e.metaKey || e.altKey || /^(INPUT|TEXTAREA|SELECT)$/.test(e.target.tagName) && !(e.target.type === 'checkbox' || e.key === 'Escape')) { return; }
        var k = e.key.toLowerCase(), s = STEPS[at];
        if (e.key === 'Escape') { if (!busy) { prev(); } }
        else if (s && s.yes && (k === 's' || k === 'n')) { answer(k === 's' ? '1' : '0'); }
    });

    // ------------------------------------------------------------ montagem
    function finish() {
        if (!anything()) {
            $('sr-bar').style.width = '96%';
            stage('<div class="sr-orb"><i class="ti ti-mood-puzzled"></i></div><h2 class="sr-q">' + words('Assim o relatório fica vazio') + '</h2><p class="sr-hint">' + (ctx.improvements || ctx.projects.length || ctx.tickets.open + ctx.tickets.new ? 'Escolha pelo menos um assunto: melhorias, projetos ou chamados.' : 'Não há nada nesse período. Tente outro.') + '</p><div class="sr-opts"><button type="button" class="sr-opt is-main" data-again><i class="ti ti-refresh"></i> Responder de novo</button></div>');
            return;
        }
        create({ period: ans.period, from: ans.from || '', to: ans.to || '', who: who(), improvements: ans.improvements ? 1 : 0, projects: ans.projects.join(','), tickets: ans.tickets ? 1 : 0, audience: ans.audience || 'gestao', focus: ans.focus.join(','), ask: ans.ask });
    }
    function create(p) {
        show('work');
        busy = false;
        var list = [['improvements', 'Lendo as melhorias', function (d) { var i = d.improvements; return pl(i.done, 'melhoria entregue', 'melhorias entregues') + ' e ' + i.open + ' em aberto'; }],
            ['projects', 'Conferindo os projetos', function (d) { return pl((d.projects || []).length, 'projeto conferido', 'projetos conferidos') + ' com as tarefas'; }],
            ['tickets', 'Contando os chamados', function (d) { return pl(d.tickets.new, 'chamado aberto', 'chamados abertos') + ' e ' + pl(d.tickets.done, 'resolvido', 'resolvidos') + ' no período'; }]].filter(function (x) { return p[x[0]] && String(p[x[0]]).length; });
        var ul = $('sr-steps'), k = 0, data = null, error = null, asked = false, left = false;
        ul.innerHTML = '';
        $('sr-now').hidden = true;
        $('sr-now').onclick = function () { left = true; address(data.id); draw(data, true); };
        var f = new FormData();
        f.append('report_action', 'create');
        Object.keys(p).forEach(function (x) { f.append(x, Array.isArray(p[x]) ? p[x].join(',') : p[x] === true ? 1 : p[x] === false ? 0 : p[x]); });
        call('', f).then(function (d) { data = d.report; }).catch(function (e) { error = e; });
        (function tick() {
            var last = ul.lastElementChild;
            if (left || $('sr-work').hidden) { return; }
            if (error) { show('ask'); trail = trail && trail.length ? trail : [0]; ctx = ctx || { projects: [], tickets: {} }; at = STEPS.length - 1; return stage('<div class="sr-orb"><i class="ti ti-alert-triangle"></i></div><h2 class="sr-q">Não consegui montar</h2><p class="sr-hint">' + esc(error.message) + '</p><div class="sr-opts"><button type="button" class="sr-opt is-main" data-again><i class="ti ti-refresh"></i> Responder de novo</button></div>'); }
            if (k < list.length && ul.children.length === k) {
                ul.insertAdjacentHTML('beforeend', '<li><i class="ti ti-loader-2"></i><span>' + list[k][1] + '</span></li>');
                last = ul.lastElementChild;
            }
            if (!data) { return setTimeout(tick, 200); }
            if (k < list.length) {
                setTimeout(function () { last.className = 'is-ok'; last.firstChild.className = 'ti ti-circle-check'; last.lastChild.textContent = list[k][2](data.data); k++; setTimeout(tick, 160); }, k ? 260 : 60);
                return;
            }
            if (data.status !== 'writing') { address(data.id); return setTimeout(function () { draw(data, true); }, 250); }
            if (!asked) {
                asked = true;
                ul.insertAdjacentHTML('beforeend', '<li><i class="ti ti-loader-2"></i><span>Escolhendo o que importa ' + { gestao: 'para a gestão', equipe: 'para a equipe', eu: 'para você' }[data.params.audience] + '</span></li>');
                setTimeout(function () { $('sr-now').hidden = false; }, 3000);
            }
            setTimeout(function () {
                call('?poll=' + data.id).then(function (r) { data.status = r.status; data.text = r.text; }).catch(function () {}).then(tick);
            }, 1200);
        })();
    }
    function openReport(id, push) {
        call('?open=' + id).then(function (d) { if (push) { address(id); } draw(d.report); }).catch(function (e) { window.alert(e.message); home(true); });
    }

    // ------------------------------------------------------------- relatorio
    var ROWS = 8;
    function kpi(n, label, small, bad) { return '<div class="sr-kpi"><b' + (bad && n ? ' class="is-bad"' : '') + '>' + n + '</b><span>' + label + '</span>' + (small ? '<small>' + small + '</small>' : '') + '</div>'; }
    function table(head, rows, cells) {
        if (!rows.length) { return ''; }
        return '<table class="sr-table"><thead><tr>' + head.map(function (h) { return '<th' + (h.c ? ' class="' + h.c + '"' : '') + '>' + (h.t === undefined ? h : h.t) + '</th>'; }).join('') + '</tr></thead><tbody>'
            + rows.map(function (r, i) { return '<tr' + (i >= ROWS ? ' hidden' : '') + '>' + cells(r) + '</tr>'; }).join('') + '</tbody></table>'
            + (rows.length > ROWS ? '<button type="button" class="sr-more" data-more>Ver mais ' + (rows.length - ROWS) + '</button>' : '');
    }
    var link = function (r) { return '<a href="' + esc(r.url) + '" target="_blank" rel="noopener">' + esc(r.name) + '</a>'; };
    var lateTag = function (r, f) { return r.late_days > 0 ? '<span class="sr-tag is-bad">' + pl(r.late_days, 'dia', 'dias') + ' de atraso</span>' : r.due_txt ? '<span class="sr-tag">' + r.due_txt + '</span>' : '<span class="sr-tag">Sem prazo</span>'; };
    var delta = function (now, before) { return before === now ? 'igual ao período anterior' : before + ' no período anterior'; };

    function skeleton() {
        var sk = function (a) { return a.map(function (w) { return '<div class="sr-sk" style="width:' + w + '%"></div>'; }).join(''); };
        return '<div class="sr-text"><p class="sr-writing"><i class="ti ti-sparkles"></i> A Janet ainda está escolhendo os destaques…</p>' + sk([92, 86, 58]) + '</div>';
    }
    function top(r) {
        var t = r.text, m = r.metrics, h = '';
        if (t.aviso) { h += '<p class="sr-note"><i class="ti ti-info-circle"></i> ' + esc(t.aviso) + '</p>'; }
        h += '<p class="sr-lead">' + esc(t.resumo || '') + '</p>';
        var n = (t.numeros || []).filter(function (x) { return m[x.id]; });
        if (n.length) { h += '<div class="sr-nums-top" style="--n:' + n.length + '">' + n.map(function (x) { var v = m[x.id]; return '<div' + (v.bad ? ' class="is-bad"' : '') + '><b>' + esc(v.v) + '</b><span>' + esc(v.t) + '</span>' + (x.leitura ? '<small>' + esc(x.leitura) + '</small>' : '') + '</div>'; }).join('') + '</div>'; }
        var f = (t.foco || []).filter(function (x) { return r.items[x.id]; });
        if (f.length) {
            h += '<h2 class="sr-h">Em foco</h2><div class="sr-foco">' + f.map(function (x) {
                var i = r.items[x.id];
                return '<a class="sr-fc is-' + (i.tone || 'none') + '" href="' + esc(i.url) + '" target="_blank" rel="noopener"><span class="sr-fc-t"><b>' + esc(i.name) + '</b>' + (x.motivo ? '<span>' + esc(x.motivo) + '</span>' : '') + '<small>' + [i.kind + ' ' + esc(i.number), esc(i.who)].filter(Boolean).join(' · ') + '</small></span><span class="sr-tag ' + (i.tone ? 'is-' + i.tone : '') + '">' + esc(i.when) + '</span></a>';
            }).join('') + '</div>';
        }
        var col = function (c, i, k, l) { return l && l.length ? '<div class="' + c + '"><h3><i class="ti ti-' + i + '"></i> ' + k + '</h3><ul>' + l.map(function (x) { return '<li>' + esc(x) + '</li>'; }).join('') + '</ul></div>' : ''; };
        var cols = col('is-g', 'circle-check', 'O que avançou', t.avancos) + col('is-b', 'alert-triangle', 'Pontos de atenção', t.atencao) + col('is-n', 'arrow-right', 'Próximos passos', t.proximos);
        return '<div class="sr-text">' + h + (cols ? '<div class="sr-cols">' + cols + '</div>' : '') + '</div>';
    }
    function improvements(i) {
        var h = '<div class="sr-kpis">' + kpi(i.done, 'Entregues no período', i.on_time_pct === null ? '' : i.on_time_pct + '% no prazo') + kpi(i.new, 'Novas no período') + kpi(i.open, 'Em aberto', i.waiting ? pl(i.waiting, 'aguarda', 'aguardam') + ' aprovação' : '') + kpi(i.late, 'Atrasadas', '', true) + '</div>' + MORE;
        if (i.done_rows.length) {
            h += '<h3>Entregues</h3>' + table([{ t: '#', c: 'num' }, 'Melhoria', { t: 'Responsável', c: 'hide-s' }, { t: 'Entrega', c: 'hide-s' }, 'Prazo'], i.done_rows, function (r) {
                return '<td class="num">' + esc(r.number) + '</td><td>' + link(r) + '<small>' + esc(r.area) + '</small></td><td class="hide-s">' + esc(r.who) + '</td><td class="hide-s">' + r.done_txt + '</td><td>' + (r.on_time === null ? '<span class="sr-tag">Sem prazo</span>' : r.on_time ? '<span class="sr-tag is-ok">No prazo</span>' : '<span class="sr-tag is-bad">Fora do prazo</span>') + '</td>';
            });
        }
        if (i.open_rows.length) {
            h += '<h3>Em aberto</h3>' + table([{ t: '#', c: 'num' }, 'Melhoria', { t: 'Responsável', c: 'hide-s' }, 'Prazo'], i.open_rows, function (r) {
                return '<td class="num">' + esc(r.number) + '</td><td>' + link(r) + '<small>' + esc(r.area) + '</small></td><td class="hide-s">' + esc(r.who) + '</td><td>' + lateTag(r) + '</td>';
            });
        }
        return h + END;
    }
    // Parte resumida: so os numeros; o resto abre no botao (na impressao tambem fica fechado)
    var MORE = '<div class="sr-body">', END = '</div>';
    function projKpis(l) {
        var o = l.filter(function (p) { return !p.closed; }), sum = function (k) { return l.reduce(function (a, p) { return a + p[k].length; }, 0); };
        return kpi(o.length, 'Em aberto') + kpi(o.filter(function (p) { return p.late_days > 0; }).length, 'Atrasados', '', true) + kpi(sum('done_tasks'), 'Tarefas entregues no período') + kpi(sum('late_tasks'), 'Tarefas atrasadas', '', true);
    }
    function projects(list) {
        var part = function (title, l, f) { return l.length ? '<div><h4>' + title + '</h4><ul>' + l.map(function (t) { return '<li>' + esc(t.name) + ' <small>' + [esc(t.who), f(t)].filter(Boolean).join(' · ') + '</small></li>'; }).join('') + '</ul></div>' : ''; };
        return '<div class="sr-kpis">' + projKpis(list) + '</div>' + MORE + list.map(function (p) {
            var tag = p.closed ? (p.state === 'Cancelado' ? '' : 'is-ok') : p.late_days ? 'is-bad' : 'is-blue';
            var when = p.closed ? 'Encerrado em ' + p.closed_txt : p.due_txt ? (p.late_days ? 'Venceu em ' + p.due_txt + ' (' + pl(p.late_days, 'dia', 'dias') + ' de atraso)' : 'Prazo ' + p.due_txt) : 'Sem prazo';
            var body = part('Entregue no período', p.done_tasks, function (t) { return t.done_txt; }) + part('Atrasadas', p.late_tasks, function (t) { return 'venceu em ' + t.due_txt; }) + part('Próximas tarefas', p.next_tasks, function (t) { return t.due_txt ? 'até ' + t.due_txt : ''; });
            return '<article class="sr-pj"><div class="sr-pj-h"><a href="' + esc(p.url) + '" target="_blank" rel="noopener">' + esc(p.name) + '</a><span class="sr-tag ' + tag + '">' + esc(p.state) + '</span><em>' + p.percent + '%</em></div>'
                + '<span class="sr-track"><i class="' + (p.closed ? 'is-ok' : p.late_days ? 'is-bad' : '') + '" style="width:' + p.percent + '%"></i></span><div class="sr-pj-m">' + [when, p.tasks_total ? p.tasks_done + ' de ' + pl(p.tasks_total, 'tarefa concluída', 'tarefas concluídas') : 'Sem tarefas', p.manager ? 'Gerente: ' + esc(p.manager) : ''].filter(Boolean).join(' · ') + '</div>'
                + (body ? '<div class="sr-pj-t">' + body + '</div>' : '') + '</article>';
        }).join('') + END;
    }
    function hbars(list, val, max, cls) {
        return list.map(function (x) { return '<div class="sr-hb"><span title="' + esc(x.name) + '">' + esc(x.name) + '</span><span class="sr-hb-r"><span class="sr-track"><i class="' + (cls ? cls(x) : '') + '" style="width:' + (max ? Math.min(100, Math.round(val(x) * 100 / max)) : 0) + '%"></i></span><b>' + val(x) + '</b></span></div>'; }).join('');
    }
    function tickets(t, blocks) {
        var has = function (b) { return blocks.indexOf(b) >= 0; }, h = '<div class="sr-kpis">' + kpi(t.new, 'Abertos no período', delta(t.new, t.prev_new)) + kpi(t.done, 'Resolvidos no período', delta(t.done, t.prev_done))
            + kpi(t.open, 'Em aberto agora', t.no_tech ? t.no_tech + ' sem responsável' : '') + kpi(t.late, 'Fora do prazo', '', true) + '</div>' + MORE;
        var q = [];
        if (t.sla.tto !== null) { q.push('1º atendimento no prazo: <b>' + dec(t.sla.tto) + '%</b>'); }
        if (t.sla.ttr !== null) { q.push('Encerramento no prazo: <b>' + dec(t.sla.ttr) + '%</b>'); }
        if (t.rating.avg !== null) { q.push('Nota dos usuários: <b>' + dec(t.rating.avg) + ' de 5</b> (' + pl(t.rating.n, 'avaliação', 'avaliações') + ')'); }
        if (q.length && has('qualidade')) { h += '<p style="margin:14px 0 0;font-size:14px">' + q.join(' &nbsp;·&nbsp; ') + (t.sla.tto !== null || t.sla.ttr !== null ? ' &nbsp;·&nbsp; Meta do SLA: ' + t.sla.goal + '%' : '') + '</p>'; }
        var c = t.chart.rows, max = Math.max.apply(null, c.map(function (x) { return Math.max(x.new, x.done); }).concat([1]));
        if (has('grafico') && c.length > 1 && t.new + t.done > 0) {
            var few = c.length <= 16;
            h += '<h3>Abertos e resolvidos por ' + t.chart.by + '</h3><div class="sr-leg"><span><i class="n"></i>Abertos</span><span><i class="d"></i>Resolvidos</span></div><div class="sr-chart">' + c.map(function (x) {
                var bar = function (n, k) { return '<i class="' + k + '" style="height:' + Math.round(n * 86 / max) + '%">' + (few && n ? '<span>' + n + '</span>' : '') + '</i>'; };
                return '<div title="' + x.label + ': ' + pl(x.new, 'aberto', 'abertos') + ', ' + pl(x.done, 'resolvido', 'resolvidos') + '"><div class="sr-bars">' + bar(x.new, 'n') + bar(x.done, 'd') + '</div><small>' + x.label + '</small></div>';
            }).join('') + '</div>';
        }
        if (has('abertos') && t.open_rows.length) {
            h += '<h3>Em aberto</h3>' + table([{ t: '#', c: 'num' }, 'Chamado', { t: 'Responsável', c: 'hide-s' }, { t: 'Prioridade', c: 'hide-s' }, 'Prazo'], t.open_rows, function (r) {
                return '<td class="num">' + esc(r.number) + '</td><td>' + link(r) + '<small>' + esc(r.area) + '</small></td><td class="hide-s">' + esc(r.who) + '</td><td class="hide-s">' + esc(r.priority) + '</td><td>' + (r.late && !r.late_days ? '<span class="sr-tag is-bad">Venceu hoje</span>' : lateTag(r)) + '</td>';
            });
        }
        var cats = has('assuntos') && t.categories.length ? '<div><h3>Assuntos mais abertos</h3>' + hbars(t.categories, function (x) { return x.n; }, t.categories[0].n) + '</div>' : '';
        var ppl = has('responsaveis') && t.people.length ? '<div><h3>Por responsável</h3><table class="sr-table sr-nums"><thead><tr><th>Pessoa</th><th>Resolvidos</th><th>Em aberto</th></tr></thead><tbody>' + t.people.map(function (p) { return '<tr><td>' + esc(p.name) + '</td><td>' + p.done + '</td><td>' + p.open + '</td></tr>'; }).join('') + '</tbody></table></div>' : '';
        return h + (cats || ppl ? '<div class="sr-two' + (cats && ppl ? '' : ' is-one') + '">' + cats + ppl + '</div>' : '') + END;
    }
    function load(list) {
        return (list.length ? table(['Pessoa', { t: 'Demandas', c: 'hide-s' }, { t: '', c: 'hide-s' }, 'Ocupação'], list, function (c) {
            var k = { ok: 'is-ok', warn: 'is-warn', bad: 'is-bad' }[c.status];
            return '<td><b>' + esc(c.name) + '</b></td><td class="hide-s">' + esc(c.mix) + '<small>' + esc(c.reason) + '</small></td><td class="hide-s" style="width:22%;vertical-align:middle"><span class="sr-track"><i class="' + k + '" style="width:' + Math.min(100, c.pct) + '%"></i></span></td><td><span class="sr-tag ' + k + '">' + c.pct + '% · ' + esc(c.label) + '</span></td>';
        }) : '<p class="sr-none">Ninguém com demanda em aberto.</p>');
    }
    // Cada tipo na sua tabela: chamado e melhoria nunca na mesma lista
    var LATE = [['Chamado', 'Chamados', 'ticket'], ['Melhoria', 'Melhorias', 'bulb'], ['Projeto', 'Projetos', 'briefcase'], ['Tarefa', 'Tarefas de projeto', 'checklist']];
    function late(list) {
        return LATE.map(function (k) {
            var mine = (list || []).filter(function (r) { return r.kind === k[0]; });
            return mine.length ? '<h3 class="sr-late-h"><i class="ti ti-' + k[2] + '"></i> ' + k[1] + ' <em>' + mine.length + '</em></h3>' + table(['Item', { t: 'Responsável', c: 'hide-s' }, { t: 'Prazo', c: 'hide-s' }, 'Atraso'], mine, function (r) {
                return '<td>' + (r.number ? '<b>' + esc(r.number) + '</b> ' : '') + link(r) + (r.sub ? '<small>' + esc(r.sub) + '</small>' : '') + '</td><td class="hide-s">' + esc(r.who) + '</td><td class="hide-s">' + r.due_txt + '</td><td><span class="sr-tag is-bad">' + (r.late_days ? pl(r.late_days, 'dia', 'dias') : 'hoje') + '</span></td>';
            }) : '';
        }).join('');
    }
    var NAMES = { atrasados: ['Atrasados', 'clock-exclamation'], melhorias: ['Melhorias', 'bulb'], projetos: ['Projetos', 'briefcase'], chamados: ['Chamados', 'ticket'], ocupacao: ['Ocupação da equipe', 'users'] };
    function section(id, r, all) {
        var d = r.data, b = all ? ['qualidade', 'grafico', 'abertos', 'assuntos', 'responsaveis'] : r.text.blocos || [];
        return { atrasados: function () { return late(d.late); }, melhorias: function () { return improvements(d.improvements); }, projetos: function () { return projects(d.projects); }, chamados: function () { return tickets(d.tickets, b); }, ocupacao: function () { return load(d.load); } }[id]();
    }
    function draw(r, fresh, all) {
        report = r;
        var d = r.data, t = r.text, writing = r.status === 'writing', out = false;
        show('doc');
        var secs = (writing ? [] : t.secoes || []).map(function (s) {
            if (s.modo === 'fora' && !all) { out = true; return ''; }
            var brief = s.modo === 'resumido' && !all;
            out = out || brief;
            // Tabela sem numeros proprios: resumida mostra so as 3 primeiras linhas
            ROWS = brief ? 3 : 8;
            return '<section class="sr-sec' + (brief ? ' is-brief' : '') + '"><h2><i class="ti ti-' + NAMES[s.id][1] + '"></i> ' + NAMES[s.id][0] + '</h2>' + (s.leitura ? '<p class="sr-read">' + esc(s.leitura) + '</p>' : '') + section(s.id, r, all)
                + (brief && s.id !== 'atrasados' && s.id !== 'ocupacao' ? '<button type="button" class="sr-more" data-open-sec><i class="ti ti-chevron-down"></i> Ver detalhes</button>' : '') + '</section>';
        }).join('');
        ROWS = 8;
        if (writing) { secs = ['melhorias', 'projetos', 'chamados'].filter(function (k) { var v = d[{ melhorias: 'improvements', projetos: 'projects', chamados: 'tickets' }[k]]; return v && v.length !== 0; }).map(function (k) { return '<section class="sr-sec"><h2><i class="ti ti-' + NAMES[k][1] + '"></i> ' + NAMES[k][0] + '</h2>' + section(k, r, true) + '</section>'; }).join(''); }
        $('sr-doc').innerHTML = '<div class="sr-tools"><button type="button" class="sr-btn" data-do="home"><i class="ti ti-arrow-left"></i> Voltar</button><span class="sp"></span>'
            + '<button type="button" class="sr-btn" data-do="again" title="Mesmas respostas, números de agora"><i class="ti ti-refresh"></i> Atualizar</button><button type="button" class="sr-btn" data-do="new"><i class="ti ti-plus"></i> Novo</button><button type="button" class="sr-btn is-main" data-do="print"><i class="ti ti-printer"></i> Imprimir ou salvar PDF</button></div>'
            + '<div class="sr-paper' + (fresh ? ' is-new' : '') + '"><header class="sr-head"><div class="sr-head-t"><span>Status Report</span><h1>' + esc(t.titulo || (writing ? 'Preparando os destaques' : d.who)) + '</h1></div><ul><li><i class="ti ti-calendar"></i> ' + esc(d.range) + '</li><li><i class="ti ti-users"></i> ' + esc(d.who) + '</li><li><i class="ti ti-clock"></i> Gerado em ' + esc(d.at) + '</li></ul></header><div class="sr-in">'
            + (writing ? skeleton() : top(r)) + secs
            + (!writing && out ? '<footer class="sr-out"><i class="ti ti-sparkles"></i><p>' + (t.fora ? esc(t.fora) : 'Algumas partes foram resumidas para o relatório ficar direto.') + '</p><button type="button" class="sr-btn" data-do="all">Mostrar tudo</button></footer>' : '') + '</div></div>';
        document.title = 'Status Report ' + d.range;
        if (writing) { poll(r.id); }
    }
    function poll(id) {
        clearTimeout(pollTimer);
        pollTimer = setTimeout(function () {
            call('?poll=' + id).then(function (p) {
                if (!report || report.id !== id || $('sr-doc').hidden) { return; }
                if (p.status === 'writing') { return poll(id); }
                report.status = p.status; report.text = p.text;
                draw(report, true);
            }).catch(function () { poll(id); });
        }, 1500);
    }
    $('sr-doc').addEventListener('click', function (e) {
        var b = e.target.closest('[data-do]'), m = e.target.closest('[data-more]');
        if (m) { m.previousElementSibling.querySelectorAll('tr[hidden]').forEach(function (t) { t.hidden = false; }); m.remove(); }
        var o = e.target.closest('[data-open-sec]');
        if (o) { o.closest('.sr-sec').classList.remove('is-brief'); o.remove(); }
        if (!b) { return; }
        if (b.dataset.do === 'home') { home(true); }
        if (b.dataset.do === 'new') { address(0); start(); }
        if (b.dataset.do === 'again') { trail = []; ctx = null; create(report.params); }
        if (b.dataset.do === 'all') { draw(report, false, true); }
        if (b.dataset.do === 'print') { window.print(); }
    });
    window.addEventListener('popstate', function () { var id = +(new URLSearchParams(location.search).get('r') || 0); if (id) { openReport(id); } else { home(); } });

    // Como esta agora, na tela inicial
    call('?context=1&period=month&who=0').then(function (d) {
        var c = d.context, l = [], add = function (n, a, b, bad) { if (n) { l.push('<li' + (bad ? ' class="is-late"' : '') + '><b>' + n + '</b> ' + (n === 1 ? a : b) + '</li>'); } };
        add(c.tickets.open, 'chamado em aberto', 'chamados em aberto');
        if (c.improvements) { add(c.improvements.open, 'melhoria em aberto', 'melhorias em aberto'); }
        add(c.projects.filter(function (p) { return !p.closed; }).length, 'projeto em aberto', 'projetos em aberto');
        // Atrasos de cada tipo a parte
        add(c.tickets.late, 'chamado fora do prazo', 'chamados fora do prazo', true);
        if (c.improvements) { add(c.improvements.late, 'melhoria atrasada', 'melhorias atrasadas', true); }
        add(c.projects.filter(function (p) { return p.late; }).length, 'projeto atrasado', 'projetos atrasados', true);
        $('sr-pulse').innerHTML = l.join('');
    }).catch(function () {});
    recent(boot.recent);
    if (boot.open) { openReport(boot.open); }
})();

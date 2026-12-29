/* Cofre > Usuarios da Ativa: arquivos da VPN. Varios de uma vez (o dono vem do
   atv.nome.sobrenome no nome do arquivo ou da pasta) ou direto na linha da pessoa.
   Sempre mostra de quem e cada um antes de gravar. */
(function () {
    'use strict';
    var dlg = document.getElementById('ac-vpn');
    if (!dlg) { return; }
    var url = dlg.getAttribute('data-url');
    var $ = function (s) { return dlg.querySelector(s); };
    var person = null;   // {id, name} quando aberto pela linha
    var groups = [];     // {name, folder, items: [{path, file}], id, person, why, has}
    var changed = false;
    var busy = false;
    var labels = {};

    var el = function (tag, cls, text) { var e = document.createElement(tag); if (cls) { e.className = cls; } if (text !== undefined) { e.textContent = text; } return e; };
    var icon = function (n) { return el('i', 'ti ' + n); };
    var plural = function (n) { return n + (n === 1 ? ' arquivo' : ' arquivos'); };
    var say = function (text, bad) { var m = $('.ac-vpn-msg'); m.textContent = text || ''; m.classList.toggle('is-bad', !!bad); };
    var api = function (body, id) {
        var meta = document.querySelector('meta[property="glpi:csrf_token"]');
        return fetch(url + (id && !body ? '?id=' + id : ''), { method: body ? 'POST' : 'GET', body: body, credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest', 'X-Glpi-Csrf-Token': meta ? meta.getAttribute('content') : '' } })
            .then(function (r) {
                if (r.status === 423) { location.reload(); throw new Error('O cofre fechou.'); }
                return r.text();
            }).then(function (t) {
                var d;
                try { d = JSON.parse(t); } catch (e) { throw new Error('O GLPI não respondeu direito. Atualize a página e tente de novo.'); }
                if (!d.ok) { throw new Error(d.error || 'Não deu certo.'); }
                return d;
            });
    };
    var form = function (o) { var f = new FormData(); Object.keys(o).forEach(function (k) { f.append(k, o[k]); }); return f; };

    // Pessoas da lista para escolher quando o nome do arquivo nao diz de quem e
    var list = document.getElementById('ac-vpn-people');
    JSON.parse(document.getElementById('ac-vpn-data').textContent).forEach(function (p) {
        var l = p.name + (p.vpn ? ' · ' + p.vpn : '');
        if (labels[l]) { l += ' · nº ' + p.id; }
        labels[l] = p.id;
        var o = el('option'); o.value = l; list.appendChild(o);
    });

    var drawFiles = function (files) {
        var box = $('.ac-vpn-files');
        box.textContent = '';
        box.hidden = !person;
        if (!person) { return; }
        if (!files.length) { box.appendChild(el('p', 'ac-vpn-none', 'Nenhum arquivo da VPN ainda.')); return; }
        files.forEach(function (f) {
            var row = el('div', 'ac-vpn-file');
            row.appendChild(icon('ti-file-certificate'));
            var t = el('span'); t.appendChild(el('b', '', f.path)); t.appendChild(el('small', '', [f.size, f.date, f.by].filter(Boolean).join(' · '))); row.appendChild(t);
            var a = el('a', 'ac-vault-mini'); a.href = url + '?id=' + person.id + '&get=' + f.id; a.title = 'Baixar'; a.setAttribute('aria-label', 'Baixar ' + f.path); a.appendChild(icon('ti-download')); row.appendChild(a);
            var x = el('button', 'ac-vault-mini is-del'); x.type = 'button'; x.title = 'Tirar'; x.setAttribute('aria-label', 'Tirar ' + f.path); x.appendChild(icon('ti-trash'));
            x.addEventListener('click', function () {
                if (busy || !confirm('Tirar o arquivo "' + f.path + '" do cofre?')) { return; }
                api(form({ 'do': 'remove', id: person.id, file: f.id })).then(function (d) { changed = true; drawFiles(d.files); }).catch(function (e) { say(e.message, true); });
            });
            row.appendChild(x);
            box.appendChild(row);
        });
    };

    var draw = function () {
        var body = $('.ac-vpn-rows');
        body.textContent = '';
        var ready = 0, total = 0;
        groups.forEach(function (g, i) {
            var row = el('div', 'ac-vpn-row' + (g.id ? '' : ' is-miss'));
            row.appendChild(icon(g.folder ? 'ti-folder' : 'ti-file'));
            var t = el('span'); t.appendChild(el('b', '', g.name));
            t.appendChild(el('small', '', (g.folder ? 'Pasta · ' + plural(g.items.length) : 'Arquivo') + (g.has ? ' · já existe, vai trocar pelo novo' : '')));
            row.appendChild(t);
            var who = el('span', 'ac-vpn-who');
            if (g.id && !g.picked) {
                who.appendChild(el('b', '', g.person));
                if (g.why) { who.appendChild(el('small', 'is-warn', g.why)); }
                if (g.other) { who.appendChild(el('small', 'is-warn', 'Pelo nome, parece ser de ' + g.other)); }
            } else {
                var inp = el('input'); inp.setAttribute('list', 'ac-vpn-people'); inp.placeholder = 'Escolha a pessoa'; inp.value = g.label || '';
                inp.setAttribute('aria-label', 'Pessoa de ' + g.name);
                inp.addEventListener('change', function () { g.label = inp.value; g.id = labels[inp.value] || 0; g.picked = true; draw(); });
                who.appendChild(inp);
                if (!g.id) { who.appendChild(el('small', 'is-warn', g.why)); }
            }
            row.appendChild(who);
            var x = el('button', 'ac-vault-mini'); x.type = 'button'; x.title = 'Não anexar'; x.setAttribute('aria-label', 'Não anexar ' + g.name); x.appendChild(icon('ti-x'));
            x.addEventListener('click', function () { if (!busy) { groups.splice(i, 1); draw(); } });
            row.appendChild(x);
            body.appendChild(row);
            total += g.items.length;
            if (g.id) { ready += g.items.length; }
        });
        body.hidden = !groups.length;
        var go = $('.ac-vpn-go');
        go.disabled = busy || !ready;
        go.lastElementChild.textContent = ready ? ' Anexar ' + (total > ready ? ready + ' de ' : '') + plural(total) : ' Anexar';
        if (!busy) { say(total > ready ? plural(total - ready) + ' sem pessoa: não ' + (total - ready === 1 ? 'vai ser anexado' : 'vão ser anexados') + '. Escolha de quem é, no começo da lista.' : '', total > ready); }
    };

    // Pasta ou arquivo com atv.nome.sobrenome = um grupo; o caminho comeca nele
    // (pasta de fora chamada so "ATV-VPNs" nao conta)
    var add = function (entries) {
        if (busy) { return; }
        var by = {};
        groups.forEach(function (g) { by[g.name] = g; });
        var fresh = [];
        entries.forEach(function (e) {
            if (/(^|\/)(thumbs\.db|desktop\.ini|\.ds_store)$/i.test(e.path)) { return; }
            var parts = e.path.split('/').filter(Boolean);
            var at = parts.findIndex(function (p) { return /(^|[^a-z0-9])atv[._-][a-z0-9-]+[._][a-z0-9]/i.test(p); });
            if (at < 0) { at = Math.max(0, parts.length - 2); }
            var name = parts[at];
            var g = by[name];
            if (!g) { g = by[name] = { name: name, folder: at < parts.length - 1, items: [], id: 0, person: '', why: '' }; groups.push(g); fresh.push(g); }
            var path = parts.slice(at).join('/');
            g.items = g.items.filter(function (x) { return x.path !== path; });
            g.items.push({ path: path, file: e.file });
        });
        if (!fresh.length) { draw(); return; }
        say('Conferindo de quem é cada um…');
        api(form({ 'do': 'match', names: JSON.stringify(fresh.map(function (g) { return g.name; })) })).then(function (d) {
            d.items.forEach(function (m, i) {
                var g = fresh[i];
                g.why = m.why; g.has = m.has; g.id = m.id; g.person = m.person;
                if (person) {
                    g.other = m.id && m.id !== person.id ? m.person : '';
                    if (g.other) { g.has = false; }
                    g.id = person.id; g.person = person.name; g.why = '';
                }
            });
            // Os que precisam de escolha ou conferencia primeiro
            var rank = function (g) { return g.id ? (g.why || g.other ? 1 : 2) : 0; };
            groups.sort(function (a, b) { return rank(a) - rank(b); });
            draw();
        }).catch(function (e) { groups = groups.filter(function (g) { return fresh.indexOf(g) < 0; }); draw(); say(e.message, true); });
    };

    // Arrastar pasta: le tudo dentro dela (o navegador entrega em blocos de 100)
    var walk = function (entry, base) {
        return new Promise(function (ok, bad) {
            if (entry.isFile) { entry.file(function (f) { ok([{ path: base + f.name, file: f }]); }, bad); return; }
            var rd = entry.createReader(), all = [];
            var next = function () {
                rd.readEntries(function (list) {
                    if (!list.length) { Promise.all(all).then(function (r) { ok([].concat.apply([], r)); }, bad); return; }
                    list.forEach(function (e) { all.push(walk(e, base + entry.name + '/')); });
                    next();
                }, bad);
            };
            next();
        });
    };
    var dropped = function (dt) {
        var entries = [].slice.call(dt.items || []).map(function (i) { return i.webkitGetAsEntry ? i.webkitGetAsEntry() : null; }).filter(Boolean);
        if (!entries.length) { add([].slice.call(dt.files).map(function (f) { return { path: f.name, file: f }; })); return; }
        Promise.all(entries.map(function (e) { return walk(e, ''); })).then(function (r) { add([].concat.apply([], r)); }).catch(function () { say('Não foi possível ler a pasta.', true); });
    };

    var show = function (p) {
        person = p; groups = []; changed = false;
        $('h3 span').textContent = p ? 'Arquivos da VPN de ' + p.name : 'Anexar arquivos da VPN';
        $('.ac-vpn-help').textContent = p ? 'Tudo o que você anexar aqui fica com esta pessoa.' : 'Solte vários arquivos ou pastas de uma vez. Cada um vai para a pessoa do atv.nome.sobrenome que está no nome.';
        drawFiles([]); draw();
        if (p) { $('.ac-vpn-files').textContent = 'Carregando…'; api(null, p.id).then(function (d) { drawFiles(d.files); }).catch(function (e) { say(e.message, true); }); }
        dlg.showModal();
    };
    document.addEventListener('click', function (ev) {
        var b = ev.target.closest('[data-vpnfiles]');
        if (b) { show(b.getAttribute('data-vpnfiles') ? JSON.parse(b.getAttribute('data-vpnfiles')) : null); }
    });

    var drop = $('.ac-vault-drop');
    ['dragenter', 'dragover'].forEach(function (n) { dlg.addEventListener(n, function (e) { e.preventDefault(); drop.classList.add('is-over'); }); });
    dlg.addEventListener('dragleave', function (e) { if (!dlg.contains(e.relatedTarget)) { drop.classList.remove('is-over'); } });
    dlg.addEventListener('drop', function (e) { e.preventDefault(); drop.classList.remove('is-over'); dropped(e.dataTransfer); });
    dlg.querySelectorAll('input[type=file]').forEach(function (inp) {
        inp.addEventListener('change', function () {
            add([].slice.call(inp.files).map(function (f) { return { path: f.webkitRelativePath || f.name, file: f }; }));
            inp.value = '';
        });
    });
    $('[data-pickdir]').addEventListener('click', function () { $('input[webkitdirectory]').click(); });

    // Em partes de ate 10 arquivos ou 8 MB, para nao passar do limite do servidor
    $('.ac-vpn-go').addEventListener('click', function () {
        var parts = [];
        groups.forEach(function (g) {
            if (!g.id) { return; }
            var cur = null;
            g.items.forEach(function (it) {
                if (!cur || cur.items.length >= 10 || cur.size + it.file.size > 8388608) { cur = { g: g, items: [], size: 0 }; parts.push(cur); }
                cur.items.push(it); cur.size += it.file.size;
            });
        });
        if (!parts.length || busy) { return; }
        busy = true; draw();
        var total = parts.reduce(function (n, p) { return n + p.items.length; }, 0), done = 0, saved = 0, errors = [], bad = [];
        parts.reduce(function (prev, p) {
            return prev.then(function () {
                say('Anexando ' + (done + 1) + ' de ' + total + '…');
                var f = form({ 'do': 'upload', id: p.g.id, names: JSON.stringify(p.items.map(function (i) { return i.path; })) });
                p.items.forEach(function (i) { f.append('files[]', i.file, i.file.name); });
                return api(f).then(function (d) {
                    saved += d.saved;
                    if (d.errors.length) { errors = errors.concat(d.errors); bad.push(p.g); }
                }).catch(function (e) { errors.push(p.g.name + ': ' + e.message); bad.push(p.g); }).then(function () { done += p.items.length; });
            });
        }, Promise.resolve()).then(function () {
            busy = false;
            changed = changed || saved > 0;
            // Fica na tela so o que falta: sem pessoa ou com erro
            groups = groups.filter(function (g) { return !g.id || bad.indexOf(g) >= 0; });
            if (!errors.length && !groups.length && !person) { dlg.close(); return; }
            draw();
            if (person) { api(null, person.id).then(function (d) { drawFiles(d.files); }).catch(function () {}); }
            var text = saved ? plural(saved) + (saved === 1 ? ' anexado.' : ' anexados.') : '';
            say((text + ' ' + (errors.length ? 'Não entraram: ' + errors.join('; ') : (groups.length ? 'Estes ainda não foram: escolha a pessoa e clique em Anexar.' : ''))).trim(), errors.length > 0 || groups.length > 0);
        });
    });
    dlg.addEventListener('cancel', function (e) { if (busy) { e.preventDefault(); } });
    $('[data-vpnclose]').addEventListener('click', function () { if (!busy) { dlg.close(); } });
    dlg.addEventListener('close', function () { if (changed) { location.reload(); } });
})();

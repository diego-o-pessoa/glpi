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
    var notice = '';     // pasta que nao deu para ler: fica na mensagem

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
    // .zip simples (sem comprimir), montado no navegador: a pasta vira um arquivo so
    var crcTable = null;
    var crc = function (b) {
        if (!crcTable) { crcTable = []; for (var n = 0; n < 256; n++) { var c = n; for (var k = 0; k < 8; k++) { c = c & 1 ? 0xEDB88320 ^ (c >>> 1) : c >>> 1; } crcTable[n] = c >>> 0; } }
        var r = 0xFFFFFFFF;
        for (var i = 0; i < b.length; i++) { r = crcTable[(r ^ b[i]) & 255] ^ (r >>> 8); }
        return (r ^ 0xFFFFFFFF) >>> 0;
    };
    var zip = function (items, name) {
        return Promise.all(items.map(function (it) { return it.file.arrayBuffer().then(function (a) { return { path: new TextEncoder().encode(it.path), data: new Uint8Array(a), at: new Date(it.file.lastModified || Date.now()) }; }); })).then(function (list) {
            var out = [], dir = [], pos = 0, dirSize = 0;
            var head = function (f, sum, offset) {
                var central = offset !== undefined, h = new DataView(new ArrayBuffer(central ? 46 : 30)), o = 0;
                var w2 = function (v) { h.setUint16(o, v, true); o += 2; }, w4 = function (v) { h.setUint32(o, v, true); o += 4; };
                w4(central ? 0x02014b50 : 0x04034b50); if (central) { w2(20); }
                w2(20); w2(0x0800); w2(0);
                w2(f.at.getHours() << 11 | f.at.getMinutes() << 5 | f.at.getSeconds() >> 1);
                w2(Math.max(0, f.at.getFullYear() - 1980) << 9 | (f.at.getMonth() + 1) << 5 | f.at.getDate());
                w4(sum); w4(f.data.length); w4(f.data.length); w2(f.path.length); w2(0);
                if (central) { w2(0); w2(0); w2(0); w4(0); w4(offset); }
                return h.buffer;
            };
            list.forEach(function (f) {
                var sum = crc(f.data);
                out.push(head(f, sum), f.path, f.data);
                dir.push(head(f, sum, pos), f.path);
                pos += 30 + f.path.length + f.data.length;
                dirSize += 46 + f.path.length;
            });
            var e = new DataView(new ArrayBuffer(22));
            e.setUint32(0, 0x06054b50, true); e.setUint16(8, list.length, true); e.setUint16(10, list.length, true); e.setUint32(12, dirSize, true); e.setUint32(16, pos, true);
            return new File(out.concat(dir, [e.buffer]), name, { type: 'application/zip' });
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
        var top = body.scrollTop;
        body.textContent = '';
        var ready = 0, total = 0;
        groups.forEach(function (g, i) {
            var row = el('div', 'ac-vpn-row' + (g.id ? '' : ' is-miss') + (g.off ? ' is-off' : ''));
            var ck = el('input'); ck.type = 'checkbox'; ck.checked = !g.off; ck.disabled = busy; ck.setAttribute('aria-label', 'Anexar ' + g.save);
            ck.addEventListener('change', function () { g.off = !ck.checked; draw(); var again = $('.ac-vpn-rows').children[i]; if (again) { again.querySelector('input').focus({ preventScroll: true }); } });
            row.appendChild(ck);
            row.appendChild(icon(g.folder ? 'ti-folder' : 'ti-file'));
            var t = el('span'); t.appendChild(el('b', '', g.save));
            t.appendChild(el('small', '', (g.folder ? 'Pasta com ' + plural(g.items.length) + ', vai em .zip' : 'Arquivo') + (g.has ? ' · já existe, vai trocar pelo novo' : '')));
            row.appendChild(t);
            var who = el('span', 'ac-vpn-who');
            if (g.id && !g.picked) {
                who.appendChild(el('b', '', g.person));
                if (g.why) { who.appendChild(el('small', 'is-warn', g.why)); }
                if (g.other) { who.appendChild(el('small', 'is-warn', 'Pelo nome, parece ser de ' + g.other)); }
                if (!person) {
                    var sw = el('button', 'ac-vpn-swap', 'Trocar pessoa'); sw.type = 'button'; sw.setAttribute('aria-label', 'Trocar a pessoa de ' + g.name);
                    sw.addEventListener('click', function () { if (busy) { return; } g.picked = true; g.label = ''; g.id = 0; g.has = false; draw(); });
                    who.appendChild(sw);
                }
            } else {
                var inp = el('input'); inp.setAttribute('list', 'ac-vpn-people'); inp.placeholder = 'Escolha a pessoa'; inp.value = g.label || '';
                inp.setAttribute('aria-label', 'Pessoa de ' + g.name);
                inp.addEventListener('change', function () { g.label = inp.value; g.id = labels[inp.value] || 0; g.picked = true; g.has = false; draw(); });
                who.appendChild(inp);
                if (!g.id) { who.appendChild(el('small', 'is-warn', g.why)); }
            }
            row.appendChild(who);
            body.appendChild(row);
            if (g.off) { return; }
            total++;
            if (g.id) { ready++; }
        });
        body.scrollTop = top;
        body.hidden = !groups.length;
        // Marcar todos: para escolher varias pastas dentro da pasta de fora
        var all = $('.ac-vpn-all');
        all.hidden = groups.length < 2;
        all.firstElementChild.checked = total === groups.length;
        all.firstElementChild.indeterminate = total > 0 && total < groups.length;
        all.firstElementChild.disabled = busy;
        all.lastElementChild.textContent = 'Marcar todos (' + total + ' de ' + groups.length + ')';
        var go = $('.ac-vpn-go');
        go.disabled = busy || !ready;
        go.lastElementChild.textContent = ready ? ' Anexar ' + (total > ready ? ready + ' de ' : '') + plural(total) : ' Anexar';
        if (!busy) { say((notice ? notice + ' ' : '') + (total > ready ? plural(total - ready) + ' (de ' + total + ' marcados) sem pessoa: não ' + (total - ready === 1 ? 'vai ser anexado' : 'vão ser anexados') + '. Escolha de quem é, no começo da lista.' : (total ? plural(total) + (total === 1 ? ' marcado' : ' marcados') + ' e com pessoa. Confira e clique em Anexar.' : '')), !!notice || total > ready); }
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
            if (at < 0) { at = person ? 0 : Math.max(0, Math.min(1, parts.length - 2)); }
            var name = parts[at];
            var g = by[name];
            var folder = at < parts.length - 1;
            if (!g) { g = by[name] = { name: name, save: name + (folder ? '.zip' : ''), folder: folder, items: [], id: 0, person: '', why: '' }; groups.push(g); fresh.push(g); }
            g.off = false;
            var path = parts.slice(at).join('/');
            g.items = g.items.filter(function (x) { return x.path !== path; });
            g.items.push({ path: path, file: e.file });
        });
        if (!fresh.length) { draw(); return; }
        say('Conferindo de quem é cada um…');
        api(form({ 'do': 'match', names: JSON.stringify(fresh.map(function (g) { return g.save; })) })).then(function (d) {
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
        // So as pastas passam pela leitura; os arquivos soltos vem direto da lista do
        // navegador (um item sem "entry" ou com erro nao pode sumir nem derrubar os outros)
        var dirs = [].slice.call(dt.items || []).map(function (i) { return i.webkitGetAsEntry ? i.webkitGetAsEntry() : null; }).filter(function (e) { return e && e.isDirectory; });
        var names = dirs.map(function (d) { return d.name; });
        var loose = [].slice.call(dt.files).filter(function (f) { return names.indexOf(f.name) < 0; }).map(function (f) { return { path: f.name, file: f }; });
        var lost = [];
        Promise.all(dirs.map(function (d) { return walk(d, '').catch(function () { lost.push(d.name); return []; }); })).then(function (r) {
            var all = loose.concat([].concat.apply([], r));
            notice = lost.length ? 'Não foi possível ler: ' + lost.join(', ') + '. Tente por Selecionar › Pasta.' : (all.length ? '' : 'Nenhum arquivo recebido. De dentro de um .zip, extraia antes de arrastar.');
            if (all.length) { add(all); } else { draw(); }
        });
    };

    var show = function (p) {
        person = p; groups = []; changed = false; notice = '';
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
    // Colar (Ctrl+V): o unico jeito de escolher varias pastas marcadas no Windows sem arrastar
    document.addEventListener('paste', function (e) {
        if (!dlg.open || busy || !e.clipboardData || !e.clipboardData.files.length) { return; }
        e.preventDefault();
        dropped(e.clipboardData);
    });
    dlg.querySelectorAll('input[type=file]').forEach(function (inp) {
        inp.addEventListener('change', function () {
            add([].slice.call(inp.files).map(function (f) { return { path: f.webkitRelativePath || f.name, file: f }; }));
            inp.value = '';
        });
    });
    // Um botao so: o navegador nao tem janela que marque arquivos e pastas juntos
    var pick = $('[data-vpnmenu]');
    var menu = function (on) { $('.ac-vpn-menu').hidden = !on; pick.setAttribute('aria-expanded', on ? 'true' : 'false'); };
    pick.addEventListener('click', function () { menu($('.ac-vpn-menu').hidden); });
    dlg.addEventListener('click', function (e) { if (!e.target.closest('.ac-vpn-pick')) { menu(false); } });
    $('.ac-vpn-all input').addEventListener('change', function (e) { groups.forEach(function (g) { g.off = !e.target.checked; }); draw(); });
    dlg.querySelectorAll('[data-vpnpick]').forEach(function (b) {
        b.addEventListener('click', function () { menu(false); $('[data-vpnin="' + b.getAttribute('data-vpnpick') + '"]').click(); });
    });

    // Um por vez: arquivo como esta, pasta em .zip
    $('.ac-vpn-go').addEventListener('click', function () {
        var parts = groups.filter(function (g) { return g.id && !g.off; });
        if (!parts.length || busy) { return; }
        busy = true; notice = ''; menu(false); draw();
        var saved = 0, errors = [], bad = [];
        parts.reduce(function (prev, g, n) {
            return prev.then(function () {
                say('Anexando ' + (n + 1) + ' de ' + parts.length + '…');
                return (g.folder ? zip(g.items, g.save) : Promise.resolve(g.items[0].file)).then(function (file) {
                    var f = form({ 'do': 'upload', id: g.id, names: JSON.stringify([g.save]) });
                    f.append('files[]', file, g.save);
                    return api(f);
                }).then(function (d) {
                    saved += d.saved;
                    if (d.errors.length) { errors = errors.concat(d.errors); bad.push(g); }
                }).catch(function (e) { errors.push(g.save + ': ' + (e.name === 'NotReadableError' || e.name === 'NotFoundError' ? 'não foi possível ler no computador' : e.message)); bad.push(g); });
            });
        }, Promise.resolve()).then(function () {
            busy = false;
            changed = changed || saved > 0;
            // Fica na tela so o que falta: sem pessoa ou com erro
            groups = groups.filter(function (g) { return !g.off && (!g.id || bad.indexOf(g) >= 0); });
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

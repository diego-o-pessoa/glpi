// Janet IA: Status Report em PowerPoint. Le os slides ja montados na tela (.sd, folha de
// 1280 x 720) e recria cada parte como item nativo: titulo, textos, formas, tabelas e
// grafico, tudo editavel. A biblioteca (vendor/pptxgen.bundle.js) so carrega no clique.
window.SrPptx = (function () {
    'use strict';
    var IN = 1 / 96, PT = .75, FONT = 'Calibri', GROW = 1.07; // Calibri e mais estreita que a letra da tela
    var hex = function (n) { return ('0' + Math.round(n).toString(16)).slice(-2); };
    // Cor do CSS em RRGGBB; transparente = null
    function color(c) {
        var m = /rgba?\(([^)]+)\)/.exec(c || ''), v = m ? m[1].split(/[ ,\/]+/).map(parseFloat) : null;
        return !v || v[3] === 0 ? null : (hex(v[0]) + hex(v[1]) + hex(v[2])).toUpperCase();
    }
    var css = function (el, p) { return getComputedStyle(el, p); };
    var num = function (v) { return parseFloat(v) || 0; };
    var isIcon = function (el) { return el.classList.contains('ti'); };
    var isInline = function (el) { return !isIcon(el) && !color(css(el).backgroundColor) && /^inline/.test(css(el).display) || el.tagName === 'BR'; };
    var hasText = function (el) { return [].some.call(el.childNodes, function (n) { return n.nodeType === 3 && n.data.trim(); }); };

    function load(src) {
        return new Promise(function (ok, no) {
            if (window.PptxGenJS) { return ok(); }
            var s = document.createElement('script');
            s.src = src; s.onload = function () { ok(); }; s.onerror = function () { s.remove(); no(new Error('Não consegui carregar o gerador do PowerPoint.')); };
            document.head.appendChild(s);
        });
    }
    function picture(img) {
        var c = document.createElement('canvas');
        c.width = img.naturalWidth; c.height = img.naturalHeight;
        c.getContext('2d').drawImage(img, 0, 0);
        return c.toDataURL('image/png');
    }
    // Icone da fonte do GLPI vira imagem, com folga para nao ficar serrilhado
    var icons = {};
    function icon(el) {
        var s = css(el), b = css(el, '::before'), ch = (b.content || '').replace(/^["']|["']$/g, ''), key = ch + s.color + s.webkitTextStrokeWidth;
        if (!ch || ch === 'none') { return null; }
        if (!icons[key]) {
            var c = document.createElement('canvas'), x = c.getContext('2d'), line = num(s.webkitTextStrokeWidth) / num(s.fontSize) * 192;
            c.width = c.height = 192;
            x.font = b.fontWeight + ' 192px ' + (b.fontFamily || s.fontFamily); x.textAlign = 'center'; x.textBaseline = 'middle';
            x.fillStyle = x.strokeStyle = s.color; x.lineWidth = line;
            x.fillText(ch, 96, 96);
            if (line) { x.strokeText(ch, 96, 96); }
            icons[key] = c.toDataURL('image/png');
        }
        return icons[key];
    }

    function convert(pres, sd, no) {
        var base = sd.getBoundingClientRect(), k = base.width / 1280, ops = [], zoom = num((sd.querySelector('.sd-z') || sd).style.zoom) || 1;
        var isCover = sd.classList.contains('sd-cover'), out = pres.addSlide({ masterName: isCover ? 'Capa' : 'Conteudo' });
        var rect = function (r) { return { x: (r.left - base.left) / k, y: (r.top - base.top) / k, w: r.width / k, h: r.height / k }; };
        var of = function (el) { return rect(el.getBoundingClientRect()); };
        var scale = function (el) { return el.closest('.sd-z') ? zoom : 1; };
        var inch = function (r, o) { o = o || {}; o.x = r.x * IN; o.y = r.y * IN; o.w = Math.max(r.w, .5) * IN; o.h = Math.max(r.h, .5) * IN; return o; };
        var put = function (z, f) { ops.push({ z: z, i: ops.length, f: f }); };
        var size = function (el) { return Math.round(num(css(el).fontSize) * scale(el) * PT * GROW * 2) / 2; };

        // Trechos do texto com cor, negrito e tamanho de cada um
        function runs(el) {
            var list = [], brk = function () { if (list.length) { list[list.length - 1].options.breakLine = true; } };
            (function walk(n, own) {
                [].forEach.call(n.childNodes, function (c) {
                    if (c.nodeType === 3) {
                        var t = c.data.replace(/[ \t\r\n]+/g, ' '), s = css(own);
                        if (!list.length || list[list.length - 1].options.breakLine) { t = t.replace(/^ /, ''); }
                        if (!t) { return; }
                        if (s.textTransform === 'uppercase') { t = t.toUpperCase(); }
                        list.push({ text: t, options: { color: color(s.color) || '1E293B', bold: num(s.fontWeight) >= 600, fontSize: size(own), fontFace: FONT } });
                    } else if (c.tagName === 'BR') {
                        brk();
                    } else if (c.nodeType === 1 && !isIcon(c) && !color(css(c).backgroundColor)) {
                        var block = css(c).display === 'block';
                        if (block) { brk(); }
                        walk(c, c);
                        if (block) { brk(); }
                    }
                });
            })(el, el);
            if (list.length) { list[list.length - 1].text = list[list.length - 1].text.replace(/ $/, ''); delete list[list.length - 1].options.breakLine; }
            return cut(el, list);
        }
        // Texto que a tela corta com reticencias sai cortado igual
        function cut(el, list) {
            var s = css(el), a = el.querySelector('a'), c = a && css(a).webkitLineClamp !== 'none' ? a : el, part = 1;
            if (css(c).webkitLineClamp !== 'none' && c.scrollHeight > c.clientHeight + 3) { part = c.clientHeight / c.scrollHeight; }
            if (s.whiteSpace === 'nowrap' && s.overflowX === 'hidden' && el.scrollWidth > el.clientWidth + 1) { part = el.clientWidth / el.scrollWidth; }
            if (part === 1) { return list; }
            var left = Math.floor(list.reduce(function (n, r) { return n + r.text.length; }, 0) * part) - 1;
            return list.filter(function (r) {
                if (left <= 0) { return false; }
                if (r.text.length > left) { r.text = r.text.slice(0, left).trim() + '…'; }
                left -= r.text.length;
                return true;
            });
        }
        // Area ocupada so pelas letras (sem icones e formas ao lado)
        function area(el) {
            var box = null, w = document.createTreeWalker(el, NodeFilter.SHOW_TEXT), n, r = document.createRange();
            while ((n = w.nextNode())) {
                if (!n.data.trim()) { continue; }
                r.selectNodeContents(n);
                [].forEach.call(r.getClientRects(), function (q) {
                    if (!q.width) { return; }
                    box = box ? { left: Math.min(box.left, q.left), top: Math.min(box.top, q.top), right: Math.max(box.right, q.right), bottom: Math.max(box.bottom, q.bottom) } : { left: q.left, top: q.top, right: q.right, bottom: q.bottom };
                });
            }
            return box && rect({ left: box.left, top: box.top, width: box.right - box.left, height: box.bottom - box.top });
        }
        function inner(el) {
            var r = of(el), s = css(el), z = scale(el), l = num(s.paddingLeft) * z, t = num(s.paddingTop) * z;
            return { x: r.x + l, y: r.y + t, w: r.w - l - num(s.paddingRight) * z, h: r.h - t - num(s.paddingBottom) * z };
        }
        var lead = function (el) { var s = css(el); return (num(s.lineHeight) || num(s.fontSize) * 1.4) * scale(el); };

        function text(el, z) {
            var list = runs(el), a = area(el), i = inner(el), s = css(el), line = lead(el);
            if (!list.length || !a) { return; }
            var one = a.h < line * 1.5, o = { margin: 0, isTextBox: true, align: s.textAlign === 'center' || el.classList.contains('sd-pill') ? 'center' : el.matches('.sd-pb > b, .sd-hb > b, .sd-strip > div:first-child > b, .sd-col h3 small') ? 'right' : 'left', valign: one || el.closest('.sd-box') ? 'middle' : 'top', wrap: !one };
            if (el.querySelector('.ti')) { a.x += 5; a.w -= 5; }
            // Bolinha da lista: paragrafo com marcador de verdade
            var li = el.closest('li'), dot = li && css(li, '::before').content.indexOf('•') >= 0;
            if (dot) {
                var from = of(li).x + (css(li, '::before').position === 'absolute' ? 2 * scale(li) : 0), gap = Math.max(8, a.x - from);
                list[0].options.bullet = { indent: gap * PT }; i.w += i.x - from; i.x = from;
                a.w += a.x - from; a.x = from;
            }
            if (!one) { o.lineSpacing = Math.round(line * PT * 10) / 10; }
            var r = { x: o.align === 'center' ? i.x : a.x, y: one ? a.y : i.y, w: o.align === 'center' ? i.w : i.x + i.w - a.x, h: one ? a.h : Math.max(i.h, a.h) };
            if (o.align === 'right') { r.x = a.x; r.w = a.w; }
            if (r.w < a.w) { r.x = a.x; r.w = a.w; }
            put(z, function () { out.addText(list, inch(r, o)); });
        }
        // Listas e riscos sem icone ao lado: uma caixa so, um paragrafo por item
        function group(el, items, z) {
            var list = [], i = inner(el), first = area(items[0]), dot = items[0].tagName === 'LI' && css(items[0], '::before').content.indexOf('•') >= 0;
            if (!first) { return; }
            items.forEach(function (it) {
                var l = runs(it), s = css(it), after = (num(s.marginBottom) + num(s.paddingBottom) + num(s.paddingTop)) * scale(it) * PT;
                if (!l.length) { return; }
                // As regras do paragrafo valem pelo primeiro trecho dele
                var p = l.length - 1;
                while (p > 0 && !l[p - 1].options.breakLine) { p--; }
                l[p].options.paraSpaceAfter = after;
                if (dot) { l[0].options.bullet = { indent: Math.max(8, first.x - i.x - 2) * PT }; }
                l[l.length - 1].options.breakLine = true;
                list = list.concat(l);
            });
            if (!list.length) { return; }
            delete list[list.length - 1].options.breakLine;
            var y = of(items[0]).y, last = of(items[items.length - 1]);
            put(z, function () { out.addText(list, inch({ x: i.x, y: y, w: i.w, h: Math.max(last.y + last.h - y, 20) }, { margin: 0, isTextBox: true, valign: 'top', lineSpacing: Math.round(lead(items[0]) * PT * 10) / 10 })); });
        }
        function shape(el, z) {
            var s = css(el), bg = color(s.backgroundColor), r = of(el);
            if (!bg || r.w < .5 || r.h < .5) { return; }
            var o = { fill: { color: bg } }, kind = 'rect', rad = Math.min(num(s.borderTopLeftRadius) * scale(el), r.w / 2, r.h / 2);
            if (s.borderTopLeftRadius === '50%') { kind = 'ellipse'; }
            else if (el.tagName === 'U') { kind = 'diamond'; }
            else if (rad > 1) { kind = 'roundRect'; o.rectRadius = rad * IN; }
            put(z, function () { out.addShape(kind, inch(r, o)); });
        }
        function glyph(el, z) {
            var r = of(el), d = icon(el), n = num(css(el).fontSize) * scale(el);
            if (d) { put(z, function () { out.addImage(inch({ x: r.x + (r.w - n) / 2, y: r.y + (r.h - n) / 2, w: n, h: n }, { data: d, altText: el.title || '' })); }); }
        }
        function table(el, z) {
            var trs = [].slice.call(el.rows), box = of(el), extra = [];
            var data = trs.map(function (tr) {
                return [].map.call(tr.cells, function (td) {
                    var s = css(td), q = scale(td) * PT, l = td.querySelector('.sd-bar, .ti') ? [] : runs(td);
                    if (!l.length) { extra.push(td); }
                    return { text: l.length ? l : '', options: { fill: { color: color(s.backgroundColor) || 'FFFFFF' }, valign: 'middle', align: s.textAlign === 'center' ? 'center' : 'left', fontFace: FONT, fontSize: size(td),
                        margin: [num(s.paddingTop) * .5, num(s.paddingRight) * .6, num(s.paddingBottom) * .5, num(s.paddingLeft)].map(function (v) { return v * q / 72; }) } };
                });
            });
            put(z, function () {
                out.addTable(data, { x: box.x * IN, y: box.y * IN, w: box.w * IN, border: { type: 'none' }, autoPage: false,
                    colW: [].map.call(trs[0].cells, function (c) { return of(c).w * IN; }), rowH: trs.map(function (t) { return of(t).h * IN; }) });
            });
            extra.forEach(function (td) { [].forEach.call(td.children, function (c) { walk(c, z); }); });
        }
        function chart(el, z) {
            var bars = function (c) { return [].map.call(el.children, function (d) { return +d.querySelector('i.' + c).dataset.n; }); };
            var names = [].map.call(el.children, function (d) { return d.lastChild.textContent; }), few = names.length <= 16;
            put(z, function () {
                out.addChart('bar', [{ name: 'Abertos', labels: names, values: bars('is-todo') }, { name: 'Resolvidos', labels: names, values: bars('is-ok') }], inch(of(el), {
                    barDir: 'col', barGrouping: 'clustered', barGapWidthPct: 60, chartColors: ['11448B', '4FB748'], showLegend: false, showTitle: false, showValue: few, dataLabelPosition: 'outEnd', dataLabelFormatCode: '#,##0;;', dataLabelFontSize: 10, dataLabelColor: '1E293B', dataLabelFontFace: FONT,
                    catAxisLabelFontSize: 10, catAxisLabelColor: '5B6B82', catAxisLabelFontFace: FONT, valAxisHidden: true, valAxisMinVal: 0, valGridLine: { style: 'none' }, catGridLine: { style: 'none' }, altText: 'Chamados abertos e resolvidos' }));
            });
        }
        function walk(el, z) {
            var s = css(el);
            if (s.display === 'none' || el.tagName === 'IMG') { return; }
            if (num(s.zIndex) > 0) { z = num(s.zIndex); }
            if (isIcon(el)) { return glyph(el, z); }
            if (el.tagName === 'TABLE') { return table(el, z); }
            if (el.classList.contains('sd-ch')) { return chart(el, z); }
            shape(el, z);
            // Linha de hoje no cronograma
            if (el.tagName === 'EM' && s.borderLeftStyle === 'dashed') {
                var r = of(el);
                put(z, function () { out.addShape('line', { x: (r.x + 1) * IN, y: r.y * IN, w: 0, h: r.h * IN, line: { color: 'DC2626', width: 1.5, dashType: 'dash' } }); });
            }
            var kids = [].slice.call(el.children);
            if (el.tagName === 'UL' && kids.length && !el.classList.contains('is-list') && !el.querySelector('.ti')) { return group(el, kids, z); }
            if (el.classList.contains('sd-risk')) {
                var ps = kids.filter(function (c) { return c.tagName === 'P'; });
                kids.forEach(function (c) { if (c.tagName !== 'P') { walk(c, z); } });
                return ps.length ? group(el, ps, z) : null;
            }
            var flex = /flex|grid/.test(s.display) && !/box/.test(s.display), direct = hasText(el);
            if (direct || !flex && kids.length && el.tagName === 'P' && kids.every(isInline)) {
                text(el, z);
                kids.forEach(function (c) { if (!isInline(c) && (isIcon(c) || color(css(c).backgroundColor))) { walk(c, z); } });
                return;
            }
            kids.forEach(function (c) { walk(c, z); });
        }

        // O titulo vai no espaco de titulo do PowerPoint (aparece na lista de slides)
        var h = sd.querySelector('h1, h2');
        out.addText(isCover ? h.textContent.replace(' de Projetos', '\nde Projetos') : cut(h, [{ text: h.textContent }])[0].text, { placeholder: 'title' });
        if (isCover) {
            [].forEach.call(sd.querySelector('.sd-cover-t').children, function (c) { if (c !== h) { text(c, 0); } });
        } else {
            [].forEach.call(sd.querySelectorAll('header p, header .sd-pill'), function (c) { walk(c, 0); });
            walk(sd.querySelector('.sd-z'), 0);
        }
        ops.sort(function (a, b) { return a.z - b.z || a.i - b.i; }).forEach(function (o) { o.f(); });
    }

    // Moldura: logo, rodape e numero ficam no layout, nao em cada slide
    function layouts(pres, deck, logo) {
        var at = function (x, y, w, h, o) { o = o || {}; o.x = x * IN; o.y = y * IN; o.w = w * IN; o.h = h * IN; return o; };
        var one = deck.querySelector('.sd > header img'), cover = deck.querySelector('.sd-cover img'), ratio = cover.naturalHeight / cover.naturalWidth, foot = deck.querySelector('.sd > footer span');
        var title = deck.querySelector('.sd-cover h1'), top = (title.getBoundingClientRect().top - title.closest('.sd').getBoundingClientRect().top) * 1280 / title.closest('.sd').getBoundingClientRect().width;
        var small = { fontFace: FONT, fontSize: 10.5, color: '5B6B82', margin: 0 };
        pres.defineSlideMaster({ title: 'Capa', background: { color: '11448B' }, objects: [
            { placeholder: { options: at(78, top, 620, 146, { name: 'title', type: 'title', align: 'left', valign: 'middle', margin: 0, fontFace: FONT, fontSize: 46, bold: true, color: 'FFFFFF' }), text: '' } }
        ] });
        pres.defineSlideMaster({ title: 'Conteudo', background: { color: 'FFFFFF' }, objects: [
            { image: at(1148, 38, 74, 74 * ratio, { data: logo }) },
            { placeholder: { options: at(58, 36, 1060, 46, { name: 'title', type: 'title', align: 'left', valign: 'middle', margin: 0, fontFace: FONT, fontSize: 29, bold: true, color: '11448B' }), text: '' } }
        ].concat(one && foot ? [{ text: { text: foot.textContent.replace(/\s+/g, ' '), options: at(58, 678, 700, 20, Object.assign({}, small)) } }] : []),
            slideNumber: at(1162, 678, 60, 20, Object.assign({ align: 'right' }, small)) });
        return { ratio: ratio, at: at };
    }

    // A biblioteca repete as regras do paragrafo a cada trecho de texto, o que o PowerPoint
    // pode tratar como arquivo com defeito: fica so a primeira de cada paragrafo
    function tidy(data) {
        return window.JSZip.loadAsync(data).then(function (zip) {
            var clean = new window.JSZip();
            return Promise.all(Object.keys(zip.files).filter(function (n) { return !zip.files[n].dir; }).map(function (n) {
                var xml = /^ppt\/(slides|slideLayouts)\/[^\/]+\.xml$/.test(n);
                return zip.files[n].async(xml ? 'string' : 'uint8array').then(function (c) {
                    return [n, xml ? c.replace(/<a:p>[\s\S]*?<\/a:p>/g, function (p) {
                        var first = true;
                        return p.replace(/<a:pPr\b[^>]*?(?:\/>|>[\s\S]*?<\/a:pPr>)/g, function (m) { var keep = first; first = false; return keep ? m : ''; });
                    }) : c];
                });
            })).then(function (all) {
                all.forEach(function (x) { clean.file(x[0], x[1], { createFolders: false }); });
                return clean.generateAsync({ type: 'blob', compression: 'DEFLATE', mimeType: 'application/vnd.openxmlformats-officedocument.presentationml.presentation' });
            });
        });
    }

    function save(deck, src, name) {
        return load(src).then(function () { return document.fonts ? document.fonts.ready : null; }).then(function () {
            // Animacao pela metade mudaria as medidas
            deck.getAnimations && deck.getAnimations({ subtree: true }).forEach(function (a) { try { a.finish(); } catch (e) { /* infinita */ } });
            var pres = new window.PptxGenJS(), logo = picture(deck.querySelector('.sd-cover img'));
            pres.layout = 'LAYOUT_WIDE'; pres.title = name; pres.company = 'Ativa Locação'; pres.author = 'T.I. Ativa Locação'; pres.theme = { headFontFace: FONT, bodyFontFace: FONT };
            var f = layouts(pres, deck, logo);
            [].forEach.call(deck.querySelectorAll('.sd'), function (sd, i) {
                convert(pres, sd, i + 1);
                if (!i) {
                    var s = pres.slides[0];
                    // Circulo branco da capa, cortado na borda do slide
                    s.addShape('custGeom', f.at(786, 0, 494, 720, { fill: { color: 'FFFFFF' }, points: [{ x: 494 * IN, y: 0, moveTo: true }, { x: 494 * IN, y: 720 * IN }, { x: 134.2 * IN, y: 720 * IN }, { x: 134.2 * IN, y: 0, curve: { type: 'arc', hR: 550 * IN, wR: 550 * IN, stAng: 139.1, swAng: 81.8 } }, { close: true }] }));
                    s.addImage(f.at(970, 360 - 102 * f.ratio, 204, 204 * f.ratio, { data: logo, altText: 'Ativa Locação' }));
                }
            });
            return pres.write({ outputType: 'arraybuffer' });
        }).then(tidy).then(function (blob) {
            var a = document.createElement('a');
            a.href = URL.createObjectURL(blob); a.download = name + '.pptx';
            document.body.appendChild(a); a.click(); a.remove();
            setTimeout(function () { URL.revokeObjectURL(a.href); }, 60000);
        });
    }
    return { save: save };
})();

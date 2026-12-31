/*
 * Ativa Central - acabamento da moldura em todas as paginas.
 *
 * A barra lateral e o topo ja chegam prontos do servidor e o CSS (shell.css)
 * cuida da aparencia sozinho. Este arquivo so acrescenta o que o HTML do GLPI
 * nao permite: selo de chamados novos, item ativo correto, botoes do topo e
 * os atalhos no menu do usuario. Se algo aqui falhar, a pagina segue normal.
 */
(function () {
    'use strict';

    var data = {};
    try {
        var meta = document.querySelector('meta[name="ativacentral"]');
        data = meta ? JSON.parse(meta.getAttribute('content') || '{}') : {};
    } catch (error) {
        data = {};
    }

    function el(tag, className, text) {
        var node = document.createElement(tag);
        if (className) { node.className = className; }
        if (text !== undefined && text !== null) { node.textContent = text; }
        return node;
    }

    function icon(name) {
        return el('i', 'ti ' + name);
    }

    /* "/plugins/ativarede/front/planta.php" -> "ativarede". */
    function pluginOf(path) {
        var match = /\/(?:plugins|marketplace)\/([^/]+)\//.exec(path);
        return match ? match[1].toLowerCase() : '';
    }

    /* "/front/knowbaseitem.form.php" -> "knowbaseitem". */
    function frontBase(path) {
        var match = /\/front\/([a-z0-9_]+?)(?:\.form)?\.php$/i.exec(path);
        return match ? match[1].toLowerCase() : '';
    }

    function fileOf(path) {
        return path.substring(path.lastIndexOf('/') + 1).toLowerCase();
    }

    // ------------------------------------------------------------------
    // Pagina inicial e projetos nativos: seguem para as telas novas
    // (o servidor ja pede isso numa tag <meta>; aqui e a garantia caso o
    // navegador ignore).
    // ------------------------------------------------------------------
    function redirectHome() {
        var query = new URLSearchParams(location.search);
        if (query.has('embed')) {
            return false;
        }
        if (/\/front\/project\.php$/i.test(location.pathname) && data.projects) {
            if (data.projects !== location.pathname + location.search) {
                location.replace(data.projects);
                return true;
            }
            return false;
        }
        if (query.has('ac_native') || !/\/(front\/central\.php|Central)$/.test(location.pathname) || query.has('redirect')) {
            return false;
        }
        // Perfil so com paineis (ex.: Ativa - Gestor): a pagina inicial do GLPI
        // nao tem nada para ele. Vai para o primeiro painel da barra lateral,
        // que o GLPI ja montou so com o que ele pode ver (Wallpaper, Ramal...).
        var target = data.panelOnly ? firstPanelLink() : data.home;
        if (!target || target === location.pathname + location.search) {
            return false;
        }
        location.replace(target);
        return true;
    }

    function firstPanelLink() {
        var links = document.querySelectorAll('.sidebar #navbar-menu .navbar-nav > li > a.nav-link[href]');
        for (var i = 0; i < links.length; i++) {
            var href = links[i].getAttribute('href') || '';
            if (href && href.indexOf('#') === -1 && !links[i].classList.contains('dropdown-toggle')
                && !/\/front\/central\.php/.test(href)) {
                return href;
            }
        }
        return '';
    }

    // ------------------------------------------------------------------
    // Barra lateral
    // ------------------------------------------------------------------
    function sidebar() {
        var list = document.querySelector('.sidebar #navbar-menu .navbar-nav');
        if (!list) {
            return;
        }
        var links = [];
        Array.prototype.slice.call(list.children).forEach(function (item) {
            // Sobra vazia do template do GLPI e menus originais (escondidos).
            if (!item.children.length || item.querySelector(':scope > .dropdown-toggle')) {
                item.classList.add('ac-native');
                item.setAttribute('aria-hidden', 'true');
                return;
            }
            var link = item.querySelector(':scope > a.nav-link');
            if (!link) {
                return;
            }
            if (link.querySelector('i.' + (data.section || 'ac-section'))) {
                // Titulo de secao: deixa de ser link (teclado e leitor de tela).
                var label = el('div', 'ac-section-label', link.textContent.trim());
                item.classList.remove('dropdown', 'active');
                item.classList.add('ac-nav-section');
                item.replaceChild(label, link);
                return;
            }
            item.classList.add('ac-nav-item');
            link.title = link.textContent.trim();
            links.push({ item: item, link: link });
        });

        badges(links);
        markActive(links);
        sectionToggles(list);
        keepScroll();
        // Menu pronto (secoes, rolagem): so agora aparece, sem o "pulo"
        document.documentElement.classList.add('ac-nav-ready');
        foldButton();
        findButton();
    }

    /* Ao trocar de pagina a barra voltava para o topo: guarda a rolagem do
     * menu e devolve na proxima pagina (sem isso, garante o item ativo visivel). */
    function keepScroll() {
        var box = document.querySelector('.sidebar #navbar-menu');
        if (!box) {
            return;
        }
        var KEY = 'ac-nav-scroll';
        var saved = null;
        try { saved = sessionStorage.getItem(KEY); } catch (error) { saved = null; }
        if (saved !== null && box.scrollHeight > box.clientHeight) {
            box.scrollTop = parseInt(saved, 10) || 0;
        }
        var active = box.querySelector('.ac-nav-item.active');
        if (active) {
            var a = active.getBoundingClientRect();
            var b = box.getBoundingClientRect();
            if (a.top < b.top || a.bottom > b.bottom) {
                active.scrollIntoView({ block: 'nearest' });
            }
        }
        var target = saved !== null ? (parseInt(saved, 10) || 0) : null;
        var touched = false;
        var save = function () {
            try { sessionStorage.setItem(KEY, String(box.scrollTop)); } catch (error) { /* sem armazenamento */ }
        };
        var queued = false;
        box.addEventListener('click', save, true);
        box.addEventListener('scroll', function () {
            if (queued) { return; }
            queued = true;
            window.requestAnimationFrame(function () { queued = false; save(); });
        }, { passive: true });
        ['wheel', 'touchstart', 'keydown'].forEach(function (ev) {
            box.addEventListener(ev, function () { touched = true; }, { passive: true });
        });
        window.addEventListener('pagehide', save);
        // Fontes e imagens mudam a altura depois: confere de novo no fim da carga
        // (se a pessoa ainda nao mexeu no menu).
        var again = function () {
            if (!touched && target !== null && Math.abs(box.scrollTop - target) > 2) {
                box.scrollTop = target;
            }
        };
        if (document.readyState !== 'complete') {
            window.addEventListener('load', again);
        }
        if (document.fonts && document.fonts.ready) {
            document.fonts.ready.then(again);
        }
    }

    /* Secoes do menu abrem e fecham pelo titulo; a escolha fica no navegador.
     * Estacoes e Administracao comecam fechadas. O item da pagina atual
     * continua visivel mesmo com a secao fechada. */
    function sectionToggles(list) {
        var KEY = 'ac-nav-secs';
        var saved = {};
        try { saved = JSON.parse(localStorage.getItem(KEY) || '{}') || {}; } catch (error) { saved = {}; }
        var defaults = { 'Estações': true, 'Administração': true };
        var current = null;
        var groups = [];
        Array.prototype.slice.call(list.children).forEach(function (item) {
            if (item.classList.contains('ac-nav-section')) {
                current = { head: item, items: [], name: item.textContent.trim() };
                groups.push(current);
            } else if (current && item.classList.contains('ac-nav-item')) {
                current.items.push(item);
            }
        });
        groups.forEach(function (g) {
            var label = g.head.querySelector('.ac-section-label');
            if (!label || !g.items.length) {
                return;
            }
            label.setAttribute('role', 'button');
            label.setAttribute('tabindex', '0');
            // Nome numa linha (com cadeado nos Acessos estrategicos) e a seta a direita
            var name = el('span', 'ac-sec-name', label.textContent.trim());
            if (/^acessos estrat/i.test(g.name)) {
                name.appendChild(el('i', 'ti ti-lock ac-sec-lock'));
            }
            label.textContent = '';
            label.appendChild(name);
            label.appendChild(el('i', 'ti ti-chevron-down ac-sec-chev'));
            var apply = function (closed) {
                g.head.classList.toggle('is-closed', closed);
                label.setAttribute('aria-expanded', closed ? 'false' : 'true');
                g.items.forEach(function (it) { it.classList.toggle('ac-sec-folded', closed); });
            };
            var closed = Object.prototype.hasOwnProperty.call(saved, g.name) ? !!saved[g.name] : !!defaults[g.name];
            apply(closed);
            var toggle = function () {
                closed = !closed;
                apply(closed);
                saved[g.name] = closed;
                try { localStorage.setItem(KEY, JSON.stringify(saved)); } catch (error) { /* sem armazenamento */ }
            };
            label.addEventListener('click', toggle);
            label.addEventListener('keydown', function (e) {
                if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); toggle(); }
            });
        });
    }

    /* "Encontrar menu" (busca nas opcoes do menu, Ctrl+Alt+G): a seta do GLPI
     * parecia "sair"; com o menu recolhido, uma lupa diz o que ele faz. */
    function findButton() {
        var button = document.querySelector('.sidebar .trigger-fuzzy');
        if (!button) {
            return;
        }
        var icon = button.querySelector('i.ti');
        if (icon) {
            icon.className = icon.className.replace(/\bti-arrow-big-right\b/, 'ti-search');
        }
        var shortcut = (button.getAttribute('data-bs-original-title') || button.getAttribute('title') || '').trim();
        var tip = 'Buscar no menu' + (shortcut ? ' (' + shortcut + ')' : '');
        button.setAttribute('title', tip);
        button.setAttribute('data-bs-original-title', tip);
        button.setAttribute('aria-label', tip);
    }

    /* Recolher/expandir a barra lateral. O botao do GLPI fica no pe da barra
     * e, com ela recolhida, nao havia como voltar: este fica no topo, ao lado
     * da marca, sempre visivel. Usa a mesma funcao do GLPI (a preferencia e
     * salva no perfil, como no botao original). */
    function foldButton() {
        var brand = document.querySelector('.sidebar .navbar-brand');
        if (!brand || document.querySelector('.sidebar .ac-fold')) {
            return;
        }
        var button = el('button', 'ac-fold');
        button.type = 'button';
        button.appendChild(el('i', 'ti ti-chevrons-left'));
        function label() {
            var collapsed = document.body.classList.contains('navbar-collapsed');
            button.title = collapsed ? 'Expandir menu' : 'Recolher menu';
            button.setAttribute('aria-label', button.title);
            button.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
        }
        button.addEventListener('click', function () {
            if (typeof window.switchFoldMenu === 'function') {
                window.switchFoldMenu();
            } else {
                var native = document.querySelector('.sidebar .reduce-menu');
                if (native) {
                    native.click();
                } else {
                    document.body.classList.toggle('navbar-collapsed');
                }
            }
        });
        brand.parentNode.insertBefore(button, brand.nextSibling);
        // Um botao so (no topo) para recolher e expandir: o do pe da barra sai.
        var native = document.querySelector('.sidebar .reduce-menu');
        if (native) {
            (native.closest('p') || native).classList.add('ac-native-fold');
        }
        label();
        // O GLPI troca a classe do <body> depois da resposta do servidor.
        if (window.MutationObserver) {
            new MutationObserver(label).observe(document.body, { attributes: true, attributeFilter: ['class'] });
        }
    }

    function badges(links) {
        var total = data.badges && Number(data.badges.helpdesk);
        if (!total || total < 1) {
            return;
        }
        links.forEach(function (entry) {
            if (entry.link.getAttribute('href').indexOf('hub.php?s=helpdesk') === -1) {
                return;
            }
            var badge = el('span', 'ac-badge', total > 99 ? '99+' : String(total));
            badge.title = total + (total === 1 ? ' chamado novo' : ' chamados novos');
            entry.link.appendChild(badge);
        });
    }

    /* O GLPI marca o item ativo pelo titulo da secao. Isso erra quando a
     * pagina pertence a um item que mora dentro de outra secao (ex.: Ativa
     * Guardian em "Administracao", Base de conhecimento em "Ferramentas"). */
    function markActive(links) {
        var herePlugin = pluginOf(location.pathname);
        var hereFront = frontBase(location.pathname);
        var hereQuery = new URLSearchParams(location.search);
        var best = null;
        var bestScore = 0;

        links.forEach(function (entry) {
            var url;
            try {
                url = new URL(entry.link.href, location.href);
            } catch (error) {
                return;
            }
            var score = 0;
            var plugin = pluginOf(url.pathname);
            if (herePlugin && plugin === herePlugin) {
                if (herePlugin !== 'ativacentral') {
                    score = 80;
                } else if (fileOf(url.pathname) === fileOf(location.pathname)
                    && (url.searchParams.get('s') || '') === (hereQuery.get('s') || '')) {
                    score = 100;
                }
                // Artigo da base de conhecimento marca a lista
                if (!score && fileOf(location.pathname) === 'knowledge.view.php' && fileOf(url.pathname) === 'knowledge.php') {
                    score = 100;
                }
                // Entregas no prazo e Pendencias ficam dentro de Relatorios
                if (!score && /^(reports|performance|pending|shift|sla\.report|kpi\.report|rating\.report|improvement\.report)\.php$/.test(fileOf(location.pathname))
                    && fileOf(url.pathname) === 'hub.php' && url.searchParams.get('s') === 'reports') {
                    score = 100;
                }
            } else if (!herePlugin && /^project/.test(hereFront) && plugin === 'ativacentral' && fileOf(url.pathname) === 'projects.php') {
                score = 90;
            } else if (!herePlugin && !plugin && hereFront) {
                var linkFront = frontBase(url.pathname);
                if (linkFront === hereFront || (/^project/.test(hereFront) && /^project/.test(linkFront))) {
                    score = 90;
                }
            }
            if (score > bestScore) {
                best = entry;
                bestScore = score;
            }
        });

        if (!best) {
            return;
        }
        links.forEach(function (entry) {
            var on = entry === best;
            entry.item.classList.toggle('active', on);
            entry.link.classList.toggle('active', on);
            entry.item.classList.toggle('ac-inactive', !on);
        });
    }

    // ------------------------------------------------------------------
    // Topo
    // ------------------------------------------------------------------
    function header() {
        var bar = document.querySelector('body.vertical-layout > .page > header.navbar');
        if (!bar) {
            return;
        }

        var first = bar.querySelector('.breadcrumb .breadcrumb-item a');
        if (first && data.home) {
            first.href = data.home;
            first.textContent = 'Central Ativa T.I';
            first.title = 'Visão geral';
        }

        // Em qualquer tela de projeto/tarefa, tira "Ferramentas" da trilha para
        // ninguem clicar ali e cair em Ferramentas.
        var isProjectPage = (pluginOf(location.pathname) === 'ativacentral' && fileOf(location.pathname) === 'projects.php')
            || (!pluginOf(location.pathname) && /^project/.test(frontBase(location.pathname)));
        if (isProjectPage && data.projects) {
            Array.prototype.forEach.call(bar.querySelectorAll('.breadcrumb .breadcrumb-item'), function (item, index) {
                if (index === 0) {
                    return;
                }
                var link = item.querySelector('a');
                if (!link) {
                    return;
                }
                var href = link.getAttribute('href') || '';
                var text = link.textContent.trim().toLowerCase();
                if (href.indexOf('hub.php?s=tools') !== -1 || text === 'ferramentas' || text === 'tools') {
                    item.remove();
                } else if (/\/front\/project\.php/i.test(href) || text === 'projetos') {
                    link.href = data.projects;
                }
            });
        }

        var search = bar.querySelector('#global-search');
        if (search) {
            search.placeholder = 'Buscar chamado, ativo, usuário…';
        }

        var userMenu = bar.querySelector('.user-menu');
        if (userMenu && !bar.querySelector('.ac-top-actions')) {
            var actions = el('div', 'ac-top-actions');

            var helpItem = userMenu.querySelector('.dropdown-menu a.dropdown-item .ti-help');
            var helpLink = helpItem ? helpItem.closest('a') : null;
            if (helpLink && helpLink.getAttribute('href')) {
                var help = el('a', 'ac-top-btn');
                help.href = helpLink.href;
                help.target = '_blank';
                help.rel = 'noopener';
                help.title = 'Ajuda';
                help.setAttribute('aria-label', 'Ajuda');
                help.appendChild(icon('ti-help'));
                actions.appendChild(help);
            }

            if (data.notifUrl) {
                actions.appendChild(notificationsBell(data.notifUrl));
            }

            var holder = userMenu.closest('.btn-group');
            holder = holder && holder.parentNode ? holder.parentNode : null;
            if (holder && holder.parentNode && actions.children.length) {
                holder.parentNode.insertBefore(actions, holder);
            }
        }
    }

    /* Menu do usuario (no topo e na versao para telas pequenas): cabecalho
     * com perfil e entidade, botao "Trocar para Self-Service" e os itens do
     * GLPI separados em Conta e Sistema. Os itens nativos sao movidos (nao
     * copiados), entao continuam funcionando como antes. */
    function userMenus() {
        Array.prototype.forEach.call(document.querySelectorAll('.user-menu .dropdown-menu[data-testid="user-menu-dropdown"]'), function (menu) {
            if (menu.classList.contains('ac-umenu')) {
                return;
            }
            try {
                buildUserMenu(menu);
            } catch (e) {
                // Se o GLPI mudar o menu, fica o original
            }
        });
    }

    function textOf(node) {
        return node ? (node.textContent || '').replace(/\s+/g, ' ').trim() : '';
    }

    function setLabel(node, iconName, label, right) {
        while (node.firstChild) { node.removeChild(node.firstChild); }
        node.appendChild(icon(iconName));
        node.appendChild(el('span', 'ac-um-txt', label));
        if (right) {
            node.appendChild(el('span', 'ac-um-right', right));
        }
    }

    function buildUserMenu(menu) {
        var find = function (sel) { return menu.querySelector(sel); };
        var header = find('.dropdown-header');
        var profileBtn = find('button[aria-label][data-bs-toggle="dropdown"]');
        var profileBox = profileBtn ? profileBtn.closest('.dropdown') : null;
        var entityLink = find('.entity-dropdown-toggle');
        var entityBox = entityLink ? entityLink.closest('.dropdown') : null;
        var entityText = entityBox ? null : (find('.ti-stack') ? find('.ti-stack').closest('.dropdown-item') : null);
        var debug = find('a[href*="switchdebug"]');
        var langIcon = find('.ti-language');
        var lang = langIcon ? langIcon.closest('.dropdown-item') : null;
        var helpIcon = find('a.dropdown-item .ti-help');
        var help = helpIcon ? helpIcon.closest('a') : null;
        var about = find('[data-testid="about-link"]');
        var prefs = find('a[href*="preference.php"]');
        var logout = find('a[href*="logout.php"]');

        var toggle = menu.closest('.dropdown') ? menu.closest('.dropdown').querySelector('.user-menu-dropdown-toggle') : null;
        var lines = toggle ? toggle.querySelectorAll('.pe-2 > div') : [];
        var profileName = lines[0] ? textOf(lines[0]) : (profileBtn ? textOf(profileBtn) : '');
        var entityFull = lines[1] ? (lines[1].getAttribute('title') || textOf(lines[1])) : '';
        var entityShort = entityFull.split('>').pop().trim();
        entityShort = entityShort.replace(/\(estrutura de árvore\)/i, '(árvore)');
        var fullName = textOf(header);
        var company = '';
        var dash = fullName.indexOf(' - ');
        if (dash > 0) {
            company = fullName.slice(dash + 3);
            fullName = fullName.slice(0, dash);
        }

        menu.classList.add('ac-umenu');

        // Cabecalho: foto, nome, empresa, perfil e entidade
        var head = el('div', 'ac-um-head');
        var picture = toggle ? toggle.querySelector('.avatar') : null;
        if (picture) {
            var pic = picture.cloneNode(true);
            pic.className = (pic.className || '') + ' ac-um-avatar';
            head.appendChild(pic);
        }
        var who = el('div', 'ac-um-who');
        who.appendChild(el('b', '', fullName));
        if (company) { who.appendChild(el('small', '', company)); }
        var chips = el('div', 'ac-um-chips');
        if (profileName) {
            var c1 = el('span', 'ac-um-chip');
            c1.appendChild(icon('ti-shield-check'));
            c1.appendChild(document.createTextNode(' ' + profileName));
            chips.appendChild(c1);
        }
        if (entityShort) {
            var c2 = el('span', 'ac-um-chip is-gray');
            c2.title = entityFull;
            c2.appendChild(icon('ti-stack'));
            c2.appendChild(document.createTextNode(' ' + entityShort));
            chips.appendChild(c2);
        }
        who.appendChild(chips);
        head.appendChild(who);

        var parts = [head];

        // Trocar para Self-Service (so para quem tem esse perfil)
        if (data.selfService) {
            var form = el('form', 'ac-um-switchform');
            form.method = 'post';
            form.action = data.selfService;
            var tk = el('input');
            tk.type = 'hidden';
            tk.name = '_glpi_csrf_token';
            tk.value = csrfToken();
            form.appendChild(tk);
            var btn = el('button', 'ac-um-switch');
            btn.type = 'submit';
            btn.appendChild(icon('ti-arrows-exchange'));
            var bt = el('span', 'ac-um-switch-txt');
            bt.appendChild(el('b', '', 'Trocar para Self-Service'));
            bt.appendChild(el('small', '', 'Ver o portal como os usuários'));
            btn.appendChild(bt);
            btn.appendChild(icon('ti-chevron-right'));
            form.appendChild(btn);
            form.addEventListener('submit', function () { btn.disabled = true; });
            parts.push(form);
        }

        // Conta
        var account = el('div', 'ac-um-sec');
        account.appendChild(el('div', 'ac-um-lbl', 'Conta'));
        if (prefs) { setLabel(prefs, 'ti-user-cog', 'Minhas configurações'); account.appendChild(prefs); }
        var profileCount = profileBox ? profileBox.querySelectorAll('form').length : 0;
        if (profileBox && profileCount > 1) {
            setLabel(profileBtn, 'ti-users', 'Outros perfis', profileName);
            account.appendChild(profileBox);
        }
        if (entityBox) {
            setLabel(entityLink, 'ti-stack', 'Entidade', entityShort);
            account.appendChild(entityBox);
        } else if (entityText) {
            setLabel(entityText, 'ti-stack', 'Entidade', entityShort);
            account.appendChild(entityText);
        }
        if (lang) {
            lang.classList.add('ac-um-lang');
            var langForm = lang.querySelector('form');
            while (lang.firstChild) { lang.removeChild(lang.firstChild); }
            lang.appendChild(icon('ti-language'));
            lang.appendChild(el('span', 'ac-um-txt', 'Idioma'));
            if (langForm) { lang.appendChild(langForm); }
            account.appendChild(lang);
        }
        parts.push(account);

        // Sistema
        var system = el('div', 'ac-um-sec');
        system.appendChild(el('div', 'ac-um-lbl', 'Sistema'));
        if (data.config) {
            var cfg = el('a', 'dropdown-item ac-user-item');
            cfg.href = data.config;
            setLabel(cfg, 'ti-layout-dashboard', 'Opções do Ativa Central');
            system.appendChild(cfg);
        }
        if (debug) {
            var on = debug.classList.contains('bg-red-lt');
            setLabel(debug, 'ti-bug', 'Modo de depuração', on ? 'Ligado' : 'Desligado');
            system.appendChild(debug);
        }
        if (help) { setLabel(help, 'ti-help', 'Ajuda'); system.appendChild(help); }
        if (about) {
            var badge = about.querySelector('.badge');
            setLabel(about, 'ti-info-circle', 'Sobre');
            if (badge) { about.appendChild(badge); }
            system.appendChild(about);
        }
        if (data.classic) {
            var cl = el('a', 'dropdown-item ac-user-item');
            cl.href = data.classic;
            setLabel(cl, 'ti-arrow-back-up', 'Visual clássico do GLPI');
            system.appendChild(cl);
        }
        parts.push(system);

        if (logout) {
            var out = el('div', 'ac-um-sec');
            setLabel(logout, 'ti-logout', 'Sair');
            logout.classList.add('ac-um-logout');
            out.appendChild(logout);
            parts.push(out);
        }

        // Troca o conteudo (o que sobrou do original sai: titulos e divisorias)
        while (menu.firstChild) { menu.removeChild(menu.firstChild); }
        parts.forEach(function (p) { menu.appendChild(p); });
    }

    // ------------------------------------------------------------------
    // Chamado: botao "Finalizar chamado"
    //
    // No GLPI, encerrar um chamado fica escondido em "Responder > Adicionar
    // uma solucao". O botao abre uma janela simples: o tecnico escreve o que
    // foi feito e escolhe entre solucionar (o requerente confirma) ou fechar
    // de vez. Quem grava e o proprio GLPI (front/ticket.finish.php).
    // ------------------------------------------------------------------
    function ticketId() {
        if (!/\/front\/ticket\.form\.php$/i.test(location.pathname)) {
            return 0;
        }
        var id = Number(new URLSearchParams(location.search).get('id'));
        return id > 0 ? id : 0;
    }

    function csrfToken() {
        var tag = document.querySelector('meta[property="glpi:csrf_token"]');
        return tag ? tag.getAttribute('content') || '' : '';
    }

    /* A ficha do chamado chega depois da pagina (o GLPI carrega o conteudo da
     * aba numa segunda requisicao) e e refeita a cada troca de aba. Por isso o
     * botao e colocado quando o rodape aparece, e recolocado se ele for
     * redesenhado. */
    var finishState = null;
    var finishPending = false;

    function finishTicket() {
        if (!ticketId() || !data.finish) {
            return;
        }
        placeFinishButton();
        if (!window.MutationObserver) {
            return;
        }
        var scheduled = false;
        new MutationObserver(function () {
            if (scheduled) {
                return;
            }
            scheduled = true;
            window.setTimeout(function () {
                scheduled = false;
                placeFinishButton();
            }, 150);
        }).observe(document.body, { childList: true, subtree: true });
    }

    function placeFinishButton() {
        var id = ticketId();
        var footer = document.querySelector('#itil-footer');
        if (!id || !footer || footer.querySelector('.ac-finish')) {
            return;
        }
        if (finishState) {
            addFinishButton(id, footer, finishState);
            return;
        }
        if (finishPending) {
            return;
        }
        finishPending = true;
        fetch(data.finish + '?id=' + id, {
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
        }).then(function (response) {
            if (!response.ok) { throw new Error('HTTP ' + response.status); }
            return response.json();
        }).then(function (state) {
            if (!state || !state.ok) {
                return;
            }
            finishState = state;
            // O rodape pode ter sido redesenhado enquanto a resposta vinha.
            var current = document.querySelector('#itil-footer');
            if (current) {
                addFinishButton(id, current, state);
            }
        }).catch(function (error) {
            // Sem o botao a tela segue como a do GLPI; o motivo fica no console.
            finishPending = false;
            if (window.console) { console.warn('Ativa Central: botao Finalizar indisponivel.', error); }
        });
    }

    function addFinishButton(id, footer, state) {
        if (footer.querySelector('.ac-finish') || state.closed || (!state.can_solve && !state.can_close)) {
            return;
        }
        // Ja solucionado: so falta fechar (se o perfil puder).
        if (state.solved && !state.can_close) {
            return;
        }
        var button = el('button', 'btn ac-finish');
        button.type = 'button';
        button.appendChild(icon('ti-circle-check'));
        button.appendChild(el('span', '', state.solved ? 'Fechar chamado' : 'Finalizar chamado'));
        button.addEventListener('click', function () { finishDialog(id, state); });

        var anchorNode = footer.querySelector('.timeline-buttons .main-actions');
        if (anchorNode && anchorNode.parentNode) {
            anchorNode.parentNode.insertBefore(button, anchorNode.nextSibling);
        } else {
            (footer.querySelector('.buttons-bar') || footer).appendChild(button);
        }
    }

    function finishDialog(id, state) {
        var old = document.querySelector('.ac-modal');
        if (old) { old.remove(); }

        var overlay = el('div', 'ac-modal');
        var box = el('div', 'ac-modal-box');
        box.setAttribute('role', 'dialog');
        box.setAttribute('aria-modal', 'true');
        box.setAttribute('aria-label', 'Finalizar chamado');

        var head = el('div', 'ac-modal-head');
        var badge = el('span', 'ac-modal-icon');
        badge.appendChild(icon('ti-circle-check'));
        head.appendChild(badge);
        var titles = el('div');
        titles.appendChild(el('div', 'ac-modal-title', state.solved ? 'Fechar o chamado #' + id : 'Finalizar o chamado #' + id));
        titles.appendChild(el('div', 'ac-modal-sub', state.solved
            ? 'O chamado já tem solução registrada. Fechar encerra o atendimento de vez.'
            : 'Descreva o que foi feito. O texto fica no histórico como a solução do chamado.'));
        head.appendChild(titles);
        box.appendChild(head);

        var text = null;
        if (!state.solved) {
            text = el('textarea', 'ac-modal-text');
            text.rows = 5;
            text.maxLength = 20000;
            text.placeholder = 'Ex.: Reinstalado o OneDrive e refeito o login com a conta do usuário.';
            text.setAttribute('aria-label', 'Solução do chamado');
            box.appendChild(text);
        }

        var error = el('div', 'ac-modal-error');
        box.appendChild(error);

        var actions = el('div', 'ac-modal-actions');
        var cancel = el('button', 'btn btn-ghost-secondary', 'Cancelar');
        cancel.type = 'button';
        actions.appendChild(cancel);
        var buttons = [cancel];

        function unlock(button) {
            buttons.forEach(function (b) { b.disabled = false; });
            button.classList.remove('is-loading');
        }

        function send(mode, button) {
            var content = text ? text.value.trim() : '';
            if (text && content.length < 3) {
                error.textContent = 'Descreva o que foi feito para resolver o chamado.';
                text.focus();
                return;
            }
            error.textContent = '';
            buttons.forEach(function (b) { b.disabled = true; });
            button.classList.add('is-loading');
            var body = new FormData();
            body.append('id', String(id));
            body.append('mode', mode);
            body.append('content', content);
            fetch(data.finish, {
                method: 'POST', body: body, credentials: 'same-origin',
                headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-Glpi-Csrf-Token': csrfToken() }
            }).then(function (response) {
                return response.json().catch(function () { return { ok: false, message: 'Erro ' + response.status + ' no GLPI.' }; });
            }).then(function (result) {
                if (result.ok || result.reload) {
                    // Recarrega: o GLPI mostra o chamado no estado novo (e as
                    // mensagens dele, se recusou algum campo).
                    location.reload();
                    return;
                }
                error.textContent = result.message || 'Não foi possível finalizar o chamado.';
                unlock(button);
            }).catch(function () {
                error.textContent = 'Falha de comunicação com o GLPI.';
                unlock(button);
            });
        }

        if (!state.solved && state.can_solve) {
            var solve = el('button', 'btn ac-finish', 'Solucionar');
            solve.type = 'button';
            solve.title = 'Marca como solucionado. O requerente pode aprovar ou reabrir.';
            solve.addEventListener('click', function () { send('solve', solve); });
            actions.appendChild(solve);
            buttons.push(solve);
        }
        if (state.can_close && (state.solved || state.can_solve)) {
            var close = el('button', state.solved ? 'btn ac-finish' : 'btn btn-outline-secondary', state.solved ? 'Fechar chamado' : 'Solucionar e fechar');
            close.type = 'button';
            close.title = 'Encerra o chamado de vez, sem esperar a aprovação do requerente.';
            close.addEventListener('click', function () { send('close', close); });
            actions.appendChild(close);
            buttons.push(close);
        }
        box.appendChild(actions);
        overlay.appendChild(box);

        function onKey(event) {
            if (event.key === 'Escape') { dismiss(); }
        }
        function dismiss() {
            overlay.remove();
            document.removeEventListener('keydown', onKey);
        }
        cancel.addEventListener('click', dismiss);
        overlay.addEventListener('mousedown', function (event) { if (event.target === overlay) { dismiss(); } });
        document.addEventListener('keydown', onKey);

        document.body.appendChild(overlay);
        (text || cancel).focus();
    }

    // ------------------------------------------------------------------
    // Lista de chamados: coluna "Entidade" vira "Filial"
    //
    // "Grupo Ativa > Ativa Locacao - Matriz" vira "Matriz". Chamado da raiz
    // usa a localizacao; sem nenhuma das duas, um traco. Quem decide e o
    // servidor (front/branch.php). A lista e redesenhada pelo GLPI ao ordenar
    // ou paginar, por isso a troca e refeita quando a tabela muda.
    // ------------------------------------------------------------------
    var branchCache = {};
    var branchLoading = false;

    function branchColumn() {
        if (!data.branch || !/\/front\/ticket\.php$/i.test(location.pathname)) {
            return;
        }
        applyBranches();
        if (!window.MutationObserver) {
            return;
        }
        var scheduled = false;
        new MutationObserver(function () {
            if (scheduled) {
                return;
            }
            scheduled = true;
            window.setTimeout(function () {
                scheduled = false;
                applyBranches();
            }, 150);
        }).observe(document.body, { childList: true, subtree: true });
    }

    function entityColumn(table) {
        var cells = table.querySelectorAll('thead tr:last-child > th');
        for (var i = 0; i < cells.length; i++) {
            var text = cells[i].textContent.trim().toLowerCase();
            if (text === 'entidade' || text === 'filial' || text === 'entity') {
                return { index: i, cell: cells[i] };
            }
        }
        return null;
    }

    function renameHeader(cell) {
        if (cell.getAttribute('data-ac-branch') === '1') {
            return;
        }
        var walker = document.createTreeWalker(cell, NodeFilter.SHOW_TEXT);
        var node;
        while ((node = walker.nextNode())) {
            if (/entidade|entity/i.test(node.nodeValue)) {
                node.nodeValue = node.nodeValue.replace(/entidade|entity/i, 'Filial');
            }
        }
        cell.setAttribute('data-ac-branch', '1');
    }

    // Sino: mini menu com o que pede atencao (chamados novos, respostas,
    // aprovacoes). Os dados vem de front/notifications.php.
    function notificationsBell(url) {
        var wrap = el('div', 'ac-notif');
        var bell = el('button', 'ac-top-btn');
        bell.type = 'button';
        bell.title = 'Notificações';
        bell.setAttribute('aria-label', 'Notificações');
        bell.setAttribute('aria-expanded', 'false');
        bell.appendChild(icon('ti-bell'));
        var panel = el('div', 'ac-notif-panel');
        panel.hidden = true;
        wrap.appendChild(bell);
        wrap.appendChild(panel);
        var loaded = null;

        function render(payload) {
            panel.innerHTML = '';
            var head = el('div', 'ac-notif-head');
            head.appendChild(el('b', '', 'Notificações'));
            var pending = Number(payload.pending) || 0;
            head.appendChild(el('span', 'ac-notif-sum', pending > 0 ? pending + ' pendente' + (pending === 1 ? '' : 's') : 'Tudo em dia'));
            if (pending > 0) {
                // Limpar: tira da lista o que esta aqui (volta se algo mudar).
                var clear = el('button', 'ac-notif-clear');
                clear.type = 'button';
                clear.title = 'Limpar notificações';
                clear.appendChild(icon('ti-checks'));
                clear.appendChild(document.createTextNode(' Limpar'));
                clear.addEventListener('click', function (e) {
                    e.stopPropagation();
                    clear.disabled = true;
                    load('clear');
                });
                head.appendChild(clear);
            }
            panel.appendChild(head);
            if (!payload.groups || !payload.groups.length) {
                var empty = el('div', 'ac-notif-empty');
                empty.appendChild(icon('ti-circle-check'));
                empty.appendChild(el('span', '', 'Nada pedindo sua atenção agora.'));
                panel.appendChild(empty);
                return;
            }
            payload.groups.forEach(function (g) {
                var sec = el('div', 'ac-notif-group');
                var title = el('div', 'ac-notif-title is-' + g.tone);
                title.appendChild(icon(g.icon));
                title.appendChild(el('span', '', g.title));
                title.appendChild(el('em', '', String(g.count)));
                sec.appendChild(title);
                (g.items || []).forEach(function (it) {
                    var a = el('a', 'ac-notif-item' + (it.unseen ? ' is-unseen' : ''));
                    a.href = it.url;
                    a.appendChild(el('b', '', it.title));
                    if (it.sub) { a.appendChild(el('small', '', it.sub)); }
                    sec.appendChild(a);
                });
                if (g.more && g.count > (g.items || []).length) {
                    var more = el('a', 'ac-notif-more', 'Ver todos');
                    more.href = g.more;
                    sec.appendChild(more);
                }
                panel.appendChild(sec);
            });
        }

        // mode: '' (so le), 'seen' (abriu o sino) ou 'clear' (botao Limpar).
        function load(mode) {
            loaded = fetch(url + (mode ? '?' + mode + '=1' : ''), { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
                .then(function (r) { return r.ok ? r.json() : { total: 0, groups: [] }; })
                .catch(function () { return { total: 0, groups: [] }; })
                .then(function (payload) {
                    // Numero no sino = o que ainda nao foi visto (some ao abrir).
                    var total = Number(payload.total) || 0;
                    var badge = bell.querySelector('.ac-count');
                    if (total > 0) {
                        if (!badge) { badge = el('span', 'ac-count'); bell.appendChild(badge); }
                        badge.textContent = total > 99 ? '99+' : String(total);
                    } else if (badge) {
                        badge.remove();
                    }
                    bell.title = total > 0 ? total + ' notificaç' + (total === 1 ? 'ão nova' : 'ões novas') : 'Notificações';
                    render(payload);
                    return payload;
                });
            return loaded;
        }

        bell.addEventListener('click', function (e) {
            e.stopPropagation();
            var open = panel.hidden;
            panel.hidden = !open;
            bell.setAttribute('aria-expanded', open ? 'true' : 'false');
            if (open) {
                if (!loaded) { panel.appendChild(el('div', 'ac-notif-empty', 'Carregando…')); }
                load('seen'); // sempre atualiza ao abrir e marca como visto
            }
        });
        document.addEventListener('click', function (e) {
            if (!panel.hidden && !wrap.contains(e.target)) {
                panel.hidden = true;
                bell.setAttribute('aria-expanded', 'false');
            }
        });
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') { panel.hidden = true; }
        });
        load(); // bolinha vermelha ao abrir a pagina
        return wrap;
    }

    function rowTicketId(row) {
        var link = row.querySelector('a[href*="ticket.form.php?id="]');
        var match = link ? /[?&]id=(\d+)/.exec(link.getAttribute('href')) : null;
        return match ? match[1] : '';
    }

    function applyBranches() {
        var table = document.querySelector('table.search-results');
        if (!table) {
            return;
        }
        var column = entityColumn(table);
        if (!column) {
            return;
        }
        renameHeader(column.cell);

        var missing = [];
        var rows = table.querySelectorAll('tbody > tr');
        Array.prototype.forEach.call(rows, function (row) {
            var cell = row.children[column.index];
            var id = rowTicketId(row);
            if (!cell || !id || cell.querySelector('.ac-branch')) {
                return;
            }
            if (Object.prototype.hasOwnProperty.call(branchCache, id)) {
                fillBranch(cell, branchCache[id]);
            } else {
                missing.push(id);
            }
        });
        if (!missing.length || branchLoading) {
            return;
        }
        branchLoading = true;
        fetch(data.branch + '?ids=' + missing.join(','), {
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
        }).then(function (response) {
            if (!response.ok) { throw new Error('HTTP ' + response.status); }
            return response.json();
        }).then(function (result) {
            var found = (result && result.branches) || {};
            missing.forEach(function (id) {
                // Chamado que nao voltou (sem acesso): fica como o GLPI mostrou.
                if (Object.prototype.hasOwnProperty.call(found, id)) {
                    branchCache[id] = found[id];
                }
            });
            branchLoading = false;
            applyBranches();
        }).catch(function (error) {
            branchLoading = false;
            if (window.console) { console.warn('Ativa Central: coluna Filial indisponivel.', error); }
        });
    }

    function fillBranch(cell, name) {
        cell.innerHTML = '';
        var chip = el('span', 'ac-branch' + (name ? '' : ' is-empty'), name || '—');
        chip.title = name ? 'Filial: ' + name : 'Sem filial na entidade, no chamado nem no solicitante';
        cell.appendChild(chip);
    }

    // ------------------------------------------------------------------
    // Ficha de chamado/problema/mudanca cabendo na tela
    //
    // O GLPI fixa a altura da ficha em "100vh - 187px", conta feita para o
    // topo original. Com o topo do visual novo ela passa da tela e o rodape
    // (Salvar, Responder...) so aparece rolando a pagina. Aqui a altura e a
    // que sobra de verdade: a pagina para de rolar e a linha do tempo e o
    // painel da direita rolam por dentro.
    // ------------------------------------------------------------------
    var FIT_MIN_WIDTH = 992;   // abaixo disso o GLPI empilha os paineis
    var FIT_MIN_HEIGHT = 320;  // tela muito baixa: deixa a pagina rolar

    function fitItilForm() {
        if (!/\.form\.php$/i.test(location.pathname)) {
            return;
        }
        var scheduled = false;
        function schedule() {
            if (scheduled) {
                return;
            }
            scheduled = true;
            window.setTimeout(function () {
                scheduled = false;
                applyItilFit();
            }, 120);
        }
        applyItilFit();
        window.addEventListener('resize', schedule);
        if (window.MutationObserver) {
            new MutationObserver(schedule).observe(document.body, { childList: true, subtree: true });
        }
    }

    function applyItilFit() {
        var form = document.querySelector('.itil-object');
        if (!form) {
            return;
        }
        if (window.innerWidth < FIT_MIN_WIDTH || !form.offsetParent) {
            form.style.removeProperty('height');
            return;
        }
        var root = document.documentElement;
        var top = form.getBoundingClientRect().top + window.scrollY;
        var footer = document.querySelector('#itil-footer');
        var below = footer && !form.contains(footer) ? footer.offsetHeight : 0;
        var height = Math.floor(window.innerHeight - top - below - 16);
        form.style.setProperty('height', Math.max(height, FIT_MIN_HEIGHT) + 'px', 'important');

        // O que ainda sobrar (margens e bordas dos cartoes em volta) sai da ficha.
        var overflow = root.scrollHeight - window.innerHeight;
        if (overflow > 0 && height - overflow >= FIT_MIN_HEIGHT) {
            var before = root.scrollHeight;
            form.style.setProperty('height', (height - overflow) + 'px', 'important');
            // A rolagem vinha de outra coisa (ex.: lista de abas longa): nao encolhe a toa.
            if (root.scrollHeight >= before) {
                form.style.setProperty('height', height + 'px', 'important');
            }
        }
        if (window.scrollY > 0 && root.scrollHeight <= window.innerHeight + 1) {
            window.scrollTo(0, 0);
        }
    }

    // Nomes "Fulano - Ativa Locação" nas listas de selecao (select2): mostra
    // so "Fulano". Vale para as opcoes abertas e para o que ja foi escolhido.
    var COMPANY_SUFFIX = /\s*[-\u2013\u2014]\s*Ativa\s+Loca\S*\s*$/i;
    function cleanNames(root) {
        var nodes = (root.querySelectorAll ? root : document).querySelectorAll(
            '.select2-results__option, .select2-selection__rendered, .select2-selection__choice, .select2-selection__choice__display, select option'
        );
        Array.prototype.forEach.call(nodes, function (el) {
            // O select2 do GLPI poe o nome dentro de <span>: olha todo texto do item
            var walker = document.createTreeWalker(el, NodeFilter.SHOW_TEXT, null);
            var n;
            while ((n = walker.nextNode())) {
                if (COMPANY_SUFFIX.test(n.nodeValue)) {
                    n.nodeValue = n.nodeValue.replace(COMPANY_SUFFIX, '');
                }
            }
            [el].concat(Array.prototype.slice.call(el.querySelectorAll('[title]'))).forEach(function (t) {
                if (t.title && COMPANY_SUFFIX.test(t.title)) {
                    t.title = t.title.replace(COMPANY_SUFFIX, '');
                }
            });
        });
    }
    function companyNames() {
        cleanNames(document);
        var pending = false;
        new MutationObserver(function () {
            if (pending) { return; }
            pending = true;
            window.requestAnimationFrame(function () { pending = false; cleanNames(document); });
        }).observe(document.body, { childList: true, subtree: true, characterData: true });
    }

    // Editores de altura fixa (descricao de tarefa/projeto): o autoresize do
    // GLPI esconde a barra de rolagem dentro do editor, entao o texto longo
    // ficava cortado sem dar para descer. Libera a rolagem dentro dele.
    function scrollEditors() {
        var css = 'html,body{overflow-y:auto !important;}';
        function fix(ed) {
            try {
                var el = ed.getContainer && ed.getContainer();
                if (!el || !el.closest('.ac-pnew-editor') || ed.__acScroll) { return; }
                var doc = ed.getDoc();
                var st = doc.createElement('style');
                st.textContent = css;
                doc.head.appendChild(st);
                ed.__acScroll = true;
            } catch (e) { /* editor ainda carregando */ }
        }
        function hook() {
            if (!window.tinymce) { return false; }
            (window.tinymce.get() || []).forEach(function (ed) { if (ed.initialized) { fix(ed); } else { ed.on('init', function () { fix(ed); }); } });
            window.tinymce.on('AddEditor', function (e) { e.editor.on('init', function () { fix(e.editor); }); });
            return true;
        }
        if (!document.querySelector('.ac-pnew-editor')) { return; }
        if (!hook()) {
            var tries = 0, t = setInterval(function () { if (hook() || ++tries > 40) { clearInterval(t); } }, 250);
        }
    }

    function start() {
        if (redirectHome()) {
            return;
        }
        [sidebar, header, userMenus, finishTicket, branchColumn, fitItilForm, companyNames, scrollEditors].forEach(function (step) {
            try {
                step();
            } catch (error) {
                if (window.console) { console.warn('Ativa Central:', error); }
            }
        });
        document.documentElement.classList.add('ac-ready', 'ac-nav-ready');
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', start);
    } else {
        start();
    }
})();

/*
 * Trava de clique duplo: um formulario POST so envia uma vez. O segundo clique
 * (ex.: Finalizar duas vezes) chegava com o token ja usado e o GLPI respondia
 * que a requisicao era invalida. Formulario com data-ac-noguard fica de fora;
 * libera de novo em 15 s (download que nao troca de pagina).
 */
(function () {
    'use strict';
    document.addEventListener('submit', function (e) {
        var f = e.target;
        if (!f || f.tagName !== 'FORM' || e.defaultPrevented) { return; }
        if ((f.getAttribute('method') || 'get').toLowerCase() !== 'post' || f.hasAttribute('data-ac-noguard')) { return; }
        var t = (f.getAttribute('target') || '').toLowerCase();
        if (t && t !== '_self') { return; }
        var now = Date.now();
        var last = parseInt(f.getAttribute('data-ac-sent') || '0', 10);
        if (last && now - last < 15000) {
            e.preventDefault();
            e.stopImmediatePropagation();
            return;
        }
        f.setAttribute('data-ac-sent', String(now));
        // Depois do envio (o botao clicado ja foi junto): botoes apagados
        setTimeout(function () {
            if (e.defaultPrevented) { f.removeAttribute('data-ac-sent'); return; }
            f.classList.add('ac-sending');
        }, 0);
        setTimeout(function () { f.removeAttribute('data-ac-sent'); f.classList.remove('ac-sending'); }, 15000);
    });
    // Voltar pelo navegador (pagina do cache): libera os formularios
    window.addEventListener('pageshow', function (ev) {
        if (ev.persisted) {
            document.querySelectorAll('form[data-ac-sent]').forEach(function (f) { f.removeAttribute('data-ac-sent'); f.classList.remove('ac-sending'); });
        }
    });
})();

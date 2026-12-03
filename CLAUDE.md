# CLAUDE.md — GLPI da Ativa Locação

Responda sempre em **português**. Regras complementares (seguir sempre):
`.claude/rules/token-efficiency.md` e `.claude/rules/unified-installer.md`.

## O que é

GLPI 11 (PHP 8.2+, Symfony, Twig) da Ativa Locação com plugins próprios
"Ativa" e clientes Windows em Python. Produção: servidor Linux em `/opt/glpi`
(Docker), atualizado com `git pull origin main`. Cópia Windows do usuário em
`C:\Github\glpi` (onde se gera o instalador unificado).

## Estrutura

- `docker-compose.yml` — `mysql` (8.0.46), `glpi` (diouxx/glpi, porta 8443,
  monta `./glpi_data`), `portal_registro` (`./portal-ativa`), `rustdesk_hbbs`
  e `rustdesk_hbbr` (servidor RustDesk próprio; IP em `RUSTDESK_BIND_IP` no
  `.env`, chaves em `./rustdesk_data`, fora do Git).
- `glpi_data/` — GLPI completo. Código próprio fica em `glpi_data/plugins/ativa*`.
  `glpi_data/src/` = núcleo do GLPI (só consultar quando a tarefa depender dele).
- Não varrer: `glpi_data/vendor/`, `glpi_data/files/`, `glpi_data/marketplace/`,
  `__pycache__/`, `dist/`, `build/`.

## Plugins Ativa (`glpi_data/plugins/`)

| Plugin | Papel |
|---|---|
| ativacentral | Visual novo do GLPI (shell, menu, home); CSS/JS em todas as páginas. Projetos no Super-Admin: lista (`front/projects.php`), novo projeto (`project.new.php`), tela do projeto (`project.view.php`), projeto padrão (`src/ProjectBlueprint.php`: fases Preparação/Execução/Finalização com tarefas, usado no Novo projeto e no botão "Adicionar do modelo" da aba Tarefas), tarefa (`task.form.php`; encerrar tarefa passa pela aprovação do gestor em `src/TaskApproval.php`: estado "Aguardando aprovação", e-mail ao gestor, aprovar/reprovar também no Self-Service), equipe (aba própria `src/ProjectTeamView.php`, com remover), encerramento com aceite do solicitante (`src/ProjectClosure.php`: um solicitante por projeto, etapa obrigatória Finalização › Aceite e encerramento sempre por último e sem exclusão, tarefa de aceite "Em andamento" abre 2 semanas para o solicitante aprovar com nota 1 a 5 em `front/project.rate.php`, lembrete diário na ação automática ProjectClosure, aprovado = status "Aprovado" na tarefa, botão Encerrar projeto do gerente; membros da equipe entram em todas as tarefas no projeto padrão e, opcional, ao adicionar na aba Equipe), ordem das tarefas (`src/TaskOrder.php`: ordem de criação, nova por último na principal; arrastar e soltar na aba Tarefas grava a posição em `glpi_plugin_ativacentral_taskorder` e pode mudar a principal; encerramento sempre por último), minhas tarefas (`my_tasks.php`, `src/MyTasks.php`; a busca nativa projecttask.php redireciona) e modelos de tarefa (`task.templates.php`, só T.I.). Parceiros (seção do menu, com Documentos): fornecedores (`suppliers.php`, `supplier.view.php`, `src/SupplierPage.php`), contatos (`contacts.php`, `src/PartnersLists.php`) e contratos (`contracts.php`, `contract.view.php`, `src/ContractPage.php`); certificados (`certificates.php`, `certificate.view.php`, `src/Certificates.php`: cadastro em `src/CertRegistry.php` (botão Cadastrar certificado na lista; arquivo .pfx/.cer, usuário e senha criptografados com GLPIKey, arquivo em `GLPI_PLUGIN_DOC_DIR/ativacentral/certs`, ver senha/baixar em `front/certificate.secret.php`; cadastro pede só arquivo, usuário e senha; o resto é lido do certificado, .pfx antigo pelo comando openssl -legacy); só os cadastrados (coluna `registered`) são puxados das máquinas pelo agente Ativa Workspace, casando por impressão digital, série ou nome, sem os da Microsoft (MS), Adobe, governo e de nome só código (GUID), vigentes antes dos vencidos, nome da pessoa como no Ativa Remote (Ativa Rede/VPN), um Certificado nativo por impressão digital, extras em `glpi_plugin_ativacentral_certinfo`, quem tem instalado em `..._certinstalls`, aba Usuários com setor, aba Pedidos (todos os pedidos de instalação do certificado; na lateral só o último; andamento da instalação automática em `CertRequests::progress` e `_cert_progress.html.twig`: Aprovado → Agente recebeu → Instalado, o Workspace segue consultando a cada 5 min, mas o Guardian (que já consulta a cada minuto) recebe `workspace_wake` do servidor quando há ação na fila e cria `ProgramData\AtivaLocacao\Workspace\wake.flag`, que acorda o Workspace na hora, situação ao vivo a cada 10 s sem recarregar: `_cert_req_status.html.twig` + `front/certificate.progress.php`, no Self-Service `certificates.php?progress=1`); pedido de instalação em `src/CertRequests.php`: o usuário pede no Self-Service `painel/front/certificates.php` (card Solicitar certificado na Visão Geral, sem aba no menu; o aprovador vê no card quantos pedidos aguardam), o aprovador configurado na lista (padrão Roberto Chieco) aprova lá ou na lista do Super-Admin, aprovado: o agente Ativa Workspace instala sozinho na máquina de quem pediu (só se as 2 checagens baterem com quem pediu: IP do navegador = IP do agente de uma única máquina e usuário do perfil da VPN (agente ou Ativa Rede); a conta do Windows não é checada (só ajuda a achar a sessão); VPN refeita na aprovação, na entrega do .pfx e, na máquina, na sessão; ação `install_certificate` em `MachineAction`, .pfx e senha só pelo endpoint `/api/v1/machines/{guid}/actions/{id}/certificate`; instalação automática: o robô Jarbas (usuário `jarbas`, criado sozinho com perfil de técnico e sem senha, id em Config `jarbas_user`) abre o chamado já como atendente e autor da mensagem ("Em atendimento"; requerente é o gestor que aprovou) "X aprovou o certificado para Y na máquina Z" e o soluciona/fecha quando instala; se falhar, deixa acompanhamento e o chamado fica para o T.I.; sem máquina/.pfx abre chamado de Serviço em nome do gestor que aprovou, já com a aprovação dele registrada; quem já teve o certificado aprovado (`CertRequests::grant`) só vê "Solicitar instalação": o pedido nasce aprovado (`granted_from` aponta a aprovação original), sem passar de novo pelo gestor, e o chamado tem como requerente a própria pessoa, com a aprovação do gestor original no texto e no card de aprovação), e-mails ao aprovador e ao usuário); gavetas compartilhadas em `templates/_contact_fields`, `_contract_fields` e `_list_drawer.js`. Chamados: lista (`front/tickets.php`, `src/TicketsList.php`), novo chamado (`ticket.new.php`, `src/TicketForm.php`) e tela do chamado do atendente (`ticket.view.php`, `src/TicketView.php`: conversa, situação automática pelos atendentes, status escolhido com aviso ao usuário em `glpi_plugin_ativacentral_ticketevents`, eventos mostrados como linha do tempo compacta por `src/TimelineUpdates.php`, também no Self-Service, atendentes, aprovação, finalizar; qualquer link de ticket.form.php ou ticket.php vai sempre para as telas novas, sem `?classic=1`; menu "Chamados" aponta para ela); excluir de vez (sem lixeira) pela tela ou em massa nas listas de Chamados e Melhorias, `front/tickets.delete.php` e `templates/_bulk_delete.html.twig`). Categorias dos chamados (`src/TicketCategories.php`: categoria > subcategoria na árvore nativa do GLPI, lista fixa em `CATEGORIES` criada uma vez (marcador `ticket_categories_v1` em Config, apagou as antigas "Departamento - Tipo"); Módulo do Protheus em `MODULES`, por chamado em `glpi_plugin_ativacentral_ticketmodules`, opcional, só no Protheus; categoria em blocos + Subcategoria + Módulo no Self-Service `painel/front/create_ticket.php` e no novo chamado do Super-Admin, editáveis no card Informações do chamado, filtro Categoria na lista de Chamados; mesma lista de módulos na Melhoria; tipo de chamado fixo por subcategoria em `KIND_BY_SUB`, marcado sozinho na tela e garantido no servidor; "Projeto" não aparece mais como tipo para escolher). Melhorias (menu abaixo de Chamados, `front/improvements.php`, `src/Improvements.php`: chamado do tipo Melhoria fica fora de Chamados, com numeração própria (#1, #2, coluna `number`); pede aprovação do gestor do setor de melhorias (T.I.) cadastrado em Gestores, com e-mail próprio ao gestor e outro aviso ao T.I.; tela da melhoria `front/improvement.approve.php`: aprovar definindo horas, prioridade, ferramenta e módulo, reprovar (rejeitada vira chamado normal Serviço em Chamados e fica no histórico de Reprovadas), lembrar o gestor, mudar para Serviço (vira chamado normal); lista das aprovadas com filtros; ferramenta e módulo em combo, listas `Improvements::TOOLS`/`MODULES`; na tela do chamado da melhoria aprovada o gestor aprovador edita tudo no card da melhoria: responsável, tipo, prioridade, categoria, ferramenta, módulo, horas e previsão; importar por planilha em `front/improvements.import.php` + `src/ImprovementImport.php`: .xlsx/.xls/.csv, colunas reconhecidas pelo nome em qualquer ordem, conferir antes (nada gravado), importadas entram já aprovadas por quem importou e sem e-mail, linhas que não são Melhoria ficam de fora, entram como Melhoria ou como chamado normal (escolha na conferência), assuntos repetidos ficam de fora por padrão, importa em lotes de 10 por fetch). Pessoas (`src/People.php`: chamado/melhoria tem 1 solicitante (aprova a entrega: ao finalizar o status vira 5 "Aguardando aprovação", ele aprova ou recusa com motivo no Self-Service, que reabre; sem resposta fecha sozinho em 7 dias, `autoclose_delay` da entidade), 1 responsável (atendente único; extras viraram visualizadores na migração `ticket_people_v1`) e visualizadores (observador do GLPI, só leitura no portal, aba Acompanhando na lista de chamados); na tela do chamado: card "Chamado #id" no topo (estilo do card da melhoria: situação, tipo, prioridade, categoria/subcategoria/módulo; salva ao mudar, ação `details`) e card Pessoas (solicitante, responsável, visualizadores), também na melhoria; chamado e melhoria usam o layout de uma tela só (classe `is-imp`: conversa e lateral com altura da janela, lateral rola por dentro; lateral larga com cards em 3 colunas, Status dentro do card do chamado/melhoria (`status_block`), categoria e subcategoria na faixa do cabeçalho); projeto: visualizadores em `glpi_plugin_ativacentral_projectviewers`, card Visualizadores na tela do projeto, só leitura no portal; visualizadores recebem e-mail (alvo Observador nos modelos, `Mail` v7) e aviso no sino (`NotificationsMenu::pushFeed`); sino do Self-Service em `painel/front/_bell.php`, link em `notification_go.php` marca como visto). Gestores (`front/managers.php`, `src/Managers.php`, card em Usuários e equipes: gestor por setor na matriz e gestor da unidade nas outras; setor que aprova melhorias). Status dos chamados (`src/Statuses.php`: Status `STATUS` = Backlog, Em execução, Aguardando usuário/terceiro/aprovação, Concluído, Cancelado, a partir do status do GLPI e do motivo de pendência; Cancelado quando o usuário encerra no Self-Service antes de concluir, em `glpi_plugin_ativacentral_ticketclosed`; Concluído quando o atendente finaliza; Situação `SITUATIONS` automática = Aguardando atendente, Em atendimento, Finalizado; motivos de pendência e nomes via tradução local em `files/_locales/core_ativa`; no Self-Service `painel/inc/status.php`). Alerta do servidor por e-mail (`src/ServerHealth.php`: ação automática ServerHealth a cada 10 min; destinatários e limites em Configurar > Plugins > Ativa Central). Menu do usuário (perfil) no Super-Admin refeito por `buildUserMenu` em `public/js/shell.js` (cabeçalho com perfil e entidade, botão "Trocar para Self-Service" para quem tem perfil helpdesk (`Shell::selfServiceProfileId`, POST em `front/selfservice.php` → Visão Geral do Self-Service), seções Conta (com Outros perfis) e Sistema; itens nativos movidos, não copiados). Sino da barra do topo: mini menu de notificações (`src/NotificationsMenu.php`, `front/notifications.php`: chamados novos, respostas, aprovações de chamado e de tarefa). E-mails (`src/Mail.php`): modelos dos chamados aberto/resposta/solucionado e aviso de equipe do projeto. Documentos: biblioteca (`documents.php`, `src/DocumentsLibrary.php`) e aba Documentos de qualquer item trocada pelo painel `src/DocumentsPanel.php` (ganchos pre/post_show_tab; envio em `front/documents.action.php`); `src/Shell.php` redireciona os formulários nativos para essas telas (`?classic=1` mantém o GLPI). Cadastros (Gestão e sistema, `front/hub.php?s=registers`, `Hubs::registers`): Status de itens com lista nova (`front/states.php`, filtro por tipo de item com contagem) e tela do status (`front/state.view.php`, `src/StatesPage.php`: criar/editar numa tela, ícone e cor escolhidos em `glpi_plugin_ativacentral_stateicons` (sem escolha, pelo nome), lista em ordem de criação, depois de salvar volta à lista, "Disponível para" em caixas de marcar; state.php/state.form.php nativos redirecionam, voltar leva a Cadastros). Formulário de item de Lista Suspensa (qualquer `front/<tipo>.form.php` de classe CommonDropdown, ex.: Status de item): `public/js/dropdown-form.js` + `css/dropdown-form.css` trocam os Sim/Não por caixas de marcar em grade (item novo vem tudo desmarcado; "Marcar todos" por seção), o select original continua escondido e é o que vai no envio |
| ativaupdater | Distribui o instalador unificado; serviço Windows `client/unified_updater_service.py` (versão em `UPDATER_VERSION`); pedido de acesso remoto do Ativa Remote em janela própria (`--consent-ui`, tkinter, aberta na sessão do usuário; se falhar, caixa simples do Windows); limite de downloads em `src/DownloadSlots.php`; ao publicar uma versão (`front/action.php`) já manda "verificar agora" a todos (comando lido a cada minuto), em vez de esperar o intervalo de 1 h |
| ativaremote | Acesso remoto (RustDesk): painel, API dos computadores (`/api/v1/report`), celulares (`/api/v1/mobile/*`) e app do T.I. (`/api/v1/tech/*`, `src/Controller/TechController.php`, `src/TechSessions.php`); servidor próprio em `src/RendezvousConfig.php` |
| ativawallpaper | Papel de parede (cliente usa `api.ativalocacao.com.br`, Cloudflare Tunnel, quando o endereço interno não responde, assim como o Updater; segredo `X-Ativa-Key` conferido por `src/TunnelGate.php`, configurado em Configurações e levado no build pelo campo `api_gate_key` do bootstrap; `src/ClientIp.php` lê o IP real do túnel) + **instalador unificado** em `deployment/unified-installer/` (Inno Setup `.iss`, `build-unified-installer.ps1`, `unified-version.txt`) e cliente em `client/` |
| ativaguardian | Monitoramento/saúde das máquinas; cliente `client/ativa_guardian_service.py` |
| ativaworkspace | Provisionamento/inventário de estações; scripts em `client/` (certificados pessoais da máquina e de cada perfil, no registro e nos arquivos `AppData\Roaming\Microsoft\SystemCertificates\My`, em `client/ativa_workspace_certificates.py`; instalação do certificado aprovado em `client/ativa_workspace_certinstall.py`: exe copiado para `ProgramData\AtivaLocacao\WorkspaceCert` (usuários só leem), aberto com `--cert-import` na sessão de quem pediu, .pfx e senha pelo stdin, PFXImportCertStore da memória para o Pessoal com chave não exportável, depois apaga cópias do mesmo .pfx em Downloads/Desktop/Documentos/OneDrive; testes em `client/tests`) |
| ativaramal | Ramais/telefonia (API TW Solutions), dashboard e lista de ramais |
| ativarede | Mapa/planta da rede e coleta |
| ativaprint | Impressoras, insumos e volumetria |
| ativasplash | Tela de login |

`glpisaml*`, `primeiroacesso` não são plugins Ativa: não mexer sem pedido. `painel` = portal Self-Service (chamados e projetos); aba Visão Geral antes de Chamados (`painel/front/overview.php`: cards de atalho e meus chamados em andamento; estilo base das páginas novas em `_base_style.php`); cards Onboarding de Colaborador e Solicitar certificado; Onboarding (`painel/front/onboarding.php` + `ativacentral/src/Onboarding.php`: formulário do DP vira chamado Administrativo › Onboarding de Colaborador com assunto `[Onboarding] nome – início data – setor`, alerta se faltam menos de 3 dias úteis; Unidade obrigatória; sem pergunta de monitor adicional; estoque = computadores/monitores com status de item "Em estoque" (criado sozinho) e sem usuário; sem estoque abre chamado em Administrativo › Compras ligado ao do onboarding); tela de erro do Self-Service (`painel/front/_error_page.php`: sem acesso e não encontrado, no estilo do portal em vez da página do GLPI; listener de `kernel.exception` registrado no post_init em `plugin_painel_listen_errors`, só para perfil helpdesk); trava de clique duplo nos formulários POST (`painel/front/_submit_guard.php`, incluída na topbar, ticket.php e profile.php; o token CSRF vale uma vez só; envio repetido que chegar ao servidor só volta para a página anterior, sem repetir a ação); o andamento automático dos projetos fica em `painel/inc/progress.php` (hooks de ProjectTask; tarefa principal conclui sozinha quando todas as filhas estão concluídas, `painel_close_parents`).

Padrões dos plugins: `setup.php` (versão, hooks, rotas stateless em
`plugin_<nome>_boot`), `hook.php` (install), `src/` (namespace
`GlpiPlugin\<Nome>`), `src/Controller/` (rotas Symfony por atributo),
`front/` (páginas), `templates/` (Twig), `public/` (css/js). Colunas novas às
vezes são criadas "na hora" com marcador em `Config` (ver `MobileDevices::ensureSchema`).

## Repositório relacionado

`diego-o-pessoa/ativa-suporte-android` (fork do RustDesk, branch
`claude/ativa-suporte`): app Android **Ativa Suporte**, **Ativa Instalador**
(`instalador/`) e app Windows **Ativa Remote T.I.** (`flutter/lib/ativa/tech/`).
Builds só no GitHub Actions (`ativa-android.yml`, `ativa-instalador.yml`,
`ativa-windows.yml`); a ponte Rust/Dart não existe localmente.

## Testes (rodar só os da área alterada)

```bash
# Ativa Updater — serviço Windows (~60 s)
cd glpi_data/plugins/ativaupdater && python3 -m unittest tests.test_unified_updater
# Ativa Updater — PHP
php glpi_data/plugins/ativaupdater/tests/php/run.php
# Clientes Python
cd glpi_data/plugins/ativawallpaper/client && python3 -m unittest discover tests
cd glpi_data/plugins/ativaguardian/client && python3 -m unittest discover tests
# PHP: checagem de sintaxe
php -l <arquivo>
```

Para uma classe só: `python3 -m unittest tests.test_unified_updater.RemoteAccessTests`.
No Linux, 9 testes do Ativa Guardian já falham por dependerem do Windows
(`ctypes.WinDLL`, antivírus): não é regressão; compare com o estado antes da mudança.
Testar contra um GLPI real exige banco (não há um pronto no repositório).

## Convenções

- Commits em português, prefixo `Fix:`, `Feat:`, `Add:`, `Update:`; corpo
  explicando o porquê. Mudanças do GLPI vão para `main` (o usuário faz
  `git pull origin main` no servidor).
- Instalador unificado: qualquer mudança em `.iss`, build ou clientes Windows
  sobe 1 no último número de `unified-version.txt` (sem quebra de linha) e o
  usuário roda `git pull` em `C:\Github\glpi` antes do build
  (detalhes em `.claude/rules/unified-installer.md`).
- Mudou a versão do serviço (`UPDATER_VERSION`)? Atualizar também a asserção
  em `tests/test_unified_updater.py` (`VersionTests`).
- Nunca versionar segredos (`.env`, `bootstrap-config.json`, chaves).
- Comentários no código em português sem acento, como no restante do código.

## Como trabalhar (economia de contexto)

1. Não reler arquivos que não mudaram; reaproveitar o que já está no contexto.
2. Localizar com `grep`/busca antes de abrir arquivos; ler só o trecho relevante.
3. Nada de varreduras completas do projeto sem necessidade; começar pelo plugin
   da tarefa e só ir ao núcleo (`glpi_data/src/`) se precisar.
4. Não repetir diagnósticos e verificações já feitos na sessão.
5. Alterações pontuais, preservando o comportamento existente; não refatorar
   o que não foi pedido.
6. Planos e explicações curtos; relatar só o que mudou, decisões e resultado dos testes.
7. Agrupar operações relacionadas (leituras, edições e um único commit por entrega).
8. Rodar apenas os testes que cobrem a alteração (suíte completa só se a mudança for ampla).
9. Manter este arquivo atualizado quando mudar estrutura, comandos ou convenções.

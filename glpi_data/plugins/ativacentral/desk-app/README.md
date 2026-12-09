# Ativa Atendimento

Programa do Windows (WPF nativo) para o T.I. atender chamados, no estilo do
TomTicket. Conversa com o GLPI pela API `ativacentral/front/desk.api.php`
(dados reais: lista, fases, SLA, conversa, status, responsável) e usa as
mesmas regras da tela do chamado do GLPI (`TicketView::handle`).

- **Só T.I.**: equipe e gestor do setor das melhorias (Gestores) e quem
  administra o GLPI. Outras contas recebem "O Ativa Atendimento é só para o T.I.".
- **Login**: janela de login com a conta Microsoft (o mesmo SAML do GLPI); em
  máquina no Microsoft 365 a conta do Windows entra sozinha. O programa guarda
  o login em `%LOCALAPPDATA%\AtivaAtendimento` e só pede de novo quando a
  sessão do GLPI cair.
- Lateral: Chamados (Situação, Prazos, Prioridade, Categoria) e Meus chamados
  (Todos, Abertos, Aguardando usuário, SLA estourado, Acompanhando, Finalizados).
- Chamado: fases, conversa, Responder / Nota privada / Solução (Ctrl+Enter),
  status depois de enviar, Assumir, Cancelar, Reabrir, Finalizar e o painel
  com solicitante, SLA, responsável, status, prioridade e tipo. Anexos abrem
  com o programa padrão do Windows.
- Novo chamado abre o formulário do GLPI no navegador.
- Fechar no X deixa na bandeja; aviso do Windows com as novidades do sino.
- Endereço: padrão `https://chamados.ativalocacao.com.br:8443`; para trocar,
  `config.json` ao lado do exe ou em `%ProgramData%\AtivaLocacao\Atendimento\`:
  `{ "Url": "https://servidor:porta", "NotifySeconds": 20 }`

## Instalador e atualização

Fora do instalador unificado (é só do T.I.). O instalador próprio
(`installer/AtivaAtendimento.iss`, Inno Setup) instala em
`C:\Program Files\Ativa Atendimento`; instalar uma versão nova por cima fecha o
programa, troca os arquivos e abre de novo, mantendo login e configuração.

A cada entrega suba `<Version>` no `AtivaAtendimento.csproj`. Para gerar,
no Windows: `git pull` em `C:\Github\glpi` e duplo clique em
`desk-app\Criar-Instalador.cmd` (instala o .NET SDK 8 e o Inno Setup 6 pelo
winget se faltarem). Sai em `desk-app\output\AtivaAtendimento-Setup-<versão>.exe`.

# Ativa Atendimento

Programa do Windows para o T.I. atender chamados. Abre a Central de
Atendimento do GLPI (`ativacentral/front/desk.php`) numa janela própria
(Microsoft Edge WebView2, já vem no Windows 10/11).

- Fechar no X deixa o programa na bandeja; Sair pelo botão direito do ícone.
- Aviso do Windows quando chega novidade no sino do GLPI; clicar abre o chamado.
- Bandeja: Iniciar com o Windows.
- Endereço: padrão `https://chamados.ativalocacao.com.br:8443/...desk.php`; para trocar,
  `config.json` ao lado do exe ou em `%ProgramData%\AtivaLocacao\Atendimento\`:
  `{ "Url": "https://.../plugins/ativacentral/front/desk.php", "NotifySeconds": 20 }`
- Dados (login do GLPI) em `%LOCALAPPDATA%\AtivaAtendimento`.

Build (Windows, .NET SDK 8+): `.\build-desk.ps1` → `dist\AtivaAtendimento.exe`.

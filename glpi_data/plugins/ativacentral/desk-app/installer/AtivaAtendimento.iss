; Instalador do Ativa Atendimento (programa do T.I. para atender chamados).
; Instalar uma versao nova por cima atualiza: fecha o programa aberto, troca os
; arquivos e abre de novo. Configuracao e login ficam (em %LOCALAPPDATA%).
; Instala na pasta do usuario (sem pedir administrador) para o programa poder se
; atualizar sozinho: ele baixa a versao publicada no GLPI (front/desk.release.php)
; e roda este instalador com /VERYSILENT.
; Gerado pelo build-desk.ps1 ou pelo GitHub Actions (ativa-atendimento.yml).

#ifndef AppVersion
  #define AppVersion "1.0.0"
#endif
#ifndef DistDir
  #define DistDir "..\dist"
#endif

[Setup]
AppId={{6B1E2A55-3C8E-4C71-9F0D-5A7E1D0A7E01}
AppName=Ativa Atendimento
AppVersion={#AppVersion}
AppVerName=Ativa Atendimento {#AppVersion}
AppPublisher=Ativa Locação
VersionInfoVersion={#AppVersion}
DefaultDirName={localappdata}\Programs\Ativa Atendimento
DefaultGroupName=Ativa Atendimento
DisableProgramGroupPage=yes
DisableDirPage=auto
UsePreviousAppDir=yes
PrivilegesRequired=lowest
ArchitecturesInstallIn64BitMode=x64compatible
OutputDir=..\output
OutputBaseFilename=AtivaAtendimento-Setup-{#AppVersion}
SetupIconFile=..\app.ico
UninstallDisplayIcon={app}\AtivaAtendimento.exe
Compression=lzma2
SolidCompression=yes
WizardStyle=modern
CloseApplications=force
RestartApplications=no

[Languages]
Name: "pt"; MessagesFile: "compiler:Languages\BrazilianPortuguese.isl"

[Tasks]
Name: "desktopicon"; Description: "Criar atalho na área de trabalho"; GroupDescription: "Atalhos:"

[InstallDelete]
; Versao 1.0 (janela web) deixava estes arquivos
Type: files; Name: "{app}\Microsoft.Web.WebView2.WinForms.dll"

[Files]
Source: "{#DistDir}\*"; DestDir: "{app}"; Flags: ignoreversion recursesubdirs createallsubdirs

[Icons]
Name: "{group}\Ativa Atendimento"; Filename: "{app}\AtivaAtendimento.exe"
Name: "{group}\Desinstalar Ativa Atendimento"; Filename: "{uninstallexe}"
Name: "{autodesktop}\Ativa Atendimento"; Filename: "{app}\AtivaAtendimento.exe"; Tasks: desktopicon

[Run]
Filename: "{app}\AtivaAtendimento.exe"; Description: "Abrir o Ativa Atendimento"; Flags: nowait postinstall

[UninstallRun]
Filename: "{sys}\taskkill.exe"; Parameters: "/F /IM AtivaAtendimento.exe"; Flags: runhidden; RunOnceId: "FecharAtendimento"

[Code]
// Fecha o programa aberto (inclusive o que esta so na bandeja) antes de trocar os arquivos.
function PrepareToInstall(var NeedsRestart: Boolean): String;
var
  Code: Integer;
begin
  Exec(ExpandConstant('{sys}\taskkill.exe'), '/F /IM AtivaAtendimento.exe', '', SW_HIDE, ewWaitUntilTerminated, Code);
  Sleep(800);
  Result := '';
end;

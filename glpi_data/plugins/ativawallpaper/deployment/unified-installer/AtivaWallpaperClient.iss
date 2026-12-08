#ifndef WallpaperClientPath
  #error WallpaperClientPath is required
#endif
#ifndef UnifiedUpdaterPath
  #error UnifiedUpdaterPath is required
#endif
#ifndef RustDeskPath
  #error RustDeskPath is required
#endif
#ifndef GuardianPath
  #error GuardianPath is required
#endif
#ifndef GuardianConfigPath
  #error GuardianConfigPath is required
#endif
#ifndef UpdaterConfigPath
  #error UpdaterConfigPath is required
#endif
#ifndef BootstrapConfigPath
  #error BootstrapConfigPath is required
#endif
#ifndef AgentMsiPath
  #error AgentMsiPath is required
#endif
#ifndef AgentVersion
  #error AgentVersion is required
#endif
#ifndef AgentServerUrl
  #error AgentServerUrl is required
#endif
#ifndef BuildOutputDir
  #error BuildOutputDir is required
#endif
#ifndef BundleVersion
  #define BundleVersion "1.5.0"
#endif
#ifndef ClientVersion
  #define ClientVersion "?"
#endif
#ifndef UpdaterVersion
  #define UpdaterVersion "?"
#endif
#ifndef GuardianVersion
  #define GuardianVersion "?"
#endif
#ifndef WorkspaceVersion
  #define WorkspaceVersion ""
#endif

; SHA-1 dos executaveis do pacote, calculado no build. Na maquina, o arquivo
; instalado so e regravado (e o servico dele so e parado) quando e diferente:
; reinstalar a mesma versao nao mexe em executavel em uso e nao da mais
; "acesso negado" (Repetir/Ignorar) para cada servico.
#define UpdaterSha1 GetSHA1OfFile(UnifiedUpdaterPath)
#define RustDeskSha1 GetSHA1OfFile(RustDeskPath)
#define GuardianSha1 GetSHA1OfFile(GuardianPath)
#ifdef WorkspacePath
  #define WorkspaceSha1 GetSHA1OfFile(WorkspacePath)
#endif

[Setup]
AppId={{9F8B7C6D-E5D4-4C32-8A1A-B445015310C1}
AppName=Ativa Unified Agent
AppVersion={#BundleVersion}
VersionInfoVersion={#BundleVersion}
; Shown in the file properties: the bundle number alone does not tell which components it carries.
; Inno Setup keeps this field short (about 60 characters).
VersionInfoDescription=Ativa: Wallpaper {#ClientVersion}, Updater {#UpdaterVersion}, Guardian {#GuardianVersion}
AppPublisher=Ativa Locacao
AppPublisherURL=https://chamados.ativalocacao.com.br:8443/
CreateAppDir=no
PrivilegesRequired=admin
ArchitecturesAllowed=x64compatible
ArchitecturesInstallIn64BitMode=x64compatible
DisableProgramGroupPage=yes
DisableReadyPage=no
Uninstallable=no
OutputDir={#BuildOutputDir}
OutputBaseFilename=Ativa-Unified-Agent-Setup
Compression=lzma2/ultra64
SolidCompression=yes
WizardStyle=modern
SetupLogging=yes
CloseApplications=no
RestartApplications=no
; Services up to 1.4.0 pass /CLOSEAPPLICATIONS, which overrides CloseApplications=no.
; The Restart Manager then tried to stop the updater service for 90 s and aborted
; the installation. A filter that matches no file keeps it from checking anything.
CloseApplicationsFilter=*.ativa-restart-manager-disabled

[Files]
Source: "{#WallpaperClientPath}"; DestDir: "{tmp}"; DestName: "AtivaWallpaperClient.exe"; Flags: deleteafterinstall ignoreversion
Source: "{#UnifiedUpdaterPath}"; DestDir: "{commonappdata}\AtivaLocacao\UnifiedUpdater"; DestName: "AtivaUnifiedUpdater.exe"; Flags: ignoreversion; Check: FileDiffers('{commonappdata}\AtivaLocacao\UnifiedUpdater\AtivaUnifiedUpdater.exe', '{#UpdaterSha1}')
Source: "{#RustDeskPath}"; DestDir: "{commonappdata}\AtivaLocacao\UnifiedUpdater"; DestName: "rustdesk.exe"; Flags: ignoreversion; Check: FileDiffers('{commonappdata}\AtivaLocacao\UnifiedUpdater\rustdesk.exe', '{#RustDeskSha1}')
Source: "{#AgentMsiPath}"; DestDir: "{tmp}"; DestName: "GLPI-Agent-{#AgentVersion}-x64.msi"; Flags: deleteafterinstall ignoreversion
Source: "{#BootstrapConfigPath}"; DestDir: "{tmp}"; DestName: "bootstrap-config.json"; Flags: deleteafterinstall ignoreversion
; OpenSSH Server para administracao do T.I. (le a chave publica e a sub-rede da VPN do bootstrap).
Source: "Install-OpenSSH.ps1"; DestDir: "{tmp}"; Flags: deleteafterinstall ignoreversion
Source: "{#UpdaterConfigPath}"; DestDir: "{tmp}"; DestName: "ativaupdater-service-config.json"; Flags: deleteafterinstall ignoreversion
; O Guardian mora em Program Files (nao em ProgramData, onde ficam so os dados dele).
; O servico e parado em ssInstall para o arquivo nao estar em uso nesta copia.
Source: "{#GuardianPath}"; DestDir: "{commonpf}\Ativa Locacao\Guardian"; DestName: "AtivaGuardian.exe"; Flags: ignoreversion; Check: FileDiffers('{commonpf}\Ativa Locacao\Guardian\AtivaGuardian.exe', '{#GuardianSha1}')
; Copia para liberar a manutencao quando o Guardian instalado sumiu (so sob demanda).
Source: "{#GuardianPath}"; DestName: "AtivaGuardianAuth.exe"; Flags: dontcopy
Source: "{#GuardianConfigPath}"; DestDir: "{tmp}"; DestName: "ativaguardian-service-config.json"; Flags: deleteafterinstall ignoreversion
#ifdef WorkspaceConfigPath
; Config do Ativa Workspace (etapa ENTRA_LOGIN). Opcional: so entra quando o
; build recebe a config baixada em Ativa Workspace > Configuracoes.
Source: "{#WorkspaceConfigPath}"; DestDir: "{tmp}"; DestName: "ativaworkspace-service-config.json"; Flags: deleteafterinstall ignoreversion
#endif
#ifdef WorkspacePath
; Servico Ativa Workspace, proprio (independente do Updater). Mora em ProgramData.
Source: "{#WorkspacePath}"; DestDir: "{commonappdata}\AtivaLocacao\Workspace"; DestName: "AtivaWorkspace.exe"; Flags: ignoreversion; Check: FileDiffers('{commonappdata}\AtivaLocacao\Workspace\AtivaWorkspace.exe', '{#WorkspaceSha1}')
; Copia reserva: se depois do [Files] o exe instalado nao for a versao do pacote
; (visto em campo: arquivo "instalado" seguia respondendo 1.8.17), regrava.
Source: "{#WorkspacePath}"; DestName: "AtivaWorkspacePacote.exe"; Flags: dontcopy
#endif
#ifdef UninstallerPath
; Desinstalador (AtivaUninstaller.iss), registrado em Aplicativos do Windows.
Source: "{#UninstallerPath}"; DestDir: "{commonpf}\Ativa Locacao\Desinstalar"; DestName: "Desinstalar-Ativa.exe"; Flags: ignoreversion
#endif

; O atalho "Manutencao Ativa" e criado em [Code] (CreateMaintenanceShortcut):
; em [Icons], uma falha ao gravar o .lnk (ex.: "IPersistFile::Save failed;
; code 0x80070005", sobra de instalacao anterior ou antivirus) abortava a
; instalacao inteira. O atalho e so um atalho - nunca pode impedir a instalacao.
[UninstallDelete]
Type: files; Name: "{commonprograms}\Ativa\Manutencao Ativa.lnk"
Type: dirifempty; Name: "{commonprograms}\Ativa"

[Code]
var
  AgentRestartRequired: Boolean;
  ReplacedUpdaterPath: String;
  { Motivo da falha do GLPI Agent (vazio = instalou). Os demais componentes
    seguem instalando; o aviso aparece no fim. }
  AgentFailure: String;
  WallpaperFailure: String;
  { Outro antivirus ativo (o Windows desligou o Defender): nome para o aviso final. }
  OtherAntivirus: String;
  { Algum arquivo instalado estava sem permissao e precisou de conserto. }
  PermissionsRepaired: Boolean;

procedure RunRequired(const Description, Filename, Parameters: String);
var
  ResultCode: Integer;
begin
  WizardForm.StatusLabel.Caption := Description;
  Log(Description + ': ' + Filename + ' ' + Parameters);
  if not Exec(Filename, Parameters, '', SW_HIDE, ewWaitUntilTerminated, ResultCode) then
    RaiseException(Description + ' nao pode ser iniciada. Codigo: ' + IntToStr(ResultCode));

  if (ResultCode <> 0) and (ResultCode <> 1641) and (ResultCode <> 3010) then
    RaiseException(Description + ' falhou. Codigo de saida: ' + IntToStr(ResultCode));

  if (ResultCode = 1641) or (ResultCode = 3010) then
    AgentRestartRequired := True;
end;

{ sc.exe com a saida guardada: o codigo sozinho ("2", "1072") nao diz nada
  na tela; o texto do Windows vai para o log e para a mensagem de erro. }
function ScRun(const Parameters: String; var Output: String): Integer;
var
  OutFile: String;
  Lines: TArrayOfString;
  I, ResultCode: Integer;
begin
  OutFile := ExpandConstant('{tmp}\sc-saida.txt');
  DeleteFile(OutFile);
  if not Exec(ExpandConstant('{cmd}'),
      '/C ""' + ExpandConstant('{sys}\sc.exe') + '" ' + Parameters + ' > "' + OutFile + '" 2>&1"',
      '', SW_HIDE, ewWaitUntilTerminated, ResultCode) then
    ResultCode := -1;
  Output := '';
  if LoadStringsFromFile(OutFile, Lines) then
    for I := 0 to GetArrayLength(Lines) - 1 do
      if Trim(Lines[I]) <> '' then
        Output := Output + ' ' + Trim(Lines[I]);
  Output := Trim(Output);
  Log('sc ' + Parameters + ' -> codigo ' + IntToStr(ResultCode) + ': ' + Output);
  Result := ResultCode;
end;

{ O executavel instalado e diferente do que vem no pacote (ou nao existe)?
  Usado no [Files] (Check) e antes de parar cada servico. Na duvida (arquivo
  ilegivel), considera diferente: o comportamento antigo, de regravar. }
function FileDiffers(const Path, Sha1: String): Boolean;
var
  Target, Current: String;
begin
  Target := ExpandConstant(Path);
  Result := True;
  if not FileExists(Target) then
    exit;
  try
    Current := GetSHA1OfFile(Target);
  except
    Log('Nao foi possivel ler ' + Target + ' para comparar: ' + GetExceptionMessage);
    exit;
  end;
  Result := CompareText(Current, Sha1) <> 0;
  if not Result then
    Log('Ja instalado e identico ao do pacote; nao sera regravado: ' + Target);
end;

{ PID do processo de um servico (0 se parado ou nao achado), pelo "sc queryex". }
function ServicePid(const Service: String): Integer;
var
  Output, Digits: String;
  P, I: Integer;
begin
  Result := 0;
  if ScRun('queryex ' + Service, Output) <> 0 then
    exit;
  P := Pos('PID', Uppercase(Output));
  if P = 0 then
    exit;
  Output := Copy(Output, P + 3, 40);
  P := Pos(':', Output);
  if P = 0 then
    exit;
  Digits := '';
  for I := P + 1 to Length(Output) do begin
    if (Output[I] >= '0') and (Output[I] <= '9') then
      Digits := Digits + Output[I]
    else if Digits <> '' then
      break
    else if Output[I] <> ' ' then
      break;
  end;
  Result := StrToIntDef(Digits, 0);
end;

{ Espera o servico chegar a STOPPED; se nao chegar no prazo, encerra o
  processo dele. Sem isso o [Files] seguia com o executavel ainda em uso e o
  Windows respondia "acesso negado" (Repetir/Ignorar) para cada servico. }
procedure WaitServiceStopped(const Service: String; Seconds: Integer);
var
  Attempt, Pid, ResultCode: Integer;
  Output: String;
begin
  for Attempt := 1 to Seconds do begin
    ScRun('query ' + Service, Output);
    if Pos('STOPPED', Uppercase(Output)) > 0 then begin
      Log('Servico ' + Service + ' parado.');
      { O SCM informa STOPPED pouco antes de o processo liberar o executavel. }
      Sleep(2000);
      exit;
    end;
    Sleep(1000);
  end;
  Pid := ServicePid(Service);
  if Pid > 0 then begin
    Log('Servico ' + Service + ' nao parou em ' + IntToStr(Seconds) + ' s; encerrando o processo ' + IntToStr(Pid) + '.');
    Exec(ExpandConstant('{sys}\taskkill.exe'), '/PID ' + IntToStr(Pid) + ' /F', '', SW_HIDE, ewWaitUntilTerminated, ResultCode);
    Sleep(3000);
  end;
end;

{ Registra/atualiza o servico AtivaUnifiedUpdater.
  Visto em campo: logo apos desinstalar, o servico antigo ainda existia
  ("sc query" achava) mas o "sc config" falhava (codigo 2) e o instalador
  parava. Servico marcado para exclusao, ou com o registro pela metade, nao
  aceita alteracao: agora ele e parado, apagado, o Windows tem ate 30 s para
  solta-lo e ele e criado de novo. }
procedure ConfigureUpdaterService(const UpdaterPath: String);
var
  Code, Tries: Integer;
  Output, ServiceArgs: String;
begin
  ServiceArgs := 'binPath= "' + UpdaterPath + ' --service" start= auto DisplayName= "Ativa Unified Updater"';
  WizardForm.StatusLabel.Caption := 'Atualizando os parametros do servico...';
  if ScRun('query AtivaUnifiedUpdater', Output) = 0 then begin
    if ScRun('config AtivaUnifiedUpdater ' + ServiceArgs, Output) = 0 then
      exit;
    Log('O servico antigo nao aceitou a nova configuracao; recriando.');
    WizardForm.StatusLabel.Caption := 'Recriando o servico de atualizacao...';
    ScRun('stop AtivaUnifiedUpdater', Output);
    Sleep(3000);
    ScRun('delete AtivaUnifiedUpdater', Output);
  end;
  { Servico "marcado para exclusao" so some quando o Windows solta o ultimo
    acesso a ele (processo antigo, console de servicos aberto...). }
  Tries := 0;
  while (ScRun('query AtivaUnifiedUpdater', Output) = 0) and (Tries < 15) do begin
    Sleep(2000);
    Tries := Tries + 1;
  end;
  WizardForm.StatusLabel.Caption := 'Registrando o servico de atualizacao...';
  Code := ScRun('create AtivaUnifiedUpdater ' + ServiceArgs, Output);
  if Code <> 0 then
    RaiseException(
      'Nao foi possivel registrar o servico Ativa Unified Updater (codigo ' + IntToStr(Code) + ').' + #13#10 +
      'Windows: ' + Output + #13#10#13#10 +
      'O servico da instalacao anterior ainda esta preso no Windows. Feche a janela "Servicos" se estiver ' +
      'aberta, reinicie o computador e rode o instalador de novo.');
end;

procedure RunOptional(const Filename, Parameters: String);
var
  ResultCode: Integer;
begin
  Log('Executando: ' + Filename + ' ' + Parameters);
  if Exec(Filename, Parameters, '', SW_HIDE, ewWaitUntilTerminated, ResultCode) then
    Log('Codigo de saida: ' + IntToStr(ResultCode));
end;

{ OpenSSH Server para administracao do T.I. Uma falha NAO aborta o pacote
  (os demais componentes seguem). O script le a chave publica e a sub-rede da
  VPN do bootstrap-config.json; sem chave, nao faz nada. }
procedure InstallOpenSSH();
var
  ResultCode: Integer;
begin
  WizardForm.StatusLabel.Caption := 'Configurando o acesso de administracao (OpenSSH)...';
  Log('Instalando/ajustando o OpenSSH Server.');
  if not Exec(ExpandConstant('{sys}\WindowsPowerShell\v1.0\powershell.exe'),
      '-NoProfile -ExecutionPolicy Bypass -File "' + ExpandConstant('{tmp}\Install-OpenSSH.ps1') +
      '" -BootstrapConfig "' + ExpandConstant('{tmp}\bootstrap-config.json') + '"',
      '', SW_HIDE, ewWaitUntilTerminated, ResultCode) then
    ResultCode := -1;
  Log('OpenSSH Server: codigo ' + IntToStr(ResultCode));
end;

{ Linha do log do msiexec que explica a falha: o "Error/Erro NNNN" antes do
  primeiro "Return value 3" (a acao que falhou). Vazio se nao achar. }
function MsiFailureReason(const LogPath: String): String;
var
  Lines: TArrayOfString;
  I, J, Stop: Integer;
  Line: String;
begin
  Result := '';
  if not LoadStringsFromFile(LogPath, Lines) then
    exit;
  for I := 0 to GetArrayLength(Lines) - 1 do begin
    Line := Lowercase(Lines[I]);
    if (Pos('return value 3', Line) > 0) or (Pos('valor de retorno 3', Line) > 0) then begin
      Stop := I - 80;
      if Stop < 0 then
        Stop := 0;
      for J := I - 1 downto Stop do begin
        Line := Lowercase(Lines[J]);
        if (Pos('error ', Line) > 0) or (Pos('erro ', Line) > 0) then begin
          Result := Trim(Lines[J]);
          break;
        end;
      end;
      if Result = '' then
        Result := Trim(Lines[I]);
      break;
    end;
  end;
  if Length(Result) > 300 then
    Result := Copy(Result, 1, 300) + '...';
end;

function RunAgentMsi(const Parameters: String): Integer;
var
  Attempt: Integer;
begin
  Result := -1;
  for Attempt := 1 to 10 do begin
    Log('Instalando o GLPI Agent (tentativa ' + IntToStr(Attempt) + '): msiexec.exe ' + Parameters);
    if not Exec(ExpandConstant('{sys}\msiexec.exe'), Parameters, '', SW_HIDE, ewWaitUntilTerminated, Result) then begin
      Log('msiexec nao pode ser iniciado. Codigo: ' + IntToStr(Result));
      exit;
    end;
    { 1618: outra instalacao do Windows Installer em andamento (ex.: Windows Update). }
    if Result <> 1618 then
      exit;
    Log('Windows Installer ocupado (1618); nova tentativa em 30 segundos.');
    Sleep(30000);
  end;
end;

{ Motivo da falha do cliente de Wallpaper, do log dele (o codigo de saida
  so diz 2 = erro conhecido, 3 = inesperado). Para erro inesperado, a ultima
  linha do traceback (ex.: "PermissionError: [WinError 5] Acesso negado: ..."). }
function WallpaperFailureReason(): String;
var
  Dir: String;
  Rec: TFindRec;
  Newest: String;
  NewestHigh, NewestLow: Cardinal;
  Lines: TArrayOfString;
  I: Integer;
  Line, LastError, TraceTail: String;
begin
  Result := '';
  Dir := ExpandConstant('{commonappdata}\AtivaLocacao\Wallpaper\logs\');
  Newest := '';
  NewestHigh := 0;
  NewestLow := 0;
  if FindFirst(Dir + 'client-*.log', Rec) then begin
    try
      repeat
        if (Newest = '') or (Rec.LastWriteTime.dwHighDateTime > NewestHigh) or
           ((Rec.LastWriteTime.dwHighDateTime = NewestHigh) and (Rec.LastWriteTime.dwLowDateTime > NewestLow)) then begin
          Newest := Rec.Name;
          NewestHigh := Rec.LastWriteTime.dwHighDateTime;
          NewestLow := Rec.LastWriteTime.dwLowDateTime;
        end;
      until not FindNext(Rec);
    finally
      FindClose(Rec);
    end;
  end;
  if (Newest = '') or not LoadStringsFromFile(Dir + Newest, Lines) then begin
    Result := 'sem log do cliente (a pasta C:\ProgramData\AtivaLocacao\Wallpaper esta bloqueada?)';
    exit;
  end;
  LastError := '';
  TraceTail := '';
  for I := 0 to GetArrayLength(Lines) - 1 do begin
    Line := Lines[I];
    if Pos(' ERROR ', Line) > 0 then begin
      LastError := Trim(Copy(Line, Pos(' ERROR ', Line) + 7, 300));
      TraceTail := '';
    { Linha do traceback: sem data na frente (linhas do log comecam com o ano)
      e sem recuo ("  File ..."), ex.: "PermissionError: [WinError 5] ...". }
    end else if (LastError <> '') and (Line <> '') and (Copy(Line, 1, 1) <> ' ') and
                ((Copy(Line, 1, 1) < '0') or (Copy(Line, 1, 1) > '9')) and
                (Pos('Traceback', Line) <> 1) and (Pos(':', Line) > 0) then
      TraceTail := Trim(Line);
  end;
  if (Pos('INTERNAL_ERROR', LastError) = 1) and (TraceTail <> '') then
    Result := TraceTail
  else
    Result := LastError;
  if Length(Result) > 300 then
    Result := Copy(Result, 1, 300) + '...';
end;

{ Cliente de Wallpaper. Como o GLPI Agent, uma falha NAO aborta o pacote: o
  Updater/Guardian ficam instalados e o auto-reparo tenta de novo depois;
  o motivo aparece no fim. }
procedure InstallWallpaper();
var
  ResultCode: Integer;
  Reason: String;
begin
  WizardForm.StatusLabel.Caption := 'Instalando e registrando o cliente de wallpaper...';
  Log('Instalando o cliente de wallpaper.');
  if not Exec(ExpandConstant('{tmp}\AtivaWallpaperClient.exe'),
      '--install --bootstrap-config "' + ExpandConstant('{tmp}\bootstrap-config.json') + '"',
      '', SW_HIDE, ewWaitUntilTerminated, ResultCode) then
    ResultCode := -1;
  Log('Cliente de wallpaper: codigo ' + IntToStr(ResultCode));
  if ResultCode = 0 then
    exit;
  Reason := WallpaperFailureReason();
  WallpaperFailure := 'codigo ' + IntToStr(ResultCode);
  if Reason <> '' then
    WallpaperFailure := WallpaperFailure + ' - ' + Reason;
  Log('AVISO: o cliente de wallpaper nao foi instalado (' + WallpaperFailure + '). Os demais componentes seguem.');
end;

{ GLPI Agent. Uma falha NAO aborta o pacote: Guardian/Updater/demais seguem
  instalando (sem eles a maquina sumia dos paineis e nada tentava corrigir);
  o motivo aparece no fim e no log. }
procedure InstallGlpiAgent(const Parameters: String);
var
  ResultCode: Integer;
  Reason: String;
begin
  WizardForm.StatusLabel.Caption := 'Instalando ou atualizando o GLPI Agent...';
  ResultCode := RunAgentMsi(Parameters);
  { 1603 (erro fatal) muitas vezes e o servico antigo travado segurando os
    arquivos: para o servico e tenta mais uma vez. }
  if ResultCode = 1603 then begin
    Log('GLPI Agent: 1603; parando o servico antigo e tentando de novo.');
    WizardForm.StatusLabel.Caption := 'Instalando o GLPI Agent (nova tentativa)...';
    RunOptional(ExpandConstant('{sys}\sc.exe'), 'stop glpi-agent');
    Sleep(10000);
    ResultCode := RunAgentMsi(Parameters);
  end;

  if (ResultCode = 1641) or (ResultCode = 3010) then
    AgentRestartRequired := True;
  if (ResultCode = 0) or (ResultCode = 1641) or (ResultCode = 3010) then
    exit;

  Reason := MsiFailureReason(ExpandConstant('{commonappdata}\AtivaLocacao\UnifiedUpdater\logs\glpi-agent-msi.log'));
  AgentFailure := 'codigo ' + IntToStr(ResultCode);
  if Reason <> '' then
    AgentFailure := AgentFailure + ' - ' + Reason;
  Log('AVISO: o GLPI Agent nao foi instalado (' + AgentFailure + '). Os demais componentes seguem.');
end;

function UpdaterServiceRunning(): Boolean;
var
  ResultCode: Integer;
begin
  Result := Exec(ExpandConstant('{cmd}'),
    '/C ""' + ExpandConstant('{sys}\sc.exe') + '" query AtivaUnifiedUpdater | "' + ExpandConstant('{sys}\find.exe') + '" "RUNNING""',
    '', SW_HIDE, ewWaitUntilTerminated, ResultCode) and (ResultCode = 0);
end;

{ Instalacao por cima: o que importa e o servico terminar EM EXECUCAO. Antes,
  "sc start" exigia codigo 0 e abortava a atualizacao inteira com 1056 (o
  servico antigo ainda nao tinha parado, mas estava rodando). }
procedure StartUpdaterService();
var
  Attempt: Integer;
  ResultCode: Integer;
begin
  WizardForm.StatusLabel.Caption := 'Iniciando o servico de atualizacao...';
  if not Exec(ExpandConstant('{sys}\sc.exe'), 'start AtivaUnifiedUpdater', '', SW_HIDE, ewWaitUntilTerminated, ResultCode) then
    ResultCode := -1;
  Log('sc start AtivaUnifiedUpdater: codigo ' + IntToStr(ResultCode));
  for Attempt := 1 to 45 do begin
    if UpdaterServiceRunning() then begin
      if ResultCode = 1056 then
        Log('Aviso: o servico ja estava em execucao (nao parou a tempo); o vigia/Guardian o reinicia na versao nova.');
      Log('Servico AtivaUnifiedUpdater em execucao.');
      exit;
    end;
    Sleep(1000);
  end;
  RaiseException('O servico de atualizacao nao ficou em execucao (sc start: codigo ' + IntToStr(ResultCode) + ').');
end;

procedure StopUpdaterService();
var
  ResultCode: Integer;
begin
  if not Exec(ExpandConstant('{sys}\sc.exe'), 'query AtivaUnifiedUpdater', '', SW_HIDE, ewWaitUntilTerminated, ResultCode) or (ResultCode <> 0) then begin
    Log('Servico AtivaUnifiedUpdater ainda nao instalado.');
    exit;
  end;

  { O servico pode ter iniciado este proprio instalador. Pare-o antes de substituir o executavel. }
  RunOptional(ExpandConstant('{sys}\sc.exe'), 'stop AtivaUnifiedUpdater');
  WaitServiceStopped('AtivaUnifiedUpdater', 60);
end;

procedure StopGuardianService();
var
  ResultCode: Integer;
begin
  if not Exec(ExpandConstant('{sys}\sc.exe'), 'query AtivaGuardian', '', SW_HIDE, ewWaitUntilTerminated, ResultCode) or (ResultCode <> 0) then begin
    Log('Servico AtivaGuardian ainda nao instalado.');
    exit;
  end;

  { Upgrade: o executavel fica em uso enquanto o servico roda, e a secao [Files]
    nao conseguiria substitui-lo. Ao contrario do Updater, o Guardian nunca e
    quem executa esta instalacao, entao parar e suficiente - nao ha necessidade
    de renomear o arquivo. }
  RunOptional(ExpandConstant('{sys}\sc.exe'), 'stop AtivaGuardian');
  { A coleta do Ativa Rede (captura LLDP de ~65 s) pode segurar o processo. }
  WaitServiceStopped('AtivaGuardian', 30);
end;

procedure InstallGuardian();
var
  GuardianExe: String;
  ResultCode: Integer;
  Attempt: Integer;
begin
  GuardianExe := ExpandConstant('{commonpf}\Ativa Locacao\Guardian\AtivaGuardian.exe');

  ForceDirectories(ExpandConstant('{commonappdata}\AtivaLocacao\Guardian\logs'));

  { A configuracao e SEMPRE regravada, inclusive em upgrade.

    O que precisa sobreviver a uma atualizacao e a identidade da maquina, e ela
    mora em machine.json - que este instalador nao toca. O config.json nao tem
    nada especifico da maquina: e inteiramente fornecido pelo servidor (API,
    token, intervalo, coordenadas do Updater para o reparo).

    Preservar o config.json antigo, como era feito antes, significava que uma
    rotacao de token ou um campo novo nunca chegavam a quem ja tinha o Guardian
    instalado - o upgrade instalava o binario novo com configuracao velha. }
  RunRequired(
    'Configurando o Ativa Guardian...',
    GuardianExe,
    '--configure "' + ExpandConstant('{tmp}\ativaguardian-service-config.json') + '"'
  );

  { --install-service cria ou reconfigura (sem duplicar), define startup
    automatico, aplica a recuperacao restart/restart/restart e inicia. }
  RunRequired(
    'Registrando o servico Ativa Guardian...',
    GuardianExe,
    '--install-service'
  );

  { Confirma que ficou realmente Running; o SCM leva alguns segundos. Na
    metade da espera, se ainda nao subiu, pede o inicio mais uma vez. }
  for Attempt := 1 to 40 do begin
    if Attempt = 20 then
      Exec(ExpandConstant('{sys}\sc.exe'), 'start AtivaGuardian', '', SW_HIDE, ewWaitUntilTerminated, ResultCode);
    if Exec(ExpandConstant('{cmd}'),
      '/C ""' + ExpandConstant('{sys}\sc.exe') + '" query AtivaGuardian | "' + ExpandConstant('{sys}\find.exe') + '" "RUNNING""',
      '', SW_HIDE, ewWaitUntilTerminated, ResultCode) and (ResultCode = 0) then begin
      Log('Servico AtivaGuardian em execucao.');
      exit;
    end;
    Sleep(1000);
  end;
  { Nao aborta a instalacao: Agent, Wallpaper e Updater ja foram instalados com
    sucesso e o Windows ainda tentara subir o servico pela politica de falha. }
  Log('AVISO: o servico AtivaGuardian nao confirmou estado RUNNING.');
end;

function IsSupervisedByUpdater(): Boolean;
begin
  { O servico passa /SUPERVISED=1 quando acompanha este instalador ate o fim. }
  Result := ExpandConstant('{param:SUPERVISED|0}') = '1';
end;

procedure PrepareUpdaterExecutable();
var
  UpdaterPath: String;
  ReplacedPath: String;
begin
  UpdaterPath := ExpandConstant('{commonappdata}\AtivaLocacao\UnifiedUpdater\AtivaUnifiedUpdater.exe');
  if IsSupervisedByUpdater() and FileExists(UpdaterPath) then begin
    { O servico continua rodando para registrar falhas e tentar de novo. Um executavel em uso
      pode ser renomeado, liberando o caminho para a nova versao; o servico e reiniciado no fim. }
    ReplacedPath := UpdaterPath + '.old-' + GetDateTimeString('yyyymmddhhnnss', #0, #0);
    if RenameFile(UpdaterPath, ReplacedPath) then begin
      { Guardado para DeinitializeSetup devolver o executavel se a instalacao for abortada. }
      ReplacedUpdaterPath := ReplacedPath;
      Log('Executavel do servico em uso renomeado para ' + ReplacedPath);
      exit;
    end;
    Log('Nao foi possivel renomear o executavel do servico; o servico sera parado.');
  end;
  StopUpdaterService();
end;

procedure SetupWatchdog(const UpdaterPath: String);
var
  WatchdogDir: String;
  WatchdogExe: String;
begin
  { O vigia e uma copia separada do servico, executada por uma tarefa agendada como SYSTEM.
    Ele religa o servico, encerra instalador travado e restaura o executavel se uma atualizacao
    quebra-lo. O proprio servico substitui essa copia depois de conversar com a API. }
  WatchdogDir := ExpandConstant('{commonappdata}\AtivaLocacao\UnifiedUpdater\watchdog');
  WatchdogExe := WatchdogDir + '\AtivaUnifiedUpdater.exe';
  ForceDirectories(WatchdogDir);
  if not FileExists(WatchdogExe) then
    RunOptional(ExpandConstant('{cmd}'), '/C copy /Y "' + UpdaterPath + '" "' + WatchdogExe + '"');
  RunOptional(
    ExpandConstant('{sys}\schtasks.exe'),
    '/Create /F /TN "Ativa Unified Updater Watchdog" /RU SYSTEM /RL HIGHEST /SC MINUTE /MO 15 ' +
    '/TR "\"' + WatchdogExe + '\" --watchdog"'
  );
end;

procedure StartForInteractiveUser(const UpdaterPath: String);
var
  ResultCode: Integer;
  ClientPath: String;
begin
  ClientPath := ExpandConstant('{commonappdata}\AtivaLocacao\Wallpaper\AtivaWallpaperClient.exe');
  if not FileExists(ClientPath) then begin
    Log('Cliente instalado nao foi encontrado para iniciar o polling: ' + ClientPath);
    exit;
  end;

  { Como SYSTEM (servico de atualizacao ou GLPI Inventory), ExecAsOriginalUser iniciaria o
    cliente na sessao 0, sem area de trabalho visivel. O servico inicia uma instancia em cada
    sessao de usuario conectada e retorna 3 quando o instalador nao roda na sessao 0. }
  if Exec(UpdaterPath, '--start-wallpaper-clients', '', SW_HIDE, ewWaitUntilTerminated, ResultCode) and (ResultCode = 0) then begin
    Log('Cliente de wallpaper iniciado nas sessoes de usuario conectadas.');
    exit;
  end;
  Log('Inicio por sessao nao aplicado (codigo ' + IntToStr(ResultCode) + '); usando o usuario que executou o instalador.');

  if ExecAsOriginalUser(ClientPath, '', '', SW_HIDE, ewNoWait, ResultCode) then begin
    Log('Cliente de wallpaper iniciado em modo continuo para o usuario interativo.');
  end else begin
    Log('Nao ha usuario interativo disponivel; o cliente iniciara no proximo login.');
  end;
end;

{ O Defender marca o servico por heuristica de comportamento, nao por assinatura:
  instalar servico + criar tarefa agendada + substituir o proprio executavel e o
  padrao de um dropper, e os binarios PyInstaller nao sao assinados. Ele chegou a
  remover AtivaUnifiedUpdater.exe de maquinas em producao, deixando-as sem updater
  e sem vigia (que mora na mesma pasta e cai junto).

  As exclusoes entram antes de [Files] gravar qualquer coisa: registrar depois nao
  adianta, o arquivo recem-copiado ja teria sido posto em quarentena.

  Falhar aqui nao interrompe a instalacao. Em maquina com outro antivirus, com o
  Defender desativado por politica ou sem os cmdlets do modulo Defender, o comando
  apenas retorna erro e o restante segue normalmente. }
{ O Windows Defender e o antivirus em uso (servico WinDefend rodando). Com
  outro antivirus instalado (ex.: Bitdefender) o Windows desliga o Defender. }
function DefenderIsActive(): Boolean;
var
  Output: String;
begin
  Result := (ScRun('query WinDefend', Output) = 0) and
            ((Pos('RUNNING', Uppercase(Output)) > 0) or (Pos(': 4 ', Output) > 0));
end;

{ Nome do antivirus ativo que nao e o Defender (Central de Seguranca do
  Windows), so para o aviso no fim e no log. Vazio se nao achar. }
function OtherAntivirusName(): String;
var
  Locator, Service, Products, Product: Variant;
  I: Integer;
  Name: String;
begin
  Result := '';
  try
    Locator := CreateOleObject('WbemScripting.SWbemLocator');
    Service := Locator.ConnectServer('.', 'root\SecurityCenter2');
    Products := Service.ExecQuery('SELECT displayName, productState FROM AntiVirusProduct');
    for I := 0 to Products.Count - 1 do begin
      Product := Products.ItemIndex(I);
      Name := Trim(String(Product.displayName));
      { Bit 12 do productState = antivirus ligado. }
      if (Pos('defender', Lowercase(Name)) = 0) and (((Integer(Product.productState) shr 12) and $F) = 1) then begin
        Result := Name;
        exit;
      end;
    end;
  except
    Result := '';
  end;
end;

procedure ExcludeFromDefender();
var
  ProductDir: String;
  GuardianDir: String;
  AgentDir: String;
  Command: String;
begin
  { A raiz do produto, e nao cada subpasta: abaixo dela ficam UnifiedUpdater (o
    servico, o runner e o vigia), Wallpaper (o cliente por usuario) e Deploy (onde
    o Deploy-AtivaUnifiedAgent.ps1 deposita o proprio setup, que tambem ja foi
    posto em quarentena antes de conseguir rodar). Uma entrada so cobre as tres e
    qualquer subpasta que venha depois. }
  ProductDir := ExpandConstant('{commonappdata}\AtivaLocacao');
  { O Guardian e o unico componente que mora em Program Files; sem esta segunda
    entrada o executavel dele ficaria fora da exclusao e seria posto em
    quarentena pela mesma heuristica que ja removeu o Updater em producao. }
  GuardianDir := ExpandConstant('{commonpf}\Ativa Locacao');
  { GLPI Agent: milhares de arquivos Perl examinados na primeira partida do
    servico estouravam os 30 s do Windows (Error 1920 -> msiexec 1603, visto em
    campo numa maquina so com o Defender). So a pasta, nao o processo perl. }
  AgentDir := ExpandConstant('{commonpf}\GLPI-Agent');

  { ExclusionPath cobre os executaveis que o proprio servico regrava a cada
    atualizacao; ExclusionProcess e o que desarma o Behavior:Win32/Persistence,
    que observa o processo em execucao e nao o arquivo em disco. }
  Command :=
    '-NoProfile -NonInteractive -ExecutionPolicy Bypass -Command "' +
    'try { ' +
      'Add-MpPreference -ExclusionPath ''' + ProductDir + ''',''' + GuardianDir + ''',''' + AgentDir + ''' -ErrorAction Stop; ' +
      'Add-MpPreference -ExclusionProcess ''AtivaUnifiedUpdater.exe'',''AtivaWallpaperClient.exe'',''AtivaGuardian.exe'',''AtivaWorkspace.exe'' -ErrorAction Stop; ' +
      'exit 0 ' +
    '} catch { exit 1 }"';

  { So com o Defender em uso. Com outro antivirus (Bitdefender...) o Windows
    desliga o Defender e estas exclusoes nao protegem nada; e alterar a
    configuracao de um antivirus e justamente o que os outros vigiam: visto
    em campo, o instalador era fechado e removido nesse ponto. A liberacao,
    nesse caso, e feita na console do antivirus em uso (aviso no fim). }
  if not DefenderIsActive() then begin
    OtherAntivirus := OtherAntivirusName();
    if OtherAntivirus = '' then
      OtherAntivirus := 'outro antivirus';
    Log('Windows Defender nao esta em uso (' + OtherAntivirus + '); exclusoes do Defender nao registradas.');
    exit;
  end;
  WizardForm.StatusLabel.Caption := 'Registrando exclusoes no Windows Defender...';
  RunOptional(ExpandConstant('{sys}\WindowsPowerShell\v1.0\powershell.exe'), Command);
end;

{ Grava a config do Workspace (api_url + token) em ProgramData, com acesso
  restrito a SYSTEM e Administradores. O modulo do executor (embutido no servico)
  le esse arquivo. Sem a config no pacote, nao faz nada. }
{ Libera AtivaWorkspace.exe antes de [Files] tentar substitui-lo. }
procedure StopWorkspaceService();
var
  ResultCode: Integer;
begin
  if not Exec(ExpandConstant('{sys}\sc.exe'), 'query AtivaWorkspace', '', SW_HIDE, ewWaitUntilTerminated, ResultCode) or (ResultCode <> 0) then
    exit;
  { Antes so pedia para parar e seguia: o [Files] encontrava AtivaWorkspace.exe
    ainda em uso e dava "acesso negado". }
  RunOptional(ExpandConstant('{sys}\sc.exe'), 'stop AtivaWorkspace');
  WaitServiceStopped('AtivaWorkspace', 30);
end;

{ Grava a config e registra o servico Ativa Workspace. So roda quando o exe foi
  incluido no pacote (build com -WorkspaceConfig). O proprio exe valida a config,
  restringe a pasta e registra/inicia o servico (start= auto -> sobe no boot). }
{ Versao que o exe instalado responde (--version); vazio se nao rodou. }
function WorkspaceExeVersion(const Exe: String): String;
var
  OutFile: String;
  Text: AnsiString;
  ResultCode: Integer;
begin
  Result := '';
  OutFile := ExpandConstant('{tmp}\workspace-versao.txt');
  DeleteFile(OutFile);
  if Exec(ExpandConstant('{cmd}'), '/C ""' + Exe + '" --version > "' + OutFile + '" 2>&1"', '', SW_HIDE, ewWaitUntilTerminated, ResultCode)
    and LoadStringFromFile(OutFile, Text) then
    Result := Trim(String(Text));
end;

{ Confere se o AtivaWorkspace.exe instalado e a versao do pacote. Se nao for,
  regrava a partir da copia reserva e confere de novo; se ainda assim nao bater,
  falha com os SHA1 no log (o Updater mostra o erro no painel em vez de "Atualizado"). }
procedure VerifyWorkspaceExe(const Exe: String);
var
  Got, PkgCopy: String;
begin
#ifndef WorkspacePath
  exit;
#else
  if '{#WorkspaceVersion}' = '' then
    exit;
  Got := WorkspaceExeVersion(Exe);
  Log('Ativa Workspace instalado responde "' + Got + '" (pacote: {#WorkspaceVersion}; SHA1 instalado ' + GetSHA1OfFile(Exe) + ', pacote {#WorkspaceSha1}).');
  if Got = '{#WorkspaceVersion}' then
    exit;
  Log('Versao do Ativa Workspace diferente do pacote: regravando o executavel.');
  StopWorkspaceService();
  ExtractTemporaryFile('AtivaWorkspacePacote.exe');
  PkgCopy := ExpandConstant('{tmp}\AtivaWorkspacePacote.exe');
  DeleteFile(Exe + '.old');
  if FileExists(Exe) and not RenameFile(Exe, Exe + '.old') then
    DeleteFile(Exe);
  if not FileCopy(PkgCopy, Exe, False) then
    RaiseException('Nao foi possivel regravar ' + Exe + ' (acesso negado ou arquivo bloqueado pelo antivirus).');
  DeleteFile(Exe + '.old');
  Got := WorkspaceExeVersion(Exe);
  Log('Depois de regravar, o Ativa Workspace responde "' + Got + '" (SHA1 ' + GetSHA1OfFile(Exe) + ').');
  if Got <> '{#WorkspaceVersion}' then
    RaiseException('O Ativa Workspace instalado responde a versao "' + Got + '", mas o pacote traz {#WorkspaceVersion}. ' +
      'Algum programa (antivirus?) devolveu o arquivo antigo: veja o log do instalador.');
#endif
end;

procedure InstallWorkspace();
var
  Exe, ConfigSrc: String;
begin
  Exe := ExpandConstant('{commonappdata}\AtivaLocacao\Workspace\AtivaWorkspace.exe');
  ConfigSrc := ExpandConstant('{tmp}\ativaworkspace-service-config.json');
  { O Workspace faz parte obrigatoria do pacote unificado. Nao silencie um
    pacote incompleto: o updater precisa registrar a falha e tentar novamente. }
  if not FileExists(Exe) then
    RaiseException('Ativa Workspace nao foi incluido no instalador: ' + Exe);
  if not FileExists(ConfigSrc) then
    RaiseException('Configuracao do Ativa Workspace ausente no instalador: ' + ConfigSrc);
  VerifyWorkspaceExe(Exe);
  RunRequired('Configurando o Ativa Workspace...', Exe, '--configure "' + ConfigSrc + '"');
  RunRequired('Registrando o servico Ativa Workspace...', Exe, '--install-service');
  Log('Servico Ativa Workspace instalado.');
end;

{ Atalho do Menu Iniciar para o Ativa Manutencao. Apaga o atalho anterior
  (que pode ter ficado de uma tentativa interrompida) e, se mesmo assim nao
  conseguir gravar, so registra no log e segue: a manutencao continua
  acessivel por AtivaGuardian.exe --maintenance. }
procedure CreateMaintenanceShortcut();
var
  Folder: String;
  Link: String;
begin
  Folder := ExpandConstant('{commonprograms}\Ativa');
  Link := Folder + '\Manutencao Ativa.lnk';
  try
    if FileExists(Link) and not DeleteFile(Link) then
      Log('Aviso: nao foi possivel apagar o atalho anterior ' + Link + '.');
    ForceDirectories(Folder);
    CreateShellLink(Link, 'Autorizar manutencao com a senha Ativa',
      ExpandConstant('{commonpf}\Ativa Locacao\Guardian\AtivaGuardian.exe'), '--maintenance',
      ExpandConstant('{commonpf}\Ativa Locacao\Guardian'), '', 0, SW_SHOWNORMAL);
    Log('Atalho Manutencao Ativa criado.');
  except
    Log('Aviso: atalho Manutencao Ativa nao criado (' + GetExceptionMessage + '). A instalacao continua.');
  end;
end;

{ Entrada "Ativa Unified Agent" em Aplicativos do Windows, apontando para o
  desinstalador com tudo marcado. Como o atalho: falhar nunca impede a instalacao. }
procedure RegisterUninstallEntry();
#ifdef UninstallerPath
var
  Key: String;
  Exe: String;
begin
  Key := 'SOFTWARE\Microsoft\Windows\CurrentVersion\Uninstall\AtivaUnifiedAgent';
  Exe := ExpandConstant('{commonpf}\Ativa Locacao\Desinstalar\Desinstalar-Ativa.exe');
  if not (RegWriteStringValue(HKLM64, Key, 'DisplayName', 'Ativa Unified Agent') and
          RegWriteStringValue(HKLM64, Key, 'DisplayVersion', '{#BundleVersion}') and
          RegWriteStringValue(HKLM64, Key, 'Publisher', 'Ativa Locacao') and
          RegWriteStringValue(HKLM64, Key, 'UninstallString', '"' + Exe + '" /TYPE=tudo') and
          RegWriteStringValue(HKLM64, Key, 'DisplayIcon', ExpandConstant('{commonpf}\Ativa Locacao\Guardian\AtivaGuardian.exe')) and
          RegWriteStringValue(HKLM64, Key, 'InstallLocation', ExpandConstant('{commonpf}\Ativa Locacao')) and
          RegWriteDWordValue(HKLM64, Key, 'NoModify', 1) and
          RegWriteDWordValue(HKLM64, Key, 'NoRepair', 1)) then
    Log('Aviso: entrada em Aplicativos do Windows nao registrada. A instalacao continua.')
  else
    Log('Entrada em Aplicativos do Windows registrada.');
end;
#else
begin
  Log('Build sem desinstalador: entrada em Aplicativos do Windows nao registrada.');
end;
#endif

{ Pasta do produto em que nem administrador entra. Visto em campo: o antivirus
  interrompeu a protecao das pastas no meio (heranca removida, permissoes ainda
  nao concedidas) e, dali em diante, TODA copia de arquivo dava "acesso
  negado" e o Explorer pedia "permissao de administrador" a um administrador.
  So age quando o proprio instalador nao consegue gravar na pasta: retoma a
  posse e recria as permissoes (SYSTEM e Administradores; usuarios so leitura
  onde o componente precisa). Cada componente reaplica as suas ao instalar. }
procedure RepairFolderAccess(const Dir: String; UsersRead: Boolean);
var
  Probe, Grants, Takeown, Icacls: String;
begin
  if not DirExists(Dir) then
    exit;
  Probe := Dir + '\.ativa-acesso.tmp';
  if SaveStringToFile(Probe, 'x', False) then begin
    DeleteFile(Probe);
    exit;
  end;
  Log('Sem acesso de gravacao a ' + Dir + '; recriando as permissoes.');
  WizardForm.StatusLabel.Caption := 'Corrigindo permissoes das pastas Ativa...';
  Takeown := ExpandConstant('{sys}\takeown.exe');
  Icacls := ExpandConstant('{sys}\icacls.exe');
  { /D e a resposta a "sem permissao de leitura, substituir?": S em portugues,
    Y em ingles. A do outro idioma so da erro de sintaxe, sem efeito. }
  RunOptional(Takeown, '/F "' + Dir + '" /A /R /D S');
  RunOptional(Takeown, '/F "' + Dir + '" /A /R /D Y');
  Grants := '*S-1-5-18:(OI)(CI)F *S-1-5-32-544:(OI)(CI)F';
  if UsersRead then
    Grants := Grants + ' *S-1-5-32-545:(OI)(CI)RX';
  RunOptional(Icacls, '"' + Dir + '" /grant:r ' + Grants + ' /C /Q');
  { O conteudo volta a herdar da pasta (ja restrita acima). }
  RunOptional(Icacls, '"' + Dir + '\*" /reset /T /C /L /Q');
  if SaveStringToFile(Probe, 'x', False) then begin
    DeleteFile(Probe);
    Log('Permissoes de ' + Dir + ' corrigidas.');
  end else
    Log('AVISO: ainda sem acesso a ' + Dir + ' (antivirus bloqueando a pasta?).');
end;

procedure RepairAtivaFolders();
var
  Root: String;
begin
  Root := ExpandConstant('{commonappdata}\AtivaLocacao');
  RepairFolderAccess(Root, True);
  RepairFolderAccess(Root + '\Guardian', False);
  RepairFolderAccess(Root + '\UnifiedUpdater', False);
  RepairFolderAccess(Root + '\Workspace', False);
  RepairFolderAccess(Root + '\WorkspaceHelper', True);
  RepairFolderAccess(Root + '\Wallpaper', True);
  RepairFolderAccess(ExpandConstant('{commonpf}\Ativa Locacao'), True);
  RepairFolderAccess(ExpandConstant('{commonpf}\Ativa Locacao\Guardian'), True);
end;

function CanReadFile(const Path: String): Boolean;
var
  Stream: TFileStream;
begin
  Result := True;
  try
    Stream := TFileStream.Create(Path, fmOpenRead or fmShareDenyNone);
    Stream.Free;
  except
    Result := False;
  end;
end;

{ Arquivo que nem administrador consegue abrir. Primeiro tenta o conserto de
  permissao do proprio arquivo; se continuar negado, quem bloqueia e um driver
  (antivirus) e nao ha copia que funcione: devolve o caminho para o aviso. }
function BlockedFile(const Path: String): String;
begin
  Result := '';
  if not FileExists(Path) or CanReadFile(Path) then
    exit;
  { Pode ser so um instante em uso por outro processo: espera e tenta de novo. }
  Sleep(1500);
  if CanReadFile(Path) then
    exit;
  Log('Sem acesso a ' + Path + '; tentando recriar a permissao do arquivo.');
  PermissionsRepaired := True;
  { Visto em campo: arquivo SEM permissao nenhuma, com o grupo Administradores
    como dono. O takeown e negado nesse estado; o que funciona e o icacls
    /reset (o dono sempre pode regravar as permissoes). Por isso o reset vem
    primeiro; o takeown fica para quando o dono e outro. }
  RunOptional(ExpandConstant('{sys}\icacls.exe'), '"' + Path + '" /reset /C /Q');
  if CanReadFile(Path) then begin
    Log('Permissao de ' + Path + ' recriada.');
    exit;
  end;
  RunOptional(ExpandConstant('{sys}\takeown.exe'), '/F "' + Path + '" /A');
  RunOptional(ExpandConstant('{sys}\icacls.exe'), '"' + Path + '" /reset /C /Q');
  if not CanReadFile(Path) then
    Result := Path;
end;

{ Visto em campo: o antivirus marcou o Updater e o Wallpaper como ameaca e
  passou a negar o acesso a eles e aos arquivos que gravaram - ate o takeown
  de administrador. O instalador so mostrava "acesso negado" arquivo por
  arquivo (Repetir/Ignorar) e travava no Wallpaper. Agora para ANTES de mexer
  em qualquer coisa e diz o que fazer. }
procedure CheckBlockedFiles();
var
  Data, List, One: String;
  Files: array[0..7] of String;
  I: Integer;
begin
  Data := ExpandConstant('{commonappdata}\AtivaLocacao');
  Files[0] := Data + '\UnifiedUpdater\AtivaUnifiedUpdater.exe';
  Files[1] := Data + '\UnifiedUpdater\service-config.json';
  Files[2] := Data + '\UnifiedUpdater\state.json';
  Files[3] := Data + '\Wallpaper\AtivaWallpaperClient.exe';
  Files[4] := Data + '\Wallpaper\client.json';
  Files[5] := Data + '\Wallpaper\version.json';
  Files[6] := Data + '\Workspace\AtivaWorkspace.exe';
  Files[7] := ExpandConstant('{commonpf}\Ativa Locacao\Guardian\AtivaGuardian.exe');
  List := '';
  PermissionsRepaired := False;
  for I := 0 to 7 do begin
    One := BlockedFile(Files[I]);
    if One <> '' then
      List := List + #13#10 + '  ' + One;
  end;
  { Havia arquivo sem permissao: os vizinhos (logs, configuracao) costumam
    estar no mesmo estado. O conteudo volta a herdar da pasta de cada
    componente, que mantem a propria protecao. }
  if PermissionsRepaired then begin
    WizardForm.StatusLabel.Caption := 'Corrigindo permissoes dos arquivos Ativa...';
    RunOptional(ExpandConstant('{sys}\icacls.exe'), '"' + Data + '\UnifiedUpdater\*" /reset /T /C /L /Q');
    RunOptional(ExpandConstant('{sys}\icacls.exe'), '"' + Data + '\Wallpaper\*" /reset /T /C /L /Q');
    RunOptional(ExpandConstant('{sys}\icacls.exe'), '"' + Data + '\Workspace\*" /reset /T /C /L /Q');
  end;
  if List = '' then
    exit;
  Log('Arquivos bloqueados mesmo para administrador:' + List);
  RaiseException(
    'O Windows esta negando o acesso a arquivos da Ativa mesmo para administrador:' + #13#10 + List + #13#10#13#10 +
    'O instalador tentou recriar as permissoes desses arquivos e nao conseguiu. Reinicie o computador e rode o ' +
    'instalador de novo. Se repetir, algum programa esta bloqueando esses arquivos (antivirus): libere-os na ' +
    'console do antivirus (quarentena / exclusoes) antes de instalar.' + #13#10#13#10 +
    'Nada foi instalado nesta tentativa.');
end;

procedure CurStepChanged(CurStep: TSetupStep);
var
  GuardianAuth: String;
  UpdaterPath: String;
  UpdaterLogDir: String;
  AgentMsi: String;
  AgentParameters: String;
  ResultCode: Integer;
  GuardianChanged, WorkspaceChanged: Boolean;
begin
  if CurStep = ssInstall then begin
    { Ask the installed Guardian BEFORE changing any file/service. Automatic
      deployments run as SYSTEM; local administrators use the Ativa password. }
    { Antes de tudo: sem acesso as pastas, nem o maintenance.json abaixo e visto. }
    RepairAtivaFolders();
    { Arquivo que nem administrador abre (antivirus): para aqui, com instrucao. }
    CheckBlockedFiles();
    if FileExists(ExpandConstant('{commonappdata}\AtivaLocacao\Guardian\maintenance.json')) then begin
      GuardianAuth := ExpandConstant('{commonpf}\Ativa Locacao\Guardian\AtivaGuardian.exe');
      { Protecao ativa, mas o Guardian instalado sumiu (visto em campo: o
        antivirus o apagou numa tentativa anterior). Sem esta liberacao os
        servicos seguiam trancados e rodando, e toda copia de arquivo dava
        "acesso negado". Usa o Guardian do proprio pacote para pedir a senha. }
      if not FileExists(GuardianAuth) then begin
        Log('Guardian instalado nao encontrado; usando o do pacote para liberar a manutencao.');
        ExtractTemporaryFile('AtivaGuardianAuth.exe');
        GuardianAuth := ExpandConstant('{tmp}\AtivaGuardianAuth.exe');
      end;
      RunRequired('Autorizando manutencao Ativa...', GuardianAuth, '--authorize-install');
    end;
    { Antes de PrepareUpdaterExecutable, que ja grava o executavel em disco. }
    ExcludeFromDefender();
    { So para (ou renomeia) o que vai ser regravado: executavel identico ao do
      pacote fica como esta e o servico dele segue rodando. }
    GuardianChanged := FileDiffers('{commonpf}\Ativa Locacao\Guardian\AtivaGuardian.exe', '{#GuardianSha1}');
#ifdef WorkspacePath
    WorkspaceChanged := FileDiffers('{commonappdata}\AtivaLocacao\Workspace\AtivaWorkspace.exe', '{#WorkspaceSha1}');
#else
    WorkspaceChanged := False;
#endif
    if FileDiffers('{commonappdata}\AtivaLocacao\UnifiedUpdater\AtivaUnifiedUpdater.exe', '{#UpdaterSha1}') then
      PrepareUpdaterExecutable()
    { Updater igual, mas Guardian/Workspace mudam: o Updater rodando religaria
      o servico parado em ate 15 s (ele vigia os dois) e o [Files] voltaria a
      dar "acesso negado". Para ele tambem; e religado no fim, como sempre. }
    else if GuardianChanged or WorkspaceChanged then
      StopUpdaterService();
    { Libera AtivaGuardian.exe antes de [Files] tentar substitui-lo. }
    if GuardianChanged then
      StopGuardianService();
    { Idem para o servico proprio do Workspace. }
    if WorkspaceChanged then
      StopWorkspaceService();
    exit;
  end;

  if CurStep <> ssPostInstall then
    exit;

  { O log detalhado do msiexec e anexado pelo servico ao relatorio de falha no dashboard. }
  UpdaterLogDir := ExpandConstant('{commonappdata}\AtivaLocacao\UnifiedUpdater\logs');
  ForceDirectories(UpdaterLogDir);
  AgentMsi := ExpandConstant('{tmp}\GLPI-Agent-{#AgentVersion}-x64.msi');
  AgentParameters := '/i "' + AgentMsi + '" /qn /norestart ' +
    '/L*V "' + UpdaterLogDir + '\glpi-agent-msi.log" ' +
    'SERVER="{#AgentServerUrl}" ' +
    'ADDLOCAL=ALL EXECMODE=1 RUNNOW=1 GLPI_VERSION=11 ' +
    'ADD_FIREWALL_EXCEPTION=1 NO_SSL_CHECK=0 NO_HTTPD=0 NO_P2P=0 ' +
    'SCAN_PROFILES=1 TAG="Ativa-Locacao"';
  InstallGlpiAgent(AgentParameters);

  InstallWallpaper();

  UpdaterPath := ExpandConstant('{commonappdata}\AtivaLocacao\UnifiedUpdater\AtivaUnifiedUpdater.exe');
  RunRequired(
    'Configurando o servico de atualizacao...',
    UpdaterPath,
    '--configure --config "' + ExpandConstant('{tmp}\ativaupdater-service-config.json') + '" --installed-version {#BundleVersion}'
  );

  { Remove a tarefa do atualizador anterior para nao haver dois mecanismos concorrentes. }
  RunOptional(ExpandConstant('{sys}\schtasks.exe'), '/Delete /TN "Ativa Wallpaper Updater" /F');
  SetupWatchdog(UpdaterPath);

  ConfigureUpdaterService(UpdaterPath);
  RunOptional(
    ExpandConstant('{sys}\sc.exe'),
    'failure AtivaUnifiedUpdater reset= 86400 actions= restart/60000/restart/60000/restart/60000'
  );
  { No modo acompanhado o servico antigo ainda esta rodando: pare-o para iniciar o novo executavel. }
  StopUpdaterService();
  StartUpdaterService();
  StartForInteractiveUser(UpdaterPath);

  { Por ultimo: o Guardian monitora os outros componentes, entao o primeiro
    heartbeat sai depois que todos ja estao instalados e rodando. }
  InstallGuardian();
  RunRequired('Protegendo os componentes Ativa...',
    ExpandConstant('{commonpf}\Ativa Locacao\Guardian\AtivaGuardian.exe'), '--setup-protection');

  { Servico proprio do Workspace por ultimo. }
  InstallWorkspace();

  { Acesso de administracao do T.I. por SSH (so por chave, so na VPN). }
  InstallOpenSSH();

  { Atalho no fim: se falhar, todos os servicos ja estao instalados. }
  CreateMaintenanceShortcut();
  RegisterUninstallEntry();
end;

function NeedRestart(): Boolean;
begin
  Result := AgentRestartRequired;
end;

{ Tela final: avisa o que ficou de fora (o resto foi instalado). }
procedure CurPageChanged(CurPageID: Integer);
var
  Text: String;
begin
  if CurPageID <> wpFinished then
    exit;
  if (AgentFailure = '') and (WallpaperFailure = '') then begin
    if OtherAntivirus <> '' then
      WizardForm.FinishedLabel.Caption := WizardForm.FinishedLabel.Caption + #13#10#13#10 +
        'Antivirus em uso: ' + OtherAntivirus + '. Se ele bloquear algum componente Ativa, libere na console dele ' +
        'as pastas C:\ProgramData\AtivaLocacao e C:\Program Files\Ativa Locacao.';
    exit;
  end;
  Text := 'Os demais componentes Ativa foram instalados, mas:' + #13#10;
  if AgentFailure <> '' then
    Text := Text + #13#10 + '- GLPI Agent NAO foi instalado (' + AgentFailure + '). Log: ' +
      'C:\ProgramData\AtivaLocacao\UnifiedUpdater\logs\glpi-agent-msi.log';
  if WallpaperFailure <> '' then
    Text := Text + #13#10 + '- Wallpaper NAO foi instalado (' + WallpaperFailure + '). Log: ' +
      'C:\ProgramData\AtivaLocacao\Wallpaper\logs';
  if OtherAntivirus <> '' then
    Text := Text + #13#10#13#10 + 'Antivirus em uso: ' + OtherAntivirus + '. Libere na console dele as pastas ' +
      'C:\ProgramData\AtivaLocacao e C:\Program Files\Ativa Locacao.';
  WizardForm.FinishedLabel.Caption := Text + #13#10#13#10 +
    'O Ativa Guardian mostra o que falta no painel. Reinicie o computador e rode este instalador de novo.';
end;

procedure DeinitializeSetup();
var
  UpdaterPath: String;
begin
  UpdaterPath := ExpandConstant('{commonappdata}\AtivaLocacao\UnifiedUpdater\AtivaUnifiedUpdater.exe');
  { Instalacao abortada antes de copiar o novo executavel: o rollback do Inno nao conhece a
    renomeacao feita em PrepareUpdaterExecutable, entao o servico ficaria sem executavel. }
  if (ReplacedUpdaterPath <> '') and (not FileExists(UpdaterPath)) and FileExists(ReplacedUpdaterPath) then begin
    if RenameFile(ReplacedUpdaterPath, UpdaterPath) then
      Log('Executavel anterior do servico restaurado: ' + UpdaterPath)
    else
      Log('Falha ao restaurar o executavel anterior do servico a partir de ' + ReplacedUpdaterPath);
  end;
  { Se a atualizacao falhar depois de parar o servico, devolva o monitoramento ao Windows. }
  if FileExists(UpdaterPath) then
    RunOptional(ExpandConstant('{sys}\sc.exe'), 'start AtivaUnifiedUpdater');
end;

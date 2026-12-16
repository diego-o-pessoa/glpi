"""
Ativa Workspace - instalacao automatica de certificado digital aprovado.

Fluxo (sem arquivo no disco e sem senha em linha de comando):
1. O servico (SYSTEM) escolhe a sessao do usuario que pediu o certificado.
2. Baixa o .pfx e a senha do servidor (so para esta maquina, so nesta acao).
3. Abre o proprio exe na sessao do usuario com "--cert-import" e entrega os
   dados por um pipe anonimo (stdin), que so esse processo filho le.
4. O filho, ja como o usuario, importa da memoria (PFXImportCertStore) para o
   repositorio Pessoal dele, com a chave NAO exportavel e sem aviso de uso, e
   apaga copias do mesmo .pfx que estejam nas pastas do usuario.
Antes, confere na maquina: sessao de quem pediu e VPN conectada dela (o
servidor ja conferiu IP, VPN e conta do Windows no pedido e na entrega).

O exe do filho fica numa pasta que usuarios leem e executam mas nao alteram
(senao alguem trocaria o exe e receberia o certificado e a senha).
"""

from __future__ import annotations

import base64
import ctypes
import json
import logging
import os
import re
import shutil
import subprocess
import unicodedata
from ctypes import wintypes
from pathlib import Path

PROGRAM_DATA = Path(os.environ.get("PROGRAMDATA", r"C:\ProgramData"))
CERT_HELPER_DIR = PROGRAM_DATA / "AtivaLocacao" / "WorkspaceCert"
CERT_HELPER_EXE = CERT_HELPER_DIR / "AtivaWorkspaceCert.exe"
IMPORT_TIMEOUT_MS = 120_000
WAITING_PREFIX = "AGUARDANDO:"  # servidor recoloca na fila (usuario ainda nao entrou)

# Codigos de saida do filho
EXIT_OK = 0
EXIT_BAD_INPUT = 10
EXIT_BAD_PASSWORD = 11
EXIT_IMPORT_FAILED = 12
EXIT_NO_KEY = 13
EXIT_STORE_FAILED = 14
EXIT_ADD_FAILED = 15
EXIT_OK_REMOVED = 20  # 20 + n: instalado e n copias do .pfx apagadas do PC
EXIT_MESSAGES = {
    EXIT_OK: "Certificado instalado (chave nao exportavel).",
    EXIT_BAD_INPUT: "Dados do certificado invalidos.",
    EXIT_BAD_PASSWORD: "Senha do certificado incorreta.",
    EXIT_IMPORT_FAILED: "O Windows nao conseguiu ler o certificado.",
    EXIT_NO_KEY: "O arquivo nao tem a chave privada (use o .pfx).",
    EXIT_STORE_FAILED: "Nao foi possivel abrir o repositorio Pessoal do usuario.",
    EXIT_ADD_FAILED: "Nao foi possivel gravar o certificado no repositorio do usuario.",
}

# Pastas do usuario onde se procuram copias do .pfx para apagar
CLEAN_FOLDERS = ("Downloads", "Desktop", "Documents", "OneDrive")
CLEAN_MAX_DEPTH = 4
CLEAN_MAX_FILES = 400
CLEAN_MAX_SIZE = 1024 * 1024

# CryptoAPI
class CRYPT_DATA_BLOB(ctypes.Structure):
    _fields_ = [("cbData", wintypes.DWORD), ("pbData", ctypes.POINTER(ctypes.c_ubyte))]


CRYPT_USER_KEYSET = 0x1000
PKCS12_NO_PERSIST_KEY = 0x8000
CERT_SHA1_HASH_PROP_ID = 3
CERT_STORE_PROV_SYSTEM_W = 10
CERT_SYSTEM_STORE_CURRENT_USER = 0x10000
CERT_STORE_ADD_REPLACE_EXISTING = 3
CERT_KEY_PROV_INFO_PROP_ID = 2
ERROR_INVALID_PASSWORD = 86


# --------------------------------------------------------------------------- #
#  Escolha da sessao
# --------------------------------------------------------------------------- #

def normalize(text: str) -> str:
    """'AzureAD\\Diego.Pessoa' / 'diego.pessoa@x' / 'Diego Pessoa' -> 'diegopessoa'."""
    text = str(text or "")
    if "\\" in text:
        text = text.rsplit("\\", 1)[1]
    text = text.split("@", 1)[0]
    text = unicodedata.normalize("NFKD", text).encode("ascii", "ignore").decode("ascii")
    return re.sub(r"[^a-z0-9]", "", text.lower())


def pick_session(sessions: list[tuple[int, str]], hints: list[str]) -> int | None:
    """
    Sessao do usuario que pediu: a cujo nome bate com algum dos hints (login,
    nome completo, conta do Windows vista no pedido). Outra pessoa logada nao
    recebe: espera quem pediu entrar. Sem hints, so com uma unica sessao.
    """
    wanted = {normalize(h) for h in hints if normalize(h)}
    for session_id, user in sessions:
        if normalize(user) in wanted:
            return session_id
    if not wanted and len(sessions) == 1:
        return sessions[0][0]
    return None


VPN_PREFIXES = ("atv", "ativa", "vpn", "usr", "user")


def vpn_user(profile: str) -> str:
    """Usuario do perfil da VPN ("SIMP-ATI-VPN-01-UDP4-1195-atv.diego.pessoa" -> "diegopessoa")."""
    name = os.path.basename(str(profile or "").replace("\\", "/")).strip()
    name = re.sub(r"\.(ovpn|conf)$", "", name, flags=re.I)
    match = re.search(r"-(?:udp|tcp)\d?6?-\d{1,5}-(.+)$", name, flags=re.I)
    user = match.group(1) if match else name.rsplit("-", 1)[-1]
    # Prefixo da empresa antes do nome ("atv.diego.pessoa" -> "diego.pessoa").
    tokens = [t for t in re.split(r"[^a-z]+", re.sub(r"\d+", "", user.lower())) if t]
    while len(tokens) > 1 and tokens[0] in VPN_PREFIXES:
        tokens.pop(0)
    return normalize("".join(tokens))


def vpn_matches(profiles: list[str], expected: str, hints: list[str]) -> bool:
    """VPN conectada na sessao e de quem pediu. Sem VPN conectada agora: vale a do servidor."""
    users = [vpn_user(p) for p in profiles if vpn_user(p)]
    if not users:
        return True
    wanted = {normalize(expected)} | {normalize(h) for h in hints}
    wanted.discard("")
    return any(u in wanted for u in users)


def session_user_name(session_id: int) -> str:
    """Nome do usuario da sessao (WTSUserName)."""
    wtsapi32 = ctypes.windll.wtsapi32
    buffer = wintypes.LPWSTR()
    size = wintypes.DWORD()
    WTS_USER_NAME = 5
    if not wtsapi32.WTSQuerySessionInformationW(None, session_id, WTS_USER_NAME, ctypes.byref(buffer), ctypes.byref(size)):
        return ""
    try:
        return buffer.value or ""
    finally:
        wtsapi32.WTSFreeMemory(buffer)


# --------------------------------------------------------------------------- #
#  Exe do filho em pasta somente leitura para usuarios
# --------------------------------------------------------------------------- #

def prepare_helper(service_exe: Path, logger: logging.Logger) -> Path | None:
    """Copia o exe para CERT_HELPER_DIR (SYSTEM/Admins total, Usuarios so leitura/execucao)."""
    try:
        CERT_HELPER_DIR.mkdir(parents=True, exist_ok=True)
        no_window = getattr(subprocess, "CREATE_NO_WINDOW", 0)
        for arguments in (
            ["/grant:r", "*S-1-5-18:(OI)(CI)F", "/grant:r", "*S-1-5-32-544:(OI)(CI)F",
             "/grant:r", "*S-1-5-32-545:(OI)(CI)RX"],
            ["/inheritance:r"],
            # Tira qualquer permissao de escrita deixada por versao anterior
            ["/remove:g", "*S-1-5-11", "/remove:g", "*S-1-1-0"],
        ):
            completed = subprocess.run(["icacls", str(CERT_HELPER_DIR), *arguments],
                                       capture_output=True, timeout=30, creationflags=no_window)
            if completed.returncode != 0:
                logger.warning("icacls falhou na pasta do certificado (%s).", completed.returncode)
                return None
        if not service_exe.is_file():
            logger.warning("Executavel do Workspace nao encontrado: %s", service_exe)
            return None
        shutil.copy2(service_exe, CERT_HELPER_EXE)
        return CERT_HELPER_EXE
    except (OSError, subprocess.SubprocessError):
        logger.exception("Nao foi possivel preparar o instalador de certificado.")
        return None


# --------------------------------------------------------------------------- #
#  Servico: abre o filho na sessao e entrega os dados pelo pipe
# --------------------------------------------------------------------------- #

def run_import_in_session(session_id: int, exe: Path, payload: bytes, logger: logging.Logger,
                          argument: str = "--cert-import", timeout_ms: int = IMPORT_TIMEOUT_MS) -> int:
    """Roda "exe <argument>" na sessao; payload vai pelo stdin. Devolve o codigo de saida."""
    advapi32 = ctypes.windll.advapi32
    kernel32 = ctypes.windll.kernel32
    userenv = ctypes.windll.userenv
    wtsapi32 = ctypes.windll.wtsapi32

    class SECURITY_ATTRIBUTES(ctypes.Structure):
        _fields_ = [("nLength", wintypes.DWORD), ("lpSecurityDescriptor", ctypes.c_void_p), ("bInheritHandle", wintypes.BOOL)]

    class STARTUPINFOW(ctypes.Structure):
        _fields_ = [
            ("cb", wintypes.DWORD), ("lpReserved", wintypes.LPWSTR),
            ("lpDesktop", wintypes.LPWSTR), ("lpTitle", wintypes.LPWSTR),
            ("dwX", wintypes.DWORD), ("dwY", wintypes.DWORD),
            ("dwXSize", wintypes.DWORD), ("dwYSize", wintypes.DWORD),
            ("dwXCountChars", wintypes.DWORD), ("dwYCountChars", wintypes.DWORD),
            ("dwFillAttribute", wintypes.DWORD), ("dwFlags", wintypes.DWORD),
            ("wShowWindow", wintypes.WORD), ("cbReserved2", wintypes.WORD),
            ("lpReserved2", ctypes.c_void_p), ("hStdInput", wintypes.HANDLE),
            ("hStdOutput", wintypes.HANDLE), ("hStdError", wintypes.HANDLE),
        ]

    class PROCESS_INFORMATION(ctypes.Structure):
        _fields_ = [("hProcess", wintypes.HANDLE), ("hThread", wintypes.HANDLE),
                    ("dwProcessId", wintypes.DWORD), ("dwThreadId", wintypes.DWORD)]

    advapi32.CreateProcessAsUserW.argtypes = [
        wintypes.HANDLE, wintypes.LPCWSTR, wintypes.LPWSTR, ctypes.c_void_p, ctypes.c_void_p,
        wintypes.BOOL, wintypes.DWORD, ctypes.c_void_p, wintypes.LPCWSTR,
        ctypes.POINTER(STARTUPINFOW), ctypes.POINTER(PROCESS_INFORMATION),
    ]
    advapi32.CreateProcessAsUserW.restype = wintypes.BOOL

    token = wintypes.HANDLE()
    if not wtsapi32.WTSQueryUserToken(session_id, ctypes.byref(token)):
        logger.warning("Sem token de usuario na sessao %s (erro %s).", session_id, kernel32.GetLastError())
        return -1

    read_end = wintypes.HANDLE()
    write_end = wintypes.HANDLE()
    sa = SECURITY_ATTRIBUTES(ctypes.sizeof(SECURITY_ATTRIBUTES), None, True)
    env = ctypes.c_void_p()
    pi = PROCESS_INFORMATION()
    try:
        if not kernel32.CreatePipe(ctypes.byref(read_end), ctypes.byref(write_end), ctypes.byref(sa), len(payload) + 4096):
            return -1
        # So a ponta de leitura passa para o filho
        HANDLE_FLAG_INHERIT = 1
        kernel32.SetHandleInformation(write_end, HANDLE_FLAG_INHERIT, 0)

        if not userenv.CreateEnvironmentBlock(ctypes.byref(env), token, False):
            env = ctypes.c_void_p()
        command = ctypes.create_unicode_buffer(f'"{exe}" {argument}')
        si = STARTUPINFOW()
        si.cb = ctypes.sizeof(STARTUPINFOW)
        si.lpDesktop = "winsta0\\default"
        STARTF_USESTDHANDLES = 0x100
        si.dwFlags = STARTF_USESTDHANDLES
        si.hStdInput = read_end
        working_dir = str(Path(os.environ.get("SystemRoot", r"C:\Windows")) / "System32")
        CREATE_UNICODE_ENVIRONMENT = 0x00000400
        CREATE_NO_WINDOW = 0x08000000
        ok = advapi32.CreateProcessAsUserW(
            token, None, command, None, None, True,
            CREATE_UNICODE_ENVIRONMENT | CREATE_NO_WINDOW,
            env if env.value else None, working_dir, ctypes.byref(si), ctypes.byref(pi),
        )
        kernel32.CloseHandle(read_end)
        read_end = wintypes.HANDLE()
        if not ok:
            logger.warning("Nao foi possivel abrir o instalador na sessao %s (erro %s).", session_id, kernel32.GetLastError())
            return -1
        written = wintypes.DWORD()
        buffer = ctypes.create_string_buffer(payload, len(payload))
        kernel32.WriteFile(write_end, buffer, len(payload), ctypes.byref(written), None)
        ctypes.memset(buffer, 0, len(payload))
        kernel32.CloseHandle(write_end)
        write_end = wintypes.HANDLE()

        kernel32.WaitForSingleObject(pi.hProcess, timeout_ms)
        code = wintypes.DWORD()
        kernel32.GetExitCodeProcess(pi.hProcess, ctypes.byref(code))
        STILL_ACTIVE = 259
        if code.value == STILL_ACTIVE:
            kernel32.TerminateProcess(pi.hProcess, 1)
            return -2
        return int(code.value)
    finally:
        for handle in (read_end, write_end, pi.hProcess, pi.hThread):
            if handle and getattr(handle, "value", handle):
                kernel32.CloseHandle(handle)
        if env.value:
            userenv.DestroyEnvironmentBlock(env)
        kernel32.CloseHandle(token)


def install(api, action: dict, sessions: list[int], service_exe: Path, logger: logging.Logger,
            vpn_profiles_for=None) -> tuple[bool, str]:
    """Acao "install_certificate": confere a sessao e a VPN, busca o certificado e instala."""
    params = action.get("params") if isinstance(action.get("params"), dict) else {}
    hints = [str(h) for h in params.get("user_hints", []) if h] if isinstance(params.get("user_hints"), list) else []
    named = [(s, session_user_name(s)) for s in sessions]
    session_id = pick_session(named, hints)
    need_vpn = False
    if session_id is None and len(named) == 1:
        # Conta do Windows sem o nome da pessoa: vale se a VPN conectada nela for de quem pediu.
        session_id, need_vpn = named[0][0], True
    if session_id is None:
        # Ninguem (ou outra pessoa) logado: o servidor recoloca na fila.
        return False, WAITING_PREFIX + " usuario que pediu nao esta logado"
    profiles = vpn_profiles_for(session_id) if callable(vpn_profiles_for) else []
    if need_vpn and not any(vpn_user(p) for p in profiles):
        return False, WAITING_PREFIX + " aguardando quem pediu conectar a VPN"
    if not vpn_matches(profiles, "", hints):
        return False, WAITING_PREFIX + " VPN conectada e de outra pessoa"
    exe = prepare_helper(service_exe, logger)
    if exe is None:
        return False, "Nao foi possivel preparar o instalador de certificado."
    data, error = api.certificate_payload(int(action.get("id", 0)))
    if data is None:
        return False, "Certificado nao entregue pelo servidor (maquina nao confere): " + error
    if not vpn_matches(profiles, str(data.get("vpn_user", "")), []):
        data.clear()
        return False, "VPN conectada nao e de quem pediu; nao instalado."
    payload = json.dumps({"pfx": data.get("pfx", ""), "password": data.get("password", "")}).encode("utf-8")
    data.clear()
    try:
        code = run_import_in_session(session_id, exe, payload, logger)
    finally:
        payload = b""
    user = dict(named).get(session_id, "")
    if code == EXIT_OK or EXIT_OK_REMOVED <= code < EXIT_OK_REMOVED + 100:
        removed = max(0, code - EXIT_OK_REMOVED) if code else 0
        logger.info("Certificado instalado para %s (%s copias apagadas).", user or f"sessao {session_id}", removed)
        text = f"Instalado para {user} (chave nao exportavel)." if user else EXIT_MESSAGES[EXIT_OK]
        if removed:
            text += f" {removed} copia(s) do .pfx apagada(s) do PC."
        return True, text
    if code == -2:
        return False, "Tempo esgotado instalando o certificado."
    return False, EXIT_MESSAGES.get(code, f"Falha ao instalar o certificado (codigo {code}).")


# --------------------------------------------------------------------------- #
#  Filho (--cert-import), roda como o usuario
# --------------------------------------------------------------------------- #

def _read_stdin(limit: int = 8 * 1024 * 1024) -> bytes:
    kernel32 = ctypes.windll.kernel32
    STD_INPUT_HANDLE = -10
    kernel32.GetStdHandle.restype = wintypes.HANDLE
    handle = kernel32.GetStdHandle(STD_INPUT_HANDLE)
    chunks = []
    total = 0
    buffer = ctypes.create_string_buffer(65536)
    read = wintypes.DWORD()
    while total < limit:
        if not kernel32.ReadFile(handle, buffer, 65536, ctypes.byref(read), None) or read.value == 0:
            break
        chunks.append(buffer.raw[:read.value])
        total += read.value
    ctypes.memset(buffer, 0, 65536)
    return b"".join(chunks)


def import_pfx_current_user(pfx: bytes, password: str) -> int:
    """Importa para CurrentUser\\My, chave nao exportavel e sem aviso de uso."""
    crypt32 = ctypes.windll.crypt32
    kernel32 = ctypes.windll.kernel32

    crypt32.PFXImportCertStore.restype = ctypes.c_void_p
    crypt32.PFXImportCertStore.argtypes = [ctypes.POINTER(CRYPT_DATA_BLOB), wintypes.LPCWSTR, wintypes.DWORD]
    crypt32.CertOpenStore.restype = ctypes.c_void_p
    crypt32.CertOpenStore.argtypes = [ctypes.c_void_p, wintypes.DWORD, ctypes.c_void_p, wintypes.DWORD, ctypes.c_void_p]
    crypt32.CertEnumCertificatesInStore.restype = ctypes.c_void_p
    crypt32.CertEnumCertificatesInStore.argtypes = [ctypes.c_void_p, ctypes.c_void_p]
    crypt32.CertGetCertificateContextProperty.argtypes = [ctypes.c_void_p, wintypes.DWORD, ctypes.c_void_p, ctypes.POINTER(wintypes.DWORD)]
    crypt32.CertAddCertificateContextToStore.argtypes = [ctypes.c_void_p, ctypes.c_void_p, wintypes.DWORD, ctypes.c_void_p]
    crypt32.CertCloseStore.argtypes = [ctypes.c_void_p, wintypes.DWORD]
    crypt32.CertFreeCertificateContext.argtypes = [ctypes.c_void_p]

    raw = (ctypes.c_ubyte * len(pfx)).from_buffer_copy(pfx)
    blob = CRYPT_DATA_BLOB(len(pfx), raw)
    secret = ctypes.create_unicode_buffer(password)
    try:
        # Sem CRYPT_EXPORTABLE (chave nao exportavel) e sem CRYPT_USER_PROTECTED (sem aviso).
        pfx_store = crypt32.PFXImportCertStore(ctypes.byref(blob), secret, CRYPT_USER_KEYSET)
        if not pfx_store:
            return EXIT_BAD_PASSWORD if kernel32.GetLastError() == ERROR_INVALID_PASSWORD else EXIT_IMPORT_FAILED
    finally:
        ctypes.memset(secret, 0, ctypes.sizeof(secret))
        ctypes.memset(raw, 0, len(pfx))
    my_store = crypt32.CertOpenStore(ctypes.c_void_p(CERT_STORE_PROV_SYSTEM_W), 0, None,
                                     CERT_SYSTEM_STORE_CURRENT_USER, ctypes.c_wchar_p("My"))
    if not my_store:
        crypt32.CertCloseStore(ctypes.c_void_p(pfx_store), 0)
        return EXIT_STORE_FAILED
    added = 0
    failed = False
    thumbs: set[bytes] = set()
    try:
        context = None
        while True:
            context = crypt32.CertEnumCertificatesInStore(ctypes.c_void_p(pfx_store), ctypes.c_void_p(context) if context else None)
            if not context:
                break
            size = wintypes.DWORD()
            # So o certificado com chave (o da empresa); a cadeia da AC nao entra no Pessoal.
            if not crypt32.CertGetCertificateContextProperty(ctypes.c_void_p(context), CERT_KEY_PROV_INFO_PROP_ID, None, ctypes.byref(size)):
                continue
            if crypt32.CertAddCertificateContextToStore(ctypes.c_void_p(my_store), ctypes.c_void_p(context), CERT_STORE_ADD_REPLACE_EXISTING, None):
                added += 1
                thumb = _thumbprint(crypt32, context)
                if thumb:
                    thumbs.add(thumb)
            else:
                failed = True
    finally:
        crypt32.CertCloseStore(ctypes.c_void_p(my_store), 0)
        crypt32.CertCloseStore(ctypes.c_void_p(pfx_store), 0)
    if added:
        # Copias do mesmo .pfx nas pastas do usuario sao apagadas (so fica no repositorio).
        removed = remove_copies(thumbs, password)
        return EXIT_OK_REMOVED + min(removed, 99) if removed else EXIT_OK
    return EXIT_ADD_FAILED if failed else EXIT_NO_KEY


def _thumbprint(crypt32, context) -> bytes:
    size = wintypes.DWORD(20)
    buffer = ctypes.create_string_buffer(20)
    if crypt32.CertGetCertificateContextProperty(ctypes.c_void_p(context), CERT_SHA1_HASH_PROP_ID, buffer, ctypes.byref(size)):
        return buffer.raw[:size.value]
    return b""


def _pfx_thumbprints(content: bytes, password: str) -> set[bytes]:
    """Impressoes digitais dentro de um .pfx, lido so na memoria (a chave nao e gravada)."""
    crypt32 = ctypes.windll.crypt32

    raw = (ctypes.c_ubyte * len(content)).from_buffer_copy(content)
    blob = CRYPT_DATA_BLOB(len(content), raw)
    store = crypt32.PFXImportCertStore(ctypes.byref(blob), ctypes.c_wchar_p(password), PKCS12_NO_PERSIST_KEY)
    found: set[bytes] = set()
    if not store:
        return found
    try:
        context = None
        while True:
            context = crypt32.CertEnumCertificatesInStore(ctypes.c_void_p(store), ctypes.c_void_p(context) if context else None)
            if not context:
                break
            thumb = _thumbprint(crypt32, context)
            if thumb:
                found.add(thumb)
    finally:
        crypt32.CertCloseStore(ctypes.c_void_p(store), 0)
    return found


def candidate_files(home: Path) -> list[Path]:
    """.pfx/.p12 pequenos nas pastas comuns do usuario (profundidade limitada)."""
    out: list[Path] = []
    roots = [home / name for name in CLEAN_FOLDERS]
    roots += [p for p in home.glob("OneDrive*") if p.is_dir() and p.name != "OneDrive"]
    for root in roots:
        if not root.is_dir():
            continue
        base_depth = len(root.parts)
        for folder, dirs, files in os.walk(root):
            if len(Path(folder).parts) - base_depth >= CLEAN_MAX_DEPTH:
                dirs[:] = []
            for name in files:
                if not name.lower().endswith((".pfx", ".p12")):
                    continue
                path = Path(folder) / name
                try:
                    if 0 < path.stat().st_size <= CLEAN_MAX_SIZE:
                        out.append(path)
                except OSError:
                    continue
                if len(out) >= CLEAN_MAX_FILES:
                    return out
    return out


def remove_copies(thumbs: set[bytes], password: str) -> int:
    """Apaga do PC do usuario os .pfx do mesmo certificado (abertos com a mesma senha)."""
    if not thumbs:
        return 0
    home = Path(os.environ.get("USERPROFILE", "") or ".")
    if not os.environ.get("USERPROFILE") or not home.is_dir():
        return 0
    removed = 0
    for path in candidate_files(home):
        try:
            content = path.read_bytes()
        except OSError:
            continue
        if thumbs & _pfx_thumbprints(content, password):
            try:
                path.unlink()
                removed += 1
            except OSError:
                continue
    return removed


def child_main() -> int:
    """Entrada do "--cert-import": le o JSON do stdin e importa."""
    raw = _read_stdin()
    try:
        data = json.loads(raw.decode("utf-8"))
        pfx = base64.b64decode(str(data.get("pfx", "")), validate=True)
        password = str(data.get("password", ""))
    except (ValueError, UnicodeDecodeError, AttributeError):
        return EXIT_BAD_INPUT
    finally:
        raw = b""
    if not pfx:
        return EXIT_BAD_INPUT
    try:
        return import_pfx_current_user(pfx, password)
    finally:
        password = ""
        pfx = b""



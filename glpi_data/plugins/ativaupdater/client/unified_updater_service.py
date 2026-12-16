from __future__ import annotations

import argparse
import csv
import ctypes
from ctypes import wintypes
import hashlib
import http.client
import io
import json
import logging
from logging.handlers import RotatingFileHandler
import os
from pathlib import Path
import re
import secrets
import shutil
import socket
import ssl
import subprocess
import sys
import threading
import time
from typing import Any, Callable
from urllib.error import HTTPError, URLError
from urllib.parse import quote, urlsplit
from urllib.request import Request, build_opener, HTTPRedirectHandler, HTTPSHandler


SERVICE_NAME = "AtivaUnifiedUpdater"
SERVICE_DISPLAY_NAME = "Ativa Unified Updater"
UPDATER_VERSION = "1.7.27"
DEFAULT_INTERVAL = 3600
COMMAND_POLL_SECONDS = 60

# check_once results.
RESULT_OK = 0
RESULT_RETRY = 2
RESULT_SERVICE_STOPPING = 10
RESULT_RESTART_NOW = 20

# Commands sent from the dashboard (polled continuously, even during an installation).
COMMAND_CHECK = "check"
COMMAND_REINSTALL = "reinstall"
COMMAND_RESTART_SERVICE = "restart_service"
COMMAND_SEND_LOGS = "send_logs"
COMMANDS = (COMMAND_CHECK, COMMAND_REINSTALL, COMMAND_RESTART_SERVICE, COMMAND_SEND_LOGS)

# Transient network failures (timeouts, resets) are retried before a check fails.
API_RETRY_DELAYS_SECONDS = (5, 15)
DOWNLOAD_RETRY_DELAYS_SECONDS = (10, 30)
# Sem vaga no GLPI (DownloadSlots, HTTP 503 DOWNLOAD_BUSY): espera a vez na
# fila, sem contar como falha, tentando de novo a cada 15-75 s (aleatorio, para
# os computadores nao voltarem todos juntos). Desiste depois de 3 h.
DOWNLOAD_QUEUE_MAX_SECONDS = 3 * 3600
DOWNLOAD_QUEUE_WAIT_SECONDS = (15, 75)
DOWNLOAD_QUEUE_REPORT_SECONDS = 300
STATUS_QUEUED = "queued"
DIAGNOSTICS_MAX_CHARS = 60000

# Watchdog: a scheduled task that runs a separate copy of this executable.
WATCHDOG_TASK_NAME = "Ativa Unified Updater Watchdog"
WATCHDOG_INTERVAL_MINUTES = 15
WATCHDOG_INSTALL_LIMIT_SECONDS = 2700
WATCHDOG_HEARTBEAT_LIMIT_SECONDS = 1800
WATCHDOG_MUTEX_NAME = r"Global\AtivaUnifiedUpdaterWatchdog"
MAX_INSTALLER_BYTES = 2 * 1024 * 1024 * 1024
VERSION_RE = re.compile(r"^\d{1,5}\.\d{1,5}\.\d{1,5}$")

# Mirrors GlpiPlugin\Ativaupdater\ReleasePolicy. Packages older than this
# re-register the Wallpaper Client with a possibly rotated secret and cannot be
# installed over a newer package safely.
ROLLBACK_MIN_VERSION = (1, 6, 0)
ACTION_UPGRADE = "upgrade"
ACTION_DOWNGRADE = "downgrade"
ACTION_CURRENT = "current"
ACTION_BLOCKED_DOWNGRADE = "blocked_downgrade"

# The service supervises the installer process. A run that exits with an error,
# exceeds the timeout or disappears without configuring the service is a failed
# attempt. After the first failure the same package is retried
# MAX_INSTALL_RETRIES more times; when all of them fail the dashboard shows
# "Falha na Instalacao" with the collected log, and one automatic attempt per
# day follows (Verificar agora starts a new cycle immediately).
INSTALL_TIMEOUT_SECONDS = 1200
# The install runner enforces INSTALL_TIMEOUT_SECONDS on the setup itself; the
# service gives it extra time to stop the service, clean up and write the result.
INSTALL_SUPERVISION_SECONDS = INSTALL_TIMEOUT_SECONDS + 300
PENDING_RECHECK_SECONDS = 30
SERVICE_STOP_TIMEOUT_SECONDS = 60
RUNNER_TIMEOUT_EXIT_CODE = 1460
RUNNER_MUTEX_NAME = r"Global\AtivaUnifiedUpdaterInstall"
MAX_INSTALL_RETRIES = 3
TOTAL_INSTALL_ATTEMPTS = MAX_INSTALL_RETRIES + 1
RETRY_DELAYS_SECONDS = (60, 300, 900)
FAILED_RETRY_SECONDS = 86400
INSTALL_LOG_MAX_CHARS = 24000
SETUP_IMAGE_PREFIX = "ativa-unified-agent-setup"
STATUS_RETRYING = "retrying"
STATUS_INSTALL_FAILED = "install_failed"
NOT_SESSION_ZERO_EXIT_CODE = 3

# Inno Setup exit codes (https://jrsoftware.org/ishelp/topic_setupexitcodes.htm).
SETUP_EXIT_CODES = {
    1: "o instalador nao conseguiu inicializar",
    2: "instalacao cancelada antes de iniciar",
    3: "erro fatal ao preparar a instalacao",
    4: "erro fatal durante a instalacao",
    5: "instalacao cancelada ou abortada durante a execucao",
    6: "instalador encerrado a forca",
    7: "a etapa de preparacao impediu a instalacao",
    8: "a etapa de preparacao exige reiniciar o Windows",
}

PROGRAM_DATA = Path(os.environ.get("PROGRAMDATA", r"C:\ProgramData"))
PRODUCT_DIR = PROGRAM_DATA / "AtivaLocacao" / "UnifiedUpdater"
CONFIG_PATH = PRODUCT_DIR / "service-config.json"
STATE_PATH = PRODUCT_DIR / "state.json"
DOWNLOAD_DIR = PRODUCT_DIR / "downloads"
LOG_DIR = PRODUCT_DIR / "logs"
WALLPAPER_VERSION_PATH = PROGRAM_DATA / "AtivaLocacao" / "Wallpaper" / "version.json"
WORKSPACE_VERSION_PATH = PROGRAM_DATA / "AtivaLocacao" / "Workspace" / "version.json"
WALLPAPER_CLIENT_PATH = PROGRAM_DATA / "AtivaLocacao" / "Wallpaper" / "AtivaWallpaperClient.exe"
WALLPAPER_LOG_DIR = PROGRAM_DATA / "AtivaLocacao" / "Wallpaper" / "logs"
MSI_LOG_PATH = LOG_DIR / "glpi-agent-msi.log"
INSTALL_FAILURE_LOG_PATH = LOG_DIR / "install-failure.log"
SERVICE_EXE = PRODUCT_DIR / "AtivaUnifiedUpdater.exe"
WATCHDOG_DIR = PRODUCT_DIR / "watchdog"
WATCHDOG_EXE = WATCHDOG_DIR / "AtivaUnifiedUpdater.exe"
# Separate copy that runs the installation, so the setup can stop the service and
# replace SERVICE_EXE (the same steps as Deploy-AtivaUnifiedAgent.ps1).
RUNNER_DIR = PRODUCT_DIR / "runner"
RUNNER_EXE = RUNNER_DIR / "AtivaUnifiedUpdater.exe"
INSTALL_RESULT_PATH = PRODUCT_DIR / "install-result.json"
RUNNER_LOG_NAME = "install-runner.log"
HEARTBEAT_PATH = PRODUCT_DIR / "heartbeat.json"
RECOVERY_MARKER_PATH = PRODUCT_DIR / "watchdog-recovery.json"
MUTEX_NAME = r"Global\AtivaUnifiedUpdater"


class UpdaterError(RuntimeError):
    pass


class NoReleaseError(UpdaterError):
    pass


class OperationCancelled(UpdaterError):
    """The dashboard asked to cancel the current work and start over."""


class DownloadBusy(UpdaterError):
    """O GLPI esta com todas as vagas de download ocupadas: esperar a vez."""

    def __init__(self, message: str, retry_after: int = 60):
        super().__init__(message)
        self.retry_after = retry_after


class SingleInstance:
    def __init__(self, name: str = MUTEX_NAME) -> None:
        self.name = name
        self.handle = None

    def __enter__(self):
        if os.name != "nt":
            return self
        kernel32 = ctypes.WinDLL("kernel32", use_last_error=True)
        kernel32.CreateMutexW.restype = wintypes.HANDLE
        self.handle = kernel32.CreateMutexW(None, False, self.name)
        if not self.handle:
            raise ctypes.WinError(ctypes.get_last_error())
        if ctypes.get_last_error() == 183:
            kernel32.CloseHandle(self.handle)
            self.handle = None
            raise UpdaterError("Outra instancia do atualizador ja esta em execucao.")
        return self

    def __exit__(self, *_args) -> None:
        if self.handle and os.name == "nt":
            ctypes.WinDLL("kernel32", use_last_error=True).CloseHandle(self.handle)
            self.handle = None


class NoRedirect(HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):  # noqa: ANN001
        raise UpdaterError(f"Redirecionamento HTTP inesperado ({code}).")


def configure_logging(debug: bool = False, filename: str = "service.log") -> logging.Logger:
    LOG_DIR.mkdir(parents=True, exist_ok=True)
    logger = logging.getLogger("AtivaUnifiedUpdater." + filename)
    for handler in logger.handlers[:]:
        handler.close()
        logger.removeHandler(handler)
    logger.setLevel(logging.DEBUG if debug else logging.INFO)
    logger.propagate = False
    file_handler = RotatingFileHandler(
        LOG_DIR / filename, maxBytes=5 * 1024 * 1024, backupCount=5, encoding="utf-8"
    )
    file_handler.setFormatter(logging.Formatter("%(asctime)s %(levelname)s %(message)s"))
    logger.addHandler(file_handler)
    if debug:
        console = logging.StreamHandler()
        console.setFormatter(file_handler.formatter)
        logger.addHandler(console)
    return logger


def load_json(path: Path) -> dict[str, Any]:
    if not path.is_file() or path.stat().st_size > 1024 * 1024:
        raise UpdaterError(f"Arquivo de configuracao ausente ou invalido: {path}")
    try:
        value = json.loads(path.read_text(encoding="utf-8"))
    except (OSError, json.JSONDecodeError) as exc:
        raise UpdaterError(f"JSON invalido em {path.name}: {exc}") from exc
    if not isinstance(value, dict):
        raise UpdaterError(f"O arquivo {path.name} deve conter um objeto JSON.")
    return value


def atomic_json(path: Path, value: dict[str, Any]) -> None:
    path.parent.mkdir(parents=True, exist_ok=True)
    temporary = path.with_suffix(path.suffix + ".tmp")
    temporary.write_text(json.dumps(value, indent=2, ensure_ascii=False), encoding="utf-8")
    os.replace(temporary, path)


def atomic_json_retry(path: Path, value: dict[str, Any], attempts: int = 20, delay: float = 0.5,
                      sleep=time.sleep) -> None:
    """atomic_json tolerante a arquivo momentaneamente em uso.

    Instalacao por cima: o servico antigo (ou o antivirus) pode estar com o
    arquivo aberto e o Windows nega a troca (WinError 5/32) por instantes.
    Antes isso abortava a atualizacao inteira em "Configurando o servico".
    """
    for attempt in range(attempts):
        try:
            atomic_json(path, value)
            return
        except PermissionError:
            if attempt + 1 >= attempts:
                raise
            sleep(delay)


def version_tuple(value: str) -> tuple[int, int, int]:
    if not VERSION_RE.fullmatch(value):
        raise UpdaterError(f"Versao invalida: {value}")
    return tuple(int(part) for part in value.split("."))  # type: ignore[return-value]


def decide_action(installed: str, available: str, allow_downgrade: bool) -> str:
    target = version_tuple(available)
    try:
        current = version_tuple(installed)
    except UpdaterError:
        return ACTION_UPGRADE
    if current < target:
        return ACTION_UPGRADE
    if current == target:
        return ACTION_CURRENT
    if allow_downgrade and target >= ROLLBACK_MIN_VERSION:
        return ACTION_DOWNGRADE
    return ACTION_BLOCKED_DOWNGRADE


def clear_install_failures(state: dict[str, Any]) -> None:
    for key in ("failed_version", "failed_sha256", "failed_attempts", "retry_after"):
        state.pop(key, None)


def clear_pending_install(state: dict[str, Any]) -> None:
    for key in ("pending_version", "pending_sha256", "pending_action", "pending_started_at"):
        state.pop(key, None)


def attempt_number(state: dict[str, Any], version: str, sha256: str) -> int:
    """Number of the next installation attempt of this package (1 = first try)."""
    if state.get("failed_version") == version and state.get("failed_sha256") == sha256:
        return int(state.get("failed_attempts", 0) or 0) + 1
    return 1


def register_install_failure(state: dict[str, Any], now: float) -> tuple[int, int, bool]:
    """Turn the pending installation into a failed attempt.

    Returns (failed_attempts, retry_delay_seconds, exhausted); exhausted means
    the first attempt and all MAX_INSTALL_RETRIES retries failed.
    """
    version = str(state.get("pending_version", ""))
    sha256 = str(state.get("pending_sha256", ""))
    attempts = attempt_number(state, version, sha256)
    clear_pending_install(state)
    exhausted = attempts >= TOTAL_INSTALL_ATTEMPTS
    delay = (
        FAILED_RETRY_SECONDS
        if exhausted
        else RETRY_DELAYS_SECONDS[min(attempts, len(RETRY_DELAYS_SECONDS)) - 1]
    )
    state.update({
        "failed_version": version,
        "failed_sha256": sha256,
        "failed_attempts": attempts,
        "retry_after": now + delay,
    })
    return attempts, delay, exhausted


def install_block_reason(state: dict[str, Any], release: dict[str, Any], now: float) -> tuple[str, str] | None:
    """(status, message) while this release must wait before the next attempt."""
    if state.get("failed_version") != release["version"] or state.get("failed_sha256") != release["sha256"]:
        return None
    attempts = int(state.get("failed_attempts", 0) or 0)
    remaining = int(float(state.get("retry_after", 0) or 0) - now)
    if remaining <= 0:
        return None
    if attempts >= TOTAL_INSTALL_ATTEMPTS:
        return (
            STATUS_INSTALL_FAILED,
            f"Falha na instalacao de {release['version']} apos {attempts} tentativas. "
            f"Nova tentativa automatica em {max(1, remaining // 3600)} h; "
            "use Verificar agora para tentar imediatamente.",
        )
    return (
        STATUS_RETRYING,
        f"Falha na tentativa {attempts} de {TOTAL_INSTALL_ATTEMPTS} ao instalar {release['version']}; "
        f"nova tentativa ({attempts} de {MAX_INSTALL_RETRIES}) em {remaining} segundos.",
    )


def next_check_delay(result: int, state: dict[str, Any], now: float) -> int:
    """Seconds until the next full check, never missing a scheduled retry."""
    delay = configured_interval(state) if result == 0 else 300
    if state.get("pending_version"):
        # An installation is finishing (e.g. the setup already restarted the
        # service): report its result soon instead of in five minutes.
        delay = min(delay, PENDING_RECHECK_SECONDS)
    try:
        retry_after = float(state.get("retry_after", 0) or 0)
    except (TypeError, ValueError):
        retry_after = 0.0
    if retry_after > now:
        delay = min(delay, max(30, int(retry_after - now) + 1))
    return delay


def describe_outcome(outcome: str, exit_code: int | None, detail: str = "") -> str:
    if outcome == "timeout":
        return f"o instalador excedeu {INSTALL_TIMEOUT_SECONDS // 60} minutos e foi finalizado"
    if outcome == "error":
        return f"falha ao preparar a instalacao: {detail or 'erro desconhecido'}"
    if outcome == "missing":
        return "o instalador foi encerrado sem concluir a configuracao do servico"
    if outcome == "incomplete":
        return "o instalador terminou sem registrar a nova versao"
    detail = SETUP_EXIT_CODES.get(int(exit_code or 0), "erro no instalador")
    return f"codigo de saida {exit_code} ({detail})"


def decode_log(raw: bytes, utf16: bool) -> str:
    if utf16:
        return raw.decode("utf-16-le", errors="replace").lstrip("\ufeff")
    try:
        return raw.decode("utf-8").lstrip("\ufeff")
    except UnicodeDecodeError:
        return raw.decode("cp1252", errors="replace")


def read_log_tail(path: Path, max_lines: int, max_bytes: int = 262144) -> list[str]:
    try:
        size = path.stat().st_size
        with path.open("rb") as stream:
            head = stream.read(2)
            # msiexec writes UTF-16 logs; keep the offset on a character boundary.
            utf16 = head == b"\xff\xfe"
            start = max(len(head) if utf16 else 0, size - max_bytes)
            if utf16 and start % 2:
                start += 1
            stream.seek(start)
            raw = stream.read()
    except OSError:
        return []
    lines = [line.rstrip() for line in decode_log(raw, utf16).splitlines() if line.strip()]
    return lines[-max_lines:]


def newest_file(directory: Path, pattern: str, not_before: float = 0.0) -> Path | None:
    candidates = newest_files(directory, pattern, not_before, 1)
    return candidates[0] if candidates else None


def newest_files(directory: Path, pattern: str, not_before: float = 0.0, limit: int = 20) -> list[Path]:
    try:
        candidates = [path for path in directory.glob(pattern) if path.stat().st_mtime >= not_before]
    except OSError:
        return []
    try:
        return sorted(candidates, key=lambda path: path.stat().st_mtime, reverse=True)[:max(0, limit)]
    except OSError:
        return []


def collect_install_log(
    version: str,
    attempt: int,
    outcome: str,
    exit_code: int | None,
    started_at: float,
    installer_log: Path | None = None,
    detail: str = "",
) -> str:
    """Build the diagnostic log sent to the dashboard for a failed attempt."""
    not_before = started_at - 60 if started_at else 0.0
    lines = [
        f"Ativa Unified Updater {UPDATER_VERSION} - falha na instalacao",
        f"Data: {time.strftime('%Y-%m-%d %H:%M:%S')}",
        f"Computador: {socket.gethostname()}",
        f"Versao: {version} | tentativa {attempt} de {TOTAL_INSTALL_ATTEMPTS}",
        f"Resultado: {describe_outcome(outcome, exit_code, detail)}",
    ]

    runner_log = LOG_DIR / RUNNER_LOG_NAME
    try:
        runner_log_recent = runner_log.is_file() and runner_log.stat().st_mtime >= not_before
    except OSError:
        runner_log_recent = False
    if runner_log_recent:
        lines.append("")
        lines.append(f"== Executor da instalacao ({RUNNER_LOG_NAME}) ==")
        lines.extend(read_log_tail(runner_log, 30))

    inno_log = installer_log if installer_log is not None and installer_log.is_file() else newest_file(
        LOG_DIR, "installer-*.log", not_before
    )
    lines.append("")
    lines.append(f"== Instalador (Inno Setup): {inno_log.name if inno_log else 'log nao encontrado'} ==")
    if inno_log:
        lines.extend(read_log_tail(inno_log, 150))

    try:
        msi_log_recent = MSI_LOG_PATH.is_file() and MSI_LOG_PATH.stat().st_mtime >= not_before
    except OSError:
        msi_log_recent = False
    if msi_log_recent:
        msi_lines = read_log_tail(MSI_LOG_PATH, 4000)
        errors = [
            line for line in msi_lines
            if "return value 3" in line.lower() or re.search(r"\b(error|erro)\b", line, re.IGNORECASE)
        ]
        lines.append("")
        lines.append("== GLPI Agent (msiexec): linhas de erro ==")
        lines.extend(errors[-20:] or ["(nenhuma linha de erro encontrada)"])
        lines.append("== GLPI Agent (msiexec): final do log ==")
        lines.extend(msi_lines[-30:])

    wallpaper_log = newest_file(WALLPAPER_LOG_DIR, "client-*.log", not_before)
    if wallpaper_log:
        lines.append("")
        lines.append(f"== Wallpaper Client: {wallpaper_log.name} ==")
        lines.extend(read_log_tail(wallpaper_log, 40))

    text = "\n".join(lines)
    if len(text) > INSTALL_LOG_MAX_CHARS:
        header = "\n".join(lines[:5])
        text = header + "\n...\n" + text[-(INSTALL_LOG_MAX_CHARS - len(header) - 5):]
    return text


def parse_setup_processes(tasklist_csv: str, interactive: bool | None = None) -> list[int]:
    """PIDs of the unified installer (setup EXE and Inno Setup's .tmp stub).

    interactive=None returns every installer. False keeps only the ones in
    session 0 (started by this service, as SYSTEM); True only the ones a person
    opened in their own session (Session# of tasklist > 0). An installer whose
    session cannot be read counts as interactive: it is never killed by mistake.
    """
    pids = []
    for row in csv.reader(io.StringIO(tasklist_csv)):
        if len(row) >= 2 and row[0].strip().lower().startswith(SETUP_IMAGE_PREFIX):
            try:
                pid = int(row[1])
            except ValueError:
                continue
            if interactive is not None:
                try:
                    in_user_session = int(row[3].strip()) != 0
                except (IndexError, ValueError):
                    in_user_session = True
                if in_user_session != interactive:
                    continue
            pids.append(pid)
    return pids


def process_ids_by_image(image: Path) -> list[int]:
    """PIDs of the processes running this executable file (compared by full path)."""
    if os.name != "nt":
        return []
    kernel32 = ctypes.WinDLL("kernel32", use_last_error=True)
    kernel32.K32EnumProcesses.argtypes = [ctypes.POINTER(wintypes.DWORD), wintypes.DWORD, ctypes.POINTER(wintypes.DWORD)]
    kernel32.OpenProcess.restype = wintypes.HANDLE
    kernel32.OpenProcess.argtypes = [wintypes.DWORD, wintypes.BOOL, wintypes.DWORD]
    kernel32.QueryFullProcessImageNameW.argtypes = [
        wintypes.HANDLE, wintypes.DWORD, wintypes.LPWSTR, ctypes.POINTER(wintypes.DWORD),
    ]
    kernel32.CloseHandle.argtypes = [wintypes.HANDLE]
    capacity = 4096
    while True:
        pids = (wintypes.DWORD * capacity)()
        needed = wintypes.DWORD()
        if not kernel32.K32EnumProcesses(pids, ctypes.sizeof(pids), ctypes.byref(needed)):
            return []
        if needed.value < ctypes.sizeof(pids):
            break
        capacity *= 2
    target = os.path.normcase(os.path.abspath(str(image)))
    matches = []
    for pid in pids[: needed.value // ctypes.sizeof(wintypes.DWORD)]:
        if not pid:
            continue
        handle = kernel32.OpenProcess(0x1000, False, pid)  # PROCESS_QUERY_LIMITED_INFORMATION
        if not handle:
            continue
        try:
            buffer = ctypes.create_unicode_buffer(32768)
            size = wintypes.DWORD(len(buffer))
            if kernel32.QueryFullProcessImageNameW(handle, 0, buffer, ctypes.byref(size)):
                if os.path.normcase(buffer.value) == target:
                    matches.append(int(pid))
        finally:
            kernel32.CloseHandle(handle)
    return matches


def own_process_ids() -> set[int]:
    # PyInstaller onefile: the bootloader (parent) runs the same executable.
    return {os.getpid(), os.getppid()}


def _tasklist_csv() -> str:
    try:
        return subprocess.run(
            ["tasklist.exe", "/FO", "CSV", "/NH"],
            capture_output=True, text=True, errors="replace", timeout=60,
            creationflags=getattr(subprocess, "CREATE_NO_WINDOW", 0),
        ).stdout or ""
    except (OSError, subprocess.SubprocessError):
        return ""


def setup_in_progress() -> bool:
    """Algum instalador unificado rodando (automatico ou aberto por uma pessoa)?

    Ele para Guardian/Workspace de proposito para trocar os executaveis:
    religar um deles nesse meio tempo trava o arquivo e o instalador da
    "acesso negado".
    """
    if os.name != "nt":
        return False
    return bool(parse_setup_processes(_tasklist_csv()))


def interactive_setup_processes() -> list[int]:
    """Unified installers a person opened by hand (outside session 0).

    This service must never kill them nor start an automatic installation while
    one runs: killing the manual installer near the end (it restarts this service
    before installing Guardian and Workspace) closed it without warning.
    """
    if os.name != "nt":
        return []
    return parse_setup_processes(_tasklist_csv(), interactive=True)


def running_setup_processes() -> list[int]:
    """Automatic unified installers (session 0) and install runners in progress.

    Never this process and never an installer a person opened by hand: every
    caller may kill what this returns.
    """
    if os.name != "nt":
        return []
    try:
        setups = parse_setup_processes(_tasklist_csv(), interactive=False)
    except (OSError, subprocess.SubprocessError):
        setups = []
    try:
        runners = process_ids_by_image(RUNNER_EXE)
    except OSError:
        runners = []
    own = own_process_ids()
    return [pid for pid in setups + runners if pid not in own]


def kill_process_tree(pid: int) -> None:
    try:
        subprocess.run(
            ["taskkill.exe", "/PID", str(pid), "/T", "/F"],
            capture_output=True, timeout=60,
            creationflags=getattr(subprocess, "CREATE_NO_WINDOW", 0),
        )
    except (OSError, subprocess.SubprocessError):
        pass


def supervise_installer(
    process: Any,
    stop_requested: Callable[[], bool],
    timeout_seconds: float = INSTALL_TIMEOUT_SECONDS,
    poll_seconds: float = 2.0,
    clock: Callable[[], float] = time.monotonic,
    cancel_requested: Callable[[], bool] = lambda: False,
) -> tuple[str, int | None]:
    """Wait for the installer: ('exited', code), ('stopping'|'cancelled'|'timeout', None).

    'stopping' means the installer is restarting this service to switch to the
    new executable; the installer keeps running and must not be killed.
    'cancelled' means the dashboard asked to start over.
    """
    deadline = clock() + timeout_seconds
    while True:
        code = process.poll()
        if code is not None:
            return "exited", int(code)
        if stop_requested():
            return "stopping", None
        if cancel_requested():
            return "cancelled", None
        if clock() >= deadline:
            return "timeout", None
        try:
            process.wait(timeout=poll_seconds)
        except subprocess.TimeoutExpired:
            pass


def cleanup_replaced_binaries() -> None:
    """Delete service executables renamed by a supervised installation."""
    try:
        candidates = list(PRODUCT_DIR.glob("AtivaUnifiedUpdater.exe.old*"))
    except OSError:
        return
    own = own_process_ids()
    for path in candidates:
        try:
            # Services up to 1.4.0 (windowed builds) could stay alive after
            # stopping, hidden behind a message box in session 0.
            for pid in process_ids_by_image(path):
                if pid not in own:
                    kill_process_tree(pid)
            path.unlink()
        except OSError:
            continue


def cleanup_downloads(keep: Path | None = None) -> None:
    """Remove installers from previous versions so ProgramData does not grow forever."""
    try:
        candidates = list(DOWNLOAD_DIR.glob("Ativa-Unified-Agent-Setup-*"))
    except OSError:
        return
    for path in candidates:
        # Keeps the current installer and its resumable partial download.
        if keep is not None and path.name.lower().startswith(keep.name.lower()):
            continue
        try:
            path.unlink()
        except OSError:
            # An installer that is still running stays locked; retry next time.
            continue


def is_glpi_agent_display_name(name: str) -> bool:
    # The official MSI registers "GLPI Agent <version>", e.g. "GLPI Agent 1.19".
    # Do not match other products such as "GLPI Agent Monitor".
    return re.fullmatch(r"glpi agent(?:\s+v?\d[\w.+-]*)?(?:\s+\(.*\))?", name.strip().lower()) is not None


# WTS_CONNECTSTATE_CLASS values that belong to a logged-on user.
WTS_ACTIVE = 0
WTS_DISCONNECTED = 4


def select_user_sessions(sessions: list[tuple[int, int]]) -> list[int]:
    """Session ids (from (id, state) pairs) where a user may be logged on."""
    return [
        session_id
        for session_id, state in sessions
        if session_id != 0 and state in (WTS_ACTIVE, WTS_DISCONNECTED)
    ]


def current_session_id() -> int | None:
    if os.name != "nt":
        return None
    kernel32 = ctypes.WinDLL("kernel32", use_last_error=True)
    kernel32.GetCurrentProcessId.restype = wintypes.DWORD
    kernel32.ProcessIdToSessionId.argtypes = [wintypes.DWORD, ctypes.POINTER(wintypes.DWORD)]
    kernel32.ProcessIdToSessionId.restype = wintypes.BOOL
    session = wintypes.DWORD()
    if not kernel32.ProcessIdToSessionId(kernel32.GetCurrentProcessId(), ctypes.byref(session)):
        return None
    return int(session.value)


class WTS_SESSION_INFOW(ctypes.Structure):
    _fields_ = [
        ("SessionId", wintypes.DWORD),
        ("pWinStationName", wintypes.LPWSTR),
        ("State", ctypes.c_int),
    ]


class STARTUPINFOW(ctypes.Structure):
    _fields_ = [
        ("cb", wintypes.DWORD),
        ("lpReserved", wintypes.LPWSTR),
        ("lpDesktop", wintypes.LPWSTR),
        ("lpTitle", wintypes.LPWSTR),
        ("dwX", wintypes.DWORD),
        ("dwY", wintypes.DWORD),
        ("dwXSize", wintypes.DWORD),
        ("dwYSize", wintypes.DWORD),
        ("dwXCountChars", wintypes.DWORD),
        ("dwYCountChars", wintypes.DWORD),
        ("dwFillAttribute", wintypes.DWORD),
        ("dwFlags", wintypes.DWORD),
        ("wShowWindow", wintypes.WORD),
        ("cbReserved2", wintypes.WORD),
        ("lpReserved2", ctypes.POINTER(ctypes.c_byte)),
        ("hStdInput", wintypes.HANDLE),
        ("hStdOutput", wintypes.HANDLE),
        ("hStdError", wintypes.HANDLE),
    ]


class PROCESS_INFORMATION(ctypes.Structure):
    _fields_ = [
        ("hProcess", wintypes.HANDLE),
        ("hThread", wintypes.HANDLE),
        ("dwProcessId", wintypes.DWORD),
        ("dwThreadId", wintypes.DWORD),
    ]


def enumerate_sessions() -> list[tuple[int, int]]:
    wtsapi32 = ctypes.WinDLL("wtsapi32", use_last_error=True)
    wtsapi32.WTSEnumerateSessionsW.argtypes = [
        wintypes.HANDLE, wintypes.DWORD, wintypes.DWORD,
        ctypes.POINTER(ctypes.POINTER(WTS_SESSION_INFOW)), ctypes.POINTER(wintypes.DWORD),
    ]
    wtsapi32.WTSEnumerateSessionsW.restype = wintypes.BOOL
    wtsapi32.WTSFreeMemory.argtypes = [wintypes.LPVOID]
    info = ctypes.POINTER(WTS_SESSION_INFOW)()
    count = wintypes.DWORD()
    if not wtsapi32.WTSEnumerateSessionsW(None, 0, 1, ctypes.byref(info), ctypes.byref(count)):
        raise ctypes.WinError(ctypes.get_last_error())
    try:
        return [(int(info[index].SessionId), int(info[index].State)) for index in range(count.value)]
    finally:
        wtsapi32.WTSFreeMemory(info)


def launch_in_session(session_id: int, executable: Path) -> None:
    """Start executable as the user logged on to session_id. Requires LocalSystem."""
    maximum_allowed = 0x02000000
    security_impersonation = 2
    token_primary = 1
    create_unicode_environment = 0x00000400
    wtsapi32 = ctypes.WinDLL("wtsapi32", use_last_error=True)
    advapi32 = ctypes.WinDLL("advapi32", use_last_error=True)
    userenv = ctypes.WinDLL("userenv", use_last_error=True)
    kernel32 = ctypes.WinDLL("kernel32", use_last_error=True)
    wtsapi32.WTSQueryUserToken.argtypes = [wintypes.ULONG, ctypes.POINTER(wintypes.HANDLE)]
    wtsapi32.WTSQueryUserToken.restype = wintypes.BOOL
    advapi32.DuplicateTokenEx.argtypes = [
        wintypes.HANDLE, wintypes.DWORD, wintypes.LPVOID, ctypes.c_int, ctypes.c_int, ctypes.POINTER(wintypes.HANDLE),
    ]
    advapi32.DuplicateTokenEx.restype = wintypes.BOOL
    advapi32.CreateProcessAsUserW.argtypes = [
        wintypes.HANDLE, wintypes.LPCWSTR, wintypes.LPWSTR, wintypes.LPVOID, wintypes.LPVOID, wintypes.BOOL,
        wintypes.DWORD, wintypes.LPVOID, wintypes.LPCWSTR, ctypes.POINTER(STARTUPINFOW),
        ctypes.POINTER(PROCESS_INFORMATION),
    ]
    advapi32.CreateProcessAsUserW.restype = wintypes.BOOL
    userenv.CreateEnvironmentBlock.argtypes = [ctypes.POINTER(wintypes.LPVOID), wintypes.HANDLE, wintypes.BOOL]
    userenv.CreateEnvironmentBlock.restype = wintypes.BOOL
    userenv.DestroyEnvironmentBlock.argtypes = [wintypes.LPVOID]
    kernel32.CloseHandle.argtypes = [wintypes.HANDLE]

    user_token = wintypes.HANDLE()
    primary_token = wintypes.HANDLE()
    environment = wintypes.LPVOID()
    try:
        if not wtsapi32.WTSQueryUserToken(session_id, ctypes.byref(user_token)):
            raise ctypes.WinError(ctypes.get_last_error())
        if not advapi32.DuplicateTokenEx(
            user_token, maximum_allowed, None, security_impersonation, token_primary, ctypes.byref(primary_token)
        ):
            raise ctypes.WinError(ctypes.get_last_error())
        if not userenv.CreateEnvironmentBlock(ctypes.byref(environment), primary_token, False):
            raise ctypes.WinError(ctypes.get_last_error())
        desktop = ctypes.create_unicode_buffer("winsta0\\default")
        command_line = ctypes.create_unicode_buffer(f'"{executable}"')
        startup = STARTUPINFOW()
        startup.cb = ctypes.sizeof(STARTUPINFOW)
        startup.lpDesktop = ctypes.cast(desktop, wintypes.LPWSTR)
        process = PROCESS_INFORMATION()
        if not advapi32.CreateProcessAsUserW(
            primary_token, str(executable), command_line, None, None, False,
            create_unicode_environment, environment, str(executable.parent),
            ctypes.byref(startup), ctypes.byref(process),
        ):
            raise ctypes.WinError(ctypes.get_last_error())
        kernel32.CloseHandle(process.hThread)
        kernel32.CloseHandle(process.hProcess)
    finally:
        if environment:
            userenv.DestroyEnvironmentBlock(environment)
        for handle in (primary_token, user_token):
            if handle:
                kernel32.CloseHandle(handle)


GUARDIAN_SERVICE_NAME = "AtivaGuardian"
GUARDIAN_EXE = Path(os.environ.get("ProgramFiles", r"C:\Program Files")) / "Ativa Locacao" / "Guardian" / "AtivaGuardian.exe"
GUARDIAN_RECOVERY_MARKER = PRODUCT_DIR / "guardian-recovery.json"
# O Workspace e instalado pelo mesmo pacote unificado, mas possui ciclo de vida
# proprio.  O Updater tambem o vigia para recuperar uma instalacao em que o
# servico foi removido/parado durante a atualizacao.
WORKSPACE_SERVICE_NAME = "AtivaWorkspace"
WORKSPACE_EXE = Path(os.environ.get("PROGRAMDATA", r"C:\ProgramData")) / "AtivaLocacao" / "Workspace" / "AtivaWorkspace.exe"
# Evita um laco reinstalar sem parar quando um antivirus fica reapagando o exe.
GUARDIAN_RECOVERY_MIN_INTERVAL = 1800


def _guardian_recovery_due(now: float) -> bool:
    try:
        last = float(load_json(GUARDIAN_RECOVERY_MARKER).get("at", 0) or 0)
    except (UpdaterError, TypeError, ValueError):
        last = 0.0
    return (now - last) >= GUARDIAN_RECOVERY_MIN_INTERVAL


def reinstall_unified_package(logger: logging.Logger) -> None:
    """Baixa e instala o pacote unificado oficial (mesmo caminho do update normal)."""
    api = ApiClient(validate_config(load_json(CONFIG_PATH)))
    release = api.latest()
    DOWNLOAD_DIR.mkdir(parents=True, exist_ok=True)
    destination = DOWNLOAD_DIR / f"Ativa-Unified-Agent-Setup-{release['version']}.exe"
    cleanup_downloads(keep=destination)
    download_with_retries(api, release, destination, logger, lambda: False)
    launch_installer(destination, logger, release["version"], release["sha256"])


def ensure_guardian_running(logger: logging.Logger) -> None:
    """Vigia o Ativa Guardian: o Guardian ja repara este servico, aqui a reciproca.

    Auto-recuperacao, nao anti-kill: nada impede o encerramento; o servico apenas
    religa/reinstala o que caiu. Mesmo mecanismo do watchdog que ja recupera este
    proprio servico. Um usuario comum nao consegue derrubar os dois ao mesmo tempo;
    admin local ainda consegue - isso e limite do Windows, nao algo que se resolva
    sem tecnica de rootkit.
    """
    if os.name != "nt":
        return
    # Janela de manutencao autorizada pelo Guardian: nao interferir.
    if guardian_maintenance_active():
        return
    try:
        service = query_service(GUARDIAN_SERVICE_NAME)
    except OSError:
        return

    if service is not None and service[0] in (SERVICE_STATE_RUNNING, SERVICE_STATE_START_PENDING):
        return
    if setup_in_progress():
        return

    if GUARDIAN_EXE.is_file():
        if service is None:
            # Executavel presente, servico sumiu: o proprio Guardian se re-registra.
            logger.info("Guardian: servico ausente com executavel presente; re-registrando.")
            try:
                subprocess.run(
                    [str(GUARDIAN_EXE), "--install-service"],
                    capture_output=True, timeout=120,
                    creationflags=getattr(subprocess, "CREATE_NO_WINDOW", 0),
                )
            except (OSError, subprocess.SubprocessError) as exc:
                logger.warning("Nao foi possivel re-registrar o Guardian: %s", exc)
            service = query_service(GUARDIAN_SERVICE_NAME)
        if service is None or service[0] not in (SERVICE_STATE_RUNNING, SERVICE_STATE_START_PENDING):
            logger.info("Guardian: servico parado; iniciando.")
            run_sc("config", GUARDIAN_SERVICE_NAME, "start=", "auto")
            run_sc("start", GUARDIAN_SERVICE_NAME)
            if not wait_service_state(SERVICE_STATE_RUNNING, 30, service_name=GUARDIAN_SERVICE_NAME):
                logger.error("Guardian: servico nao confirmou estado RUNNING apos a atualizacao.")
        return

    # Executavel ausente (antivirus ou exclusao manual): so o pacote unificado
    # traz o Guardian de volta. Limitado no tempo para nao virar loop.
    now = time.time()
    if not _guardian_recovery_due(now):
        return
    try:
        atomic_json(GUARDIAN_RECOVERY_MARKER, {"at": now})
    except OSError:
        pass
    logger.warning("Guardian: executavel ausente; reinstalando o pacote unificado.")
    try:
        reinstall_unified_package(logger)
    except Exception as exc:  # noqa: BLE001 - nunca derruba o poll
        logger.warning("Falha ao reinstalar para recuperar o Guardian: %s", exc)


def close_install_maintenance(logger: logging.Logger) -> None:
    """Fecha a janela aberta pelo ``--authorize-install`` do instalador.

    O Inno Setup autoriza a troca dos binarios antes de parar o Guardian. Se
    uma etapa anterior (por exemplo, o registro do Wallpaper) falhar, o fluxo
    nunca chega ao ``--setup-protection`` e a janela de manutencao fica ativa;
    nesse estado o watchdog deliberadamente nao inicia o Guardian. O executor
    roda como SYSTEM e pode fechar com seguranca somente a janela que ele mesmo
    abriu, restaurando tambem os servicos que estavam em execucao.
    """
    if os.name != "nt" or not GUARDIAN_EXE.is_file():
        return
    try:
        completed = subprocess.run(
            [str(GUARDIAN_EXE), "--enforce-protection"],
            capture_output=True, text=True, timeout=120,
            creationflags=getattr(subprocess, "CREATE_NO_WINDOW", 0),
        )
        if completed.returncode:
            logger.warning(
                "Guardian: nao foi possivel encerrar a manutencao pos-instalacao (codigo %s).",
                completed.returncode,
            )
        else:
            logger.info("Guardian: manutencao pos-instalacao encerrada; protecao restaurada.")
    except (OSError, subprocess.SubprocessError) as exc:
        logger.warning("Guardian: falha ao encerrar a manutencao pos-instalacao: %s", exc)


def ensure_workspace_running(logger: logging.Logger) -> None:
    """Garante que o servico do Ativa Workspace exista e esteja em execucao.

    O Workspace e um componente opcional em pacotes antigos.  Se o executavel
    nao estiver presente, apenas registramos o motivo: nao ha como criar um
    servico sem o binario.  Depois que um pacote novo o instala, esta rotina
    re-registra e inicia o servico automaticamente.
    """
    if os.name != "nt" or guardian_maintenance_active():
        return
    try:
        service = query_service(WORKSPACE_SERVICE_NAME)
    except OSError:
        return
    if service is not None and service[0] in (SERVICE_STATE_RUNNING, SERVICE_STATE_START_PENDING):
        return
    if setup_in_progress():
        return
    if not WORKSPACE_EXE.is_file():
        if service is not None:
            logger.warning("Workspace: servico instalado, mas executavel ausente em %s.", WORKSPACE_EXE)
        else:
            logger.warning("Workspace: executavel ausente; instale um pacote unificado que inclua o Workspace.")
        return
    if service is None:
        logger.info("Workspace: servico ausente com executavel presente; re-registrando.")
        try:
            subprocess.run(
                [str(WORKSPACE_EXE), "--install-service"],
                capture_output=True, timeout=120,
                creationflags=getattr(subprocess, "CREATE_NO_WINDOW", 0),
            )
        except (OSError, subprocess.SubprocessError) as exc:
            logger.warning("Workspace: nao foi possivel re-registrar o servico: %s", exc)
        try:
            service = query_service(WORKSPACE_SERVICE_NAME)
        except OSError:
            return
    if service is None or service[0] not in (SERVICE_STATE_RUNNING, SERVICE_STATE_START_PENDING):
        logger.info("Workspace: servico parado; iniciando.")
        run_sc("config", WORKSPACE_SERVICE_NAME, "start=", "auto")
        run_sc("start", WORKSPACE_SERVICE_NAME)
        if not wait_service_state(SERVICE_STATE_RUNNING, 30, service_name=WORKSPACE_SERVICE_NAME):
            logger.error("Workspace: servico nao confirmou estado RUNNING apos a atualizacao.")


def process_session_ids(image: Path) -> set[int]:
    """Sessoes de logon em que este executavel esta rodando agora.

    Serve para o watchdog saber onde o Wallpaper Client ja esta vivo e so
    relancar onde ele caiu, sem duplicar em sessoes que estao ok.
    """
    if os.name != "nt":
        return set()
    kernel32 = ctypes.WinDLL("kernel32", use_last_error=True)
    kernel32.ProcessIdToSessionId.argtypes = [wintypes.DWORD, ctypes.POINTER(wintypes.DWORD)]
    kernel32.ProcessIdToSessionId.restype = wintypes.BOOL
    sessions: set[int] = set()
    for pid in process_ids_by_image(image):
        session = wintypes.DWORD()
        if kernel32.ProcessIdToSessionId(pid, ctypes.byref(session)):
            sessions.add(int(session.value))
    return sessions


def ensure_wallpaper_running(logger: logging.Logger) -> int:
    """Relanca o Wallpaper Client nas sessoes de usuario onde ele nao esta rodando.

    O cliente roda na sessao do usuario (troca o papel de parede via HKCU), entao
    um usuario comum consegue encerra-lo pelo Gerenciador de Tarefas - ao contrario
    dos servicos SYSTEM, que o Windows ja protege. Este servico roda como SYSTEM e
    apenas reinicia o que caiu: sem hook, sem impedir o encerramento, sem qualquer
    tecnica anti-kill. E o mesmo padrao do watchdog que ja recupera este servico.

    So age quando executado na sessao 0 (o servico), que e de onde da para lancar
    em outras sessoes. Retorna quantas sessoes foram religadas.
    """
    if os.name != "nt" or current_session_id() != 0:
        return 0
    if not WALLPAPER_CLIENT_PATH.is_file():
        return 0  # cliente nao instalado: nada a vigiar

    try:
        running = process_session_ids(WALLPAPER_CLIENT_PATH)
        wanted = select_user_sessions(enumerate_sessions())
    except OSError as exc:
        logger.debug("Watchdog do wallpaper: nao foi possivel inspecionar sessoes: %s", exc)
        return 0

    relaunched = 0
    for session_id in wanted:
        if session_id in running:
            continue  # ja esta de pe nesta sessao
        try:
            launch_in_session(session_id, WALLPAPER_CLIENT_PATH)
            relaunched += 1
            logger.info("Wallpaper Client religado na sessao %s (havia sido encerrado).", session_id)
        except OSError as exc:
            logger.debug("Nao foi possivel religar o wallpaper na sessao %s: %s", session_id, exc)
    return relaunched


def start_wallpaper_clients(logger: logging.Logger) -> int:
    """Start the Wallpaper Client for every logged-on user after an installation.

    The unified installer runs as SYSTEM when launched by this service or by
    GLPI Inventory. Inno Setup's ExecAsOriginalUser would then start the client
    as SYSTEM in session 0, where it has no visible desktop, while the users'
    clients stay stopped until their next logon. Returns
    NOT_SESSION_ZERO_EXIT_CODE outside session 0 so the installer can fall back
    to starting the client for the user who ran it.
    """
    if current_session_id() != 0:
        return NOT_SESSION_ZERO_EXIT_CODE
    if not WALLPAPER_CLIENT_PATH.is_file():
        logger.warning("Cliente de wallpaper nao encontrado em %s.", WALLPAPER_CLIENT_PATH)
        return 0
    started = 0
    for session_id in select_user_sessions(enumerate_sessions()):
        try:
            launch_in_session(session_id, WALLPAPER_CLIENT_PATH)
            started += 1
        except OSError as exc:
            logger.warning("Nao foi possivel iniciar o cliente de wallpaper na sessao %s: %s", session_id, exc)
    if started > 0:
        logger.debug("Cliente de wallpaper iniciado em %d sessao(oes) de usuario.", started)
    return 0


def validate_config(config: dict[str, Any]) -> dict[str, Any]:
    api_url = str(config.get("api_url", "")).rstrip("/")
    parsed = urlsplit(api_url)
    if (
        parsed.scheme.lower() != "https"
        or not parsed.hostname
        or parsed.username is not None
        or parsed.password is not None
        or parsed.query
        or parsed.fragment
        or not parsed.path.endswith("/plugins/ativaupdater/api/v1")
    ):
        raise UpdaterError("api_url deve apontar por HTTPS para /plugins/ativaupdater/api/v1.")
    token = str(config.get("api_token", ""))
    if not re.fullmatch(r"[a-fA-F0-9]{64}", token):
        raise UpdaterError("api_token invalido.")
    if config.get("verify_tls") is not True:
        raise UpdaterError("verify_tls deve permanecer habilitado.")
    interval = int(config.get("check_interval_seconds", DEFAULT_INTERVAL))
    if interval < 300 or interval > 86400:
        raise UpdaterError("check_interval_seconds deve estar entre 300 e 86400.")
    gate = str(config.get("api_gate_key") or "").strip().lower()
    if gate and not GATE_KEY_RE.fullmatch(gate):
        raise UpdaterError("api_gate_key invalido.")
    return {
        "api_url": api_url,
        "api_token": token,
        "verify_tls": True,
        "check_interval_seconds": interval,
        "api_gate_key": gate,
    }


def configured_interval(state: dict[str, Any]) -> int:
    try:
        interval = int(state.get("check_interval_seconds", DEFAULT_INTERVAL))
    except (TypeError, ValueError):
        interval = DEFAULT_INTERVAL
    return max(300, min(86400, interval))


def get_state() -> dict[str, Any]:
    if not STATE_PATH.is_file():
        return {"installed_version": "0.0.0"}
    try:
        return load_json(STATE_PATH)
    except UpdaterError:
        return {"installed_version": "0.0.0"}


def machine_guid() -> str:
    if os.name != "nt":
        return hashlib.sha256(socket.gethostname().encode("utf-8")).hexdigest()[:32]
    import winreg

    with winreg.OpenKey(
        winreg.HKEY_LOCAL_MACHINE,
        r"SOFTWARE\Microsoft\Cryptography",
        0,
        winreg.KEY_READ | winreg.KEY_WOW64_64KEY,
    ) as key:
        return str(winreg.QueryValueEx(key, "MachineGuid")[0]).strip().lower()


def wallpaper_client_version() -> str:
    try:
        version = str(load_json(WALLPAPER_VERSION_PATH).get("client_version", ""))
        return version if VERSION_RE.fullmatch(version) else ""
    except (OSError, UpdaterError):
        return ""


def workspace_version() -> str:
    """Versao do servico Ativa Workspace (gravada por ele ao iniciar)."""
    try:
        version = str(load_json(WORKSPACE_VERSION_PATH).get("version", ""))
        return version if VERSION_RE.fullmatch(version) else ""
    except (OSError, UpdaterError):
        return ""


def glpi_agent_version() -> str:
    if os.name != "nt":
        return ""
    import winreg

    uninstall = r"SOFTWARE\Microsoft\Windows\CurrentVersion\Uninstall"
    for registry_view in (winreg.KEY_WOW64_64KEY, winreg.KEY_WOW64_32KEY):
        try:
            with winreg.OpenKey(winreg.HKEY_LOCAL_MACHINE, uninstall, 0, winreg.KEY_READ | registry_view) as root:
                for index in range(winreg.QueryInfoKey(root)[0]):
                    try:
                        with winreg.OpenKey(root, winreg.EnumKey(root, index)) as entry:
                            name = str(winreg.QueryValueEx(entry, "DisplayName")[0])
                            if not is_glpi_agent_display_name(name):
                                continue
                            version = str(winreg.QueryValueEx(entry, "DisplayVersion")[0]).strip()
                            if re.fullmatch(r"\d{1,5}\.\d{1,5}(?:\.\d{1,5})?", version):
                                return version
                    except OSError:
                        continue
        except OSError:
            continue
    return ""


# Endereco de reserva (Cloudflare Tunnel) para quando o servidor interno nao
# responde (computador fora da VPN). So a API do Updater usa a reserva.
UPDATER_API_MARKER = "/plugins/ativaupdater/api/v1"
FALLBACK_HOSTNAME = "api.ativalocacao.com.br"
PRIMARY_TIMEOUT_SECONDS = 12      # sem VPN o IP interno nao responde: nao espera o timeout inteiro
FALLBACK_RECHECK_SECONDS = 600    # usando a reserva, tenta o principal de novo a cada 10 min
_FALLBACK_STATE = {"until": 0.0}
GATE_KEY_RE = re.compile(r"[a-f0-9]{32,128}")


def fallback_url(url: str) -> str:
    """Mesmo caminho no endereco de reserva (sem porta)."""
    parts = urlsplit(url)
    return parts._replace(netloc=FALLBACK_HOSTNAME).geturl()


def is_transient_network_error(exc: BaseException) -> bool:
    """Connection problems worth retrying (timeouts, resets, gateway errors)."""
    if isinstance(exc, HTTPError):
        return exc.code in (408, 429, 502, 503, 504)
    return isinstance(exc, (URLError, OSError))


class ApiClient:
    def __init__(self, config: dict[str, Any], retry_sleep: Callable[[float], None] = time.sleep):
        self.base_url = str(config["api_url"])
        self.token = str(config["api_token"])
        self.origin = self._origin(self.base_url)
        self.opener = build_opener(NoRedirect(), HTTPSHandler(context=ssl.create_default_context()))
        gate = str(config.get("api_gate_key") or "").strip().lower()
        self.gate_key = gate if GATE_KEY_RE.fullmatch(gate) else ""
        # Reserva so para a API do Updater (o Ativa Remote usa outra API).
        self.fallback_base: str | None = None
        self.fallback_origin: tuple[str, str, int] | None = None
        self.fallback_opener: Any = None
        if urlsplit(self.base_url).path.endswith(UPDATER_API_MARKER):
            self.fallback_base = fallback_url(self.base_url)
            self.fallback_origin = self._origin(self.fallback_base)
            self.fallback_opener = build_opener(NoRedirect(), HTTPSHandler(context=ssl.create_default_context()))
        self.retry_sleep = retry_sleep
        # Highest dashboard command received; sent with every report as acknowledgement.
        self.command_seq: int | None = None
        # Note left by the watchdog after repairing this computer.
        self.recovery_note: str | None = None

    @staticmethod
    def _origin(url: str) -> tuple[str, str, int]:
        parsed = urlsplit(url)
        port = parsed.port or (443 if parsed.scheme == "https" else 80)
        return parsed.scheme.lower(), (parsed.hostname or "").lower(), port

    def _allowed_origin(self, url: str) -> bool:
        return self._origin(url) in (self.origin, self.fallback_origin)

    def _routes(self, url: str, timeout: int) -> list[tuple[str, Any, int, bool]]:
        """Enderecos a tentar, em ordem: (url, opener, timeout, e_reserva)."""
        parts = urlsplit(url)
        if self.fallback_opener is None or self.fallback_base is None or UPDATER_API_MARKER not in parts.path:
            return [(url, self.opener, timeout, False)]
        suffix = parts.path[parts.path.index(UPDATER_API_MARKER) + len(UPDATER_API_MARKER):]
        if parts.query:
            suffix += "?" + parts.query
        primary = (self.base_url + suffix, self.opener, min(timeout, PRIMARY_TIMEOUT_SECONDS), False)
        fallback = (self.fallback_base + suffix, self.fallback_opener, timeout, True)
        return [fallback, primary] if time.monotonic() < _FALLBACK_STATE["until"] else [primary, fallback]

    def _request(
        self,
        url: str,
        *,
        method: str = "GET",
        data: bytes | None = None,
        timeout: int = 60,
        headers: dict[str, str] | None = None,
        retry_delays: tuple[float, ...] = (),
    ):
        if not self._allowed_origin(url):
            raise UpdaterError("A API retornou um endereco de download fora da origem permitida.")
        request_headers = {
            "Authorization": f"Bearer {self.token}",
            "Accept": "application/json",
            "User-Agent": f"AtivaUnifiedUpdater/{UPDATER_VERSION}",
        }
        if self.gate_key:
            # Exigido pelo GLPI/Cloudflare no endereco de reserva.
            request_headers["X-Ativa-Key"] = self.gate_key
        try:
            # Identifica o computador: versao em teste so vai para o liberado no GLPI.
            request_headers["X-Ativa-Machine"] = machine_guid()
        except Exception:  # noqa: BLE001
            pass
        if data is not None:
            request_headers["Content-Type"] = "application/json"
        request_headers.update(headers or {})
        for attempt in range(len(retry_delays) + 1):
            try:
                return self._open_routes(url, data, request_headers, method, timeout)
            except HTTPError as exc:
                body = exc.read(4096).decode("utf-8", errors="replace")
                if exc.code == 404 and '"NO_RELEASE"' in body:
                    raise NoReleaseError("Nenhuma versao foi publicada.") from exc
                if exc.code == 503 and '"DOWNLOAD_BUSY"' in body:
                    try:
                        retry_after = int(exc.headers.get("Retry-After", "60"))
                    except (TypeError, ValueError, AttributeError):
                        retry_after = 60
                    raise DownloadBusy(
                        "Muitos computadores baixando agora; aguardando vaga.", max(5, min(600, retry_after))
                    ) from exc
                if attempt < len(retry_delays) and is_transient_network_error(exc):
                    self.retry_sleep(retry_delays[attempt])
                    continue
                raise UpdaterError(f"API respondeu HTTP {exc.code}: {body}") from exc
            except (URLError, OSError) as exc:
                if attempt < len(retry_delays):
                    self.retry_sleep(retry_delays[attempt])
                    continue
                raise UpdaterError(
                    f"Falha de comunicacao com a API apos {attempt + 1} tentativa(s): {exc}"
                ) from exc
        raise UpdaterError("Falha de comunicacao com a API.")

    def _open_routes(self, url: str, data: bytes | None, headers: dict[str, str], method: str, timeout: int):
        """Abre no endereco principal; sem conexao, no de reserva. Erro HTTP nao troca de endereco."""
        routes = self._routes(url, timeout)
        last: BaseException | None = None
        for target, opener, route_timeout, is_fallback in routes:
            request = Request(target, data=data, headers=headers, method=method)
            try:
                response = opener.open(request, timeout=route_timeout)
            except HTTPError:
                raise
            except (URLError, OSError) as exc:
                last = exc
                continue
            if len(routes) > 1:
                _FALLBACK_STATE["until"] = time.monotonic() + FALLBACK_RECHECK_SECONDS if is_fallback else 0.0
            return response
        assert last is not None
        raise last

    def latest(self) -> dict[str, Any]:
        with self._request(self.base_url + "/latest", retry_delays=API_RETRY_DELAYS_SECONDS) as response:
            if "application/json" not in response.headers.get("Content-Type", ""):
                raise UpdaterError("A API respondeu latest com tipo de conteudo invalido.")
            payload = json.loads(response.read(65537).decode("utf-8"))
        if not isinstance(payload, dict):
            raise UpdaterError("Resposta latest invalida.")
        version = str(payload.get("version", ""))
        sha256 = str(payload.get("sha256", "")).lower()
        size = int(payload.get("size", 0))
        download_url = str(payload.get("download_url", ""))
        if (
            not VERSION_RE.fullmatch(version)
            or not re.fullmatch(r"[a-f0-9]{64}", sha256)
            or size < 1024
            or size > MAX_INSTALLER_BYTES
            or not self._allowed_origin(download_url)
        ):
            raise UpdaterError("Metadados da versao publicada sao invalidos.")
        payload["version"] = version
        payload["sha256"] = sha256
        payload["size"] = size
        payload["download_url"] = download_url
        payload["allow_downgrade"] = payload.get("allow_downgrade") is True
        return payload

    def report(
        self, status: str, installed: str, available: str = "", message: str = "", install_log: str | None = None
    ) -> None:
        payload = {
            "machine_guid": machine_guid(),
            "hostname": socket.gethostname(),
            "updater_version": UPDATER_VERSION,
            "installed_version": installed,
            "available_version": available,
            "wallpaper_client_version": wallpaper_client_version(),
            "workspace_version": workspace_version(),
            "glpi_agent_version": glpi_agent_version(),
            "status": status,
            "message": message[:1000],
        }
        if install_log is not None:
            payload["install_log"] = install_log[:INSTALL_LOG_MAX_CHARS]
        if self.command_seq is not None:
            payload["command_seq"] = int(self.command_seq)
        recovery_note = self.recovery_note
        if recovery_note:
            payload["recovery_note"] = recovery_note[:255]
        data = json.dumps(payload, separators=(",", ":"), ensure_ascii=False).encode("utf-8")
        with self._request(
            self.base_url + "/status", method="POST", data=data, timeout=30, retry_delays=API_RETRY_DELAYS_SECONDS
        ) as response:
            response.read(4096)
        if recovery_note:
            self.recovery_note = None
            RECOVERY_MARKER_PATH.unlink(missing_ok=True)

    def commands(self) -> dict[str, Any]:
        """Pending dashboard command: {'pending': bool, 'seq': int, 'command': str | None}."""
        url = self.base_url + "/commands/" + quote(machine_guid(), safe="")
        with self._request(url, timeout=30) as response:
            if "application/json" not in response.headers.get("Content-Type", ""):
                raise UpdaterError("A API respondeu commands com tipo de conteudo invalido.")
            payload = json.loads(response.read(65537).decode("utf-8"))
        if not isinstance(payload, dict) or not isinstance(payload.get("check_now"), bool):
            raise UpdaterError("Resposta de comandos invalida.")
        return parse_command_response(payload)

    def send_diagnostics(self, diagnostics: str) -> None:
        payload = {
            "machine_guid": machine_guid(),
            "hostname": socket.gethostname(),
            "updater_version": UPDATER_VERSION,
            "diagnostics": diagnostics[:DIAGNOSTICS_MAX_CHARS],
        }
        if self.command_seq is not None:
            payload["command_seq"] = int(self.command_seq)
        data = json.dumps(payload, separators=(",", ":"), ensure_ascii=False).encode("utf-8")
        with self._request(
            self.base_url + "/diagnostics", method="POST", data=data, timeout=60, retry_delays=API_RETRY_DELAYS_SECONDS
        ) as response:
            response.read(4096)

    def post_json(self, path: str, payload: dict[str, Any], timeout: int = 30) -> dict[str, Any]:
        data = json.dumps(payload, separators=(",", ":"), ensure_ascii=False).encode("utf-8")
        with self._request(self.base_url + path, method="POST", data=data, timeout=timeout) as response:
            if "application/json" not in response.headers.get("Content-Type", ""):
                raise UpdaterError("A API respondeu com tipo de conteudo invalido.")
            value = json.loads(response.read(65537).decode("utf-8"))
        if not isinstance(value, dict):
            raise UpdaterError("Resposta da API invalida.")
        return value

    def download(
        self,
        release: dict[str, Any],
        destination: Path,
        cancel_requested: Callable[[], bool] = lambda: False,
    ) -> None:
        """Download and validate the installer, resuming a previous partial download."""
        size = int(release["size"])
        expected_sha256 = str(release["sha256"])
        partial = destination.with_name(f"{destination.name}.{expected_sha256[:16]}.part")
        offset = partial.stat().st_size if partial.is_file() else 0
        if offset > size:
            partial.unlink(missing_ok=True)
            offset = 0
        digest = hashlib.sha256()
        if offset:
            with partial.open("rb") as existing:
                for block in iter(lambda: existing.read(1024 * 1024), b""):
                    digest.update(block)
        headers = {"Range": f"bytes={offset}-"} if 0 < offset < size else None
        received = offset
        if offset < size:
            try:
                response_context = self._request(str(release["download_url"]), timeout=300, headers=headers)
            except UpdaterError as exc:
                if "HTTP 416" in str(exc):
                    partial.unlink(missing_ok=True)
                raise
            with response_context as response:
                content_type = response.headers.get("Content-Type", "").split(";", 1)[0].strip().lower()
                if content_type != "application/octet-stream":
                    raise UpdaterError(f"Tipo de conteudo inesperado: {content_type}")
                if headers and getattr(response, "status", 200) != 206:
                    # The server ignored the range: start over.
                    digest = hashlib.sha256()
                    received = 0
                with partial.open("ab" if received else "wb") as stream:
                    while True:
                        if cancel_requested():
                            raise OperationCancelled("Download cancelado pelo dashboard.")
                        block = response.read(1024 * 1024)
                        if not block:
                            break
                        received += len(block)
                        if received > size or received > MAX_INSTALLER_BYTES:
                            partial.unlink(missing_ok=True)
                            raise UpdaterError("O download excedeu o tamanho publicado.")
                        digest.update(block)
                        stream.write(block)
                    stream.flush()
                    os.fsync(stream.fileno())
        if received != size:
            raise UpdaterError(f"Download incompleto: {received} de {size} bytes; sera retomado.")
        if digest.hexdigest() != expected_sha256:
            partial.unlink(missing_ok=True)
            raise UpdaterError("O SHA-256 do instalador nao confere.")
        with partial.open("rb") as stream:
            if stream.read(2) != b"MZ":
                partial.unlink(missing_ok=True)
                raise UpdaterError("O arquivo baixado nao e um executavel Windows.")
        os.replace(partial, destination)


def parse_command_response(payload: dict[str, Any]) -> dict[str, Any]:
    pending = payload.get("check_now") is True
    seq = payload.get("request_seq")
    seq = seq if isinstance(seq, int) and not isinstance(seq, bool) and seq >= 0 else 0
    command = payload.get("command")
    if command not in COMMANDS:
        command = COMMAND_CHECK if pending else None
    return {"pending": pending, "seq": seq, "command": command if pending else None}


def download_with_retries(
    api: ApiClient,
    release: dict[str, Any],
    destination: Path,
    logger: logging.Logger,
    cancel_requested: Callable[[], bool] = lambda: False,
    sleep: Callable[[float], None] = time.sleep,
    on_queued: Callable[[int, int], None] | None = None,
    stop_requested: Callable[[], bool] = lambda: False,
    clock: Callable[[], float] = time.monotonic,
) -> None:
    """Baixa o instalador. Sem vaga no GLPI, espera a vez (fila) sem gastar
    as tentativas de erro; [on_queued] recebe (segundos na fila, proxima espera)."""
    delays = DOWNLOAD_RETRY_DELAYS_SECONDS
    attempt = 0
    queued_since: float | None = None
    while True:
        try:
            api.download(release, destination, cancel_requested)
            return
        except OperationCancelled:
            raise
        except DownloadBusy:
            now = clock()
            if queued_since is None:
                queued_since = now
            waited = int(now - queued_since)
            if waited >= DOWNLOAD_QUEUE_MAX_SECONDS:
                raise UpdaterError(
                    f"Sem vaga para baixar o instalador depois de {waited // 60} minutos na fila; "
                    "nova tentativa na proxima verificacao."
                )
            low, high = DOWNLOAD_QUEUE_WAIT_SECONDS
            wait = secrets.randbelow(high - low + 1) + low
            logger.info("Sem vaga para baixar (fila ha %s s); nova tentativa em %s s.", waited, wait)
            if on_queued is not None:
                on_queued(waited, wait)
            for _ in range(wait):
                if cancel_requested() or stop_requested():
                    raise OperationCancelled("Download cancelado enquanto aguardava vaga.")
                sleep(1)
        except (UpdaterError, OSError, http.client.HTTPException) as exc:
            if attempt >= len(delays):
                if isinstance(exc, UpdaterError):
                    raise
                raise UpdaterError(f"Falha no download do instalador: {exc}") from exc
            logger.warning("Download interrompido (%s); retomando em %s segundos.", exc, delays[attempt])
            sleep(delays[attempt])
            attempt += 1
            if cancel_requested():
                raise OperationCancelled("Download cancelado pelo dashboard.") from exc


def installer_command(path: Path, install_log: Path) -> list[str]:
    """Silent Inno Setup command, the same used by Deploy-AtivaUnifiedAgent.ps1."""
    return [
        str(path),
        "/VERYSILENT",
        "/SUPPRESSMSGBOXES",
        "/NORESTART",
        # /CLOSEAPPLICATIONS made the Restart Manager try to stop the updater
        # service for 90 s and then abort the whole installation.
        "/NOCLOSEAPPLICATIONS",
        "/SP-",
        f"/LOG={install_log}",
        # No /SUPERVISED=1: the setup stops the (already stopped) service and
        # replaces its executable, like a manual installation.
    ]


def start_detached(command: list[str]) -> Any:
    """Start a process that outlives the service (no console window, own process group)."""
    flags = getattr(subprocess, "CREATE_NO_WINDOW", 0) | getattr(subprocess, "CREATE_NEW_PROCESS_GROUP", 0)
    breakaway = 0x01000000  # CREATE_BREAKAWAY_FROM_JOB
    if os.name == "nt":
        try:
            return subprocess.Popen(command, close_fds=True, creationflags=flags | breakaway)
        except OSError:
            # Not in a job, or the job forbids breakaway: start normally.
            pass
    return subprocess.Popen(command, close_fds=True, creationflags=flags)


def prepare_runner_executable() -> list[str]:
    """Command prefix of the install runner: a copy of this executable outside SERVICE_EXE."""
    source = running_executable()
    if source is None:
        # Development (python unified_updater_service.py).
        return [sys.executable, str(Path(__file__).resolve())]
    RUNNER_DIR.mkdir(parents=True, exist_ok=True)
    if not (RUNNER_EXE.is_file() and file_sha256(RUNNER_EXE) == file_sha256(source)):
        staged = RUNNER_EXE.with_name(RUNNER_EXE.name + ".new")
        try:
            shutil.copy2(source, staged)
            os.replace(staged, RUNNER_EXE)
        except OSError as exc:
            raise UpdaterError(f"nao foi possivel preparar o executor da instalacao: {exc}") from exc
    return [str(RUNNER_EXE)]


def launch_installer(path: Path, logger: logging.Logger, version: str = "", sha256: str = "") -> tuple[Any, Path]:
    """Hand the installation over to the install runner and return (runner process, setup log)."""
    LOG_DIR.mkdir(parents=True, exist_ok=True)
    install_log = LOG_DIR / f"installer-{int(time.time())}.log"
    INSTALL_RESULT_PATH.unlink(missing_ok=True)
    command = prepare_runner_executable() + [
        "--install-package", str(path),
        "--package-version", version,
        "--package-sha256", sha256,
        "--installer-log", str(install_log),
    ]
    process = start_detached(command)
    logger.info("Executor da instalacao de %s iniciado (PID %s).", path.name, process.pid)
    return process, install_log


def read_install_result(version: str, sha256: str) -> dict[str, Any] | None:
    """Result written by the install runner for this package, if any."""
    try:
        result = load_json(INSTALL_RESULT_PATH)
    except UpdaterError:
        return None
    if result.get("version") != version or str(result.get("sha256", "")).lower() != sha256.lower():
        return None
    return result


def runner_outcome(result: dict[str, Any] | None, exit_code: int | None) -> tuple[str, int | None, str]:
    """(outcome, exit_code, detail) of an installation, preferring the runner result."""
    if result is None:
        return "exited", exit_code, ""
    outcome = result.get("outcome")
    if outcome == "timeout":
        return "timeout", None, ""
    if outcome == "error":
        return "error", None, str(result.get("message", ""))[:500]
    try:
        return "exited", int(result.get("exit_code")), ""
    except (TypeError, ValueError):
        return "exited", exit_code, ""


def stop_updater_service(logger: logging.Logger) -> None:
    service = query_service()
    if service is None or service[0] == SERVICE_STATE_STOPPED:
        return
    logger.info("Parando o servico %s para a instalacao.", SERVICE_NAME)
    run_sc("stop", SERVICE_NAME)
    if not wait_service_state(SERVICE_STATE_STOPPED, SERVICE_STOP_TIMEOUT_SECONDS):
        current = query_service()
        if current is not None and current[1]:
            logger.warning("Servico nao parou em %s s; encerrando o processo %s.", SERVICE_STOP_TIMEOUT_SECONDS, current[1])
            kill_process_tree(current[1])
            wait_service_state(SERVICE_STATE_STOPPED, 15)


def kill_leftover_processes(logger: logging.Logger) -> None:
    """Installers from earlier attempts and service executables that did not exit.

    Old windowed builds could stay alive after the service stopped (a message box
    nobody sees in session 0), keeping SERVICE_EXE locked for the setup.
    """
    own = own_process_ids()
    leftovers = [pid for pid in running_setup_processes() + process_ids_by_image(SERVICE_EXE) if pid not in own]
    for pid in leftovers:
        kill_process_tree(pid)
    if leftovers:
        logger.warning("Processos restantes encerrados antes da instalacao: %s", leftovers)
        time.sleep(3)


def ensure_service_running(logger: logging.Logger) -> bool:
    service = query_service()
    if service is not None and service[0] in (SERVICE_STATE_RUNNING, SERVICE_STATE_START_PENDING):
        return True
    if not service_exe_healthy():
        restore_service_executable(logger)
    run_sc("start", SERVICE_NAME)
    started = wait_service_state(SERVICE_STATE_RUNNING, 60)
    if started:
        logger.info("Servico %s em execucao.", SERVICE_NAME)
    else:
        logger.error("O servico %s nao iniciou; o vigia tentara novamente.", SERVICE_NAME)
    return started


def reconcile_install_state(version: str, logger: logging.Logger) -> bool:
    """Ensure a successful setup leaves the bundle version in state.json.

    Older unified installers could finish with exit code 0 while the
    ``--configure`` helper did not persist ``installed_version`` (for example
    after replacing the updater executable under SYSTEM). The runner has the
    authoritative package version, so repair only this metadata after the
    setup has produced both the service executable and its configuration.
    """
    if not version_tuple(version):
        return False
    if not SERVICE_EXE.is_file() or not CONFIG_PATH.is_file():
        logger.error("Instalacao concluida sem executavel/configuracao do updater.")
        return False
    # Nao use o mtime como prova de instalacao. Em Windows, o Inno Setup pode
    # restaurar/copiar o arquivo preservando o timestamp, e o servico pode
    # reescreve-lo alguns instantes depois de o runner validar o instalador.
    # Isso gerava falsos negativos (setup concluido com codigo 0, mas tentativa
    # marcada como falha). A existencia e a validade do JSON sao a verificacao
    # confiavel neste ponto.
    try:
        validate_config(load_json(CONFIG_PATH))
    except (UpdaterError, ValueError, TypeError, OSError) as exc:
        logger.error("Instalacao concluida com configuracao invalida do updater: %s", exc)
        return False

    state = get_state()
    if str(state.get("installed_version", "")) == version:
        return True

    state.update({
        "installed_version": version,
        "installed_at": time.strftime("%Y-%m-%dT%H:%M:%S%z"),
        "last_result": "installed",
        "last_error": "",
    })
    clear_pending_install(state)
    clear_install_failures(state)
    atomic_json(STATE_PATH, state)
    logger.warning("Estado local corrigido apos instalacao: installed_version=%s.", version)
    return True


def run_install_package(logger: logging.Logger, package: Path, version: str, sha256: str, install_log: Path) -> int:
    """Install runner: the steps of Deploy-AtivaUnifiedAgent.ps1, started by the service.

    Stops the service, removes leftovers, runs the setup silently with a timeout,
    writes INSTALL_RESULT_PATH for the service and makes sure the service runs again.
    """
    try:
        lock = SingleInstance(RUNNER_MUTEX_NAME)
        lock.__enter__()
    except UpdaterError:
        logger.warning("Outra instalacao ja esta em andamento; nada a fazer.")
        return 0
    started_at = time.time()
    result: dict[str, Any] = {
        "version": version, "sha256": sha256.lower(), "started_at": started_at, "installer_log": str(install_log),
    }
    exit_code = 1
    try:
        logger.info("Instalacao de %s iniciada pelo servico.", version)
        if not package.is_file() or file_sha256(package) != sha256.lower():
            raise UpdaterError("o instalador baixado nao confere com o SHA-256 publicado")
        stop_updater_service(logger)
        kill_leftover_processes(logger)
        process = start_detached(installer_command(package, install_log))
        logger.info("Instalador %s iniciado silenciosamente (PID %s).", package.name, process.pid)
        outcome, code = supervise_installer(process, lambda: False)
        if outcome == "timeout":
            kill_process_tree(process.pid)
            for pid in running_setup_processes():
                kill_process_tree(pid)
            logger.error("Instalador excedeu %s minutos e foi encerrado.", INSTALL_TIMEOUT_SECONDS // 60)
            result.update(outcome="timeout")
            exit_code = RUNNER_TIMEOUT_EXIT_CODE
        else:
            logger.info("Instalador terminou com codigo %s.", code)
            result.update(outcome="exited", exit_code=code)
            exit_code = int(code or 0)
            if exit_code == 0 and not reconcile_install_state(version, logger):
                result.update(
                    outcome="error",
                    exit_code=1,
                    message="o instalador terminou sem registrar a nova versao e o updater nao confirmou sua configuracao",
                )
                exit_code = 1
    except Exception as exc:
        logger.exception("Falha no executor da instalacao.")
        result.update(outcome="error", message=str(exc)[:500])
    finally:
        result["finished_at"] = time.time()
        try:
            atomic_json(INSTALL_RESULT_PATH, result)
        except OSError:
            logger.exception("Nao foi possivel gravar %s.", INSTALL_RESULT_PATH)
        try:
            ensure_service_running(logger)
            # O instalador para o Guardian para trocar o executavel. Garanta a
            # recuperacao mesmo quando o instalador termina com erro antes de
            # executar a etapa InstallGuardian do Inno Setup.
            close_install_maintenance(logger)
            ensure_guardian_running(logger)
            ensure_workspace_running(logger)
        finally:
            lock.__exit__()
    return exit_code


def report_install_failure(
    api: ApiClient,
    state: dict[str, Any],
    logger: logging.Logger,
    outcome: str,
    exit_code: int | None = None,
    installer_log: Path | None = None,
    detail: str = "",
) -> int:
    """Record a failed attempt of the pending package and tell the dashboard."""
    version = str(state.get("pending_version", ""))
    started_at = float(state.get("pending_started_at", 0) or 0)
    attempts, delay, exhausted = register_install_failure(state, time.time())
    install_log = collect_install_log(version, attempts, outcome, exit_code, started_at, installer_log, detail)
    try:
        LOG_DIR.mkdir(parents=True, exist_ok=True)
        INSTALL_FAILURE_LOG_PATH.write_text(install_log, encoding="utf-8")
    except OSError:
        logger.warning("Nao foi possivel gravar %s.", INSTALL_FAILURE_LOG_PATH)

    reason = describe_outcome(outcome, exit_code, detail)
    if exhausted:
        status = STATUS_INSTALL_FAILED
        message = (
            f"Falha na instalacao de {version} apos {attempts} tentativas: {reason}. "
            f"Nova tentativa automatica em {delay // 3600} h ou use Verificar agora."
        )
    else:
        status = STATUS_RETRYING
        message = (
            f"Falha na tentativa {attempts} de {TOTAL_INSTALL_ATTEMPTS} ao instalar {version}: {reason}. "
            f"Nova tentativa ({attempts} de {MAX_INSTALL_RETRIES}) em {delay} segundos."
        )
    installed = str(state.get("installed_version", "0.0.0"))
    state["last_result"] = status
    state["last_error"] = message[:1000]
    state["last_check"] = time.strftime("%Y-%m-%dT%H:%M:%S%z")
    atomic_json(STATE_PATH, state)
    logger.error("%s\n%s", message, install_log)
    api.report(status, installed, version, message, install_log=install_log)
    return 0 if exhausted else 2


def read_recovery_note() -> str | None:
    """Note left by the watchdog after it repaired this computer."""
    if not RECOVERY_MARKER_PATH.is_file():
        return None
    try:
        data = load_json(RECOVERY_MARKER_PATH)
    except UpdaterError:
        RECOVERY_MARKER_PATH.unlink(missing_ok=True)
        return None
    note = f"{data.get('at', '')} {data.get('note', '')}".strip()
    return note[:255] or None


def cancel_running_installation(state: dict[str, Any], logger: logging.Logger) -> bool:
    """Kill any running unified installer and forget the pending installation and failures."""
    setup_pids = running_setup_processes()
    for pid in setup_pids:
        kill_process_tree(pid)
    had_pending = bool(state.get("pending_version"))
    clear_pending_install(state)
    clear_install_failures(state)
    if setup_pids or had_pending:
        logger.warning("Instalacao em andamento cancelada pelo dashboard (PIDs %s).", setup_pids)
    return bool(setup_pids or had_pending)


def check_once(
    logger: logging.Logger,
    manual: bool = False,
    stop_requested: Callable[[], bool] = lambda: False,
    cancel_requested: Callable[[], bool] = lambda: False,
    command: str | None = None,
    command_seq: int | None = None,
) -> int:
    try:
        config = validate_config(load_json(CONFIG_PATH))
    except (UpdaterError, ValueError, TypeError) as exc:
        logger.error("Configuracao do servico invalida; nova tentativa em 5 minutos: %s", exc)
        return RESULT_RETRY
    state = get_state()
    installed = str(state.get("installed_version", "0.0.0"))
    if not VERSION_RE.fullmatch(installed):
        # A damaged state file must not stop the service: reinstalling the
        # published package rewrites installed_version through --configure.
        logger.warning("installed_version invalida no estado local (%r); considerando 0.0.0.", installed)
        installed = "0.0.0"
    api = ApiClient(config)
    api.command_seq = command_seq
    api.recovery_note = read_recovery_note()
    # "Verificar agora" and "Reinstalar" abandon whatever was in progress and start over.
    restart_requested = command in (COMMAND_CHECK, COMMAND_REINSTALL)
    try:
        cancelled_note = ""
        if restart_requested:
            if cancel_running_installation(state, logger):
                cancelled_note = " A instalacao que estava em andamento foi cancelada."
            atomic_json(STATE_PATH, state)
        elif manual and state.get("failed_attempts"):
            clear_install_failures(state)
            atomic_json(STATE_PATH, state)
            logger.info("Verificacao manual: contador de falhas de instalacao zerado.")

        manual_setups = interactive_setup_processes()
        if manual_setups:
            # Someone is installing by hand on this computer. That installer
            # restarts this service before it finishes (Guardian and Workspace
            # come last); starting an automatic installation now would kill it.
            api.report(
                "checking", installed,
                message="Instalacao manual em andamento neste computador; a verificacao espera ela terminar.",
            )
            logger.info("Instalador manual em execucao (PIDs %s); verificacao adiada.", manual_setups)
            return RESULT_RETRY

        pending_version = str(state.get("pending_version", ""))
        if pending_version:
            # A pending installation survives only when the service restarted
            # before the installer finished: an installer that stopped the
            # service, a reboot, or a crash. --configure clears it on success.
            pending_started_at = float(state.get("pending_started_at", 0) or 0)
            if pending_version == installed:
                clear_pending_install(state)
                clear_install_failures(state)
                atomic_json(STATE_PATH, state)
            else:
                setup_pids = running_setup_processes()
                if setup_pids and time.time() - pending_started_at < INSTALL_SUPERVISION_SECONDS:
                    api.report(
                        "installing", installed, pending_version,
                        f"Instalacao de {pending_version} em andamento; aguardando o instalador terminar.",
                    )
                    logger.info("Instalador de %s ainda em execucao (PIDs %s).", pending_version, setup_pids)
                    return RESULT_RETRY
                for pid in setup_pids:
                    kill_process_tree(pid)
                if setup_pids:
                    return report_install_failure(api, state, logger, "timeout")
                result = read_install_result(pending_version, str(state.get("pending_sha256", "")))
                if result is None:
                    return report_install_failure(api, state, logger, "missing")
                outcome, exit_code, detail = runner_outcome(result, None)
                if outcome == "exited" and exit_code == 0:
                    outcome = "incomplete"
                installer_log = Path(str(result.get("installer_log", ""))) if result.get("installer_log") else None
                return report_install_failure(api, state, logger, outcome, exit_code, installer_log, detail)

        start_message = {
            COMMAND_CHECK: "Verificacao reiniciada pelo dashboard.",
            COMMAND_REINSTALL: "Reinstalacao solicitada pelo dashboard.",
        }.get(command or "", "Consultando a versao publicada.")
        api.report("checking", installed, message=start_message + cancelled_note)
        try:
            release = api.latest()
        except NoReleaseError:
            state["last_check"] = time.strftime("%Y-%m-%dT%H:%M:%S%z")
            state["last_result"] = "waiting_release"
            state["last_available_version"] = ""
            state["last_error"] = ""
            state["check_interval_seconds"] = int(config["check_interval_seconds"])
            atomic_json(STATE_PATH, state)
            api.report(
                "waiting_release", installed,
                message="Computador registrado; aguardando a primeira versao publicada.",
            )
            logger.info("Nenhuma versao publicada; nova consulta no intervalo configurado.")
            return RESULT_OK
        available = str(release["version"])
        interval = max(300, min(86400, int(release.get("check_interval_seconds", config["check_interval_seconds"]))))
        state["last_check"] = time.strftime("%Y-%m-%dT%H:%M:%S%z")
        state["last_available_version"] = available
        state["check_interval_seconds"] = interval
        action = decide_action(installed, available, bool(release["allow_downgrade"]))
        reinstall = command == COMMAND_REINSTALL and action == ACTION_CURRENT
        if reinstall:
            # Repair: install the same published package again.
            action = ACTION_UPGRADE
        if action in (ACTION_CURRENT, ACTION_BLOCKED_DOWNGRADE):
            status = "current"
            if action == ACTION_CURRENT:
                clear_install_failures(state)
                cleanup_downloads()
                if state.get("last_result") == "installed":
                    # First contact after --configure: tell the dashboard the
                    # silent installation finished instead of a generic state.
                    status = "updated"
                    message = f"Versao {installed} instalada com sucesso."
                else:
                    message = "A maquina ja esta na versao publicada."
            else:
                message = (
                    f"Versao instalada {installed} e superior a publicada {available}; "
                    "downgrade nao autorizado no dashboard."
                )
                if command == COMMAND_REINSTALL:
                    message = "Reinstalacao nao aplicada: " + message
            state["last_result"] = "current"
            state["last_error"] = ""
            atomic_json(STATE_PATH, state)
            api.report(status, installed, available, message)
            logger.info("Versao atual %s; publicada %s (%s). Nenhuma acao necessaria.", installed, available, action)
            return RESULT_OK

        blocked = install_block_reason(state, release, time.time())
        if blocked is not None:
            status, message = blocked
            state["last_result"] = status
            state["last_error"] = message
            atomic_json(STATE_PATH, state)
            api.report(status, installed, available, message)
            logger.warning(message)
            return RESULT_OK if status == STATUS_INSTALL_FAILED else RESULT_RETRY

        if cancel_requested():
            raise OperationCancelled("Verificacao cancelada pelo dashboard.")
        is_rollback = action == ACTION_DOWNGRADE
        attempt = attempt_number(state, available, release["sha256"])
        attempt_label = f"tentativa {attempt} de {TOTAL_INSTALL_ATTEMPTS}"
        if reinstall:
            download_message = f"Reinstalacao: baixando a versao {available} ({attempt_label})."
            install_message = f"Reinstalacao da versao {available} iniciada ({attempt_label})."
        elif is_rollback:
            download_message = f"Rollback: baixando a versao {available} para substituir a {installed} ({attempt_label})."
            install_message = f"Rollback: voltando de {installed} para {available}; instalacao silenciosa iniciada ({attempt_label})."
        else:
            download_message = f"Baixando e validando o instalador ({attempt_label})."
            install_message = f"Instalacao silenciosa iniciada ({attempt_label})."
        DOWNLOAD_DIR.mkdir(parents=True, exist_ok=True)
        destination = DOWNLOAD_DIR / f"Ativa-Unified-Agent-Setup-{available}.exe"
        cleanup_downloads(keep=destination)
        api.report("downloading", installed, available, download_message)
        last_queue_report = [0.0]

        def report_queued(waited: int, wait: int) -> None:
            # Mostra "Na fila" no painel: ao entrar e a cada 5 minutos.
            now = time.monotonic()
            if last_queue_report[0] and now - last_queue_report[0] < DOWNLOAD_QUEUE_REPORT_SECONDS:
                return
            last_queue_report[0] = now
            try:
                api.report(
                    STATUS_QUEUED, installed, available,
                    f"Na fila para baixar (muitos computadores baixando agora); "
                    f"tentando de novo sozinho a cada poucos segundos ({waited // 60} min na fila).",
                )
            except Exception as exc:  # o painel e so informativo: a fila continua
                logger.warning("Nao foi possivel avisar o painel da fila: %s", exc)

        download_with_retries(
            api, release, destination, logger, cancel_requested,
            on_queued=report_queued, stop_requested=stop_requested,
        )
        if cancel_requested():
            raise OperationCancelled("Verificacao cancelada pelo dashboard.")
        state["last_result"] = "installing"
        state["pending_version"] = available
        state["pending_sha256"] = release["sha256"]
        state["pending_action"] = action
        state["pending_started_at"] = time.time()
        state["last_error"] = ""
        atomic_json(STATE_PATH, state)
        api.report("installing", installed, available, install_message)
        process, installer_log = launch_installer(destination, logger, available, release["sha256"])
        outcome, exit_code = supervise_installer(
            process, stop_requested, timeout_seconds=INSTALL_SUPERVISION_SECONDS, cancel_requested=cancel_requested,
        )
        if outcome == "stopping":
            # Expected: the install runner stops the service before running the
            # setup; the service started at the end reports the result.
            logger.info("Executor da instalacao parando o servico para instalar %s.", available)
            return RESULT_SERVICE_STOPPING
        if outcome == "cancelled":
            kill_process_tree(process.pid)
            for pid in running_setup_processes():
                kill_process_tree(pid)
            refreshed = get_state()
            clear_pending_install(refreshed)
            atomic_json(STATE_PATH, refreshed)
            logger.warning("Instalacao de %s cancelada pelo dashboard; recomecando a verificacao.", available)
            return RESULT_RESTART_NOW

        # The runner finished without stopping the service (e.g. it failed early).
        detail = ""
        if outcome == "exited":
            outcome, exit_code, detail = runner_outcome(read_install_result(available, release["sha256"]), exit_code)
        # Re-read the state: --configure rewrites it when the package is installed.
        refreshed = get_state()
        if refreshed.get("installed_version") == available and outcome == "exited" and exit_code == 0:
            refreshed["last_result"] = "current"
            atomic_json(STATE_PATH, refreshed)
            api.report("updated", available, available, f"Versao {available} instalada com sucesso.")
            logger.info("Instalacao de %s concluida.", available)
            return RESULT_OK
        if outcome == "timeout":
            kill_process_tree(process.pid)
            for pid in running_setup_processes():
                kill_process_tree(pid)
        elif outcome == "exited" and exit_code == 0:
            outcome = "incomplete"
        for key in ("pending_version", "pending_sha256", "pending_action", "pending_started_at",
                    "failed_version", "failed_sha256", "failed_attempts"):
            if key in state:
                refreshed[key] = state[key]
        return report_install_failure(api, refreshed, logger, outcome, exit_code, installer_log, detail)
    except OperationCancelled:
        logger.info("Verificacao cancelada pelo dashboard; recomecando.")
        return RESULT_RESTART_NOW
    except Exception as exc:
        # Re-read before writing: the installer may have rewritten the state
        # (--configure) while this check was running.
        current_state = get_state()
        current_state["last_result"] = "error"
        current_state["last_error"] = str(exc)[:1000]
        current_state["last_check"] = time.strftime("%Y-%m-%dT%H:%M:%S%z")
        atomic_json(STATE_PATH, current_state)
        try:
            api.report(
                "error", str(current_state.get("installed_version", installed)),
                str(state.get("last_available_version", "")), str(exc),
            )
        except Exception:
            logger.exception("Tambem falhou o envio do status de erro.")
        logger.exception("Falha ao verificar ou instalar atualizacao.")
        return RESULT_RETRY


def configure_service(config_source: Path, installed_version: str) -> int:
    version_tuple(installed_version)
    config = validate_config(load_json(config_source))
    PRODUCT_DIR.mkdir(parents=True, exist_ok=True)
    DOWNLOAD_DIR.mkdir(parents=True, exist_ok=True)
    LOG_DIR.mkdir(parents=True, exist_ok=True)
    if os.name == "nt":
        # A previous implementation applied /inheritance:r recursively. On
        # regular files this could remove every inherited ACE while the
        # inheritable (OI)(CI) grants only remained on the parent directory,
        # leaving the service executable with an empty ACL. Reset children
        # first, then protect only the root; children inherit SYSTEM/Admin.
        # A file icacls cannot process (e.g. locked by antivirus) must not abort
        # the whole installation: the result is logged for diagnostics instead.
        acl_log = []
        for arguments in (
            [str(PRODUCT_DIR), "/reset", "/T", "/C"],
            [str(PRODUCT_DIR), "/inheritance:r", "/grant:r", "*S-1-5-18:(OI)(CI)F", "*S-1-5-32-544:(OI)(CI)F"],
        ):
            completed = subprocess.run(
                ["icacls.exe", *arguments],
                capture_output=True,
                text=True,
                errors="replace",
                creationflags=getattr(subprocess, "CREATE_NO_WINDOW", 0),
            )
            acl_log.append(f"icacls {' '.join(arguments)} -> {completed.returncode}\n{completed.stdout}{completed.stderr}")
        try:
            (LOG_DIR / "configure.log").write_text(
                time.strftime("%Y-%m-%d %H:%M:%S") + "\n" + "\n".join(acl_log), encoding="utf-8"
            )
        except OSError:
            pass
    # Reinstalacao por cima com a mesma configuracao: nada a gravar.
    try:
        unchanged = load_json(CONFIG_PATH) == config
    except Exception:  # noqa: BLE001 - arquivo ausente ou corrompido: grava
        unchanged = False
    if not unchanged:
        atomic_json_retry(CONFIG_PATH, config)
    previous = get_state()
    previous.update({
        "installed_version": installed_version,
        "installed_at": time.strftime("%Y-%m-%dT%H:%M:%S%z"),
        "last_result": "installed",
        "last_error": "",
    })
    clear_pending_install(previous)
    clear_install_failures(previous)
    atomic_json_retry(STATE_PATH, previous)
    return 0


def file_sha256(path: Path) -> str:
    digest = hashlib.sha256()
    with path.open("rb") as stream:
        for block in iter(lambda: stream.read(1024 * 1024), b""):
            digest.update(block)
    return digest.hexdigest()


def write_heartbeat() -> None:
    """Proof of life read by the watchdog."""
    try:
        atomic_json(HEARTBEAT_PATH, {
            "at": time.time(),
            # PyInstaller onefile: the service PID known by Windows is the
            # bootloader, i.e. the parent of this Python process.
            "pids": [os.getpid(), os.getppid()],
            "version": UPDATER_VERSION,
        })
    except OSError:
        pass


def heartbeat_age(now: float) -> float | None:
    """Seconds since the last heartbeat, whichever process wrote it.

    Services older than 1.5.0 write no heartbeat at all, so a missing or unreadable
    file still returns None and the watchdog leaves them alone.

    A file written by a *different* PID used to return None as well, which left the
    worst failure invisible: a service that Windows reports as RUNNING but that wedged
    before reaching its first write still carries the previous PID in the file, so the
    watchdog saw "running, heartbeat unknown" and never repaired it. The age is real
    either way -- a fresh file means something wrote recently and no restart follows,
    a stale one means nothing has written for WATCHDOG_HEARTBEAT_LIMIT_SECONDS -- so
    the PID is no longer used to suppress it.
    """
    try:
        heartbeat = load_json(HEARTBEAT_PATH)
        value = float(heartbeat.get("at", 0) or 0)
    except (UpdaterError, TypeError, ValueError):
        return None
    return now - value if value > 0 else None


def running_executable() -> Path | None:
    return Path(sys.executable) if getattr(sys, "frozen", False) else None


def promote_known_good(logger: logging.Logger) -> bool:
    """Keep a copy of a service executable that reached the API, used by the watchdog."""
    source = running_executable()
    if os.name != "nt" or source is None or not source.is_file():
        return True
    try:
        WATCHDOG_DIR.mkdir(parents=True, exist_ok=True)
        if WATCHDOG_EXE.is_file() and file_sha256(WATCHDOG_EXE) == file_sha256(source):
            return True
        staged = WATCHDOG_EXE.with_name(WATCHDOG_EXE.name + ".new")
        shutil.copy2(source, staged)
        os.replace(staged, WATCHDOG_EXE)
        logger.info("Copia de seguranca do servico %s disponivel para o vigia.", UPDATER_VERSION)
        return True
    except OSError as exc:
        # The watchdog may be running from that copy; try again on the next check.
        logger.warning("Nao foi possivel atualizar a copia de seguranca do vigia: %s", exc)
        return False


def ensure_defender_exclusions(logger: logging.Logger) -> None:
    """Keep this product's folder out of Windows Defender's scans.

    Defender flags the service by behaviour, not signature: installing a service,
    creating a scheduled task and replacing its own executable is what a dropper
    does, and the PyInstaller binaries carry no signature. It has quarantined
    AtivaUnifiedUpdater.exe on production machines, taking the watchdog with it
    (same folder), which leaves the computer with no updater and no repair.

    Runs as SYSTEM on every service start. Add-MpPreference de-duplicates, so
    repeating it is harmless. Never raises: a machine with another antivirus, with
    Defender off, or with Tamper Protection refusing the change must still start.
    """
    if os.name != "nt":
        return
    command = (
        f"try {{ Add-MpPreference -ExclusionPath '{PROGRAM_DATA}\\AtivaLocacao' -ErrorAction Stop; "
        f"Add-MpPreference -ExclusionProcess '{SERVICE_EXE.name}','AtivaWallpaperClient.exe' -ErrorAction Stop; "
        f"exit 0 }} catch {{ exit 1 }}"
    )
    try:
        completed = subprocess.run(
            ["powershell.exe", "-NoProfile", "-NonInteractive", "-ExecutionPolicy", "Bypass", "-Command", command],
            capture_output=True, timeout=120, creationflags=getattr(subprocess, "CREATE_NO_WINDOW", 0),
        )
    except (OSError, subprocess.SubprocessError) as exc:
        logger.warning("Nao foi possivel registrar exclusoes no Defender: %s", exc)
        return
    if completed.returncode == 0:
        logger.info("Exclusoes do Windows Defender registradas.")
    else:
        # Most likely Tamper Protection, which refuses exclusion changes on managed
        # devices. Then the exclusion has to come from Intune or GPO instead.
        logger.warning(
            "Defender recusou as exclusoes (codigo %s). Se a Protecao contra Violacao estiver ativa, "
            "registre a exclusao por Intune ou GPO.", completed.returncode
        )


def ensure_watchdog_task(logger: logging.Logger) -> None:
    """Recreate the watchdog scheduled task if someone removed it."""
    if os.name != "nt":
        return
    flags = getattr(subprocess, "CREATE_NO_WINDOW", 0)
    try:
        query = subprocess.run(
            ["schtasks.exe", "/Query", "/TN", WATCHDOG_TASK_NAME], capture_output=True, timeout=60, creationflags=flags
        )
        if query.returncode == 0:
            return
        if not WATCHDOG_EXE.is_file():
            promote_known_good(logger)
        if not WATCHDOG_EXE.is_file():
            return
        created = subprocess.run(
            [
                "schtasks.exe", "/Create", "/F", "/TN", WATCHDOG_TASK_NAME, "/RU", "SYSTEM", "/RL", "HIGHEST",
                "/SC", "MINUTE", "/MO", str(WATCHDOG_INTERVAL_MINUTES), "/TR", f'"{WATCHDOG_EXE}" --watchdog',
            ],
            capture_output=True, timeout=60, creationflags=flags,
        )
        logger.info("Tarefa do vigia recriada (codigo %s).", created.returncode)
    except (OSError, subprocess.SubprocessError) as exc:
        logger.warning("Nao foi possivel verificar a tarefa do vigia: %s", exc)


def schedule_service_restart(logger: logging.Logger) -> None:
    """Start the service again a few seconds after this process stops it."""
    flags = getattr(subprocess, "DETACHED_PROCESS", 0) | getattr(subprocess, "CREATE_NEW_PROCESS_GROUP", 0)
    subprocess.Popen(
        f'cmd.exe /c "ping -n 9 127.0.0.1 >nul & sc.exe start {SERVICE_NAME}"',
        close_fds=True,
        creationflags=flags,
    )
    logger.warning("Reinicio do servico solicitado pelo dashboard.")


WALLPAPER_ERROR_RE = re.compile(r"^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}(?:,\d{3})? (?:ERROR|CRITICAL)\b")


def wallpaper_error_lines(paths: list[Path], max_lines: int = 80, max_bytes: int = 1024 * 1024) -> list[str]:
    """ERROR lines of every user's Wallpaper Client log, oldest first (without tracebacks)."""
    found: list[tuple[str, str]] = []
    for path in paths:
        for line in read_log_tail(path, 100000, max_bytes=max_bytes):
            if WALLPAPER_ERROR_RE.match(line):
                found.append((line[:19], f"{line}  [{path.name}]"))
    found.sort(key=lambda item: item[0])
    return [text for _, text in found[-max_lines:]]


def collect_diagnostics() -> str:
    """Logs and state sent to the dashboard on request ("Enviar logs"). No secrets."""
    now = time.time()
    state = get_state()
    try:
        service = query_service()
    except OSError as exc:
        service = f"erro: {exc}"
    try:
        free_bytes = shutil.disk_usage(PROGRAM_DATA).free
    except OSError:
        free_bytes = -1
    age = heartbeat_age(now)
    lines = [
        f"Ativa Unified Updater {UPDATER_VERSION} - diagnostico",
        f"Data: {time.strftime('%Y-%m-%d %H:%M:%S')}",
        f"Computador: {socket.gethostname()}",
        f"Servico (estado, PID): {service}",
        f"Heartbeat: {'ha ' + str(int(age)) + ' s' if age is not None else 'nenhum'}",
        f"Instaladores em execucao (PIDs): {running_setup_processes()}",
        f"Espaco livre em ProgramData: {free_bytes // (1024 * 1024) if free_bytes >= 0 else '?'} MB",
        f"Copia do vigia: {'presente' if WATCHDOG_EXE.is_file() else 'ausente'}",
        "Estado local: " + json.dumps(state, ensure_ascii=False, sort_keys=True),
    ]
    sections = [
        ("Servico (service.log)", LOG_DIR / "service.log", 200),
        ("Vigia (watchdog.log)", LOG_DIR / "watchdog.log", 60),
        (f"Executor da instalacao ({RUNNER_LOG_NAME})", LOG_DIR / RUNNER_LOG_NAME, 60),
        ("Resultado da ultima instalacao", INSTALL_RESULT_PATH, 20),
        ("Ultima falha de instalacao", INSTALL_FAILURE_LOG_PATH, 80),
        ("Configuracao (configure.log)", LOG_DIR / "configure.log", 30),
    ]
    # Keep the newest execution at the end so it survives the diagnostics
    # tail limit even when the computer has a long installation history.
    for installer_log in reversed(newest_files(LOG_DIR, "installer-*.log")):
        sections.append((f"Instalador ({installer_log.name})", installer_log, 80))
    wallpaper_log = newest_file(WALLPAPER_LOG_DIR, "client-*.log")
    if wallpaper_log:
        sections.append((f"Wallpaper Client ({wallpaper_log.name})", wallpaper_log, 120))
    for title, path, max_lines in sections:
        if path.is_file():
            lines.append("")
            lines.append(f"== {title} ==")
            lines.extend(read_log_tail(path, max_lines))
    # Last on purpose: the diagnostics limit keeps the end of the text. Communication
    # errors (e.g. HTTP 404 while the plugin was being updated) never reach the server,
    # so the Ativa Wallpaper dashboard reads them from here.
    wallpaper_errors = wallpaper_error_lines(newest_files(WALLPAPER_LOG_DIR, "client-*.log"))
    if wallpaper_log or wallpaper_errors:
        lines.append("")
        lines.append("== Wallpaper Client: erros recentes ==")
        lines.extend(wallpaper_errors or ["(nenhum erro registrado nos logs recentes do Wallpaper Client)"])
    text = "\n".join(lines)
    if len(text) > DIAGNOSTICS_MAX_CHARS:
        header = "\n".join(lines[:9])
        text = header + "\n...\n" + text[-(DIAGNOSTICS_MAX_CHARS - len(header) - 5):]
    return text


# --- Watchdog -------------------------------------------------------------

SC_MANAGER_CONNECT = 0x0001
SERVICE_QUERY_STATUS_ACCESS = 0x0004
SC_STATUS_PROCESS_INFO = 0
ERROR_SERVICE_DOES_NOT_EXIST = 1060
SERVICE_STATE_STOPPED = 1
SERVICE_STATE_START_PENDING = 2
SERVICE_STATE_STOP_PENDING = 3
SERVICE_STATE_RUNNING = 4


class SERVICE_STATUS_PROCESS(ctypes.Structure):
    _fields_ = [
        ("dwServiceType", wintypes.DWORD),
        ("dwCurrentState", wintypes.DWORD),
        ("dwControlsAccepted", wintypes.DWORD),
        ("dwWin32ExitCode", wintypes.DWORD),
        ("dwServiceSpecificExitCode", wintypes.DWORD),
        ("dwCheckPoint", wintypes.DWORD),
        ("dwWaitHint", wintypes.DWORD),
        ("dwProcessId", wintypes.DWORD),
        ("dwServiceFlags", wintypes.DWORD),
    ]


def query_service(name: str = SERVICE_NAME) -> tuple[int, int] | None:
    """(state, pid) of a Windows service, or None when it is not installed."""
    if os.name != "nt":
        return None
    advapi32 = ctypes.WinDLL("advapi32", use_last_error=True)
    advapi32.OpenSCManagerW.argtypes = [wintypes.LPCWSTR, wintypes.LPCWSTR, wintypes.DWORD]
    advapi32.OpenSCManagerW.restype = wintypes.HANDLE
    advapi32.OpenServiceW.argtypes = [wintypes.HANDLE, wintypes.LPCWSTR, wintypes.DWORD]
    advapi32.OpenServiceW.restype = wintypes.HANDLE
    advapi32.QueryServiceStatusEx.argtypes = [
        wintypes.HANDLE, ctypes.c_int, ctypes.c_void_p, wintypes.DWORD, ctypes.POINTER(wintypes.DWORD),
    ]
    advapi32.QueryServiceStatusEx.restype = wintypes.BOOL
    advapi32.CloseServiceHandle.argtypes = [wintypes.HANDLE]
    manager = advapi32.OpenSCManagerW(None, None, SC_MANAGER_CONNECT)
    if not manager:
        raise ctypes.WinError(ctypes.get_last_error())
    try:
        service = advapi32.OpenServiceW(manager, name, SERVICE_QUERY_STATUS_ACCESS)
        if not service:
            error = ctypes.get_last_error()
            if error == ERROR_SERVICE_DOES_NOT_EXIST:
                return None
            raise ctypes.WinError(error)
        try:
            status = SERVICE_STATUS_PROCESS()
            needed = wintypes.DWORD()
            if not advapi32.QueryServiceStatusEx(
                service, SC_STATUS_PROCESS_INFO, ctypes.byref(status), ctypes.sizeof(status), ctypes.byref(needed)
            ):
                raise ctypes.WinError(ctypes.get_last_error())
            return int(status.dwCurrentState), int(status.dwProcessId)
        finally:
            advapi32.CloseServiceHandle(service)
    finally:
        advapi32.CloseServiceHandle(manager)


def plan_watchdog(
    service: tuple[int, int] | None,
    setup_running: bool,
    install_age: float | None,
    heartbeat_seconds: float | None,
    exe_healthy: Callable[[], bool],
) -> list[str]:
    """Repair actions for the current situation, in execution order.

    install_age is how long an installer has been running (from the pending
    installation or from when the watchdog first saw it).
    """
    actions: list[str] = []
    if setup_running:
        if install_age is None or install_age <= WATCHDOG_INSTALL_LIMIT_SECONDS:
            return []  # A legitimate installation may have stopped the service.
        actions.append("kill_setup")
    if service is not None:
        if service[0] == SERVICE_STATE_RUNNING:
            if heartbeat_seconds is not None and heartbeat_seconds > WATCHDOG_HEARTBEAT_LIMIT_SECONDS:
                actions.append("restart_service")
            return actions
        if service[0] == SERVICE_STATE_START_PENDING:
            return actions
    if not exe_healthy():
        actions.append("restore_exe")
    if service is None:
        actions.append("create_service")
    if service is not None and service[0] == SERVICE_STATE_STOP_PENDING:
        actions.append("restart_service")
    else:
        actions.append("start_service")
    return actions


def setup_running_age(setup_running: bool, state: dict[str, Any], now: float) -> float | None:
    """How long the installer has been running, remembering when the watchdog first saw it."""
    watchdog_state_path = PRODUCT_DIR / "watchdog-state.json"
    try:
        watchdog_state = load_json(watchdog_state_path) if watchdog_state_path.is_file() else {}
    except UpdaterError:
        watchdog_state = {}
    if not setup_running:
        if watchdog_state.pop("setup_first_seen", None) is not None:
            atomic_json(watchdog_state_path, watchdog_state)
        return None
    started_at = float(state.get("pending_started_at", 0) or 0) if state.get("pending_version") else 0.0
    first_seen = float(watchdog_state.get("setup_first_seen", 0) or 0)
    if not first_seen:
        first_seen = now
        watchdog_state["setup_first_seen"] = now
        atomic_json(watchdog_state_path, watchdog_state)
    # The youngest estimate wins: a stale pending installation must not get a
    # freshly started (e.g. manual) installer killed.
    return min(now - first_seen, now - started_at) if started_at else now - first_seen


def service_exe_healthy() -> bool:
    """The service executable exists and starts ("--version" works in every service version)."""
    if not SERVICE_EXE.is_file():
        return False
    try:
        completed = subprocess.run(
            [str(SERVICE_EXE), "--version"],
            capture_output=True, timeout=120, creationflags=getattr(subprocess, "CREATE_NO_WINDOW", 0),
        )
        return completed.returncode == 0
    except (OSError, subprocess.SubprocessError):
        return False


def run_sc(*arguments: str, timeout: int = 60) -> int:
    try:
        return subprocess.run(
            ["sc.exe", *arguments], capture_output=True, timeout=timeout,
            creationflags=getattr(subprocess, "CREATE_NO_WINDOW", 0),
        ).returncode
    except (OSError, subprocess.SubprocessError):
        return -1


def wait_service_state(
    expected: int,
    timeout_seconds: float,
    sleep: Callable[[float], None] = time.sleep,
    service_name: str = SERVICE_NAME,
) -> bool:
    deadline = time.monotonic() + timeout_seconds
    while time.monotonic() < deadline:
        current = query_service(service_name)
        if current is not None and current[0] == expected:
            return True
        sleep(2)
    return False


def restore_service_executable(logger: logging.Logger) -> bool:
    source = running_executable() or WATCHDOG_EXE
    if not source.is_file() or source.resolve() == SERVICE_EXE.resolve():
        logger.error("Copia de seguranca do servico indisponivel para restauracao.")
        return False
    try:
        staged = SERVICE_EXE.with_name(SERVICE_EXE.name + ".restore")
        shutil.copy2(source, staged)
        os.replace(staged, SERVICE_EXE)
        logger.warning("Executavel do servico restaurado a partir da copia do vigia.")
        return True
    except OSError as exc:
        logger.error("Falha ao restaurar o executavel do servico: %s", exc)
        return False


def guardian_maintenance_active() -> bool:
    path = PRODUCT_DIR.parent / "Guardian" / "maintenance.json"
    try:
        until = float(load_json(path).get("until", 0))
        now = time.time()
        return now < until <= now + 905
    except (OSError, ValueError, TypeError, UpdaterError):
        return False


def run_watchdog(logger: logging.Logger) -> int:
    """Keep the updater service alive and repair it after a broken installation."""
    if os.name != "nt":
        return 0
    if guardian_maintenance_active():
        logger.info("Vigia aguardando o fim da manutencao autorizada pelo Guardian.")
        return 0
    kernel32 = ctypes.WinDLL("kernel32", use_last_error=True)
    kernel32.CreateMutexW.restype = wintypes.HANDLE
    mutex = kernel32.CreateMutexW(None, False, WATCHDOG_MUTEX_NAME)
    if not mutex or ctypes.get_last_error() == 183:
        return 0
    try:
        now = time.time()
        state = get_state()
        # Only automatic installers may be killed; a manual one still counts as
        # "installation in progress" (it stops the services on purpose).
        setup_pids = running_setup_processes()
        setup_running = bool(setup_pids) or bool(interactive_setup_processes())
        service = query_service()
        actions = plan_watchdog(
            service,
            setup_running,
            setup_running_age(setup_running, state, now),
            heartbeat_age(now),
            service_exe_healthy,
        )
        if not actions:
            return 0
        logger.warning("Vigia: servico=%s instaladores=%s acoes=%s", service, setup_pids, actions)
        notes: list[str] = []
        for action in actions:
            if action == "kill_setup":
                for pid in setup_pids:
                    kill_process_tree(pid)
                notes.append("instalador travado encerrado")
            elif action == "restore_exe":
                run_sc("stop", SERVICE_NAME)
                wait_service_state(SERVICE_STATE_STOPPED, 30)
                if restore_service_executable(logger):
                    notes.append("executavel do servico restaurado")
            elif action == "create_service":
                code = subprocess.run(
                    f'sc.exe create {SERVICE_NAME} binPath= "{SERVICE_EXE} --service" start= auto '
                    f'DisplayName= "{SERVICE_DISPLAY_NAME}"',
                    capture_output=True, timeout=60, creationflags=getattr(subprocess, "CREATE_NO_WINDOW", 0),
                ).returncode
                run_sc("failure", SERVICE_NAME, "reset=", "86400", "actions=", "restart/60000/restart/60000/restart/60000")
                notes.append(f"servico recriado (codigo {code})")
            elif action == "restart_service":
                run_sc("stop", SERVICE_NAME)
                if not wait_service_state(SERVICE_STATE_STOPPED, 30):
                    current = query_service()
                    if current is not None and current[1]:
                        kill_process_tree(current[1])
                    wait_service_state(SERVICE_STATE_STOPPED, 15)
                run_sc("start", SERVICE_NAME)
                started = wait_service_state(SERVICE_STATE_RUNNING, 30)
                notes.append("servico sem resposta reiniciado" + ("" if started else " (nao iniciou)"))
            elif action == "start_service":
                run_sc("start", SERVICE_NAME)
                if wait_service_state(SERVICE_STATE_RUNNING, 30):
                    notes.append("servico parado foi iniciado")
                elif "restore_exe" not in actions and restore_service_executable(logger):
                    run_sc("start", SERVICE_NAME)
                    started = wait_service_state(SERVICE_STATE_RUNNING, 30)
                    notes.append("servico nao iniciava; executavel restaurado" + ("" if started else " (ainda sem iniciar)"))
                else:
                    notes.append("servico nao conseguiu iniciar")
        if notes:
            note = "Vigia: " + "; ".join(notes)
            logger.warning(note)
            atomic_json(RECOVERY_MARKER_PATH, {"at": time.strftime("%Y-%m-%d %H:%M"), "note": note})
        return 0
    finally:
        kernel32.CloseHandle(mutex)


# --- Ativa Remote: RustDesk managed by this service -------------------------------------------
REMOTE_POLL_SECONDS = 10
REMOTE_UNAVAILABLE_SECONDS = 300
REMOTE_ID_REFRESH_SECONDS = 600
REMOTE_ID_RETRY_SECONDS = 30
REMOTE_INSTALL_RETRY_SECONDS = 1800
REMOTE_INSTALL_TIMEOUT_SECONDS = 300
REMOTE_CONSENT_TIMEOUT_SECONDS = 60
REMOTE_PASSWORD_LENGTH = 12
REMOTE_PASSWORD_ALPHABET = "ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnpqrstuvwxyz23456789"
REMOTE_ACTION_OPEN = "open"
REMOTE_ACTION_CLOSE = "close"
REMOTE_API_SUFFIX = "/plugins/ativaremote/api/v1"
RUSTDESK_SERVICE_NAME = "RustDesk"
RUSTDESK_BUNDLED_EXE = PRODUCT_DIR / "rustdesk.exe"
# Versao do rustdesk.exe que vai no pacote (build-unified-installer.ps1). Um
# RustDesk mais antigo no computador e atualizado sozinho, fora de sessao.
RUSTDESK_BUNDLED_VERSION = "1.5.0"
# Servidor RustDesk proprio (Ativa Remote > Configuracoes). Sem servidor
# configurado, volta ao publico (opcoes vazias).
RUSTDESK_RENDEZVOUS_OPTION = "custom-rendezvous-server"
RUSTDESK_KEY_OPTION = "key"
RUSTDESK_RELAY_OPTION = "relay-server"
RUSTDESK_API_OPTION = "api-server"
REMOTE_RENDEZVOUS_RECHECK_SECONDS = 600
# Sessao liberada: confere a cada 2 s se o usuario saiu/trocou de conta e
# regrava a senha da sessao nesses momentos (o RustDesk reinicia na troca).
REMOTE_GUARD_SECONDS = 2
REMOTE_GUARD_REAPPLY_DELAYS = (0, 5, 15, 30, 60)
REMOTE_GUARD_REFRESH_SECONDS = 60
# Padrao do RustDesk (senha ou o usuario clica em Aceitar). A versao 1.7.23
# deixou so senha e o usuario ficou sem o botao Aceitar: volta ao padrao.
RUSTDESK_PASSWORD_MODE = {"approve-mode": "", "verification-method": ""}
RENDEZVOUS_HOST_RE = re.compile(r"^[A-Za-z0-9.-]{1,253}(:\d{1,5})?$")
RENDEZVOUS_KEY_RE = re.compile(r"^[A-Za-z0-9+/]{43}=$")
# "rendezvous" ausente na resposta (GLPI antigo): nao mexe no servidor.
RENDEZVOUS_UNCHANGED = object()
RUSTDESK_INSTALLED_EXE = Path(os.environ.get("ProgramFiles", r"C:\Program Files")) / "RustDesk" / "rustdesk.exe"
RUSTDESK_ID_RE = re.compile(r"^[A-Za-z0-9_-]{6,32}$")
REMOTE_STATE_PATH = PRODUCT_DIR / "remote-state.json"
IDYES = 6
IDTIMEOUT = 32000


def remote_api_url(updater_api_url: str) -> str:
    """The Ativa Remote API lives on the same GLPI, next to the updater API."""
    base = updater_api_url.rstrip("/")
    suffix = "/plugins/ativaupdater/api/v1"
    if not base.endswith(suffix):
        raise UpdaterError("api_url nao aponta para a API do Ativa Updater.")
    return base[: -len(suffix)] + REMOTE_API_SUFFIX


def generate_session_password(length: int = REMOTE_PASSWORD_LENGTH) -> str:
    return "".join(secrets.choice(REMOTE_PASSWORD_ALPHABET) for _ in range(length))


def parse_rustdesk_id(output: str) -> str:
    """RustDesk prints the ID alone on a line; anything else means it is not ready."""
    for line in reversed(output.splitlines()):
        candidate = line.strip()
        if RUSTDESK_ID_RE.fullmatch(candidate):
            return candidate
    return ""


def run_rustdesk(executable: Path, *arguments: str, timeout: int = 30) -> str:
    """Run RustDesk and return its output.

    The output goes to a temporary file, not a pipe: --silent-install leaves the RustDesk
    service and tray running with the inherited handles, and on Windows subprocess waits
    for a pipe to close without any time limit, even after the timeout.
    """
    import tempfile

    with tempfile.TemporaryFile() as output:
        try:
            subprocess.run(
                [str(executable), *arguments],
                stdin=subprocess.DEVNULL, stdout=output, stderr=subprocess.STDOUT,
                timeout=timeout, creationflags=getattr(subprocess, "CREATE_NO_WINDOW", 0),
            )
        finally:
            output.seek(0)
            text = output.read(65536).decode("utf-8", errors="replace")
    return text


def rustdesk_installed_version() -> str:
    if os.name != "nt":
        return ""
    import winreg

    try:
        with winreg.OpenKey(
            winreg.HKEY_LOCAL_MACHINE,
            r"SOFTWARE\Microsoft\Windows\CurrentVersion\Uninstall\RustDesk",
            0,
            winreg.KEY_READ | winreg.KEY_WOW64_64KEY,
        ) as key:
            return str(winreg.QueryValueEx(key, "DisplayVersion")[0]).strip()[:32]
    except OSError:
        return ""


def active_user_session(sessions: list[tuple[int, int]], console_session: int | None) -> int | None:
    """The session that should see the consent prompt: the console user first, then RDP."""
    active = [session_id for session_id, state in sessions if session_id != 0 and state == WTS_ACTIVE]
    if console_session in active:
        return console_session
    return active[0] if active else None


def console_session_id() -> int | None:
    if os.name != "nt":
        return None
    kernel32 = ctypes.WinDLL("kernel32", use_last_error=True)
    kernel32.WTSGetActiveConsoleSessionId.restype = wintypes.DWORD
    value = int(kernel32.WTSGetActiveConsoleSessionId())
    return None if value == 0xFFFFFFFF else value


def ask_user_consent_box(session_id: int, requester: str, timeout_seconds: int = REMOTE_CONSENT_TIMEOUT_SECONDS) -> str:
    """Caixa Sim/Nao simples do Windows (reserva da janela propria). Returns accepted, rejected, timeout or error."""
    wtsapi32 = ctypes.WinDLL("wtsapi32", use_last_error=True)
    wtsapi32.WTSSendMessageW.argtypes = [
        wintypes.HANDLE, wintypes.DWORD, wintypes.LPWSTR, wintypes.DWORD, wintypes.LPWSTR, wintypes.DWORD,
        wintypes.DWORD, wintypes.DWORD, ctypes.POINTER(wintypes.DWORD), wintypes.BOOL,
    ]
    wtsapi32.WTSSendMessageW.restype = wintypes.BOOL
    who = f" ({requester})" if requester else ""
    title = "Suporte remoto - Ativa"
    message = (
        f"A equipe de TI da Ativa{who} solicita acesso remoto a este computador para prestar suporte.\n\n"
        "Voce autoriza o acesso?"
    )
    style = 0x04 | 0x20 | 0x10000 | 0x40000  # MB_YESNO | MB_ICONQUESTION | MB_SETFOREGROUND | MB_TOPMOST
    response = wintypes.DWORD()
    title_buffer = ctypes.create_unicode_buffer(title)
    message_buffer = ctypes.create_unicode_buffer(message)
    if not wtsapi32.WTSSendMessageW(
        None, session_id, title_buffer, len(title) * 2, message_buffer, len(message) * 2,
        style, timeout_seconds, ctypes.byref(response), True,
    ):
        return "error"
    if response.value == IDYES:
        return "accepted"
    if response.value == IDTIMEOUT:
        return "timeout"
    return "rejected"


# Janela propria de consentimento: o servico (sessao 0) abre este mesmo exe com
# --consent-ui na sessao do usuario; a resposta volta pelo codigo de saida.
CONSENT_EXIT_CODES = {"accepted": 20, "rejected": 21, "timeout": 22}
CONSENT_UI_FAILED = 23
# Sem Tk no exe (Python do build sem Tcl/Tk): a janela nunca abre.
CONSENT_UI_NO_TK = 24


def consent_initials(name: str) -> str:
    parts = [p for p in re.split(r"\s+", name.strip()) if p and p[0].isalnum()]
    if not parts:
        return "TI"
    if len(parts) == 1:
        return parts[0][:2].upper()
    return (parts[0][0] + parts[-1][0]).upper()


def encode_consent_arg(text: str) -> str:
    import base64

    return base64.urlsafe_b64encode(text.encode("utf-8")).decode("ascii") or "-"


def decode_consent_arg(value: str) -> str:
    import base64

    if value in ("", "-"):
        return ""
    try:
        return base64.urlsafe_b64decode(value.encode("ascii")).decode("utf-8")[:80]
    except (ValueError, UnicodeDecodeError):
        return ""


def run_in_session_and_wait(session_id: int, executable: Path, arguments: list[str], timeout_seconds: int) -> int | None:
    """Roda o exe como o usuario da sessao, sem console, e devolve o codigo de saida (None = nao terminou)."""
    maximum_allowed = 0x02000000
    security_impersonation = 2
    token_primary = 1
    create_unicode_environment = 0x00000400
    create_no_window = 0x08000000
    wait_timeout = 0x00000102
    wtsapi32 = ctypes.WinDLL("wtsapi32", use_last_error=True)
    advapi32 = ctypes.WinDLL("advapi32", use_last_error=True)
    userenv = ctypes.WinDLL("userenv", use_last_error=True)
    kernel32 = ctypes.WinDLL("kernel32", use_last_error=True)
    wtsapi32.WTSQueryUserToken.argtypes = [wintypes.ULONG, ctypes.POINTER(wintypes.HANDLE)]
    wtsapi32.WTSQueryUserToken.restype = wintypes.BOOL
    advapi32.DuplicateTokenEx.argtypes = [
        wintypes.HANDLE, wintypes.DWORD, wintypes.LPVOID, ctypes.c_int, ctypes.c_int, ctypes.POINTER(wintypes.HANDLE),
    ]
    advapi32.DuplicateTokenEx.restype = wintypes.BOOL
    advapi32.CreateProcessAsUserW.argtypes = [
        wintypes.HANDLE, wintypes.LPCWSTR, wintypes.LPWSTR, wintypes.LPVOID, wintypes.LPVOID, wintypes.BOOL,
        wintypes.DWORD, wintypes.LPVOID, wintypes.LPCWSTR, ctypes.POINTER(STARTUPINFOW),
        ctypes.POINTER(PROCESS_INFORMATION),
    ]
    advapi32.CreateProcessAsUserW.restype = wintypes.BOOL
    userenv.CreateEnvironmentBlock.argtypes = [ctypes.POINTER(wintypes.LPVOID), wintypes.HANDLE, wintypes.BOOL]
    userenv.CreateEnvironmentBlock.restype = wintypes.BOOL
    userenv.DestroyEnvironmentBlock.argtypes = [wintypes.LPVOID]
    kernel32.CloseHandle.argtypes = [wintypes.HANDLE]
    kernel32.WaitForSingleObject.argtypes = [wintypes.HANDLE, wintypes.DWORD]
    kernel32.WaitForSingleObject.restype = wintypes.DWORD
    kernel32.GetExitCodeProcess.argtypes = [wintypes.HANDLE, ctypes.POINTER(wintypes.DWORD)]
    kernel32.GetExitCodeProcess.restype = wintypes.BOOL
    kernel32.TerminateProcess.argtypes = [wintypes.HANDLE, wintypes.UINT]

    user_token = wintypes.HANDLE()
    primary_token = wintypes.HANDLE()
    environment = wintypes.LPVOID()
    process = PROCESS_INFORMATION()
    try:
        if not wtsapi32.WTSQueryUserToken(session_id, ctypes.byref(user_token)):
            raise ctypes.WinError(ctypes.get_last_error())
        if not advapi32.DuplicateTokenEx(
            user_token, maximum_allowed, None, security_impersonation, token_primary, ctypes.byref(primary_token)
        ):
            raise ctypes.WinError(ctypes.get_last_error())
        if not userenv.CreateEnvironmentBlock(ctypes.byref(environment), primary_token, False):
            raise ctypes.WinError(ctypes.get_last_error())
        desktop = ctypes.create_unicode_buffer("winsta0\\default")
        command_line = ctypes.create_unicode_buffer(subprocess.list2cmdline([str(executable), *arguments]))
        startup = STARTUPINFOW()
        startup.cb = ctypes.sizeof(STARTUPINFOW)
        startup.lpDesktop = ctypes.cast(desktop, wintypes.LPWSTR)
        if not advapi32.CreateProcessAsUserW(
            primary_token, str(executable), command_line, None, None, False,
            create_unicode_environment | create_no_window, environment, str(executable.parent),
            ctypes.byref(startup), ctypes.byref(process),
        ):
            raise ctypes.WinError(ctypes.get_last_error())
        kernel32.CloseHandle(process.hThread)
        if kernel32.WaitForSingleObject(process.hProcess, max(1, timeout_seconds) * 1000) == wait_timeout:
            kernel32.TerminateProcess(process.hProcess, 1)
            return None
        code = wintypes.DWORD()
        if not kernel32.GetExitCodeProcess(process.hProcess, ctypes.byref(code)):
            return None
        return int(code.value)
    finally:
        if process.hProcess:
            kernel32.CloseHandle(process.hProcess)
        if environment:
            userenv.DestroyEnvironmentBlock(environment)
        for handle in (primary_token, user_token):
            if handle:
                kernel32.CloseHandle(handle)


def ask_user_consent(
    session_id: int, requester: str, timeout_seconds: int = REMOTE_CONSENT_TIMEOUT_SECONDS,
    logger: logging.Logger | None = None,
) -> str:
    """Pergunta ao usuario na janela propria da Ativa; se ela nao abrir, usa a caixa simples do Windows."""
    if not getattr(sys, "frozen", False) and logger is not None:
        logger.warning("Ativa Remote: servico fora do exe; usando a caixa simples do Windows.")
    if getattr(sys, "frozen", False):
        started = time.monotonic()
        try:
            # Folga para o exe (onefile) abrir antes de a contagem da janela comecar.
            code = run_in_session_and_wait(
                session_id, Path(sys.executable),
                ["--consent-ui", encode_consent_arg(requester), str(timeout_seconds)],
                timeout_seconds + 30,
            )
        except OSError as exc:
            if logger is not None:
                logger.warning("Ativa Remote: nao foi possivel abrir a janela de autorizacao na sessao %s: %s", session_id, exc)
            code = CONSENT_UI_FAILED
        for answer, value in CONSENT_EXIT_CODES.items():
            if code == value:
                return answer
        if code is None:
            return "timeout"
        if logger is not None:
            reasons = {
                CONSENT_UI_NO_TK: "o exe foi gerado sem Tcl/Tk (tkinter)",
                CONSENT_UI_FAILED: "erro ao desenhar a janela",
            }
            logger.warning(
                "Ativa Remote: janela da Ativa falhou (codigo %s: %s); usando a caixa simples do Windows.",
                code, reasons.get(code, "o exe terminou sem responder"),
            )
        # Janela falhou: a caixa simples usa o tempo que sobrou (no minimo 30 s).
        remaining = max(30, timeout_seconds - int(time.monotonic() - started))
        return ask_user_consent_box(session_id, requester, remaining)
    return ask_user_consent_box(session_id, requester, timeout_seconds)


def run_consent_window(requester: str, timeout_seconds: int) -> int:
    """Janela "Pedido de acesso remoto" (roda na sessao do usuario). Devolve um CONSENT_EXIT_CODES."""
    try:
        import tkinter as tk
        import tkinter.font as tkfont
    except Exception:  # noqa: BLE001 - sem Tk no build: o servico usa a caixa simples
        return CONSENT_UI_NO_TK
    try:
        ctypes.windll.shcore.SetProcessDpiAwareness(1)  # type: ignore[attr-defined]
    except Exception:  # noqa: BLE001
        pass

    result = {"code": CONSENT_EXIT_CODES["timeout"]}
    root = tk.Tk()
    root.withdraw()
    scale = max(1.0, root.winfo_fpixels("1i") / 96.0)

    def px(value: float) -> int:
        return int(round(value * scale))

    width, height = px(440), px(452)
    key = "#ff00fe"  # cor transparente (cantos arredondados)
    root.overrideredirect(True)
    root.attributes("-topmost", True)
    root.configure(bg=key)
    try:
        root.attributes("-transparentcolor", key)
    except tk.TclError:
        pass
    x = (root.winfo_screenwidth() - width) // 2
    y = (root.winfo_screenheight() - height) // 2
    root.geometry(f"{width}x{height}+{x}+{y}")
    canvas = tk.Canvas(root, width=width, height=height, bg=key, highlightthickness=0, bd=0)
    canvas.pack()

    family = "Segoe UI"
    icons = "Segoe MDL2 Assets"
    if icons not in tkfont.families(root):
        icons = family

    def font(size: float, weight: str = "normal", fam: str = family) -> tuple:
        return (fam, -px(size), weight)

    def rounded(x1: float, y1: float, x2: float, y2: float, r: float, **kw: Any) -> int:
        x1, y1, x2, y2, r = px(x1), px(y1), px(x2), px(y2), px(r)
        points = [
            x1 + r, y1, x2 - r, y1, x2, y1, x2, y1 + r, x2, y2 - r, x2, y2, x2 - r, y2,
            x1 + r, y2, x1, y2, x1, y2 - r, x1, y1 + r, x1, y1,
        ]
        return canvas.create_polygon(points, smooth=True, splinesteps=24, **kw)

    def blend(c1: tuple, c2: tuple, t: float) -> str:
        return "#%02x%02x%02x" % tuple(int(a + (b - a) * t) for a, b in zip(c1, c2))

    # Fundo branco com cantos arredondados e faixa azul (degrade) no topo
    rounded(0, 0, 440, 452, 16, fill="#ffffff", outline="#d7dceb")
    head_h = 84
    for i in range(px(head_h)):
        color = blend((29, 78, 216), (74, 108, 247), i / max(1, px(head_h)))
        inset = 0
        if i < px(16):  # acompanha o arredondado do topo
            dy = px(16) - i
            inset = px(16) - int((px(16) ** 2 - dy ** 2) ** 0.5)
        canvas.create_line(inset + 1, i, width - inset - 1, i, fill=color)
    rounded(20, 16, 42, 38, 6, fill="#ffffff", outline="")
    canvas.create_text(px(31), px(27), text="A", fill="#1d4ed8", font=font(13, "bold"))
    canvas.create_text(px(50), px(27), text="Ativa Suporte", anchor="w", fill="#ffffff", font=font(12.5, "bold"))
    close = canvas.create_text(px(418), px(24), text="" if icons != family else "✕", fill="#dbe4ff", font=font(11, fam=icons))

    # Avatar com as iniciais de quem pediu e selo de headset
    cx, cy = 220, head_h
    canvas.create_oval(px(cx - 36), px(cy - 36), px(cx + 36), px(cy + 36), fill="#ffffff", outline="")
    canvas.create_oval(px(cx - 32), px(cy - 32), px(cx + 32), px(cy + 32), fill="#7c3aed", outline="")
    canvas.create_text(px(cx), px(cy), text=consent_initials(requester), fill="#ffffff", font=font(21, "bold"))
    bx, by = cx + 22, cy + 22
    canvas.create_oval(px(bx - 13), px(by - 13), px(bx + 13), px(by + 13), fill="#ffffff", outline="")
    canvas.create_oval(px(bx - 10), px(by - 10), px(bx + 10), px(by + 10), fill="#16a34a", outline="")
    canvas.create_text(px(bx), px(by), text="" if icons != family else "☎", fill="#ffffff", font=font(9.5, fam=icons))

    canvas.create_text(px(220), px(146), text="Pedido de acesso remoto", fill="#1a2340", font=font(18, "bold"))
    canvas.create_text(px(220), px(174), text="A equipe de T.I. quer acessar este computador para te ajudar.",
                       fill="#55607e", font=font(12.5), width=px(380), justify="center")
    who = (requester or "Equipe de T.I.") + " · T.I."
    who_font = font(12, "bold")
    who_w = tkfont.Font(root, font=who_font).measure(who) / scale + 44
    rounded(220 - who_w / 2, 194, 220 + who_w / 2, 222, 14, fill="#eef1f8", outline="")
    canvas.create_text(px(220 - who_w / 2 + 20), px(208), text="" if icons != family else "☺", fill="#475069", font=font(11, fam=icons))
    canvas.create_text(px(220 - who_w / 2 + 34), px(208), text=who, anchor="w", fill="#1a2340", font=who_font)

    rounded(26, 238, 414, 330, 12, fill="#f6f8fc", outline="")
    lines = [
        ("", "O técnico vai ver e usar a sua tela."),
        ("", "Você pode encerrar o acesso a qualquer momento."),
        ("", "Conexão segura pelo servidor da Ativa."),
    ]
    for index, (glyph, text) in enumerate(lines):
        ly = 260 + index * 24
        if icons != family:
            canvas.create_text(px(46), px(ly), text=glyph, fill="#4a6cf7", font=font(13, fam=icons))
        else:
            canvas.create_oval(px(43), px(ly - 3), px(49), px(ly + 3), fill="#4a6cf7", outline="")
        canvas.create_text(px(62), px(ly), text=text, anchor="w", fill="#475069", font=font(12.5))

    done = {"value": False}

    def finish(answer: str) -> None:
        # Sai do mainloop depois do evento atual (destruir dentro do clique derruba o Tk).
        if done["value"]:
            return
        done["value"] = True
        result["code"] = CONSENT_EXIT_CODES[answer]
        root.after(10, root.quit)

    def button(x1: float, label: str, fill: str, text_color: str, outline: str, hover: str, answer: str) -> None:
        shape = rounded(x1, 350, x1 + 189, 392, 21, fill=fill, outline=outline, width=px(1.5) if outline else 0)
        text = canvas.create_text(px(x1 + 94.5), px(371), text=label, fill=text_color, font=font(14, "bold"))
        for item in (shape, text):
            canvas.tag_bind(item, "<Button-1>", lambda _e: finish(answer))
            canvas.tag_bind(item, "<Enter>", lambda _e: (canvas.itemconfigure(shape, fill=hover), canvas.configure(cursor="hand2")))
            canvas.tag_bind(item, "<Leave>", lambda _e: (canvas.itemconfigure(shape, fill=fill), canvas.configure(cursor="")))

    button(26, "✕  Recusar", "#ffffff", "#475069", "#e2e6f0", "#f4f6fb", "rejected")
    button(225, "✓  Permitir acesso", "#16a34a", "#ffffff", "", "#15803d", "accepted")

    countdown = canvas.create_text(px(220), px(414), text="", fill="#7a85a3", font=font(11.5))
    rounded(26, 428, 414, 432, 2, fill="#eef1f8", outline="")
    bar = canvas.create_rectangle(px(26), px(428), px(414), px(432), fill="#4a6cf7", outline="")

    canvas.tag_bind(close, "<Button-1>", lambda _e: finish("rejected"))
    root.bind("<Escape>", lambda _e: finish("rejected"))
    root.protocol("WM_DELETE_WINDOW", lambda: finish("rejected"))

    # Arrastar a janela pela faixa azul
    drag = {"x": 0, "y": 0}

    def start_drag(event: Any) -> None:
        drag["x"], drag["y"] = event.x, event.y

    def do_drag(event: Any) -> None:
        if drag["y"] <= px(head_h - 36):
            root.geometry(f"+{root.winfo_x() + event.x - drag['x']}+{root.winfo_y() + event.y - drag['y']}")

    canvas.bind("<ButtonPress-1>", start_drag, add="+")
    canvas.bind("<B1-Motion>", do_drag, add="+")

    deadline = time.monotonic() + max(5, timeout_seconds)
    total = max(5, timeout_seconds)

    def tick() -> None:
        if done["value"]:
            return
        left = deadline - time.monotonic()
        if left <= 0:
            finish("timeout")
            return
        canvas.itemconfigure(countdown, text=f"Sem resposta, o pedido é recusado em {int(left) + 1} s")
        canvas.coords(bar, px(26), px(428), px(26) + int((px(414) - px(26)) * left / total), px(432))
        root.after(200, tick)

    root.deiconify()
    root.lift()
    root.focus_force()
    tick()
    root.mainloop()
    try:
        root.destroy()
    except tk.TclError:
        pass
    return int(result["code"])


def parse_remote_response(payload: Any) -> dict[str, Any]:
    if not isinstance(payload, dict):
        raise UpdaterError("Resposta do Ativa Remote invalida.")
    request = payload.get("request")
    parsed_request = None
    if isinstance(request, dict):
        seq = request.get("seq")
        action = request.get("action")
        if isinstance(seq, int) and seq > 0 and action in (REMOTE_ACTION_OPEN, REMOTE_ACTION_CLOSE):
            parsed_request = {
                "seq": seq,
                "action": action,
                "requested_by": str(request.get("requested_by") or "")[:80],
            }
    try:
        delay = int(payload.get("poll_after_seconds", REMOTE_POLL_SECONDS))
    except (TypeError, ValueError):
        delay = REMOTE_POLL_SECONDS
    return {
        "require_consent": payload.get("require_consent") is not False,
        "request": parsed_request,
        "poll_after_seconds": max(5, min(300, delay)),
        "rendezvous": parse_rendezvous(payload),
    }


def parse_rendezvous(payload: dict[str, Any]) -> Any:
    """{"host", "key"} do servidor proprio, None = publico, ou RENDEZVOUS_UNCHANGED."""
    if "rendezvous" not in payload:
        return RENDEZVOUS_UNCHANGED
    value = payload.get("rendezvous")
    if value is None:
        return None
    if isinstance(value, dict):
        host = str(value.get("host") or "").strip()
        key = str(value.get("key") or "").strip()
        if RENDEZVOUS_HOST_RE.fullmatch(host) and RENDEZVOUS_KEY_RE.fullmatch(key):
            return {"host": host, "key": key}
    # Valor estranho: melhor nao mexer do que desligar o acesso remoto.
    return RENDEZVOUS_UNCHANGED


class RemoteAgent:
    """Keeps RustDesk installed and answers remote access requests from the Ativa Remote dashboard.

    A request opens a session: the user is asked (when consent is required), a new random
    RustDesk password is set and sent only to the server. Closing a session, or a session
    the server gave up on, replaces the password with one nobody knows.
    """

    def __init__(
        self,
        logger: logging.Logger,
        stop_event: threading.Event,
        clock: Callable[[], float] = time.monotonic,
        state_path: Path = REMOTE_STATE_PATH,
    ):
        self.logger = logger
        self.stop_event = stop_event
        self.clock = clock
        self.state_path = state_path
        state = self._load_state()
        self.handled_seq = int(state.get("handled_seq", 0) or 0)
        self.session_open = bool(state.get("session_open", False))
        self.pending_result: dict[str, Any] | None = None
        self.rustdesk_id = ""
        self.message = ""
        self.id_checked_at: float | None = None
        self.install_attempted_at: float | None = None
        self.password_rotated = False
        self.last_problem = ""
        self.upgrade_attempted_at: float | None = None
        self.rendezvous_applied: Any = RENDEZVOUS_UNCHANGED
        self.rendezvous_checked_at: float | None = None
        self.password_mode_checked_at: float | None = None
        # Senha da sessao aberta, so na memoria (regravada quando o usuario sai da conta).
        self.session_password = ""
        self.guard_lock = threading.Lock()
        self.guard_signature: Any = None
        self.guard_due: list[float] = []
        self.guard_refreshed_at: float | None = None

    # -- state ------------------------------------------------------------------------------
    def _load_state(self) -> dict[str, Any]:
        try:
            return load_json(self.state_path)
        except UpdaterError:
            return {}

    def _save_state(self) -> None:
        try:
            atomic_json(self.state_path, {"handled_seq": self.handled_seq, "session_open": self.session_open})
        except OSError as exc:
            self.logger.warning("Ativa Remote: nao foi possivel gravar o estado: %s", exc)

    # -- RustDesk ---------------------------------------------------------------------------
    def rustdesk_ready(self) -> bool:
        """Install RustDesk from the bundled copy when missing and keep its service running."""
        if not RUSTDESK_INSTALLED_EXE.is_file():
            now = self.clock()
            if not RUSTDESK_BUNDLED_EXE.is_file():
                self.message = "RustDesk nao encontrado no pacote instalado."
                return False
            if self.install_attempted_at is not None and now - self.install_attempted_at < REMOTE_INSTALL_RETRY_SECONDS:
                return False
            self.install_attempted_at = now
            self.logger.info("Ativa Remote: instalando o RustDesk.")
            try:
                run_rustdesk(RUSTDESK_BUNDLED_EXE, "--silent-install", timeout=REMOTE_INSTALL_TIMEOUT_SECONDS)
            except (OSError, subprocess.SubprocessError) as exc:
                self.message = f"Falha ao instalar o RustDesk: {exc}"
                self.logger.warning("Ativa Remote: %s", self.message)
                return False
            if not RUSTDESK_INSTALLED_EXE.is_file():
                self.message = "A instalacao do RustDesk nao foi concluida; nova tentativa em 30 minutos."
                self.logger.warning("Ativa Remote: %s", self.message)
                return False
            self.logger.info("Ativa Remote: RustDesk instalado.")
        elif self.upgrade_due():
            self.upgrade_attempted_at = self.clock()
            installed = rustdesk_installed_version()
            self.logger.info("Ativa Remote: atualizando o RustDesk %s -> %s.", installed, RUSTDESK_BUNDLED_VERSION)
            try:
                run_rustdesk(RUSTDESK_BUNDLED_EXE, "--silent-install", timeout=REMOTE_INSTALL_TIMEOUT_SECONDS)
            except (OSError, subprocess.SubprocessError) as exc:
                self.logger.warning("Ativa Remote: falha ao atualizar o RustDesk: %s", exc)
            else:
                # O servico reinicia: le o ID de novo e confere o servidor.
                self.id_checked_at = None
                self.rendezvous_checked_at = None
                self.password_rotated = False
                self.logger.info("Ativa Remote: RustDesk agora na versao %s.", rustdesk_installed_version() or "?")
        service = query_service(RUSTDESK_SERVICE_NAME)
        if service is None:
            self.message = "Servico do RustDesk nao encontrado."
            return False
        if service[0] != SERVICE_STATE_RUNNING:
            self.logger.info("Ativa Remote: iniciando o servico do RustDesk.")
            run_sc("start", RUSTDESK_SERVICE_NAME)
            self.message = "Servico do RustDesk iniciando."
            return False
        return True

    def upgrade_due(self) -> bool:
        """RustDesk mais antigo que o do pacote, sem sessao aberta (a atualizacao derruba a conexao)."""
        if self.session_open or not RUSTDESK_BUNDLED_EXE.is_file():
            return False
        if self.upgrade_attempted_at is not None and self.clock() - self.upgrade_attempted_at < REMOTE_INSTALL_RETRY_SECONDS:
            return False
        installed = rustdesk_installed_version()
        try:
            return version_tuple(installed) < version_tuple(RUSTDESK_BUNDLED_VERSION)
        except UpdaterError:
            # Versao ilegivel (ex.: "1.3.1-2"): compara so os numeros iniciais.
            match = re.match(r"^(\d+)\.(\d+)\.(\d+)", installed)
            return bool(match) and tuple(int(part) for part in match.groups()) < version_tuple(RUSTDESK_BUNDLED_VERSION)

    def apply_rendezvous(self, target: Any, ready: bool) -> None:
        """Aponta o RustDesk para o servidor proprio (ou de volta ao publico).

        Nao troca com sessao aberta: a conexao do T.I. cairia. Confere de novo a
        cada 10 minutos (alguem pode ter mudado nas configuracoes do RustDesk).
        """
        if target is RENDEZVOUS_UNCHANGED or not ready or self.session_open:
            return
        now = self.clock()
        if (target == self.rendezvous_applied and self.rendezvous_checked_at is not None
                and now - self.rendezvous_checked_at < REMOTE_RENDEZVOUS_RECHECK_SECONDS):
            return
        self.rendezvous_checked_at = now
        wanted = {
            RUSTDESK_RENDEZVOUS_OPTION: target["host"] if target else "",
            RUSTDESK_KEY_OPTION: target["key"] if target else "",
            # Relay e API vazios: o RustDesk usa o mesmo servidor (hbbr na porta 21117).
            RUSTDESK_RELAY_OPTION: "",
            RUSTDESK_API_OPTION: "",
        }
        try:
            current = {name: self.read_option(name) for name in wanted}
            changed = [name for name, value in wanted.items() if current[name] != value]
            for name in changed:
                run_rustdesk(RUSTDESK_INSTALLED_EXE, "--option", name, wanted[name])
            if changed:
                after = {name: self.read_option(name) for name in changed}
                if any(after[name] != wanted[name] for name in changed):
                    self.logger.warning("Ativa Remote: o RustDesk nao aceitou o servidor %s.", wanted[RUSTDESK_RENDEZVOUS_OPTION] or "publico")
                    self.rendezvous_checked_at = None
                    return
                self.logger.info("Ativa Remote: RustDesk usando o servidor %s.", wanted[RUSTDESK_RENDEZVOUS_OPTION] or "publico")
                # O ID e o mesmo, mas o registro muda de servidor.
                self.id_checked_at = None
        except (OSError, subprocess.SubprocessError) as exc:
            self.logger.warning("Ativa Remote: falha ao configurar o servidor do RustDesk: %s", exc)
            self.rendezvous_checked_at = None
            return
        self.rendezvous_applied = target

    def ensure_password_mode(self) -> None:
        """Mantem o RustDesk no modo padrao de acesso (confere de novo a cada 10 minutos)."""
        now = self.clock()
        if self.password_mode_checked_at is not None and now - self.password_mode_checked_at < REMOTE_RENDEZVOUS_RECHECK_SECONDS:
            return
        # Mesmo com falha so tenta de novo em 10 minutos (nunca segura o pedido de acesso).
        self.password_mode_checked_at = now
        if not RUSTDESK_INSTALLED_EXE.is_file():
            return
        try:
            for name, value in RUSTDESK_PASSWORD_MODE.items():
                if self.read_option(name) != value:
                    run_rustdesk(RUSTDESK_INSTALLED_EXE, "--option", name, value, timeout=10)
                    self.logger.info("Ativa Remote: RustDesk com %s=%s.", name, value)
        except (OSError, subprocess.SubprocessError) as exc:
            self.logger.warning("Ativa Remote: falha ao configurar o modo de senha do RustDesk: %s", exc)

    def guard_once(self) -> None:
        """Mantem a senha da sessao valida quando o usuario sai ou troca de conta.

        Ao sair da conta o RustDesk reinicia e a conexao cai; o app do T.I.
        reconecta sozinho com a senha da sessao. Para ela continuar valendo
        (tambem na tela de login), a senha e regravada logo apos a troca e mais
        algumas vezes enquanto o Windows termina de trocar de sessao.
        """
        with self.guard_lock:
            password = self.session_password if self.session_open else ""
        if not password:
            self.guard_signature = None
            self.guard_due = []
            self.guard_refreshed_at = None
            return
        now = self.clock()
        try:
            signature = (console_session_id(), tuple(sorted(
                session_id for session_id, state in enumerate_sessions() if session_id != 0 and state == WTS_ACTIVE
            )))
        except (OSError, AttributeError, ValueError):
            signature = self.guard_signature
        if self.guard_signature is not None and signature != self.guard_signature:
            self.logger.info("Ativa Remote: troca de sessao do Windows; mantendo a senha da sessao.")
            self.guard_due = [now + delay for delay in REMOTE_GUARD_REAPPLY_DELAYS]
        self.guard_signature = signature
        due = [moment for moment in self.guard_due if moment <= now]
        refresh = self.guard_refreshed_at is None or now - self.guard_refreshed_at >= REMOTE_GUARD_REFRESH_SECONDS
        if not due and not refresh:
            return
        self.guard_due = [moment for moment in self.guard_due if moment > now]
        self.guard_refreshed_at = now
        with self.guard_lock:
            # A sessao pode ter sido encerrada enquanto isso: nao regrava senha velha.
            if not self.session_open or self.session_password != password:
                return
            self.set_password(password)

    def guard_run(self) -> None:
        """Roda separado do pedido de acesso: nada aqui atrasa a resposta ao GLPI."""
        while not self.stop_event.is_set():
            try:
                self.guard_once()
                if not self.session_open:
                    self.ensure_password_mode()
            except Exception as exc:  # noqa: BLE001 - a guarda nunca derruba o servico
                self.logger.warning("Ativa Remote: falha ao manter a senha da sessao: %s", exc)
            self.stop_event.wait(REMOTE_GUARD_SECONDS)

    def read_option(self, name: str) -> str:
        output = run_rustdesk(RUSTDESK_INSTALLED_EXE, "--option", name)
        lines = [line.strip() for line in output.splitlines() if line.strip()]
        value = lines[-1] if lines else ""
        if "privileges required" in value or "disabled" in value.lower():
            raise OSError(value)
        return value

    def refresh_id(self, force: bool = False) -> None:
        now = self.clock()
        interval = REMOTE_ID_REFRESH_SECONDS if self.rustdesk_id else REMOTE_ID_RETRY_SECONDS
        if not force and self.id_checked_at is not None and now - self.id_checked_at < interval:
            return
        self.id_checked_at = now
        try:
            found = parse_rustdesk_id(run_rustdesk(RUSTDESK_INSTALLED_EXE, "--get-id"))
        except (OSError, subprocess.SubprocessError) as exc:
            self.message = f"Nao foi possivel ler o ID do RustDesk: {exc}"
            return
        if found and found != self.rustdesk_id:
            self.logger.info("Ativa Remote: ID do RustDesk %s.", found)
        self.rustdesk_id = found or self.rustdesk_id
        if not self.rustdesk_id:
            self.message = "RustDesk ainda nao gerou o ID."

    def set_password(self, password: str) -> bool:
        try:
            output = run_rustdesk(RUSTDESK_INSTALLED_EXE, "--password", password)
        except (OSError, subprocess.SubprocessError) as exc:
            self.logger.warning("Ativa Remote: falha ao definir a senha do RustDesk: %s", exc)
            return False
        if "Done" not in output:
            self.logger.warning("Ativa Remote: RustDesk recusou a nova senha: %s", output.strip()[:200])
            return False
        return True

    def rotate_password(self) -> bool:
        """Replace the RustDesk password with a random one that is never sent anywhere."""
        return self.set_password(generate_session_password(24))

    # -- requests ---------------------------------------------------------------------------
    def open_session(self, seq: int, require_consent: bool, requested_by: str, ready: bool) -> dict[str, Any]:
        if not ready or not self.rustdesk_id:
            return {"seq": seq, "status": "error", "message": self.message or "RustDesk indisponivel."}
        if require_consent:
            session_id = active_user_session(enumerate_sessions(), console_session_id())
            if session_id is None:
                return {"seq": seq, "status": "no_user", "message": "Nenhum usuario conectado para autorizar."}
            self.logger.info("Ativa Remote: pedindo autorizacao ao usuario (sessao %s).", session_id)
            answer = ask_user_consent(session_id, requested_by, logger=self.logger)
            if answer != "accepted":
                messages = {
                    "rejected": "O usuario recusou o acesso.",
                    "timeout": "O usuario nao respondeu em 60 segundos.",
                    "error": "Nao foi possivel exibir a pergunta ao usuario.",
                }
                self.logger.info("Ativa Remote: %s", messages[answer])
                return {"seq": seq, "status": answer, "message": messages[answer]}
        password = generate_session_password()
        with self.guard_lock:
            if not self.set_password(password):
                return {"seq": seq, "status": "error", "message": "RustDesk nao aceitou a senha da sessao."}
            self.session_open = True
            self.session_password = password
            self.guard_refreshed_at = self.clock()
        self.logger.info("Ativa Remote: acesso liberado (#%s).", seq)
        return {
            "seq": seq,
            "status": "accepted",
            "password": password,
            "message": "Acesso autorizado pelo usuario." if require_consent else "Acesso liberado sem consentimento.",
        }

    def close_session(self, seq: int, ready: bool) -> dict[str, Any]:
        with self.guard_lock:
            self.session_open = False
            self.session_password = ""
        if not ready or not self.rotate_password():
            # poll_once keeps trying until the password is replaced.
            self.password_rotated = False
            self._save_state()
            return {"seq": seq, "status": "error", "message": "Senha do RustDesk sera trocada assim que possivel."}
        self.logger.info("Ativa Remote: sessao encerrada e senha trocada (#%s).", seq)
        return {"seq": seq, "status": "closed", "message": "Sessao encerrada."}

    def handle_request(self, request: dict[str, Any] | None, require_consent: bool, ready: bool) -> None:
        if request is None or request["seq"] <= self.handled_seq or self.pending_result is not None:
            return
        if request["action"] == REMOTE_ACTION_OPEN:
            self.pending_result = self.open_session(request["seq"], require_consent, request["requested_by"], ready)
        else:
            self.pending_result = self.close_session(request["seq"], ready)
        self.handled_seq = request["seq"]
        self._save_state()

    def build_report(self, ready: bool) -> dict[str, Any]:
        payload: dict[str, Any] = {
            "machine_guid": machine_guid(),
            "hostname": socket.gethostname(),
            "client_version": UPDATER_VERSION,
            "rustdesk": {
                "installed": RUSTDESK_INSTALLED_EXE.is_file(),
                "ready": ready,
                "id": self.rustdesk_id,
                "version": rustdesk_installed_version(),
                "message": "" if ready and self.rustdesk_id else self.message[:255],
            },
        }
        if self.pending_result is not None:
            payload["result"] = self.pending_result
        return payload

    def poll_once(self, api: ApiClient) -> int:
        ready = self.rustdesk_ready()
        if ready:
            self.refresh_id()
            if not self.password_rotated and not self.session_open:
                # A password left by an older session must not stay valid after a restart.
                self.password_rotated = self.rotate_password()
        response = parse_remote_response(api.post_json("/report", self.build_report(ready)))
        # The server has the result now; the password only lived in memory for this report.
        self.pending_result = None
        self.apply_rendezvous(response["rendezvous"], ready)
        self.handle_request(response["request"], response["require_consent"], ready)
        if self.pending_result is not None:
            response = parse_remote_response(api.post_json("/report", self.build_report(ready)))
            self.pending_result = None
        return response["poll_after_seconds"]

    def run(self) -> None:
        threading.Thread(target=self.guard_run, name="remote-guard", daemon=True).start()
        while not self.stop_event.is_set():
            delay = REMOTE_POLL_SECONDS
            try:
                config = validate_config(load_json(CONFIG_PATH))
                config["api_url"] = remote_api_url(config["api_url"])
                delay = self.poll_once(ApiClient(config, retry_sleep=self.stop_event.wait))
                self.last_problem = ""
            except Exception as exc:
                problem = str(exc)
                if "HTTP 404" in problem:
                    delay = REMOTE_UNAVAILABLE_SECONDS
                    problem = "Plugin Ativa Remote indisponivel no GLPI (HTTP 404)."
                if problem != self.last_problem:
                    self.logger.warning("Ativa Remote: %s", problem)
                    self.last_problem = problem
            self.stop_event.wait(delay)


class ServiceRuntime:
    """Main loop plus a thread that polls dashboard commands every 15 seconds.

    Commands are received even while a check downloads or supervises an
    installer: "Verificar agora" and "Reinstalar" cancel the current work and
    start over immediately.
    """

    def __init__(self):
        self.stop_event = threading.Event()
        self.cancel_event = threading.Event()
        self.wake_event = threading.Event()
        self._lock = threading.Lock()
        self._pending_command: tuple[str, int] | None = None
        self.last_command_seq = 0

    def submit_command(self, command: str, seq: int) -> None:
        with self._lock:
            self._pending_command = (command, seq)
        self.cancel_event.set()
        self.wake_event.set()

    def take_command(self) -> tuple[str, int] | None:
        with self._lock:
            command, self._pending_command = self._pending_command, None
        return command

    def handle_command_response(self, response: dict[str, Any], api: ApiClient, logger: logging.Logger) -> None:
        seq = int(response.get("seq", 0))
        if not response.get("pending") or seq <= self.last_command_seq:
            return
        self.last_command_seq = seq
        api.command_seq = seq
        command = response.get("command") or COMMAND_CHECK
        logger.info("Comando %s recebido do dashboard (#%s).", command, seq)
        if command == COMMAND_SEND_LOGS:
            api.send_diagnostics(collect_diagnostics())
        elif command == COMMAND_RESTART_SERVICE:
            api.send_diagnostics("Reinicio do servico solicitado pelo dashboard.\n\n" + collect_diagnostics())
            schedule_service_restart(logger)
            self.cancel_event.set()
            self.stop_event.set()
            self.wake_event.set()
        else:
            self.submit_command(command, seq)

    def poll_commands(self, logger: logging.Logger) -> None:
        while not self.stop_event.is_set():
            write_heartbeat()
            try:
                api = ApiClient(validate_config(load_json(CONFIG_PATH)))
                api.command_seq = self.last_command_seq
                self.handle_command_response(api.commands(), api, logger)
            except Exception as exc:
                logger.warning("Nao foi possivel consultar comandos agora: %s", exc)
            # Vigia o Wallpaper Client (roda na sessao do usuario e por isso pode
            # ser encerrado pelo Gerenciador de Tarefas): religa o que caiu, sem
            # impedir o encerramento. Falha aqui nunca derruba o poll.
            try:
                ensure_wallpaper_running(logger)
            except Exception as exc:  # noqa: BLE001
                logger.debug("Watchdog do wallpaper falhou neste ciclo: %s", exc)
            # Reciproca do watchdog: o Guardian repara este servico; aqui este
            # servico repara o Guardian. Os dois se cobrem.
            try:
                ensure_guardian_running(logger)
            except Exception as exc:  # noqa: BLE001
                logger.debug("Watchdog do Guardian falhou neste ciclo: %s", exc)
            try:
                ensure_workspace_running(logger)
            except Exception as exc:  # noqa: BLE001
                logger.debug("Watchdog do Workspace falhou neste ciclo: %s", exc)
            self.stop_event.wait(COMMAND_POLL_SECONDS)

    def run(self, logger: logging.Logger, start_poller: bool = True) -> None:
        logger.info("Servico %s iniciado; primeira consulta imediata.", UPDATER_VERSION)
        # Before anything that can block. cleanup_replaced_binaries() waits on file
        # locks and the probe below spawns PowerShell; a service that hangs in either
        # one would otherwise stay RUNNING carrying the previous run's heartbeat, and
        # the watchdog would have nothing recent to measure it against.
        write_heartbeat()
        cleanup_replaced_binaries()
        try:
            config = load_json(CONFIG_PATH)
            server = str(config.get("api_url", ""))
            if server:
                subprocess.run(
                    ["powershell.exe", "-NoProfile", "-NonInteractive", "-Command", f"try {{ Invoke-WebRequest -Uri '{server}' -UseBasicParsing -TimeoutSec 5 }} catch {{}}"],
                    creationflags=getattr(subprocess, "CREATE_NO_WINDOW", 0),
                    timeout=10,
                )
        except Exception:
            pass
        write_heartbeat()
        # Before ensure_watchdog_task: the task points at the watchdog copy, and the
        # exclusion is what keeps that copy from being quarantined again.
        ensure_defender_exclusions(logger)
        ensure_watchdog_task(logger)
        if start_poller:
            threading.Thread(target=self.poll_commands, args=(logger,), name="commands", daemon=True).start()
            remote = RemoteAgent(logger, self.stop_event)
            threading.Thread(target=remote.run, name="remote", daemon=True).start()
        next_full_check = 0.0
        promoted = False
        while not self.stop_event.is_set():
            command = self.take_command()
            if command is None and time.monotonic() < next_full_check:
                self.wake_event.wait(max(1.0, min(60.0, next_full_check - time.monotonic())))
                self.wake_event.clear()
                continue
            self.cancel_event.clear()
            try:
                result = check_once(
                    logger,
                    manual=command is not None,
                    stop_requested=self.stop_event.is_set,
                    cancel_requested=self.cancel_event.is_set,
                    command=command[0] if command else None,
                    command_seq=self.last_command_seq,
                )
            except Exception:
                # Never let an unexpected error end the service: Windows
                # only restarts it automatically after a crash, not after
                # a clean stop, and the machine would stop updating.
                logger.exception("Falha inesperada na verificacao; nova tentativa em 300 segundos.")
                result = RESULT_RETRY
            if self.stop_event.is_set():
                break
            if result == RESULT_OK and not promoted:
                promoted = promote_known_good(logger)
            start_wallpaper_clients(logger)
            if result == RESULT_RESTART_NOW:
                next_full_check = 0.0
                continue
            delay = next_check_delay(result, get_state(), time.time())
            next_full_check = time.monotonic() + delay
            if result != RESULT_OK:
                logger.warning("Nova verificacao completa agendada em %s segundos.", delay)


SERVICE_WIN32_OWN_PROCESS = 0x10
SERVICE_STOPPED = 1
SERVICE_START_PENDING = 2
SERVICE_STOP_PENDING = 3
SERVICE_RUNNING = 4
SERVICE_ACCEPT_STOP = 0x1
SERVICE_ACCEPT_SHUTDOWN = 0x4
SERVICE_CONTROL_STOP = 1
SERVICE_CONTROL_SHUTDOWN = 5
NO_ERROR = 0


class SERVICE_STATUS(ctypes.Structure):
    _fields_ = [
        ("dwServiceType", wintypes.DWORD),
        ("dwCurrentState", wintypes.DWORD),
        ("dwControlsAccepted", wintypes.DWORD),
        ("dwWin32ExitCode", wintypes.DWORD),
        ("dwServiceSpecificExitCode", wintypes.DWORD),
        ("dwCheckPoint", wintypes.DWORD),
        ("dwWaitHint", wintypes.DWORD),
    ]


if os.name == "nt":
    HANDLER_EX = ctypes.WINFUNCTYPE(wintypes.DWORD, wintypes.DWORD, wintypes.DWORD, wintypes.LPVOID, wintypes.LPVOID)
    SERVICE_MAIN = ctypes.WINFUNCTYPE(None, wintypes.DWORD, ctypes.POINTER(wintypes.LPWSTR))

    class SERVICE_TABLE_ENTRY(ctypes.Structure):
        _fields_ = [("lpServiceName", wintypes.LPWSTR), ("lpServiceProc", SERVICE_MAIN)]

    _advapi32 = ctypes.WinDLL("advapi32", use_last_error=True)
    _advapi32.RegisterServiceCtrlHandlerExW.restype = wintypes.HANDLE
    _advapi32.SetServiceStatus.argtypes = [wintypes.HANDLE, ctypes.POINTER(SERVICE_STATUS)]
    _advapi32.StartServiceCtrlDispatcherW.argtypes = [ctypes.POINTER(SERVICE_TABLE_ENTRY)]
    _service_handle = None
    _runtime: ServiceRuntime | None = None

    def set_service_status(state: int, accepted: int = 0, wait_hint: int = 0) -> None:
        status = SERVICE_STATUS(SERVICE_WIN32_OWN_PROCESS, state, accepted, 0, 0, 0, wait_hint)
        if _service_handle and not _advapi32.SetServiceStatus(_service_handle, ctypes.byref(status)):
            raise ctypes.WinError(ctypes.get_last_error())

    @HANDLER_EX
    def service_handler(control, _event_type, _event_data, _context):
        if control in (SERVICE_CONTROL_STOP, SERVICE_CONTROL_SHUTDOWN):
            set_service_status(SERVICE_STOP_PENDING, wait_hint=15000)
            if _runtime is not None:
                _runtime.stop_event.set()
        return NO_ERROR

    @SERVICE_MAIN
    def service_main(_argc, _argv):
        global _service_handle, _runtime
        _service_handle = _advapi32.RegisterServiceCtrlHandlerExW(SERVICE_NAME, service_handler, None)
        if not _service_handle:
            return
        set_service_status(SERVICE_START_PENDING, wait_hint=15000)
        logger = configure_logging(False)
        _runtime = ServiceRuntime()
        set_service_status(SERVICE_RUNNING, SERVICE_ACCEPT_STOP | SERVICE_ACCEPT_SHUTDOWN)
        try:
            with SingleInstance():
                _runtime.run(logger)
        except Exception:
            logger.exception("Falha nao tratada no servico.")
        finally:
            set_service_status(SERVICE_STOPPED)


def run_service_dispatcher() -> int:
    if os.name != "nt":
        raise UpdaterError("O modo servico esta disponivel somente no Windows.")
    table = (SERVICE_TABLE_ENTRY * 2)()
    table[0].lpServiceName = SERVICE_NAME
    table[0].lpServiceProc = service_main
    table[1].lpServiceName = None
    table[1].lpServiceProc = SERVICE_MAIN()
    if not _advapi32.StartServiceCtrlDispatcherW(table):
        raise ctypes.WinError(ctypes.get_last_error())
    return 0


def main() -> int:
    parser = argparse.ArgumentParser(description="Servico de atualizacao do instalador unificado Ativa")
    parser.add_argument("--service", action="store_true", help="Executa pelo Windows Service Control Manager")
    parser.add_argument("--run-once", action="store_true", help="Faz uma verificacao imediata")
    parser.add_argument("--configure", action="store_true", help="Instala a configuracao local protegida")
    parser.add_argument(
        "--start-wallpaper-clients", action="store_true",
        help="Inicia o cliente de wallpaper nas sessoes de usuario (uso pelo instalador como SYSTEM)",
    )
    parser.add_argument(
        "--watchdog", action="store_true",
        help="Vigia: religa o servico, encerra instalador travado e restaura o executavel (tarefa agendada)",
    )
    parser.add_argument(
        "--install-package", type=Path,
        help="Executor: para o servico, instala o pacote em silencio e religa o servico (uso interno do servico)",
    )
    parser.add_argument("--package-version", default="")
    parser.add_argument("--package-sha256", default="")
    parser.add_argument("--installer-log", type=Path)
    parser.add_argument("--config", type=Path)
    parser.add_argument("--installed-version", default="")
    parser.add_argument("--debug", action="store_true")
    parser.add_argument("--version", action="store_true")
    parser.add_argument("--consent-ui", nargs=2, metavar=("SOLICITANTE", "SEGUNDOS"), help=argparse.SUPPRESS)
    parser.add_argument("--consent-ui-check", action="store_true", help=argparse.SUPPRESS)
    args = parser.parse_args()
    if args.version:
        print(UPDATER_VERSION)
        return 0
    if args.consent_ui_check:
        # Usado pelo build: confere se o exe tem Tcl/Tk para a janela de autorizacao.
        try:
            import tkinter

            tkinter.Tcl().eval("info patchlevel")
        except Exception as exc:  # noqa: BLE001
            print(f"tkinter indisponivel: {exc}")
            return CONSENT_UI_NO_TK
        print("tkinter ok")
        return 0
    if args.consent_ui:
        # Aberto pelo servico na sessao do usuario: mostra a janela e devolve a resposta no codigo de saida.
        try:
            seconds = max(5, min(300, int(args.consent_ui[1])))
        except ValueError:
            seconds = REMOTE_CONSENT_TIMEOUT_SECONDS
        try:
            return run_consent_window(decode_consent_arg(args.consent_ui[0]), seconds)
        except Exception:  # noqa: BLE001 - qualquer falha: o servico cai na caixa simples
            return CONSENT_UI_FAILED
    if args.install_package is not None:
        version_tuple(args.package_version)
        if not re.fullmatch(r"[a-fA-F0-9]{64}", args.package_sha256):
            parser.error("--install-package exige --package-sha256 valido")
        installer_log = args.installer_log or LOG_DIR / f"installer-{int(time.time())}.log"
        return run_install_package(
            configure_logging(args.debug, RUNNER_LOG_NAME),
            args.install_package, args.package_version, args.package_sha256, installer_log,
        )
    if args.watchdog:
        return run_watchdog(configure_logging(args.debug, "watchdog.log"))
    if args.configure:
        if args.config is None or not args.installed_version:
            parser.error("--configure exige --config e --installed-version")
        return configure_service(args.config, args.installed_version)
    if args.start_wallpaper_clients:
        return start_wallpaper_clients(configure_logging(args.debug))
    if args.run_once:
        with SingleInstance():
            return check_once(configure_logging(args.debug), manual=True, command=COMMAND_CHECK)
    if args.service:
        return run_service_dispatcher()
    parser.error("selecione --service, --run-once, --configure ou --version")
    return 2


if __name__ == "__main__":
    try:
        raise SystemExit(main())
    except Exception:
        try:
            configure_logging(False).exception("Ativa Unified Updater encerrou com erro.")
        finally:
            raise SystemExit(2)

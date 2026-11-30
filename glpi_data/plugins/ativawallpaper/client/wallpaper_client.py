"""Ativa Wallpaper Client for Windows 10/11.

The installed process runs in the interactive user's session.  The GLPI
Inventory deployment process only calls ``--install`` as SYSTEM/admin.
"""

from __future__ import annotations

import argparse
import ctypes
from contextlib import contextmanager
import hashlib
import hmac
import ipaddress
import json
import logging
from logging.handlers import RotatingFileHandler
import os
from pathlib import Path
import platform
import random
import re
import shutil
import socket
import ssl
import subprocess
import sys
import time
import uuid
from typing import Any, Callable
from urllib import error, parse, request

if os.name == "nt":
    import winreg
else:  # pragma: no cover - imported only to make unit tests platform-neutral
    winreg = None  # type: ignore[assignment]


CLIENT_VERSION = "1.8.1"
SERVER_HOSTNAME = "chamados.ativalocacao.com.br"
# Endereco de reserva publicado pelo Cloudflare Tunnel: usado so quando o
# principal (rede interna/VPN) nao responde. As atualizacoes (/updates) nao
# passam por ele e continuam so pela VPN.
FALLBACK_SERVER_HOSTNAME = "api.ativalocacao.com.br"
PRIMARY_TIMEOUT_SECONDS = 12      # sem VPN o IP interno nao responde: nao espera 30 s
FALLBACK_RECHECK_SECONDS = 600    # usando a reserva, tenta o principal de novo a cada 10 min
_FALLBACK_STATE = {"until": 0.0}  # ate quando (monotonic) a reserva e a primeira opcao
# Segredo exigido pelo GLPI/Cloudflare no endereco de reserva (cabecalho X-Ativa-Key).
# Vem do bootstrap (api_gate_key) e fica no client.json.
_GATE = {"key": ""}


def set_gate_key(value: Any) -> None:
    key = str(value or "").strip().lower()
    _GATE["key"] = key if re.fullmatch(r"[a-f0-9]{32,128}", key) else ""
PRODUCT_DIR = Path(os.environ.get("PROGRAMDATA", r"C:\ProgramData")) / "AtivaLocacao" / "Wallpaper"
EXECUTABLE_NAME = "AtivaWallpaperClient.exe"
UPDATER_EXECUTABLE_NAME = "AtivaWallpaperUpdater.exe"
UPDATE_RESTART_FLAG = PRODUCT_DIR / "update-restart.flag"
RUN_KEY = r"SOFTWARE\Microsoft\Windows\CurrentVersion\Run"
RUN_VALUE = "AtivaWallpaperClient"
LOGON_TASK_NAME = "Ativa Wallpaper Logon"
PRODUCT_KEY = r"SOFTWARE\AtivaLocacao\Wallpaper"
STOP_EVENT_NAME = r"Global\AtivaWallpaperClientStop"
MAX_JSON_BYTES = 1024 * 1024
MAX_WALLPAPER_BYTES = 100 * 1024 * 1024
SPI_SETDESKWALLPAPER = 0x0014
SPI_GETDESKWALLPAPER = 0x0073
SPIF_UPDATEINIFILE = 0x01
SPIF_SENDCHANGE = 0x02
ERROR_ALREADY_EXISTS = 183
# Inicio da sessao: espera a area de trabalho existir e reaplica o wallpaper
# guardado na hora e de novo depois (o Explorer ainda repinta nos primeiros
# segundos). Nada disso depende de rede/VPN.
DESKTOP_WAIT_SECONDS = 90
SESSION_START_REAPPLY_DELAYS = (0, 20)
# Conferencia local (sem rede) entre as consultas ao servidor: sem VPN, as
# consultas falham e o intervalo cresce ate 15 min; o wallpaper nao pode
# ficar errado esse tempo todo.
LOCAL_CHECK_SECONDS = 60
# Ultimo wallpaper valido do computador (qualquer usuario): quem nunca
# sincronizou com a VPN ainda recebe a imagem definida no GLPI.
MACHINE_RECORD_NAME = "current.json"
MACHINE_RECORD_FIELDS = ("distribution_enabled", "wallpaper_path", "sha256", "style", "lock_change",
                         "wallpaper_version", "config_revision", "rollout_id")


if os.name == "nt":
    from ctypes import wintypes

    _kernel32 = ctypes.WinDLL("kernel32", use_last_error=True)
    _kernel32.CreateMutexW.argtypes = [wintypes.LPVOID, wintypes.BOOL, wintypes.LPCWSTR]
    _kernel32.CreateMutexW.restype = wintypes.HANDLE
    _kernel32.CreateEventW.argtypes = [wintypes.LPVOID, wintypes.BOOL, wintypes.BOOL, wintypes.LPCWSTR]
    _kernel32.CreateEventW.restype = wintypes.HANDLE
    _kernel32.OpenEventW.argtypes = [wintypes.DWORD, wintypes.BOOL, wintypes.LPCWSTR]
    _kernel32.OpenEventW.restype = wintypes.HANDLE
    _kernel32.SetEvent.argtypes = [wintypes.HANDLE]
    _kernel32.SetEvent.restype = wintypes.BOOL
    _kernel32.WaitForSingleObject.argtypes = [wintypes.HANDLE, wintypes.DWORD]
    _kernel32.WaitForSingleObject.restype = wintypes.DWORD
    _kernel32.CloseHandle.argtypes = [wintypes.HANDLE]
    _kernel32.CloseHandle.restype = wintypes.BOOL
    _kernel32.MoveFileExW.argtypes = [wintypes.LPCWSTR, wintypes.LPCWSTR, wintypes.DWORD]
    _kernel32.MoveFileExW.restype = wintypes.BOOL
    _kernel32.GetCurrentProcessId.restype = wintypes.DWORD
    _kernel32.ProcessIdToSessionId.argtypes = [wintypes.DWORD, ctypes.POINTER(wintypes.DWORD)]
    _kernel32.ProcessIdToSessionId.restype = wintypes.BOOL
else:
    _kernel32 = None


class ClientError(RuntimeError):
    def __init__(self, code: str, message: str, *, retriable: bool = True) -> None:
        super().__init__(message)
        self.code = code
        self.retriable = retriable


class CloseAfterEmitRotatingFileHandler(RotatingFileHandler):
    """Avoid keeping client log files locked between polling cycles on Windows."""

    def emit(self, record: logging.LogRecord) -> None:
        try:
            super().emit(record)
        finally:
            self.close()


def normalize_server_url(value: str) -> str:
    value = value.strip().rstrip("/")
    parsed = parse.urlparse(value)
    if parsed.scheme.lower() != "https" or not parsed.hostname or parsed.username or parsed.password or parsed.query or parsed.fragment:
        raise ClientError("INVALID_SERVER_URL", "Server URL must use HTTPS and a hostname", retriable=False)
    try:
        ipaddress.ip_address(parsed.hostname)
    except ValueError:
        pass
    else:
        raise ClientError("INVALID_SERVER_URL", "IP addresses are not accepted; use the certificate hostname", retriable=False)
    if parsed.hostname.lower() != SERVER_HOSTNAME:
        raise ClientError("INVALID_SERVER_URL", f"Server hostname must be {SERVER_HOSTNAME}", retriable=False)
    if not parsed.path.endswith("/plugins/ativawallpaper/api/v1"):
        raise ClientError("INVALID_SERVER_URL", "Server URL does not point to the Ativa Wallpaper v1 API", retriable=False)
    return value


def bounded_interval(value: Any, minimum: int = 60, maximum: int = 86400) -> int:
    try:
        result = int(value)
    except (TypeError, ValueError):
        result = 900
    return max(minimum, min(maximum, result))


def compare_versions(left: str, right: str) -> int:
    def parts(value: str) -> tuple[int, ...]:
        numbers = []
        for item in value.split("."):
            numeric = "".join(character for character in item if character.isdigit())
            numbers.append(int(numeric or 0))
        return tuple(numbers)

    left_parts, right_parts = parts(left), parts(right)
    width = max(len(left_parts), len(right_parts))
    left_parts += (0,) * (width - len(left_parts))
    right_parts += (0,) * (width - len(right_parts))
    return (left_parts > right_parts) - (left_parts < right_parts)


def wallpaper_registry_values(style: str) -> tuple[str, str]:
    values = {
        "center": ("0", "0"),
        "tile": ("0", "1"),
        "stretch": ("2", "0"),
        "fit": ("6", "0"),
        "fill": ("10", "0"),
        "span": ("22", "0"),
    }
    if style not in values:
        raise ClientError("INVALID_STYLE", f"Unsupported wallpaper style: {style}", retriable=False)
    return values[style]


def sha256_file(path: Path) -> str:
    digest = hashlib.sha256()
    with path.open("rb") as handle:
        for chunk in iter(lambda: handle.read(1024 * 1024), b""):
            digest.update(chunk)
    return digest.hexdigest()


def atomic_write_json(path: Path, data: dict[str, Any]) -> None:
    path.parent.mkdir(parents=True, exist_ok=True)
    temporary = path.with_name(path.name + ".tmp")
    with temporary.open("w", encoding="utf-8", newline="\n") as handle:
        json.dump(data, handle, ensure_ascii=False, indent=2, sort_keys=True)
        handle.write("\n")
        handle.flush()
        os.fsync(handle.fileno())
    os.replace(temporary, path)


def load_json(path: Path) -> dict[str, Any]:
    try:
        if path.stat().st_size > MAX_JSON_BYTES:
            raise ClientError("INVALID_CONFIG", f"JSON file is too large: {path.name}", retriable=False)
        with path.open("r", encoding="utf-8") as handle:
            value = json.load(handle)
    except ClientError:
        raise
    except (OSError, json.JSONDecodeError) as exc:
        raise ClientError("INVALID_CONFIG", f"Cannot read {path.name}: {exc}", retriable=False) from exc
    if not isinstance(value, dict):
        raise ClientError("INVALID_CONFIG", f"{path.name} must contain a JSON object", retriable=False)
    return value


def should_download(server: dict[str, Any], local: dict[str, Any]) -> bool:
    if not server.get("enabled"):
        return False
    return bool(
        server.get("force_reapply")
        or local.get("wallpaper_version") != server.get("wallpaper_version")
        or local.get("config_revision") != server.get("config_revision")
        or local.get("sha256") != server.get("sha256")
        or not local.get("wallpaper_path")
    )


def user_key() -> str:
    identity = "\\".join(filter(None, [os.environ.get("USERDOMAIN"), current_username()]))
    return hashlib.sha256(identity.encode("utf-8", "replace")).hexdigest()[:16]


def current_username() -> str:
    """Return the interactive Windows account without its domain prefix."""
    return str(os.environ.get("USERNAME") or os.environ.get("USER") or "").strip()


def machine_guid() -> str:
    if os.name != "nt" or winreg is None:
        raise ClientError("WINDOWS_REQUIRED", "MachineGuid is available only on Windows", retriable=False)
    try:
        with winreg.OpenKey(winreg.HKEY_LOCAL_MACHINE, r"SOFTWARE\Microsoft\Cryptography", 0, winreg.KEY_READ | winreg.KEY_WOW64_64KEY) as key:
            value, _ = winreg.QueryValueEx(key, "MachineGuid")
            return str(value)
    except OSError as exc:
        raise ClientError("MACHINE_GUID_ERROR", f"Cannot read MachineGuid: {exc}", retriable=False) from exc


def windows_product_name() -> str:
    if os.name != "nt" or winreg is None:
        return platform.platform()
    try:
        with winreg.OpenKey(winreg.HKEY_LOCAL_MACHINE, r"SOFTWARE\Microsoft\Windows NT\CurrentVersion", 0, winreg.KEY_READ | winreg.KEY_WOW64_64KEY) as key:
            value, _ = winreg.QueryValueEx(key, "ProductName")
            return str(value)
    except OSError:
        return platform.platform()


def ensure_supported_windows(allow_server: bool = False) -> None:
    if os.name != "nt":
        raise ClientError("WINDOWS_REQUIRED", "Ativa Wallpaper Client supports Windows only", retriable=False)
    if not allow_server and "server" in windows_product_name().lower():
        raise ClientError("WINDOWS_SERVER_EXCLUDED", "Windows Server is excluded by configuration", retriable=False)


def is_admin() -> bool:
    if os.name != "nt":
        return False
    try:
        return bool(ctypes.windll.shell32.IsUserAnAdmin())
    except (AttributeError, OSError):
        return False


def attach_parent_console() -> None:
    """Attach a console for diagnostic switches in a PyInstaller windowed EXE."""
    if os.name != "nt":
        return
    try:
        ctypes.windll.kernel32.AttachConsole(-1)  # ATTACH_PARENT_PROCESS
        if sys.stdout is None:
            sys.stdout = open("CONOUT$", "w", encoding="utf-8", buffering=1)  # type: ignore[assignment]
        if sys.stderr is None:
            sys.stderr = open("CONOUT$", "w", encoding="utf-8", buffering=1)  # type: ignore[assignment]
    except OSError:
        # Running from Explorer has no parent console; file logging remains active.
        pass


class SameOriginRedirectHandler(request.HTTPRedirectHandler):
    def __init__(self, origin: tuple[str, str, int | None]) -> None:
        self.origin = origin

    @staticmethod
    def _origin(url: str) -> tuple[str, str, int | None]:
        parsed = parse.urlparse(url)
        return parsed.scheme.lower(), (parsed.hostname or "").lower(), parsed.port

    def redirect_request(self, req: request.Request, fp: Any, code: int, msg: str, headers: Any, newurl: str) -> request.Request | None:
        if self._origin(newurl) != self.origin:
            raise ClientError("UNSAFE_REDIRECT", "Server attempted a cross-origin redirect", retriable=False)
        return super().redirect_request(req, fp, code, msg, headers, newurl)


def fallback_server_url(server: str) -> str:
    """Mesmo caminho da API no endereco de reserva (api.ativalocacao.com.br)."""
    parsed = parse.urlparse(server)
    return parsed._replace(netloc=FALLBACK_SERVER_HOSTNAME).geturl()


class ApiClient:
    def __init__(self, server: str, token: str | None = None, timeout: int = 30) -> None:
        self.server = normalize_server_url(server)
        self.fallback_server = fallback_server_url(self.server)
        self.token = token
        self.timeout = timeout
        context = ssl.create_default_context()
        self.opener = self._build_opener(self.server, context)
        self.fallback_opener = self._build_opener(self.fallback_server, context)

    @staticmethod
    def _build_opener(base: str, context: ssl.SSLContext) -> Any:
        parsed = parse.urlparse(base)
        origin = (parsed.scheme.lower(), (parsed.hostname or "").lower(), parsed.port)
        return request.build_opener(SameOriginRedirectHandler(origin), request.HTTPSHandler(context=context))

    def _routes(self, suffix: str) -> list[tuple[str, Any, int]]:
        """Bases a tentar, em ordem: (base, opener, timeout)."""
        if suffix.startswith("/updates"):
            return [(self.server, self.opener, self.timeout)]
        primary = (self.server, self.opener, min(self.timeout, PRIMARY_TIMEOUT_SECONDS))
        fallback = (self.fallback_server, self.fallback_opener, self.timeout)
        if time.monotonic() < _FALLBACK_STATE["until"]:
            return [fallback, primary]
        return [primary, fallback]

    def _remember(self, base: str) -> None:
        _FALLBACK_STATE["until"] = time.monotonic() + FALLBACK_RECHECK_SECONDS if base == self.fallback_server else 0.0

    def _suffix(self, url: str) -> str | None:
        for base in (self.server, self.fallback_server):
            if url == base or url.startswith(base + "/"):
                return url[len(base):]
        return None

    def _headers(self) -> dict[str, str]:
        headers = {"Accept": "application/json", "User-Agent": f"AtivaWallpaperClient/{CLIENT_VERSION}"}
        if _GATE["key"]:
            headers["X-Ativa-Key"] = _GATE["key"]
        if self.token:
            headers["Authorization"] = f"Bearer {self.token}"
            # Some Apache CGI/FastCGI configurations hide Authorization from
            # PHP. Keep the standard header and duplicate only the opaque
            # plugin token in a dedicated HTTPS header as a compatibility
            # fallback.
            headers["X-Ativa-Client-Token"] = self.token
        return headers

    def _json_request(self, method: str, url: str, payload: dict[str, Any] | None = None, etag: str | None = None) -> tuple[int, dict[str, Any] | None, str | None]:
        suffix = self._suffix(url)
        if suffix is None:
            return self._json_request_once(method, url, self.opener, self.timeout, payload, etag)
        last: ClientError | None = None
        for base, opener, timeout in self._routes(suffix):
            try:
                result = self._json_request_once(method, base + suffix, opener, timeout, payload, etag)
            except ClientError as exc:
                # So falha de conexao troca de endereco; erro HTTP e resposta do servidor.
                if exc.code != "SERVER_UNAVAILABLE":
                    raise
                last = exc
                continue
            self._remember(base)
            return result
        assert last is not None
        raise last

    def _json_request_once(self, method: str, url: str, opener: Any, timeout: int, payload: dict[str, Any] | None = None, etag: str | None = None) -> tuple[int, dict[str, Any] | None, str | None]:
        headers = self._headers()
        body = None
        if payload is not None:
            body = json.dumps(payload, ensure_ascii=False, separators=(",", ":")).encode("utf-8")
            headers["Content-Type"] = "application/json"
        if etag:
            headers["If-None-Match"] = f'"{etag}"'
        req = request.Request(url, data=body, headers=headers, method=method)
        try:
            with opener.open(req, timeout=timeout) as response:
                raw = response.read(MAX_JSON_BYTES + 1)
                if len(raw) > MAX_JSON_BYTES:
                    raise ClientError("RESPONSE_TOO_LARGE", "JSON response exceeds 1 MiB")
                if not str(response.headers.get("Content-Type", "")).lower().startswith("application/json"):
                    raise ClientError("INVALID_CONTENT_TYPE", "Server did not return JSON")
                try:
                    decoded = json.loads(raw.decode("utf-8"))
                except (UnicodeDecodeError, json.JSONDecodeError) as exc:
                    raise ClientError("INVALID_JSON", "Server returned invalid JSON") from exc
                if not isinstance(decoded, dict):
                    raise ClientError("INVALID_JSON", "Server JSON root is not an object")
                return int(response.status), decoded, _clean_etag(response.headers.get("ETag"))
        except error.HTTPError as exc:
            if exc.code == 304:
                return 304, None, _clean_etag(exc.headers.get("ETag")) or etag
            message = f"HTTP {exc.code}"
            try:
                raw = exc.read(8192)
                decoded = json.loads(raw.decode("utf-8"))
                message = str(decoded.get("error", {}).get("message", message))[:300]
            except (OSError, UnicodeDecodeError, json.JSONDecodeError, AttributeError):
                pass
            raise ClientError(f"HTTP_{exc.code}", message, retriable=exc.code >= 500 or exc.code in (408, 429)) from exc
        except ClientError:
            raise
        except (error.URLError, TimeoutError, OSError) as exc:
            raise ClientError("SERVER_UNAVAILABLE", f"Servidor inacessivel (verifique se o PC esta sem rede, VPN ou suspenso): {exc}") from exc

    def register(self, secret: str, identity: dict[str, str]) -> str:
        payload = dict(identity)
        payload["registration_secret"] = secret
        status, data, _ = self._json_request("POST", self.server + "/register", payload)
        token = data.get("client_token") if data else None
        if status != 201 or not isinstance(token, str) or len(token) < 32:
            raise ClientError("REGISTRATION_FAILED", "Server did not return a valid client token")
        return token

    def get_config(self, etag: str | None) -> tuple[dict[str, Any] | None, str | None]:
        status, data, response_etag = self._json_request("GET", self.server + "/config", etag=etag)
        return (None, response_etag) if status == 304 else (data, response_etag)

    def report(self, payload: dict[str, Any]) -> None:
        status, _, _ = self._json_request("POST", self.server + "/status", payload)
        if status != 202:
            raise ClientError("STATUS_REJECTED", f"Unexpected status response: {status}")

    def heartbeat(self, payload: dict[str, Any]) -> None:
        status, _, _ = self._json_request("POST", self.server + "/heartbeat", payload)
        if status != 202:
            raise ClientError("HEARTBEAT_REJECTED", f"Unexpected heartbeat response: {status}")

    def check_updates(self, payload: dict[str, Any]) -> list[dict[str, Any]]:
        status, data, _ = self._json_request("POST", self.server + "/updates/check", payload)
        if status != 200 or not isinstance(data, dict) or not isinstance(data.get("updates"), list):
            raise ClientError("UPDATE_CHECK_REJECTED", f"Unexpected update check response: {status}")
        return [item for item in data["updates"] if isinstance(item, dict)]

    def report_update(self, payload: dict[str, Any]) -> None:
        status, _, _ = self._json_request("POST", self.server + "/updates/status", payload)
        if status != 202:
            raise ClientError("UPDATE_STATUS_REJECTED", f"Unexpected update status response: {status}")

    def download(
        self,
        url: str,
        destination: Path,
        expected_sha256: str,
        expected_size: int | None = None,
        *,
        maximum_bytes: int = MAX_WALLPAPER_BYTES,
        allowed_content_types: tuple[str, ...] = ("image/jpeg", "image/png"),
    ) -> None:
        suffix = self._suffix(url)
        if suffix is None:
            raise ClientError("UNSAFE_DOWNLOAD_URL", "Wallpaper download URL has a different origin", retriable=False)
        last: ClientError | None = None
        for base, opener, timeout in self._routes(suffix):
            try:
                self._download_once(base + suffix, opener, timeout, destination, expected_sha256, expected_size,
                                    maximum_bytes=maximum_bytes, allowed_content_types=allowed_content_types)
            except ClientError as exc:
                if exc.code != "SERVER_UNAVAILABLE":
                    raise
                last = exc
                continue
            self._remember(base)
            return
        assert last is not None
        raise last

    def _download_once(
        self,
        url: str,
        opener: Any,
        timeout: int,
        destination: Path,
        expected_sha256: str,
        expected_size: int | None,
        *,
        maximum_bytes: int,
        allowed_content_types: tuple[str, ...],
    ) -> None:
        if not expected_sha256 or len(expected_sha256) != 64:
            raise ClientError("INVALID_SHA256", "Server supplied an invalid SHA-256", retriable=False)
        maximum = max(1, int(maximum_bytes))
        if expected_size is not None and (expected_size < 1 or expected_size > maximum):
            raise ClientError("INVALID_FILESIZE", "Server supplied an invalid file size", retriable=False)

        destination.parent.mkdir(parents=True, exist_ok=True)
        temporary = destination.with_name(destination.name + ".part")
        req = request.Request(url, headers=self._headers(), method="GET")
        digest = hashlib.sha256()
        total = 0
        try:
            with opener.open(req, timeout=max(timeout, 60) if timeout >= self.timeout else timeout) as response, temporary.open("wb") as handle:
                content_type = str(response.headers.get("Content-Type", "")).split(";", 1)[0].lower()
                if content_type not in allowed_content_types:
                    raise ClientError("INVALID_CONTENT_TYPE", "Server returned an unexpected file type")
                content_length = response.headers.get("Content-Length")
                if content_length and int(content_length) > maximum:
                    raise ClientError("DOWNLOAD_TOO_LARGE", "Download exceeds the client safety limit", retriable=False)
                while True:
                    chunk = response.read(1024 * 1024)
                    if not chunk:
                        break
                    total += len(chunk)
                    if total > maximum:
                        raise ClientError("DOWNLOAD_TOO_LARGE", "Download exceeds the client safety limit", retriable=False)
                    digest.update(chunk)
                    handle.write(chunk)
                handle.flush()
                os.fsync(handle.fileno())
            if expected_size is not None and total != expected_size:
                raise ClientError("DOWNLOAD_INCOMPLETE", f"Expected {expected_size} bytes, received {total}")
            if not hmac.compare_digest(digest.hexdigest(), expected_sha256.lower()):
                raise ClientError("HASH_MISMATCH", "Downloaded file SHA-256 does not match")
            os.replace(temporary, destination)
        except ClientError:
            _safe_unlink(temporary)
            raise
        except error.HTTPError as exc:
            _safe_unlink(temporary)
            raise ClientError("DOWNLOAD_FAILED", f"File download failed: {exc}") from exc
        except (error.URLError, ConnectionError, socket.timeout) as exc:
            # Sem conexao com este endereco: o chamador tenta o de reserva.
            _safe_unlink(temporary)
            raise ClientError("SERVER_UNAVAILABLE", f"Servidor inacessivel: {exc}") from exc
        except (TimeoutError, OSError, ValueError) as exc:
            _safe_unlink(temporary)
            raise ClientError("DOWNLOAD_FAILED", f"File download failed: {exc}") from exc


def _clean_etag(value: str | None) -> str | None:
    if not value:
        return None
    value = value.strip()
    if value.startswith("W/"):
        value = value[2:]
    return value.strip('"') or None


def _safe_unlink(path: Path) -> None:
    try:
        path.unlink(missing_ok=True)
    except OSError:
        pass


def set_installation_acls(root: Path) -> None:
    """Protect executable/config while allowing users to update runtime data."""
    # Grant BEFORE removing inheritance (two calls): if the antivirus interrupts
    # in between (seen in the field), the folder never ends up with no
    # permissions at all - a state where not even administrators could enter
    # and every reinstall failed with "access denied".
    for arguments in (
        [
            "/grant:r",
            "*S-1-5-18:(OI)(CI)F",       # SYSTEM
            "*S-1-5-32-544:(OI)(CI)F",  # Administrators
            "*S-1-5-32-545:(OI)(CI)RX", # Users
        ],
        ["/inheritance:r"],
    ):
        root_acl = subprocess.run(
            ["icacls", str(root), *arguments],
            check=False,
            capture_output=True,
            creationflags=getattr(subprocess, "CREATE_NO_WINDOW", 0),
        )
        if root_acl.returncode != 0:
            raise ClientError("ACL_FAILED", "Could not protect the installation directory", retriable=False)

    for directory in (root / "data", root / "state", root / "logs"):
        directory.mkdir(parents=True, exist_ok=True)
        completed = subprocess.run(
            ["icacls", str(directory), "/grant:r", "*S-1-5-32-545:(OI)(CI)M"],
            check=False,
            capture_output=True,
            creationflags=getattr(subprocess, "CREATE_NO_WINDOW", 0),
        )
        if completed.returncode != 0:
            raise ClientError("ACL_FAILED", f"Could not grant user write access to {directory.name}", retriable=False)


def configure_logging(root: Path, debug: bool) -> logging.Logger:
    log_directory = root / "logs"
    log_directory.mkdir(parents=True, exist_ok=True)
    logger = logging.getLogger("AtivaWallpaperClient")
    for existing_handler in logger.handlers[:]:
        existing_handler.close()
        logger.removeHandler(existing_handler)
    logger.setLevel(logging.DEBUG if debug else logging.INFO)
    formatter = logging.Formatter("%(asctime)s %(levelname)s %(message)s", "%Y-%m-%d %H:%M:%S")
    handler = CloseAfterEmitRotatingFileHandler(
        log_directory / f"client-{user_key()}.log",
        maxBytes=5 * 1024 * 1024,
        backupCount=5,
        encoding="utf-8",
        delay=True,
    )
    handler.setFormatter(formatter)
    logger.addHandler(handler)
    if debug:
        console = logging.StreamHandler()
        console.setFormatter(formatter)
        logger.addHandler(console)
    return logger


def apply_wallpaper(path: Path, style: str) -> None:
    if os.name != "nt" or winreg is None:
        raise ClientError("WINDOWS_REQUIRED", "Wallpaper application requires Windows", retriable=False)
    wallpaper_style, tile_wallpaper = wallpaper_registry_values(style)
    try:
        with winreg.CreateKeyEx(winreg.HKEY_CURRENT_USER, r"Control Panel\Desktop", 0, winreg.KEY_SET_VALUE) as key:
            winreg.SetValueEx(key, "Wallpaper", 0, winreg.REG_SZ, str(path))
            winreg.SetValueEx(key, "WallpaperStyle", 0, winreg.REG_SZ, wallpaper_style)
            winreg.SetValueEx(key, "TileWallpaper", 0, winreg.REG_SZ, tile_wallpaper)
        result = ctypes.windll.user32.SystemParametersInfoW(
            SPI_SETDESKWALLPAPER,
            0,
            str(path),
            SPIF_UPDATEINIFILE | SPIF_SENDCHANGE,
        )
        if not result:
            raise ctypes.WinError()
    except OSError as exc:
        raise ClientError("WALLPAPER_APPLY_FAILED", f"SystemParametersInfoW failed: {exc}") from exc


def desktop_is_ready() -> bool:
    """Explorer ja criou a area de trabalho (Progman) e a barra de tarefas."""
    if os.name != "nt":
        return True
    user32 = ctypes.windll.user32
    return bool(user32.FindWindowW("Progman", None)) and bool(user32.FindWindowW("Shell_TrayWnd", None))


def displayed_wallpaper_mtime() -> float | None:
    """Quando o Windows gravou a imagem que esta na tela (TranscodedWallpaper).

    Toda troca de wallpaper - inclusive sincronizacao de tema da conta, tema
    do Windows ou o Explorer repintando a imagem antiga apos o logon - regrava
    esse arquivo, mesmo quando o caminho no registro continua sendo o nosso.
    """
    appdata = os.environ.get("APPDATA")
    if os.name != "nt" or not appdata:
        return None
    try:
        return (Path(appdata) / "Microsoft" / "Windows" / "Themes" / "TranscodedWallpaper").stat().st_mtime
    except OSError:
        return None


def wallpaper_is_current(path: Path, style: str) -> bool:
    """Check the wallpaper actually displayed by the interactive Windows user."""
    if os.name != "nt" or winreg is None:
        return False
    buffer = ctypes.create_unicode_buffer(32768)
    try:
        result = ctypes.windll.user32.SystemParametersInfoW(
            SPI_GETDESKWALLPAPER,
            len(buffer),
            buffer,
            0,
        )
        if not result or not buffer.value:
            return False
        expected_path = os.path.normcase(os.path.normpath(str(path)))
        current_path = os.path.normcase(os.path.normpath(buffer.value))
        if expected_path != current_path:
            return False

        expected_style, expected_tile = wallpaper_registry_values(style)
        with winreg.OpenKey(winreg.HKEY_CURRENT_USER, r"Control Panel\Desktop", 0, winreg.KEY_READ) as key:
            current_style, _ = winreg.QueryValueEx(key, "WallpaperStyle")
            current_tile, _ = winreg.QueryValueEx(key, "TileWallpaper")
        return str(current_style) == expected_style and str(current_tile) == expected_tile
    except OSError:
        return False


def manage_lock_policy(lock_change: bool, wallpaper_path: Path | None, style: str, state: dict[str, Any]) -> None:
    if os.name != "nt" or winreg is None:
        return
    owned: dict[str, dict[str, Any]] = state.setdefault("owned_policy_values", {})
    targets: dict[str, tuple[str, str | int, int]] = {}
    try:
        if lock_change and wallpaper_path is not None:
            style_value, _ = wallpaper_registry_values(style)
            targets = {
                "policy_wallpaper": (r"Software\Microsoft\Windows\CurrentVersion\Policies\System", str(wallpaper_path), winreg.REG_SZ),
                "policy_style": (r"Software\Microsoft\Windows\CurrentVersion\Policies\System", style_value, winreg.REG_SZ),
                "no_change": (r"Software\Microsoft\Windows\CurrentVersion\Policies\ActiveDesktop", 1, winreg.REG_DWORD),
            }

            # Treat the three values as one policy unit. If any value belongs
            # to an external GPO, leave that policy untouched and rely on the
            # periodic compliance check instead.
            for marker, (key_path, _value, _value_type) in targets.items():
                value_name = {"policy_wallpaper": "Wallpaper", "policy_style": "WallpaperStyle", "no_change": "NoChangingWallPaper"}[marker]
                current_exists, current_value = _read_registry_value(key_path, value_name)
                if current_exists and (marker not in owned or current_value != owned[marker].get("value")):
                    _remove_owned_policy_values(owned)
                    state["policy_enforced"] = False
                    state["policy_error"] = "Uma politica externa ja controla o wallpaper deste usuario."
                    return

        for marker, (key_path, value, value_type) in targets.items():
            value_name = {"policy_wallpaper": "Wallpaper", "policy_style": "WallpaperStyle", "no_change": "NoChangingWallPaper"}[marker]
            current_exists, current_value = _read_registry_value(key_path, value_name)
            if marker in owned:
                # Update only values that are still equal to what this client last wrote.
                if current_exists and current_value != owned[marker].get("value"):
                    owned.pop(marker, None)
                    continue
            elif current_exists:
                # Never overwrite a GPO or policy created by another administrator.
                continue
            with winreg.CreateKeyEx(winreg.HKEY_CURRENT_USER, key_path, 0, winreg.KEY_SET_VALUE) as key:
                winreg.SetValueEx(key, value_name, 0, value_type, value)
            owned[marker] = {"key": key_path, "name": value_name, "value": value}

        if not lock_change:
            _remove_owned_policy_values(owned)
        state["policy_enforced"] = bool(lock_change and len(owned) == len(targets))
        state.pop("policy_error", None)
    except OSError as exc:
        # Policy keys can be ACL-protected by Windows or a domain GPO. The
        # wallpaper application itself must still succeed; periodic polling
        # provides the fallback enforcement in that case.
        state["policy_enforced"] = False
        state["policy_error"] = f"Nao foi possivel gravar a politica do Windows: {exc}"


def _remove_owned_policy_values(owned: dict[str, dict[str, Any]]) -> None:
    assert winreg is not None
    for marker, item in list(owned.items()):
        current_exists, current_value = _read_registry_value(str(item["key"]), str(item["name"]))
        if not current_exists or current_value != item.get("value"):
            owned.pop(marker, None)
            continue
        if current_exists:
            try:
                with winreg.OpenKey(winreg.HKEY_CURRENT_USER, str(item["key"]), 0, winreg.KEY_SET_VALUE) as key:
                    winreg.DeleteValue(key, str(item["name"]))
                owned.pop(marker, None)
            except FileNotFoundError:
                owned.pop(marker, None)


def _read_registry_value(key_path: str, value_name: str) -> tuple[bool, Any]:
    assert winreg is not None
    try:
        with winreg.OpenKey(winreg.HKEY_CURRENT_USER, key_path, 0, winreg.KEY_READ) as key:
            value, _ = winreg.QueryValueEx(key, value_name)
            return True, value
    except FileNotFoundError:
        return False, None


class WallpaperClient:
    def __init__(
        self,
        root: Path = PRODUCT_DIR,
        *,
        debug: bool = False,
        api_factory: Callable[[str, str], ApiClient] = lambda server, token: ApiClient(server, token),
        apply_function: Callable[[Path, str], None] = apply_wallpaper,
        policy_function: Callable[[bool, Path | None, str, dict[str, Any]], None] = manage_lock_policy,
        current_function: Callable[[Path, str], bool] = wallpaper_is_current,
        displayed_mtime_function: Callable[[], float | None] = displayed_wallpaper_mtime,
    ) -> None:
        self.root = root
        self.data_dir = root / "data"
        self.machine_record_path = self.data_dir / MACHINE_RECORD_NAME
        self.displayed_mtime_function = displayed_mtime_function
        self.state_path = root / "state" / f"state-{user_key()}.json"
        self.config_path = root / "client.json"
        self.logger = configure_logging(root, debug)
        self.api_factory = api_factory
        self.apply_function = apply_function
        self.policy_function = policy_function
        self.current_function = current_function

    def identity(self) -> dict[str, str]:
        return {
            "hostname": socket.gethostname(),
            "machine_guid": machine_guid(),
            "username": os.environ.get("USERNAME") or os.environ.get("USER") or "",
            "client_version": CLIENT_VERSION,
            "os_version": windows_product_name(),
        }

    def load_config(self) -> dict[str, Any]:
        config = load_json(self.config_path)
        if config.get("verify_tls") is False:
            raise ClientError("TLS_VERIFICATION_DISABLED", "TLS verification cannot be disabled", retriable=False)
        config["server"] = normalize_server_url(str(config.get("server", "")))
        set_gate_key(config.get("api_gate_key"))
        token = config.get("client_token")
        if not isinstance(token, str) or len(token) < 32:
            raise ClientError("MISSING_CLIENT_TOKEN", "Client is not registered; redeploy the bootstrap", retriable=False)
        return config

    def load_state(self) -> dict[str, Any]:
        if not self.state_path.exists():
            return {}
        return load_json(self.state_path)

    def save_machine_record(self, state: dict[str, Any]) -> None:
        """Guarda o wallpaper valido para os outros usuarios deste computador."""
        if state.get("distribution_enabled") is False:
            record: dict[str, Any] = {"distribution_enabled": False}
        elif state.get("wallpaper_path") and len(str(state.get("sha256", ""))) == 64:
            record = {key: state[key] for key in MACHINE_RECORD_FIELDS if key in state}
        else:
            return
        try:
            if self.machine_record_path.is_file() and load_json(self.machine_record_path) == record:
                return
            self.data_dir.mkdir(parents=True, exist_ok=True)
            atomic_write_json(self.machine_record_path, record)
        except (ClientError, OSError):
            self.logger.debug("Could not save the machine wallpaper record", exc_info=True)

    def load_state_or_machine_record(self) -> dict[str, Any]:
        """Estado deste usuario; sem ele, o ultimo wallpaper valido do computador.

        Antes, um usuario que nunca tinha sincronizado com a VPN (perfil novo,
        outra pessoa no mesmo computador) nao tinha o que reaplicar e ficava
        com o wallpaper antigo ate conectar.
        """
        state = self.load_state()
        if state:
            return state
        try:
            record = load_json(self.machine_record_path) if self.machine_record_path.is_file() else {}
        except ClientError:
            return {}
        if record.get("distribution_enabled") is False:
            return {"distribution_enabled": False}
        path_value = record.get("wallpaper_path")
        if not path_value:
            return {}
        # So imagens da pasta de dados do produto.
        try:
            if Path(str(path_value)).resolve().parent != self.data_dir.resolve():
                return {}
        except OSError:
            return {}
        state = {key: record[key] for key in MACHINE_RECORD_FIELDS if key in record}
        state["distribution_enabled"] = True
        self.logger.info("No wallpaper state for this user yet; using the machine record %s",
                         record.get("wallpaper_version", ""))
        return state

    def windows_repainted(self, state: dict[str, Any]) -> bool:
        """O Windows trocou a imagem da tela depois da nossa ultima aplicacao?

        A primeira conferencia apos aplicar so guarda a referencia (o Windows
        pode terminar de gravar a imagem alguns segundos depois); dai em
        diante, qualquer regravacao e de outra origem.
        """
        mtime = self.displayed_mtime_function()
        if mtime is None:
            return False
        baseline = state.get("displayed_mtime")
        if not isinstance(baseline, (int, float)):
            state["displayed_mtime"] = mtime
            return False
        return mtime > baseline + 1

    def apply_and_enforce(
        self,
        path: Path,
        style: str,
        lock_change: bool,
        state: dict[str, Any],
        *,
        force: bool = False,
    ) -> bool:
        changed = force or not self.current_function(path, style)
        if changed:
            # A policy created by this client would also block its own
            # SystemParametersInfo call. Temporarily release only the values
            # recorded as ours, apply, and restore the lock immediately.
            self.policy_function(False, None, style, state)
            self.apply_function(path, style)
            # Nova referencia da imagem na tela na proxima conferencia.
            state.pop("displayed_mtime", None)
        self.policy_function(lock_change, path, style, state)
        if state.get("policy_error"):
            self.logger.warning("Wallpaper policy fallback: %s", state["policy_error"])
        return changed

    def enforce_cached_wallpaper(self, state: dict[str, Any], *, force: bool = False) -> bool:
        """Reapply the last verified image without any network access.

        force=True reapplies even when Windows already reports our file: right
        after logon Explorer may still paint its own cached copy of the PREVIOUS
        image while the registry already points to ours, so the check alone
        said "current" and the old wallpaper stayed until the server (VPN)
        forced a reapply. Returns True only for a real drift (reported once).
        """
        if not state.get("distribution_enabled", bool(state.get("wallpaper_path"))):
            return False
        path_value = state.get("wallpaper_path")
        expected_hash = str(state.get("sha256", "")).lower()
        if not path_value or len(expected_hash) != 64:
            return False
        path = Path(str(path_value))
        if not path.is_file() or sha256_file(path) != expected_hash:
            # Force the next request to return the complete configuration so
            # the missing/corrupt cache can be downloaded again.
            state.pop("config_etag", None)
            return False
        style = str(state.get("style", "fill"))
        changed = not self.current_function(path, style)
        if not changed and not force and self.windows_repainted(state):
            # Caminho certo no registro, mas o Windows pintou outra imagem.
            changed = True
            self.logger.warning("Windows repainted the desktop with another image; reapplying")
        self.apply_and_enforce(
            path,
            style,
            bool(state.get("lock_change")),
            state,
            force=force or changed,
        )
        if changed:
            state["last_apply"] = time.strftime("%Y-%m-%dT%H:%M:%S%z")
            state["status_pending"] = True
            self.mark_apply_event(state, "drift_corrected")
            self.logger.warning("Wallpaper drift detected and corrected")
        return changed

    def enforce_at_session_start(self, stop: "StopEvent",
                                 delays: tuple[int, ...] = SESSION_START_REAPPLY_DELAYS,
                                 desktop_ready: Callable[[], bool] | None = None) -> None:
        """Start of the user session: put the cached wallpaper on screen BEFORE
        any server check (no VPN needed). Waits for the desktop to exist and
        reapplies again a little later, because Explorer/theme sync can still
        repaint the previous image during the first seconds of the logon."""
        ready = desktop_ready or desktop_is_ready
        deadline = time.monotonic() + DESKTOP_WAIT_SECONDS
        while not ready() and time.monotonic() < deadline:
            if stop.wait(1):
                return
        for delay in delays:
            if delay and stop.wait(delay):
                return
            state = self.load_state_or_machine_record()
            if not state:
                return
            try:
                self.enforce_cached_wallpaper(state, force=True)
            except (ClientError, OSError):
                self.logger.exception("Could not reapply the cached wallpaper at session start")
            atomic_write_json(self.state_path, state)
        self.logger.info("Cached wallpaper reapplied at session start (no network needed)")

    @staticmethod
    def report_success(api: ApiClient, identity: dict[str, str], state: dict[str, Any]) -> None:
        api.report({
            **identity,
            "wallpaper_version": state["wallpaper_version"],
            "wallpaper_sha256": state["sha256"],
            "rollout_id": state.get("rollout_id", ""),
            "apply_reason": state.get("apply_reason", ""),
            "apply_event_id": state.get("apply_event_id", ""),
            "lock_change": bool(state.get("lock_change")),
            "policy_enforced": bool(state.get("policy_enforced")),
            "status": "success",
        })

    @staticmethod
    def mark_apply_event(state: dict[str, Any], reason: str) -> None:
        state["apply_reason"] = reason
        state["apply_event_id"] = uuid.uuid4().hex

    @staticmethod
    def finish_apply_event(state: dict[str, Any]) -> None:
        state.pop("apply_reason", None)
        state.pop("apply_event_id", None)

    def wait_and_enforce(self, stop: "StopEvent", seconds: float) -> bool:
        """Espera ate a proxima consulta ao servidor conferindo o wallpaper
        localmente a cada minuto (sem rede). True se pediram para parar."""
        deadline = time.monotonic() + max(0.0, float(seconds))
        while True:
            remaining = deadline - time.monotonic()
            if remaining <= 0:
                return False
            if stop.wait(min(LOCAL_CHECK_SECONDS, remaining)):
                return True
            if deadline - time.monotonic() <= 1:
                return False  # a consulta ao servidor ja vai conferir
            try:
                state = self.load_state_or_machine_record()
                if not state:
                    continue
                before = json.dumps(state, sort_keys=True, default=str)
                self.enforce_cached_wallpaper(state)
                if json.dumps(state, sort_keys=True, default=str) != before:
                    atomic_write_json(self.state_path, state)
            except Exception:
                self.logger.exception("Local wallpaper check failed")

    def sync_once(self) -> tuple[int, int]:
        state = self.load_state_or_machine_record()
        # Reapply the last verified image BEFORE any network operation, including
        # config validation. A laptop can log on without VPN/Internet for days.
        corrected = False
        try:
            corrected = self.enforce_cached_wallpaper(state)
        except (ClientError, OSError):
            # A stale policy must not prevent fetching a corrected configuration.
            self.logger.exception("Could not restore the locally cached wallpaper")
        if state:
            atomic_write_json(self.state_path, state)
        config = self.load_config()
        identity = self.identity()
        api = self.api_factory(config["server"], config["client_token"])
        self.logger.info("Checking server configuration")
        server, response_etag = api.get_config(state.get("config_etag"))
        if server is None:
            self.logger.info("Configuration unchanged (HTTP 304)")
            state["last_cycle_action"] = "drift_corrected" if corrected else "already_current"
            if state.get("status_pending") and state.get("wallpaper_version") and state.get("sha256"):
                atomic_write_json(self.state_path, state)
                self.report_success(api, identity, state)
                state["status_pending"] = False
                self.finish_apply_event(state)
            atomic_write_json(self.state_path, state)
            self.save_machine_record(state)
            return bounded_interval(state.get("poll_interval_seconds", 900)), bounded_interval(state.get("poll_jitter_seconds", 120), 0, 3600)

        interval = bounded_interval(server.get("poll_interval_seconds"))
        jitter = bounded_interval(server.get("poll_jitter_seconds", 120), 0, 3600)
        minimum_client = str(server.get("minimum_client_version", "1.0.0"))
        if compare_versions(CLIENT_VERSION, minimum_client) < 0:
            self.logger.warning("Client %s is below minimum server version %s; schedule a GLPI Inventory upgrade", CLIENT_VERSION, minimum_client)
        state["poll_interval_seconds"] = interval
        state["poll_jitter_seconds"] = jitter

        if not server.get("enabled"):
            self.policy_function(False, None, "fill", state)
            state["distribution_enabled"] = False
            state["lock_change"] = False
            state["config_revision"] = server.get("config_revision", "")
            state["rollout_id"] = server.get("rollout_id", "")
            state["config_etag"] = response_etag
            self.logger.info("Distribution is disabled; keeping current wallpaper")
            state["last_cycle_action"] = "disabled"
            atomic_write_json(self.state_path, state)
            self.save_machine_record(state)
            return interval, jitter

        required = ("wallpaper_version", "download_url", "sha256", "style", "mime_type", "filesize")
        if any(key not in server for key in required):
            raise ClientError("INVALID_SERVER_CONFIG", "Server configuration is missing wallpaper fields")
        style = str(server["style"])
        wallpaper_registry_values(style)
        expected_hash = str(server["sha256"]).lower()
        requested_apply = should_download(server, state)
        previous_version = str(state.get("wallpaper_version", ""))
        self.data_dir.mkdir(parents=True, exist_ok=True)
        extension = ".png" if server["mime_type"] == "image/png" else ".jpg"
        safe_version = "".join(character if character.isalnum() or character in ".-_" else "_" for character in str(server["wallpaper_version"]))[:64]
        destination = self.data_dir / f"wallpaper-{safe_version}{extension}"
        previous_path = Path(str(state.get("wallpaper_path", ""))) if state.get("wallpaper_path") else None
        cached_path: Path | None = None
        for candidate in (destination, previous_path):
            if candidate is not None and candidate.is_file() and sha256_file(candidate) == expected_hash:
                cached_path = candidate
                break

        downloaded = False
        if cached_path is None:
            self.logger.info("Downloading wallpaper version %s", server["wallpaper_version"])
            staged = self.data_dir / "wallpaper.download"
            api.download(str(server["download_url"]), staged, expected_hash, int(server["filesize"]))
            self.logger.info("SHA256 verified")
            os.replace(staged, destination)
            cached_path = destination
            downloaded = True

        previous_style = str(state.get("style", "fill"))
        previous_lock = bool(state.get("lock_change"))
        try:
            applied = self.apply_and_enforce(
                cached_path,
                style,
                bool(server.get("lock_change")),
                state,
                force=requested_apply,
            )
        except Exception as exc:
            if downloaded:
                _safe_unlink(destination)
            if previous_path is not None and previous_path.is_file() and previous_path != cached_path:
                try:
                    self.apply_function(previous_path, previous_style)
                    self.policy_function(previous_lock, previous_path, previous_style, state)
                except Exception:
                    pass
            if isinstance(exc, ClientError):
                raise
            raise ClientError("WALLPAPER_APPLY_FAILED", f"Wallpaper application failed: {exc}") from exc

        state.update({
            "wallpaper_version": str(server["wallpaper_version"]),
            "config_revision": str(server.get("config_revision", "")),
            "rollout_id": str(server.get("rollout_id", "")),
            "sha256": expected_hash,
            "style": style,
            "wallpaper_path": str(cached_path),
            "distribution_enabled": True,
            "lock_change": bool(server.get("lock_change")),
            "config_etag": response_etag,
        })
        if applied or server.get("force_reapply"):
            state["last_apply"] = time.strftime("%Y-%m-%dT%H:%M:%S%z")
            state["status_pending"] = True
            if server.get("force_reapply"):
                self.mark_apply_event(state, "forced_applied")
            elif previous_version == "":
                self.mark_apply_event(state, "initial_applied")
            elif requested_apply:
                self.mark_apply_event(state, "configuration_applied")
            else:
                self.mark_apply_event(state, "drift_corrected")
        atomic_write_json(self.state_path, state)
        if state.get("status_pending"):
            state["last_cycle_action"] = str(state.get("apply_reason", "already_current"))
            self.report_success(api, identity, state)
            state["status_pending"] = False
            self.finish_apply_event(state)
            atomic_write_json(self.state_path, state)
            self.logger.info("Wallpaper applied and status sent")
        else:
            state["last_cycle_action"] = "already_current"
            atomic_write_json(self.state_path, state)
            self.logger.info("Wallpaper is already current: %s", server["wallpaper_version"])
        self.save_machine_record(state)
        return interval, jitter

    def report_heartbeat(self, wait_seconds: int, cycle_action: str | None = None) -> None:
        try:
            config = self.load_config()
            state = self.load_state()
            api = self.api_factory(config["server"], config["client_token"])
            api.heartbeat({
                **self.identity(),
                "next_check_seconds": max(5, min(86400, int(wait_seconds))),
                "cycle_action": cycle_action or str(state.get("last_cycle_action", "already_current")),
            })
        except Exception:
            self.logger.warning("Could not report next synchronization time", exc_info=True)

    def report_error(self, exc: ClientError) -> None:
        try:
            config = self.load_config()
            state = self.load_state()
            api = self.api_factory(config["server"], config["client_token"])
            api.report({
                **self.identity(),
                "wallpaper_version": state.get("wallpaper_version", ""),
                "wallpaper_sha256": state.get("sha256", ""),
                "rollout_id": state.get("rollout_id", ""),
                "status": "error",
                "error_code": exc.code[:64],
                "message": str(exc)[:500],
            })
        except Exception:
            self.logger.debug("Could not report error to server", exc_info=True)


class SingleInstance:
    def __init__(self) -> None:
        self.handle: int | None = None

    def __enter__(self) -> "SingleInstance":
        if os.name != "nt":
            return self
        assert _kernel32 is not None
        name = "Local\\AtivaWallpaperClient-" + user_key()
        self.handle = _kernel32.CreateMutexW(None, False, name)
        if not self.handle:
            raise ClientError("MUTEX_FAILED", "Cannot create instance mutex", retriable=False)
        if ctypes.get_last_error() == ERROR_ALREADY_EXISTS:
            _kernel32.CloseHandle(self.handle)
            self.handle = None
            sys.exit(0)
        return self

    def __exit__(self, *_: Any) -> None:
        if self.handle and os.name == "nt":
            assert _kernel32 is not None
            _kernel32.CloseHandle(self.handle)


@contextmanager
def windows_security_attributes(sddl: str):
    class SecurityAttributes(ctypes.Structure):
        _fields_ = [("length", wintypes.DWORD), ("descriptor", wintypes.LPVOID), ("inherit", wintypes.BOOL)]

    advapi = ctypes.WinDLL("advapi32", use_last_error=True)
    advapi.ConvertStringSecurityDescriptorToSecurityDescriptorW.argtypes = [
        wintypes.LPCWSTR, wintypes.DWORD, ctypes.POINTER(wintypes.LPVOID), ctypes.POINTER(wintypes.DWORD),
    ]
    advapi.ConvertStringSecurityDescriptorToSecurityDescriptorW.restype = wintypes.BOOL
    descriptor = wintypes.LPVOID()
    if not advapi.ConvertStringSecurityDescriptorToSecurityDescriptorW(sddl, 1, ctypes.byref(descriptor), None):
        raise ctypes.WinError(ctypes.get_last_error())
    try:
        yield SecurityAttributes(ctypes.sizeof(SecurityAttributes), descriptor, False)
    finally:
        _kernel32.LocalFree.argtypes = [wintypes.LPVOID]
        _kernel32.LocalFree.restype = wintypes.LPVOID
        _kernel32.LocalFree(descriptor)


def protect_session_process() -> None:
    """Block Task Manager/taskkill by standard users, including the owner.

    OWNER RIGHTS removes the owner's implicit WRITE_DAC. Elevated admins and
    SYSTEM retain control; this does not pretend to protect against debug rights.
    """
    if os.name != "nt":
        return
    advapi = ctypes.WinDLL("advapi32", use_last_error=True)
    advapi.SetKernelObjectSecurity.argtypes = [wintypes.HANDLE, wintypes.DWORD, wintypes.LPVOID]
    advapi.SetKernelObjectSecurity.restype = wintypes.BOOL
    _kernel32.GetCurrentProcess.restype = wintypes.HANDLE
    with windows_security_attributes("D:P(A;;GA;;;SY)(A;;GA;;;BA)(A;;RC;;;OW)(A;;0x00101000;;;AU)") as attributes:
        if not advapi.SetKernelObjectSecurity(_kernel32.GetCurrentProcess(), 0x4, attributes.descriptor):
            raise ctypes.WinError(ctypes.get_last_error())


class StopEvent:
    def __init__(self, flag_path: Path = PRODUCT_DIR / "uninstall.flag") -> None:
        self.handle: int | None = None
        self.flag_path = flag_path
        if os.name == "nt":
            assert _kernel32 is not None
            # Users may wait, but only SYSTEM/elevated administrators can signal
            # the stop event. A standard user's OpenEvent(EVENT_MODIFY_STATE)
            # must not be enough to close every user's wallpaper client.
            with windows_security_attributes("D:P(A;;GA;;;SY)(A;;GA;;;BA)(A;;RC;;;OW)(A;;0x00100000;;;AU)") as attributes:
                self.handle = _kernel32.CreateEventW(ctypes.byref(attributes), True, False, STOP_EVENT_NAME)
            if not self.handle:
                self.handle = _kernel32.OpenEventW(0x00100000, False, STOP_EVENT_NAME)
            if not self.handle:
                raise ClientError("STOP_EVENT_FAILED", "Cannot open protected stop event")

    def wait(self, seconds: int) -> bool:
        deadline = time.monotonic() + max(0, seconds)
        while True:
            if self.flag_path.exists():
                return True
            remaining = deadline - time.monotonic()
            if remaining <= 0:
                return False
            slice_seconds = min(2.0, remaining)
            if self.handle and os.name == "nt":
                assert _kernel32 is not None
                if _kernel32.WaitForSingleObject(self.handle, int(slice_seconds * 1000)) == 0:
                    return True
            else:
                time.sleep(slice_seconds)

    def close(self) -> None:
        if self.handle and os.name == "nt":
            assert _kernel32 is not None
            _kernel32.CloseHandle(self.handle)


def _bootstrap_values(args: argparse.Namespace) -> dict[str, Any]:
    values: dict[str, Any] = {}
    if args.bootstrap_config:
        values.update(load_json(Path(args.bootstrap_config).resolve()))
    if args.server:
        values["server"] = args.server
    if args.registration_secret:
        values["registration_secret"] = args.registration_secret
    if values.get("verify_tls") is False:
        raise ClientError("TLS_VERIFICATION_DISABLED", "Bootstrap cannot disable TLS verification", retriable=False)
    values["server"] = normalize_server_url(str(values.get("server", "")))
    set_gate_key(values.get("api_gate_key"))
    secret = values.get("registration_secret")
    if not isinstance(secret, str) or len(secret) < 32:
        raise ClientError("MISSING_REGISTRATION_SECRET", "Bootstrap registration secret is missing", retriable=False)
    pilot = str(values.get("pilot_hostname", "")).strip()
    if pilot and socket.gethostname().lower() != pilot.lower():
        raise ClientError("PILOT_SCOPE_MISMATCH", f"This package is restricted to pilot {pilot}", retriable=False)
    return values


def reusable_client_token(root: Path, server: str, logger: logging.Logger, api_factory=ApiClient) -> str | None:
    """Keep the current registration when reinstalling (upgrade or rollback).

    Unified packages embed the bootstrap registration secret that was valid
    when they were built. Reusing a token the server still accepts lets an
    older package reinstall after that secret has been rotated.
    """
    path = root / "client.json"
    if not path.is_file():
        return None
    try:
        existing = load_json(path)
        token = existing.get("client_token")
        if not isinstance(token, str) or len(token) < 32:
            return None
        if normalize_server_url(str(existing.get("server", ""))) != server:
            return None
    except ClientError as exc:
        logger.info("Existing registration cannot be reused (%s); registering again", exc.code)
        return None
    try:
        api_factory(server, token).get_config(None)
    except ClientError as exc:
        if exc.retriable:
            # Server unreachable or overloaded (timeout, 5xx): the token cannot be
            # checked, but aborting would fail the whole unified installation.
            # The client keeps using it and re-registers later if it is rejected.
            logger.warning("Server unavailable (%s); keeping the existing registration", exc.code)
            return token
        logger.info("Existing registration cannot be reused (%s); registering again", exc.code)
        return None
    return token


def register_with_retries(
    api: Any, secret: str, identity: dict[str, str], logger: logging.Logger,
    delays: tuple[float, ...] = (5, 15, 30), sleep: Callable[[float], None] = time.sleep,
) -> str:
    """Register a new computer, retrying transient network failures."""
    for attempt in range(len(delays) + 1):
        try:
            return api.register(secret, identity)
        except ClientError as exc:
            if not exc.retriable or attempt >= len(delays):
                raise
            logger.warning("Registration failed (%s); retrying in %s seconds", exc.code, delays[attempt])
            sleep(delays[attempt])
    raise ClientError("REGISTRATION_FAILED", "Registration failed")


def _rename_out_of_the_way(destination: Path) -> Path | None:
    """Move an in-use executable aside so the new one can take its path.

    Windows refuses to delete or overwrite a running .exe, but it does allow
    renaming it: the loaded image keeps pointing at the same file under the new
    name. The Ativa Updater already relies on this to replace its own service
    binary. Returns the new path, or None when even the rename is refused.
    """
    retired = destination.with_name(
        destination.name + ".old-" + time.strftime("%Y%m%d%H%M%S")
    )
    try:
        os.rename(destination, retired)
    except OSError:
        return None

    # Agenda a remocao para o proximo boot, quando nada mais segura o arquivo.
    # Mesmo padrao que o desinstalador ja usa; se falhar, a proxima instalacao
    # limpa em _purge_retired_executables.
    if os.name == "nt" and _kernel32 is not None:
        try:
            movefile_delay_until_reboot = 0x4
            _kernel32.MoveFileExW(str(retired), None, movefile_delay_until_reboot)
        except OSError:
            pass
    return retired


def _purge_retired_executables(destination: Path) -> None:
    """Delete leftovers from previous upgrades, once nothing holds them anymore."""
    try:
        for retired in destination.parent.glob(destination.name + ".old-*"):
            _safe_unlink(retired)
    except OSError:
        pass


def replace_executable(staged: Path, destination: Path, attempts: int = 30, delay_seconds: float = 1.0) -> None:
    """Replace the client executable, waiting for stopping clients to release it."""
    _purge_retired_executables(destination)

    last_error: OSError | None = None
    for attempt in range(attempts):
        try:
            os.replace(staged, destination)
            return
        except OSError as exc:
            last_error = exc
            if attempt + 1 < attempts:
                time.sleep(delay_seconds)

    # O cliente em execucao nao liberou o arquivo dentro do prazo. Isso acontece
    # com versoes antigas, que nao conhecem o evento Global\...Stop enviado por
    # _signal_stop(), e com um cliente preso numa chamada de rede longa: em
    # ambos os casos esperar mais nao resolve.
    #
    # Renomear o executavel em uso libera o caminho sem depender da cooperacao
    # dele. O processo antigo segue rodando a partir do arquivo renomeado ate
    # sair; a proxima instalacao apaga o que sobrou.
    if destination.exists():
        retired = _rename_out_of_the_way(destination)
        if retired is not None:
            try:
                os.replace(staged, destination)
                return
            except OSError as exc:
                last_error = exc
                # Devolve o nome original: melhor um cliente antigo funcionando
                # do que nenhum executavel no lugar.
                try:
                    os.rename(retired, destination)
                except OSError:
                    pass

    _safe_unlink(staged)
    raise ClientError("CLIENT_REPLACE_FAILED", f"Could not replace the running client: {last_error}", retriable=False)


def logon_task_xml(executable: Path) -> str:
    from xml.sax.saxutils import escape
    return f'''<?xml version="1.0" encoding="UTF-16"?>
<Task version="1.2" xmlns="http://schemas.microsoft.com/windows/2004/02/mit/task">
  <Triggers><LogonTrigger><Enabled>true</Enabled></LogonTrigger></Triggers>
  <Principals><Principal id="User"><GroupId>S-1-5-32-545</GroupId><RunLevel>LeastPrivilege</RunLevel></Principal></Principals>
  <Settings><MultipleInstancesPolicy>Parallel</MultipleInstancesPolicy>
    <DisallowStartIfOnBatteries>false</DisallowStartIfOnBatteries><StopIfGoingOnBatteries>false</StopIfGoingOnBatteries>
    <ExecutionTimeLimit>PT0S</ExecutionTimeLimit><Enabled>true</Enabled></Settings>
  <Actions Context="User"><Exec><Command>{escape(str(executable))}</Command></Exec></Actions>
</Task>'''


def install_logon_task(executable: Path) -> None:
    import tempfile
    with tempfile.TemporaryDirectory(prefix="ativa-logon-") as directory:
        xml = Path(directory) / "logon.xml"
        xml.write_text(logon_task_xml(executable), encoding="utf-16")
        result = subprocess.run(["schtasks.exe", "/Create", "/F", "/TN", LOGON_TASK_NAME, "/XML", str(xml)],
                                capture_output=True, timeout=60,
                                creationflags=getattr(subprocess, "CREATE_NO_WINDOW", 0))
        if result.returncode:
            raise ClientError("LOGON_TASK_FAILED", "Could not register immediate wallpaper logon task")


def install_client(args: argparse.Namespace) -> None:
    ensure_supported_windows(bool(args.allow_windows_server))
    if not is_admin():
        raise ClientError("ADMIN_REQUIRED", "--install must run as SYSTEM or administrator", retriable=False)
    source = Path(sys.executable if getattr(sys, "frozen", False) else __file__).resolve()
    if source.suffix.lower() != ".exe":
        raise ClientError("FROZEN_BUILD_REQUIRED", "Installation requires the PyInstaller EXE", retriable=False)
    values = _bootstrap_values(args)
    root = PRODUCT_DIR
    root.mkdir(parents=True, exist_ok=True)
    set_installation_acls(root)
    logger = configure_logging(root, args.debug)
    logger.info("Starting installation of client %s", CLIENT_VERSION)

    identity = {
        "hostname": socket.gethostname(),
        "machine_guid": machine_guid(),
        "username": current_username(),
        "client_version": CLIENT_VERSION,
        "os_version": windows_product_name(),
    }
    token = reusable_client_token(root, values["server"], logger)
    if token is not None:
        logger.info("Existing client registration reused")
    else:
        try:
            # Force SChannel to fetch the Root CA so OpenSSL can find it
            subprocess.run(
                ["powershell.exe", "-NoProfile", "-NonInteractive", "-Command", f"try {{ Invoke-WebRequest -Uri '{values['server']}' -UseBasicParsing -TimeoutSec 5 }} catch {{}}"],
                creationflags=getattr(subprocess, "CREATE_NO_WINDOW", 0),
                timeout=10,
            )
        except Exception:
            pass
        token = register_with_retries(
            ApiClient(values["server"]), str(values["registration_secret"]), identity, logger
        )

    destination = root / EXECUTABLE_NAME
    _safe_unlink(root / "uninstall.flag")
    temporary = root / (EXECUTABLE_NAME + ".new")
    if source != destination.resolve():
        shutil.copy2(source, temporary)
        if destination.exists():
            # The flag tells running clients this is an update, so they keep the
            # wallpaper policy while exiting; the installer starts them again.
            atomic_write_json(UPDATE_RESTART_FLAG, {"version": CLIENT_VERSION, "created_at": time.time()})
        try:
            if destination.exists():
                _signal_stop()
            replace_executable(temporary, destination)
        finally:
            _safe_unlink(UPDATE_RESTART_FLAG)

    atomic_write_json(root / "client.json", {
        "server": values["server"],
        "client_token": token,
        "verify_tls": True,
        "allow_windows_server": bool(values.get("allow_windows_server", False)),
        "api_gate_key": _GATE["key"],
    })
    atomic_write_json(root / "version.json", {"client_version": CLIENT_VERSION, "installed_at": time.strftime("%Y-%m-%dT%H:%M:%S%z")})
    # Inicializacao automatica: chave Run + tarefa de logon, e o servico Ativa
    # Unified Updater (SYSTEM), que religa o cliente em cada sessao de usuario a
    # cada ~15 s (ensure_wallpaper_running). Visto em campo: o antivirus negou a
    # chave Run E a tarefa (WinError 5) e a instalacao inteira abortava - mas o
    # Updater ja garante o cliente no login. Nenhuma das duas falhas aborta.
    run_ok = _set_hklm_value(RUN_KEY, RUN_VALUE, f'"{destination}"', logger)
    _set_hklm_value(PRODUCT_KEY, "ClientVersion", CLIENT_VERSION, logger)
    _set_hklm_value(PRODUCT_KEY, "InstallPath", str(root), logger)
    try:
        install_logon_task(destination)
    except ClientError:
        if run_ok:
            logger.warning("Tarefa de logon nao registrada; o cliente inicia pela chave Run.")
        else:
            logger.warning("Chave Run e tarefa de logon bloqueadas; o cliente sera iniciado pelo "
                           "servico Ativa Unified Updater a cada login.")
    logger.info("Installation completed")


def _set_hklm_value(subkey: str, name: str, value: str, logger: logging.Logger) -> bool:
    """Grava REG_SZ em HKLM (64 bits). Nao regrava valor ja igual; acesso
    negado vira aviso no log (False) em vez de abortar a instalacao."""
    assert winreg is not None
    view = winreg.KEY_WOW64_64KEY
    try:
        with winreg.OpenKey(winreg.HKEY_LOCAL_MACHINE, subkey, 0, winreg.KEY_QUERY_VALUE | view) as key:
            current, kind = winreg.QueryValueEx(key, name)
            if kind == winreg.REG_SZ and current == value:
                return True
    except OSError:
        pass  # chave ou valor ainda nao existem
    try:
        with winreg.CreateKeyEx(winreg.HKEY_LOCAL_MACHINE, subkey, 0, winreg.KEY_SET_VALUE | view) as key:
            winreg.SetValueEx(key, name, 0, winreg.REG_SZ, value)
        return True
    except PermissionError as exc:
        logger.warning("Sem permissao para gravar HKLM\\%s\\%s (%s); seguindo.", subkey, name, exc)
        return False


def _signal_stop() -> None:
    if os.name != "nt":
        return
    assert _kernel32 is not None
    event_modify_state = 0x0002
    handle = _kernel32.OpenEventW(event_modify_state, False, STOP_EVENT_NAME)
    if handle:
        _kernel32.SetEvent(handle)
        _kernel32.CloseHandle(handle)


def _spawn_update_relauncher() -> None:
    updater = PRODUCT_DIR / UPDATER_EXECUTABLE_NAME
    if not updater.is_file():
        return
    try:
        subprocess.Popen(
            [str(updater), "--relaunch-client"],
            close_fds=True,
            creationflags=getattr(subprocess, "CREATE_NO_WINDOW", 0),
        )
    except OSError:
        pass


def uninstall_client(remove_wallpaper: bool, debug: bool) -> None:
    ensure_supported_windows(True)
    if not is_admin():
        raise ClientError("ADMIN_REQUIRED", "--uninstall must run as SYSTEM or administrator", retriable=False)
    root = PRODUCT_DIR
    logger = configure_logging(root, debug)
    logger.info("Starting uninstall")
    (root / "uninstall.flag").touch(exist_ok=True)
    _signal_stop()
    time.sleep(2)
    subprocess.run(["schtasks.exe", "/Delete", "/TN", LOGON_TASK_NAME, "/F"], check=False,
                   capture_output=True, creationflags=getattr(subprocess, "CREATE_NO_WINDOW", 0))
    subprocess.run(
        ["schtasks.exe", "/Delete", "/TN", "Ativa Wallpaper Updater", "/F"],
        check=False,
        capture_output=True,
        creationflags=getattr(subprocess, "CREATE_NO_WINDOW", 0),
    )
    assert winreg is not None
    try:
        with winreg.OpenKey(winreg.HKEY_LOCAL_MACHINE, RUN_KEY, 0, winreg.KEY_QUERY_VALUE | winreg.KEY_SET_VALUE | winreg.KEY_WOW64_64KEY) as key:
            current, _ = winreg.QueryValueEx(key, RUN_VALUE)
            if str(root / EXECUTABLE_NAME).lower() in str(current).lower():
                winreg.DeleteValue(key, RUN_VALUE)
    except FileNotFoundError:
        pass
    try:
        with winreg.OpenKey(winreg.HKEY_LOCAL_MACHINE, PRODUCT_KEY, 0, winreg.KEY_QUERY_VALUE | winreg.KEY_SET_VALUE | winreg.KEY_WOW64_64KEY) as key:
            installed_path, _ = winreg.QueryValueEx(key, "InstallPath")
            if str(installed_path).lower() == str(root).lower():
                for value_name in ("ClientVersion", "InstallPath"):
                    try:
                        winreg.DeleteValue(key, value_name)
                    except FileNotFoundError:
                        pass
        try:
            winreg.DeleteKeyEx(winreg.HKEY_LOCAL_MACHINE, PRODUCT_KEY, access=winreg.KEY_WOW64_64KEY)
        except (FileNotFoundError, OSError):
            pass
    except FileNotFoundError:
        pass

    try:
        state_path = root / "state" / f"state-{user_key()}.json"
        state = load_json(state_path) if state_path.exists() else {}
        manage_lock_policy(False, None, "fill", state)
    except Exception:
        logger.warning("Could not remove current user's owned policy values", exc_info=debug)

    for path in (root / "client.json", root / "version.json"):
        _safe_unlink(path)
    shutil.rmtree(root / "state", ignore_errors=True)
    if remove_wallpaper:
        shutil.rmtree(root / "data", ignore_errors=True)
    executable = root / EXECUTABLE_NAME
    if executable.exists():
        movefile_delay_until_reboot = 0x4
        assert _kernel32 is not None
        _kernel32.MoveFileExW(str(executable), None, movefile_delay_until_reboot)
    updater = root / UPDATER_EXECUTABLE_NAME
    if updater.exists():
        assert _kernel32 is not None
        _kernel32.MoveFileExW(str(updater), None, 0x4)
    logger.info("Uninstall completed; executable deletion may finish at reboot")


def current_session_id() -> int | None:
    if os.name != "nt":
        return None
    assert _kernel32 is not None
    session = wintypes.DWORD()
    if not _kernel32.ProcessIdToSessionId(_kernel32.GetCurrentProcessId(), ctypes.byref(session)):
        return None
    return int(session.value)


def run_client(once: bool, debug: bool) -> int:
    if current_session_id() == 0:
        # Session 0 hosts services and SYSTEM. A client there has no visible
        # desktop, would report the machine account as the user and keep the
        # real users' clients from being started by the installer.
        raise ClientError("INTERACTIVE_SESSION_REQUIRED", "The client must run in a logged-on user session", retriable=False)
    ensure_supported_windows(False)
    client = WallpaperClient(debug=debug)
    stop = StopEvent()
    backoff = [60, 120, 300, 900]
    failures = 0
    try:
        with SingleInstance():
            client.logger.info("Client started, version %s", CLIENT_VERSION)
            try:
                protect_session_process()
            except OSError:
                client.logger.exception("Could not protect wallpaper process from standard-user termination")
            if not once:
                # Logo apos ligar (VPN ainda desconectada): o wallpaper guardado
                # vai para a tela antes de qualquer consulta ao servidor.
                try:
                    client.enforce_at_session_start(stop)
                except Exception:
                    client.logger.exception("Session start wallpaper reapply failed")
            while True:
                try:
                    interval, jitter = client.sync_once()
                    failures = 0
                    if once:
                        return 0
                    wait_seconds = interval + random.randint(0, jitter)
                except ClientError as exc:
                    client.logger.error("%s %s", exc.code, exc)
                    client.report_error(exc)
                    if once:
                        return 2
                    wait_seconds = backoff[min(failures, len(backoff) - 1)]
                    failures += 1
                    client.report_heartbeat(wait_seconds, "error")
                else:
                    client.report_heartbeat(wait_seconds)
                if client.wait_and_enforce(stop, wait_seconds):
                    updateRestart = UPDATE_RESTART_FLAG.exists()
                    if updateRestart:
                        _spawn_update_relauncher()
                    try:
                        # A normal stop/logoff must preserve the persisted local
                        # policy for Explorer's next logon. Only uninstall owns
                        # the decision to remove it (not a process stop event).
                        if stop.flag_path.exists():
                            state = client.load_state()
                            client.policy_function(False, None, "fill", state)
                            atomic_write_json(client.state_path, state)
                    except Exception:
                        client.logger.warning("Could not remove owned policy values while stopping", exc_info=debug)
                    client.logger.info("Stop requested")
                    return 0
    finally:
        stop.close()


def build_parser() -> argparse.ArgumentParser:
    parser = argparse.ArgumentParser(description="Ativa Wallpaper Client")
    mode = parser.add_mutually_exclusive_group()
    mode.add_argument("--install", action="store_true", help="Install and register the client")
    mode.add_argument("--uninstall", action="store_true", help="Uninstall the client")
    mode.add_argument("--once", action="store_true", help="Run one synchronization and exit")
    parser.add_argument("--version", action="store_true", help="Show client version and exit")
    parser.add_argument("--version-file", help=argparse.SUPPRESS)
    parser.add_argument("--debug", action="store_true", help="Also write logs to the console")
    parser.add_argument("--server", help="HTTPS base URL of the v1 API (installation only)")
    parser.add_argument("--registration-secret", help="Bootstrap secret (prefer --bootstrap-config)")
    parser.add_argument("--bootstrap-config", help="Path to protected bootstrap JSON")
    parser.add_argument("--allow-windows-server", action="store_true", help=argparse.SUPPRESS)
    parser.add_argument("--remove-wallpaper", action="store_true", help="Remove cached wallpaper on uninstall")
    return parser


def main(argv: list[str] | None = None) -> int:
    raw_args = list(sys.argv[1:] if argv is None else argv)
    if any(option in raw_args for option in ("--debug", "--version", "--help", "-h")):
        attach_parent_console()
    args = build_parser().parse_args(raw_args)
    if args.version:
        print(CLIENT_VERSION)
        return 0
    if args.version_file:
        Path(args.version_file).write_text(CLIENT_VERSION + "\n", encoding="utf-8")
        return 0
    try:
        if args.install:
            install_client(args)
            return 0
        if args.uninstall:
            uninstall_client(args.remove_wallpaper, args.debug)
            return 0
        return run_client(args.once, args.debug)
    except ClientError as exc:
        if args.debug:
            print(f"ERROR {exc.code}: {exc}", file=sys.stderr)
        try:
            configure_logging(PRODUCT_DIR, args.debug).error("%s %s", exc.code, exc)
        except OSError:
            pass
        return 2
    except Exception as exc:
        if args.debug:
            print(f"ERROR INTERNAL_ERROR: {exc}", file=sys.stderr)
        try:
            configure_logging(PRODUCT_DIR, args.debug).exception("INTERNAL_ERROR")
        except OSError:
            pass
        return 3


if __name__ == "__main__":
    raise SystemExit(main())

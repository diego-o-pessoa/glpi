"""
Ativa Workspace - biblioteca da etapa ENTRA_LOGIN.

Funcoes puras usadas pelo servico Ativa Workspace:
  - leitura da config (api_url + token) gravada pelo instalador;
  - cliente da API do Workspace (token Bearer, so HTTPS);
  - leitura e avaliacao do `dsregcmd /status`.

O cliente pode receber um TAP de curta duracao e uso controlado para o ingresso
automatico. Ele existe apenas na resposta em memoria/arquivo efemero do helper;
nao e registrado. A prova final usa somente o que o Windows informa
(AzureAdJoined, DeviceId, TenantId).
"""

from __future__ import annotations

import json
import os
import re
import ssl
import subprocess
from pathlib import Path
from typing import Any
from urllib.request import HTTPSHandler, Request, build_opener

PROGRAM_DATA = Path(os.environ.get("PROGRAMDATA", r"C:\ProgramData"))
# Config e estado do servico: acesso so para SYSTEM e Administradores.
WORKSPACE_DIR = PROGRAM_DATA / "AtivaLocacao" / "Workspace"
CONFIG_PATH = WORKSPACE_DIR / "config.json"

GUID_RE = re.compile(r"^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$")


# --------------------------------------------------------------------------- #
#  Config e identidade
# --------------------------------------------------------------------------- #

def load_config(path: Path = CONFIG_PATH) -> dict[str, Any] | None:
    """{api_url, api_token} gravados pelo instalador, ou None se ausente/invalido."""
    try:
        config = json.loads(path.read_text("utf-8"))
    except (OSError, ValueError):
        return None
    if not isinstance(config, dict):
        return None
    api_url = str(config.get("api_url", ""))
    token = str(config.get("api_token", ""))
    if not api_url.startswith("https://") or not re.fullmatch(r"[a-fA-F0-9]{64}", token):
        return None
    return {"api_url": api_url.rstrip("/"), "api_token": token}


def machine_guid() -> str:
    """MachineGuid do registro, lido igual ao Ativa Updater (ramo de 64 bits)."""
    import winreg  # type: ignore

    with winreg.OpenKey(
        winreg.HKEY_LOCAL_MACHINE,
        r"SOFTWARE\Microsoft\Cryptography",
        0,
        winreg.KEY_READ | winreg.KEY_WOW64_64KEY,
    ) as key:
        value, _ = winreg.QueryValueEx(key, "MachineGuid")
        return str(value).strip().lower()


# --------------------------------------------------------------------------- #
#  dsregcmd
# --------------------------------------------------------------------------- #

def run_dsregcmd(timeout: int = 30) -> str:
    """Saida de `dsregcmd /status`, ou string vazia em erro."""
    try:
        completed = subprocess.run(
            ["dsregcmd", "/status"],
            capture_output=True, text=True, timeout=timeout,
            creationflags=getattr(subprocess, "CREATE_NO_WINDOW", 0),
        )
        return completed.stdout or ""
    except (OSError, subprocess.SubprocessError):
        return ""


def parse_dsregcmd(output: str) -> dict[str, str]:
    """So as chaves que interessam; a saida do dsregcmd nao tem credenciais."""
    wanted = {"AzureAdJoined", "DeviceId", "TenantId", "TenantName", "DomainJoined"}
    fields: dict[str, str] = {}
    for line in output.splitlines():
        key, sep, value = line.partition(":")
        if sep and key.strip() in wanted:
            fields[key.strip()] = value.strip()
    return fields


def evaluate_join(fields: dict[str, str], expected_tenant: str, expected_domain: str) -> tuple[bool, str]:
    """
    (ingressado_certo, motivo). O servidor valida de novo o TenantId: esta e so
    a checagem local antes de reportar SUCCESS.
    """
    if fields.get("AzureAdJoined", "").strip().upper() != "YES":
        return False, "AzureAdJoined diferente de YES"
    tenant_id = fields.get("TenantId", "").strip().lower()
    if not GUID_RE.fullmatch(tenant_id):
        return False, "TenantId ausente ou invalido"
    expected_tenant = (expected_tenant or "").strip().lower()
    if expected_tenant and tenant_id != expected_tenant:
        return False, "ingressado em outro tenant"
    expected_domain = (expected_domain or "").strip().lower()
    tenant_name = fields.get("TenantName", "").strip().lower()
    if not expected_tenant and expected_domain and tenant_name and expected_domain.split(".")[0] not in tenant_name:
        return False, "nome do tenant nao corresponde ao dominio esperado"
    return True, "ok"


# --------------------------------------------------------------------------- #
#  API do Workspace
# --------------------------------------------------------------------------- #

class WorkspaceApi:
    """Chamadas autenticadas por token Bearer. So HTTPS, com timeout."""

    def __init__(self, base_url: str, token: str, guid: str) -> None:
        self.base_url = base_url.rstrip("/")
        self.token = token
        self.machine_guid = guid
        self.opener = build_opener(HTTPSHandler(context=ssl.create_default_context()))

    def _request(self, method: str, path: str, payload: dict | None = None, timeout: int = 20) -> tuple[int, Any]:
        data = json.dumps(payload).encode("utf-8") if payload is not None else None
        request = Request(self.base_url + path, data=data, method=method)
        request.add_header("Authorization", f"Bearer {self.token}")
        request.add_header("Accept", "application/json")
        if data is not None:
            request.add_header("Content-Type", "application/json")
        try:
            with self.opener.open(request, timeout=timeout) as response:
                raw = response.read(65536)
                return getattr(response, "status", 200), (json.loads(raw.decode("utf-8")) if raw else None)
        except Exception as exc:  # noqa: BLE001 - erro vira (status, corpo do erro)
            status = getattr(exc, "code", 0)
            status = int(status) if isinstance(status, int) else 0
            body = None
            if status and hasattr(exc, "read"):
                try:
                    body = json.loads(exc.read(8192).decode("utf-8"))
                except Exception:  # noqa: BLE001
                    body = None
            return status, body

    def next_step(self) -> tuple[int, dict | None]:
        """200 = etapa; 204 = nada a fazer; outros = erro (ver corpo)."""
        status, body = self._request("GET", f"/machines/{self.machine_guid}/step")
        return status, body if isinstance(body, dict) else None

    def progress(self, step_id: int, substate: str, log: str = "") -> bool:
        status, _ = self._request("POST", f"/steps/{step_id}/progress", {"substate": substate, "log": log[:200]})
        return status in (200, 202)

    def result(self, step_id: int, result: str, message: str = "", meta: dict | None = None) -> bool:
        payload: dict[str, Any] = {"result": result, "message": message[:200]}
        payload.update(meta or {})
        status, _ = self._request("POST", f"/steps/{step_id}/result", payload)
        return status in (200, 202)

    def send_result(self, step_id: int, result: str, message: str = "") -> int:
        """Como result(), mas devolve o HTTP status (0 = sem conexao com o servidor)."""
        status, _ = self._request("POST", f"/steps/{step_id}/result", {"result": result, "message": message[:200]})
        return status

    def request_tap(self, step_id: int) -> tuple[dict | None, str]:
        """Pede um TAP ao servidor. Retorna (dados, motivo-do-erro-se-houver)."""
        status, body = self._request("POST", f"/steps/{step_id}/tap", {}, timeout=60)
        if status == 200 and isinstance(body, dict) and body.get("tap"):
            return body, ""
        return None, describe_http_error(status, body)

    def report_inventory(self, data: dict) -> bool:
        """Envia o inventario da maquina (programas, discos, memoria, processos)."""
        status, _ = self._request("POST", f"/machines/{self.machine_guid}/inventory", data, timeout=30)
        return status in (200, 202)

    def next_action(self) -> dict | None:
        """Proxima acao pendente da maquina (ex.: desinstalar), ou None."""
        status, body = self._request("GET", f"/machines/{self.machine_guid}/action")
        return body if status == 200 and isinstance(body, dict) else None

    def report_action(self, action_id: int, ok: bool, message: str = "", details: dict | None = None) -> bool:
        body: dict = {"ok": ok, "message": message[:250]}
        if details:
            body["details"] = fit_details(details)
        status, _ = self._request("POST", f"/machines/{self.machine_guid}/actions/{action_id}/result", body)
        if status not in (200, 202) and "details" in body:
            # servidor antigo (limite menor): manda so o resultado
            status, _ = self._request("POST", f"/machines/{self.machine_guid}/actions/{action_id}/result",
                                      {"ok": ok, "message": message[:250]})
        return status in (200, 202)

    def certificate_payload(self, action_id: int) -> tuple[dict | None, str]:
        """.pfx (base64) e senha do certificado da acao, so para esta maquina. Nunca logar."""
        request = Request(f"{self.base_url}/machines/{self.machine_guid}/actions/{action_id}/certificate",
                          data=b"{}", method="POST")
        request.add_header("Authorization", f"Bearer {self.token}")
        request.add_header("Accept", "application/json")
        request.add_header("Content-Type", "application/json")
        try:
            with self.opener.open(request, timeout=60) as response:
                body = json.loads(response.read(8 * 1024 * 1024).decode("utf-8"))
        except Exception as exc:  # noqa: BLE001 - erro vira mensagem curta, sem conteudo
            status = getattr(exc, "code", 0)
            try:
                body = json.loads(exc.read(4096).decode("utf-8")) if hasattr(exc, "read") else None
            except Exception:  # noqa: BLE001
                body = None
            return None, describe_http_error(status, body)
        if isinstance(body, dict) and body.get("pfx"):
            return body, ""
        return None, "resposta sem certificado"

    def signature_payload(self, action_id: int) -> tuple[dict | None, str]:
        """Assinatura a gravar (Ativa Assinatura), so para esta maquina."""
        request = Request(f"{self.base_url}/machines/{self.machine_guid}/actions/{action_id}/signature",
                          data=b"{}", method="POST")
        request.add_header("Authorization", f"Bearer {self.token}")
        request.add_header("Accept", "application/json")
        request.add_header("Content-Type", "application/json")
        try:
            with self.opener.open(request, timeout=60) as response:
                body = json.loads(response.read(4 * 1024 * 1024).decode("utf-8"))
        except Exception as exc:  # noqa: BLE001
            status = getattr(exc, "code", 0)
            try:
                body = json.loads(exc.read(4096).decode("utf-8")) if hasattr(exc, "read") else None
            except Exception:  # noqa: BLE001
                body = None
            return None, describe_http_error(status, body)
        if isinstance(body, dict) and body.get("html"):
            return body, ""
        return None, "resposta sem assinatura"

    def signature_read(self, action_id: int, result: dict) -> tuple[bool, str]:
        """Manda ao GLPI a assinatura atual lida (com o HTML; endereco proprio, ate 6 MB)."""
        data = json.dumps(result, ensure_ascii=False).encode("utf-8")
        request = Request(f"{self.base_url}/machines/{self.machine_guid}/actions/{action_id}/signature-read",
                          data=data, method="POST")
        request.add_header("Authorization", f"Bearer {self.token}")
        request.add_header("Accept", "application/json")
        request.add_header("Content-Type", "application/json")
        try:
            with self.opener.open(request, timeout=60) as response:
                response.read(4096)
        except Exception as exc:  # noqa: BLE001
            status = getattr(exc, "code", 0)
            try:
                body = json.loads(exc.read(4096).decode("utf-8")) if hasattr(exc, "read") else None
            except Exception:  # noqa: BLE001
                body = None
            return False, describe_http_error(status, body)
        return True, ""

    def vpn_credentials(self, step_id: int) -> tuple[dict | None, str]:
        """Usuario/senha da VPN da etapa OpenVPN (so para esta maquina). Nunca logar."""
        status, body = self._request("POST", f"/steps/{step_id}/vpn-credentials",
                                     {"machine_guid": self.machine_guid}, timeout=30)
        if status == 200 and isinstance(body, dict) and body.get("username") and body.get("password"):
            return body, ""
        return None, describe_http_error(status, body)

    def download_vpn_profile(self, step_id: int, dest: Path, timeout: int = 300) -> tuple[bool, str, str]:
        """Baixa o .zip do perfil do OpenVPN (mesmo contrato do download_installer)."""
        return self.download_installer(step_id, dest, timeout,
                                       path=f"/steps/{step_id}/vpn-profile?guid={self.machine_guid}")

    def download_installer(self, step_id: int, dest: Path, timeout: int = 600, path: str = "") -> tuple[bool, str, str]:
        """
        Baixa o instalador da etapa para `dest`. Retorna (ok, sha256_do_servidor,
        erro). O SHA-256 vem no cabecalho X-Installer-Sha256 (o chamador confere).
        """
        request = Request(self.base_url + (path or f"/steps/{step_id}/installer"), method="GET")
        request.add_header("Authorization", f"Bearer {self.token}")
        try:
            with self.opener.open(request, timeout=timeout) as response:
                sha256 = str(response.headers.get("X-Installer-Sha256", "")).strip().lower()
                with open(dest, "wb") as handle:
                    while True:
                        chunk = response.read(1024 * 256)
                        if not chunk:
                            break
                        handle.write(chunk)
            return True, sha256, ""
        except Exception as exc:  # noqa: BLE001
            status = getattr(exc, "code", 0)
            return False, "", describe_http_error(int(status) if isinstance(status, int) else 0, None)


def describe_http_error(status: int, body: dict | None) -> str:
    """Motivo legivel para o log quando a API nao devolve uma etapa."""
    code = ""
    if isinstance(body, dict) and isinstance(body.get("error"), dict):
        code = str(body["error"].get("code", ""))
        # Mensagem do servidor (ex.: erro do Graph ao gerar o TAP). Nunca tem segredo.
        message = str(body["error"].get("message", ""))[:200]
        if message:
            return f"HTTP {status} {code} - {message}"
    reasons = {
        0: "sem conexao com o Workspace (rede, TLS ou URL)",
        401: "token ausente ou invalido",
        403: "token recusado (foi regenerado no GLPI? gere o pacote de novo)",
        404: "maquina nao vinculada de forma unica ao inventario (Wallpaper/Updater) ou rota inexistente",
        503: "API do Workspace desabilitada",
    }
    return f"HTTP {status} {code} - {reasons.get(status, 'resposta inesperada')}".strip()


DETAILS_MAX = 60_000


def fit_details(details: dict) -> dict:
    """Detalhes da acao cabendo no limite do servidor: tira primeiro o que e maior e menos util."""
    data = dict(details)
    for key in ("controls", "trail", "diag", "combos", "names", "options"):
        if len(json.dumps(data, ensure_ascii=False).encode("utf-8")) <= DETAILS_MAX:
            break
        data.pop(key, None)
    return data if len(json.dumps(data, ensure_ascii=False).encode("utf-8")) <= DETAILS_MAX else {}

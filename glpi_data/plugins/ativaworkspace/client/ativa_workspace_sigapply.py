"""
Ativa Workspace - aplica a assinatura de e-mail (Ativa Assinatura).

Acao "apply_signature": o servico (SYSTEM) busca no GLPI o que gravar
(/actions/{id}/signature: app da empresa, e-mail, nome e HTML) e abre o proprio
exe com --sig-apply na sessao da pessoa. O filho:
  1. pega o token do app da empresa pelo WAM com prompt=none (nunca abre janela);
  2. le as assinaturas atuais e guarda uma copia em
     %LOCALAPPDATA%\\AtivaLocacao\\assinatura-backup.json;
  3. grava a assinatura (substitui a de mesmo nome e marca como padrao);
  4. le de novo para conferir e grava o resultado (sem token).
"""

from __future__ import annotations

import json
import logging
import sys
import time
from pathlib import Path
from typing import Any
from urllib.error import HTTPError, URLError
from urllib.request import Request, urlopen

import ativa_workspace_sigprobe as probe

RESULT_NAME = "sigapply.json"
BACKUP_NAME = "assinatura-backup.json"


class FormatPending(Exception):
    """Formato da gravacao ainda nao definido para este tenant."""


def build_patch(current: Any, name: str, html: str, default: bool) -> dict[str, Any]:
    """
    Corpo da gravacao a partir das configuracoes lidas. O formato vem do teste
    de leitura (Detalhes do diagnostico) e e definido aqui.
    """
    raise FormatPending("Formato da gravacao ainda nao configurado: envie os Detalhes do teste ao T.I.")


def _send(url: str, token: str, email: str, body: dict[str, Any]) -> tuple[int, str]:
    headers = {"Authorization": "Bearer " + token, "Accept": "application/json", "Content-Type": "application/json"}
    if email:
        headers["X-AnchorMailbox"] = "UPN:" + email
    data = json.dumps(body, ensure_ascii=False).encode("utf-8")
    try:
        with urlopen(Request(url, data=data, headers=headers, method="PATCH"), timeout=60) as resp:
            return resp.status, resp.read(20000).decode("utf-8", "replace")
    except HTTPError as exc:
        return exc.code, exc.read(4000).decode("utf-8", "replace")
    except (URLError, OSError) as exc:
        return 0, str(exc)[:300]


def run(payload: dict[str, Any], backup_dir: Path) -> dict[str, Any]:
    email = str(payload.get("email", "")).strip().lower()
    params = {"tenant": str(payload.get("tenant", "")), "client_id": str(payload.get("client_id", "")), "email": email}
    name = str(payload.get("name", "Ativa")) or "Ativa"
    html = str(payload.get("html", ""))
    out: dict[str, Any] = {"at": int(time.time()), "ok": False, "summary": ""}
    if not params["client_id"] or not html:
        out["summary"] = "Assinatura ou app da empresa nao recebidos do GLPI."
        return out
    last_error = ""
    for scope, url in probe.ATTEMPTS:
        token, error = probe._token(params, scope)  # noqa: SLF001
        if not token:
            last_error = "sem acesso sem janela: " + error
            continue
        status, body = probe._get(url, token, email)  # noqa: SLF001
        if not 200 <= status < 300:
            last_error = f"leitura recusada (HTTP {status})"
            continue
        try:
            current = json.loads(body)
        except ValueError:
            last_error = "resposta da leitura nao e JSON"
            continue
        try:
            backup_dir.mkdir(parents=True, exist_ok=True)
            (backup_dir / BACKUP_NAME).write_text(body, encoding="utf-8")
        except OSError:
            pass
        try:
            patch = build_patch(current, name, html, bool(payload.get("default", True)))
        except FormatPending as exc:
            out["summary"] = str(exc)
            return out
        status, answer = _send(url, token, email, patch)
        if not 200 <= status < 300:
            out["summary"] = f"A Microsoft recusou a gravacao (HTTP {status}): {answer[:150]}"
            return out
        check_status, check = probe._get(url, token, email)  # noqa: SLF001
        token = ""
        if 200 <= check_status < 300 and name in check:
            out["ok"] = True
            out["summary"] = f"Assinatura \"{name}\" gravada no Outlook e marcada como padrao."
        else:
            out["summary"] = "Gravou, mas nao foi possivel conferir a leitura depois."
            out["ok"] = 200 <= check_status < 300
        return out
    out["summary"] = "Nao foi possivel gravar: " + last_error[:200]
    return out


def child_main() -> int:
    """Entrada do --sig-apply (sessao do usuario): o JSON vem pelo stdin."""
    base = probe.result_path().parent
    try:
        payload = json.loads(sys.stdin.buffer.read(4 * 1024 * 1024).decode("utf-8", "replace"))
        result = run(payload if isinstance(payload, dict) else {}, base)
    except Exception as exc:  # noqa: BLE001
        result = {"ok": False, "summary": f"Erro ao aplicar: {exc}"[:250]}
    try:
        base.mkdir(parents=True, exist_ok=True)
        (base / RESULT_NAME).write_text(json.dumps(result, ensure_ascii=False), encoding="utf-8")
    except OSError:
        return 3
    return 0 if result.get("ok") else 1


def apply(api, action: dict, sessions: list[int], service_exe: Path, logger: logging.Logger,
          prepare_helper, run_in_session, session_sid) -> tuple[bool, str]:
    """Servico: busca o conteudo, roda o filho na sessao e devolve (ok, mensagem)."""
    if not sessions:
        return False, "AGUARDANDO: ninguem logado no computador"
    data, error = api.signature_payload(int(action.get("id", 0)))
    if data is None:
        return False, "Assinatura nao entregue pelo servidor: " + error
    helper = prepare_helper(service_exe, logger)
    if helper is None:
        return False, "Nao foi possivel preparar a gravacao."
    code = run_in_session(sessions[0], helper, json.dumps(data).encode("utf-8"), logger, "--sig-apply")
    if code == -2:
        return False, "Tempo esgotado gravando a assinatura."
    folder = probe.profile_dir(session_sid(sessions[0]))
    path = Path(folder) / "AppData" / "Local" / "AtivaLocacao" / RESULT_NAME if folder else None
    try:
        result = json.loads(path.read_text(encoding="utf-8")) if path else None
        if path:
            path.unlink(missing_ok=True)
    except (OSError, ValueError):
        result = None
    if not isinstance(result, dict):
        return False, f"A gravacao nao devolveu resultado (codigo {code})."
    return bool(result.get("ok")), str(result.get("summary", ""))[:250]

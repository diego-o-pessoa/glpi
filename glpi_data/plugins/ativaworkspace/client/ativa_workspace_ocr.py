"""Le o texto das imagens de uma assinatura com o OCR do proprio Windows.

Assinatura so com imagem (como a da Ativa) nao tem texto no HTML: para preencher
nome, cargo, telefone e ramal, o texto e lido da imagem pelo Windows.Media.Ocr
(vem com o Windows 10/11, sem instalar nada e sem mandar a imagem para fora).
So le: nada e gravado no Outlook.
"""
from __future__ import annotations

import base64
import re
import subprocess
import sys
import tempfile
from pathlib import Path

MAX_IMAGES = 3
MIN_BYTES = 2_000          # icones pequenos ficam de fora
TIMEOUT = 60
SEPARATOR = "---ativa-ocr---"

DATA_URI = re.compile(r"""src\s*=\s*["']?data:image/(png|jpe?g|gif|bmp);base64,([A-Za-z0-9+/=\s]+)""", re.I)

# Aumenta imagem pequena (o OCR erra letra miuda) sem passar do limite do motor
SCRIPT = r"""
$ErrorActionPreference = 'Stop'
[Console]::OutputEncoding = [System.Text.Encoding]::UTF8
Add-Type -AssemblyName System.Runtime.WindowsRuntime
Add-Type -AssemblyName System.Drawing
$asTask = ([System.WindowsRuntimeSystemExtensions].GetMethods() | Where-Object {
    $_.Name -eq 'AsTask' -and $_.GetParameters().Count -eq 1 -and $_.GetParameters()[0].ParameterType.Name -eq 'IAsyncOperation`1' })[0]
function Await($op, [Type]$t) { $task = $asTask.MakeGenericMethod($t).Invoke($null, @($op)); $task.Wait(-1) | Out-Null; $task.Result }
[void][Windows.Storage.StorageFile, Windows.Storage, ContentType = WindowsRuntime]
[void][Windows.Storage.Streams.IRandomAccessStream, Windows.Storage.Streams, ContentType = WindowsRuntime]
[void][Windows.Media.Ocr.OcrEngine, Windows.Foundation, ContentType = WindowsRuntime]
[void][Windows.Media.Ocr.OcrResult, Windows.Foundation, ContentType = WindowsRuntime]
[void][Windows.Graphics.Imaging.BitmapDecoder, Windows.Graphics, ContentType = WindowsRuntime]
[void][Windows.Graphics.Imaging.SoftwareBitmap, Windows.Graphics, ContentType = WindowsRuntime]
[void][Windows.Globalization.Language, Windows.Globalization, ContentType = WindowsRuntime]
$engine = $null
foreach ($tag in @('pt-BR', 'pt')) {
    try { $engine = [Windows.Media.Ocr.OcrEngine]::TryCreateFromLanguage([Windows.Globalization.Language]::new($tag)) } catch {}
    if ($engine) { break }
}
if (-not $engine) { $engine = [Windows.Media.Ocr.OcrEngine]::TryCreateFromUserProfileLanguages() }
if (-not $engine) { throw 'OCR do Windows indisponivel' }
$limit = [Windows.Media.Ocr.OcrEngine]::MaxImageDimension
foreach ($p in $PATHS) {
    try {
        $src = [System.Drawing.Image]::FromFile($p)
        $scale = [Math]::Min(4.0, [Math]::Min(($limit - 10) / $src.Width, ($limit - 10) / $src.Height))
        $scale = [Math]::Min($scale, [Math]::Max(1.0, 2400.0 / $src.Width))
        $w = [int]($src.Width * $scale); $h = [int]($src.Height * $scale)
        $big = New-Object System.Drawing.Bitmap $w, $h
        $g = [System.Drawing.Graphics]::FromImage($big)
        $g.Clear([System.Drawing.Color]::White)
        $g.InterpolationMode = [System.Drawing.Drawing2D.InterpolationMode]::HighQualityBicubic
        $g.DrawImage($src, 0, 0, $w, $h)
        $g.Dispose(); $src.Dispose()
        $png = "$p.ocr.png"
        $big.Save($png, [System.Drawing.Imaging.ImageFormat]::Png); $big.Dispose()
        $file = Await ([Windows.Storage.StorageFile]::GetFileFromPathAsync($png)) ([Windows.Storage.StorageFile])
        $stream = Await ($file.OpenAsync([Windows.Storage.FileAccessMode]::Read)) ([Windows.Storage.Streams.IRandomAccessStream])
        $dec = Await ([Windows.Graphics.Imaging.BitmapDecoder]::CreateAsync($stream)) ([Windows.Graphics.Imaging.BitmapDecoder])
        $bmp = Await ($dec.GetSoftwareBitmapAsync()) ([Windows.Graphics.Imaging.SoftwareBitmap])
        $res = Await ($engine.RecognizeAsync($bmp)) ([Windows.Media.Ocr.OcrResult])
        foreach ($l in $res.Lines) { [Console]::Out.WriteLine($l.Text) }
        $stream.Dispose()
    } catch { [Console]::Error.WriteLine($_.Exception.Message) }
    [Console]::Out.WriteLine('""" + SEPARATOR + r"""')
}
"""


def images(html: str) -> list[bytes]:
    """Imagens embutidas (data URI) do HTML, maiores primeiro, sem icones."""
    found = []
    for _kind, data in DATA_URI.findall(html or ""):
        try:
            raw = base64.b64decode(re.sub(r"\s+", "", data), validate=False)
        except (ValueError, TypeError):
            continue
        if len(raw) >= MIN_BYTES:
            found.append(raw)
    found.sort(key=len, reverse=True)
    return found[:MAX_IMAGES]


def _ps_quote(value: str) -> str:
    return "'" + value.replace("'", "''") + "'"


def read_text(html: str) -> dict:
    """Texto das imagens do HTML: {"text": linhas, "images": n} ou {"error": motivo}."""
    pics = images(html)
    if not pics:
        return {"text": "", "images": 0}
    if sys.platform != "win32":
        return {"text": "", "images": len(pics), "error": "OCR so no Windows"}
    with tempfile.TemporaryDirectory(prefix="ativa-ocr-") as tmp:
        paths = []
        for i, raw in enumerate(pics):
            path = Path(tmp) / f"img{i}.bin"
            path.write_bytes(raw)
            paths.append(str(path))
        script = "$PATHS = @(" + ",".join(_ps_quote(p) for p in paths) + ")\n" + SCRIPT
        encoded = base64.b64encode(script.encode("utf-16-le")).decode("ascii")
        try:
            proc = subprocess.run(
                ["powershell.exe", "-NoProfile", "-NonInteractive", "-EncodedCommand", encoded],
                capture_output=True, timeout=TIMEOUT,
                creationflags=getattr(subprocess, "CREATE_NO_WINDOW", 0),
            )
        except (OSError, subprocess.SubprocessError) as exc:
            return {"text": "", "images": len(pics), "error": f"OCR falhou: {exc}"[:200]}
    out = proc.stdout.decode("utf-8", "replace")
    blocks = [b.strip() for b in out.split(SEPARATOR)]
    text = "\n".join(b for b in blocks if b)
    result = {"text": text[:4000], "images": len(pics)}
    if not text:
        result["error"] = (proc.stderr.decode("utf-8", "replace").strip() or "OCR sem texto")[:200]
    return result


def fill(part: dict) -> None:
    """Acrescenta "ocr" a uma parte lida (web/desktop) quando o HTML e so imagem."""
    html = str(part.get("html") or "")
    if not html or "<img" not in html.lower():
        return
    plain = re.sub(r"<[^>]+>", " ", re.sub(r"<(style|script)\b.*?</\1>", "", html, flags=re.I | re.S))
    if re.search(r"[A-Za-z]{3}", re.sub(r"&[a-z#0-9]+;", " ", plain)):
        return  # ja tem texto
    try:
        res = read_text(html)
    except Exception as exc:  # noqa: BLE001
        res = {"text": "", "error": f"OCR falhou: {exc}"[:200]}
    part["ocr"] = res.get("text", "")
    if res.get("error"):
        part["ocr_error"] = res["error"]

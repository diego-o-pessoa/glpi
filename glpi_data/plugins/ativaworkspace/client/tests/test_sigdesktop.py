import base64
import os
import sys
import tempfile
import time
import unittest
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))

import ativa_workspace_sigdesktop as sd  # noqa: E402

PROF = r"Software\Microsoft\Office\16.0\Outlook\Profiles"
IMG = base64.b64encode(b"\xff\xd8jpeg").decode()
HTML = f'<p>Diego<br>T.I.</p><img src="data:image/jpeg;base64,{IMG}" width="600">'


def utf16(text):
    return (text + "\x00").encode("utf-16-le")


class FakeReg:
    def __init__(self, keys=None):
        self.keys = keys or {}  # caminho -> {nome: valor}

    def subkeys(self, path):
        pre = path + "\\"
        return sorted({k[len(pre):].split("\\")[0] for k in self.keys if k.startswith(pre)})

    def get(self, path, name):
        return self.keys.get(path, {}).get(name)

    def set(self, path, name, value):
        self.keys.setdefault(path, {})[name] = value


def account(prof, sub, email):
    return {rf"{PROF}\{prof}\{sd.ACCOUNTS_KEY}\{sub}": {"Account Name": utf16(email)}}


class SigDesktopTests(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.appdata = Path(self.tmp.name) / "Roaming"
        self.local = Path(self.tmp.name) / "Local"

    def tearDown(self):
        self.tmp.cleanup()

    def run_apply(self, reg, email="diego@ativa.com.br", used=True):
        if used:  # arquivo de dados do Outlook recente = Outlook classico em uso
            data = self.local / "Microsoft" / "Outlook"
            data.mkdir(parents=True, exist_ok=True)
            (data / "diego@ativa.com.br.ost").write_bytes(b"x")
        return sd.apply("Ativa", HTML, email, reg=reg, appdata=self.appdata, local=self.local,
                        home=Path(self.tmp.name) / "Home")

    def test_installed_but_not_used_does_nothing(self):
        res = self.run_apply(FakeReg(account("Outlook", "00000002", "diego@ativa.com.br")), used=False)
        self.assertFalse(res["found"])
        self.assertTrue(res["unused"])
        self.assertFalse((self.appdata / "Microsoft").exists())
        self.assertEqual(sd.summary(res), "")

    def test_old_data_file_counts_as_not_used(self):
        data = self.local / "Microsoft" / "Outlook"
        data.mkdir(parents=True)
        old = data / "antigo.ost"
        old.write_bytes(b"x")
        past = time.time() - 60 * 86400
        os.utime(old, (past, past))
        self.assertFalse(sd.in_use(self.local, Path(self.tmp.name) / "Home"))

    def test_without_classic_outlook_does_nothing(self):
        res = self.run_apply(FakeReg())
        self.assertFalse(res["found"])
        self.assertFalse((self.appdata / "Microsoft").exists())
        self.assertEqual(sd.summary(res), "")

    def test_writes_files_and_sets_default_on_matching_account(self):
        keys = {}
        keys.update(account("Outlook", "00000002", "diego@ativa.com.br"))
        keys.update(account("Outlook", "00000003", "outra@gmail.com"))
        keys[r"Software\Microsoft\Office\16.0\Common\General"] = {"Signatures": "Assinaturas"}
        reg = FakeReg(keys)
        res = self.run_apply(reg)
        folder = self.appdata / "Microsoft" / "Assinaturas"
        htm = (folder / "Ativa.htm").read_text(encoding="utf-8")
        self.assertIn('src="Ativa_files/image001.jpg"', htm)
        self.assertNotIn("data:image", htm)
        self.assertEqual((folder / "Ativa_files" / "image001.jpg").read_bytes(), b"\xff\xd8jpeg")
        self.assertIn("Diego", (folder / "Ativa.txt").read_text(encoding="utf-16"))
        mine = rf"{PROF}\Outlook\{sd.ACCOUNTS_KEY}\00000002"
        other = rf"{PROF}\Outlook\{sd.ACCOUNTS_KEY}\00000003"
        self.assertEqual(reg.keys[mine]["New Signature"], utf16("Ativa"))
        self.assertEqual(reg.keys[mine]["Reply-Forward Signature"], utf16("Ativa"))
        self.assertNotIn("New Signature", reg.keys[other])  # a outra conta nao muda
        self.assertEqual(res["defaults"], 1)
        self.assertIn("padrao", sd.summary(res))

    def test_keeps_other_signatures_and_backs_up_previous(self):
        folder = self.appdata / "Microsoft" / "Signatures"
        folder.mkdir(parents=True)
        (folder / "Pessoal.htm").write_text("pessoal", encoding="utf-8")
        (folder / "Ativa.htm").write_text("antiga", encoding="utf-8")
        res = self.run_apply(FakeReg(account("Outlook", "00000002", "diego@ativa.com.br")))
        self.assertTrue(res["backup"])
        self.assertEqual((folder / "Pessoal.htm").read_text(encoding="utf-8"), "pessoal")
        saved = list((self.local / "AtivaLocacao" / sd.BACKUP_DIR).glob("*/Ativa.htm"))
        self.assertEqual(saved[0].read_text(encoding="utf-8"), "antiga")

    def test_single_account_without_matching_email(self):
        reg = FakeReg(account("Outlook", "00000002", "diego.pessoa@ativa.com.br"))
        res = self.run_apply(reg, email="outro@ativa.com.br")
        self.assertEqual(res["defaults"], 1)

    def test_several_accounts_none_matching_sets_no_default(self):
        keys = {}
        keys.update(account("Outlook", "00000002", "a@ativa.com.br"))
        keys.update(account("Outlook", "00000003", "b@ativa.com.br"))
        res = self.run_apply(FakeReg(keys), email="c@ativa.com.br")
        self.assertTrue(res["written"])
        self.assertEqual(res["defaults"], 0)
        self.assertIn("nao achei a conta", sd.summary(res))


    def test_read_default_with_image(self):
        acc = account("Outlook", "00000002", "diego@ativa.com.br")
        path = next(iter(acc))
        acc[path]["New Signature"] = utf16("Minha")
        sig = self.appdata / "Microsoft" / "Signatures"
        (sig / "Minha_files").mkdir(parents=True)
        (sig / "Minha_files" / "image001.png").write_bytes(b"\x89PNG")
        (sig / "Minha.htm").write_text('<html><head><meta charset="windows-1252"></head><body>'
                                       '<p>Jos\xe9</p><img src="Minha_files/image001.png">'
                                       '<img src="../../segredo.png"></body></html>', encoding="cp1252")
        (sig / "Outra.htm").write_text("<p>x</p>", encoding="utf-8")
        res = sd.read("diego@ativa.com.br", reg=FakeReg(acc), appdata=self.appdata, local=self.local,
                      home=Path(self.tmp.name) / "Home")
        self.assertTrue(res["found"])
        self.assertEqual(res["name"], "Minha")
        self.assertIn("Jos\xe9", res["html"])
        self.assertIn("data:image/png;base64,", res["html"])
        self.assertEqual(res["html"].count('src=""'), 1)  # fora da pasta nao e lido

    def test_read_without_profile(self):
        self.assertFalse(sd.read("a@x.com", reg=FakeReg(), appdata=self.appdata)["found"])


if __name__ == "__main__":
    unittest.main()


class OcrTests(__import__("unittest").TestCase):
    def test_fill_only_image_signatures(self):
        import base64
        import ativa_workspace_ocr as ocr
        img = base64.b64encode(b"x" * 5000).decode()
        part = {"html": f'<div><img src="data:image/jpeg;base64,{img}"></div>'}
        ocr.fill(part)
        self.assertIn("ocr", part)  # fora do Windows: texto vazio com o motivo
        texto = {"html": f'<p>Diego Pessoa</p><img src="data:image/png;base64,{img}">'}
        ocr.fill(texto)
        self.assertNotIn("ocr", texto)

    def test_images_skip_icons(self):
        import base64
        import ativa_workspace_ocr as ocr
        big = base64.b64encode(b"a" * 9000).decode()
        small = base64.b64encode(b"b" * 100).decode()
        html = f'<img src="data:image/png;base64,{small}"><img src=\'data:image/jpeg;base64,{big}\'>'
        self.assertEqual([len(x) for x in ocr.images(html)], [9000])

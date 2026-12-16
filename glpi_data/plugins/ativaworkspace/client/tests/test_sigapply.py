import json
import os
import sys
import tempfile
import unittest
from pathlib import Path
from unittest import mock

sys.path.insert(0, os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
import ativa_workspace_sigapply as sa  # noqa: E402

PAYLOAD = {"tenant": "t", "client_id": "c", "email": "A@X.com", "name": "Ativa", "html": "<img src='data:x'>", "default": True}


class FakePage:
    def __init__(self) -> None:
        self.typed: list[str] = []

    def eval(self, *_a, **_k):
        return True

    def type_text(self, text):
        self.typed.append(text)

    def key(self, *_a):
        pass


class FakeOwa:
    """Outlook simulado: lista de assinaturas, padroes e editor."""

    def __init__(self, names, default="Pessoal", paste_images=1, keeps=True):
        self.page = FakePage()
        self.saved = {n: "<p>%s</p>" % n for n in names}
        self.defaults = {"new": default, "reply": default}
        self.current = ""
        self.paste_images = paste_images
        self.keeps = keeps
        self.opened = 0
        self.pending: dict = {}

    def open_settings(self):
        self.opened += 1
        return {"editor": 1}

    def combos(self):
        out = {"new": {"i": 1, "value": self.defaults["new"], "select": False},
               "reply": {"i": 2, "value": self.defaults["reply"], "select": False}}
        if self.saved:
            out["list"] = {"i": 0, "value": self.current, "select": False}
        return out

    def names(self, combo):
        return list(self.saved) if combo else []

    def choose(self, combo, value):
        if combo["i"] == 0:
            self.current = value
            return value in self.saved
        if value not in self.saved:
            return False
        self.pending[combo["i"]] = value
        return True

    def js(self, call, timeout=20):
        if call == "state()":
            return {"add": True, "editor": 1, "combos": []}
        if call == "html()":
            return self.saved.get(self.current, "")
        if call.startswith("paste("):
            self.pending["html"] = "<img>" if self.paste_images else ""
            return self.paste_images
        if call == "images()":
            return 1 if "<img" in self.saved.get(self.current, "") else 0
        return None

    def click(self, kind, arg=None, what=""):
        pass

    def ensure_open(self):
        pass

    def wait(self, check, seconds, what):
        return check()

    def save(self):
        if "html" in self.pending:
            name = self.page.typed[-1] if self.page.typed else self.current
            self.saved[name] = self.pending.pop("html")
            self.current = name
        if self.keeps:
            if 1 in self.pending:
                self.defaults["new"] = self.pending.pop(1)
            if 2 in self.pending:
                self.defaults["reply"] = self.pending.pop(2)


class SigApplyTests(unittest.TestCase):
    def setUp(self) -> None:
        self.tmp = tempfile.TemporaryDirectory()
        self.dir = Path(self.tmp.name)

    def tearDown(self) -> None:
        self.tmp.cleanup()

    def test_missing_payload(self) -> None:
        self.assertFalse(sa.run({}, self.dir)["ok"])

    def test_no_edge(self) -> None:
        with mock.patch.object(sa.probe, "edge_path", return_value=""):
            out = sa.run(PAYLOAD, self.dir)
        self.assertFalse(out["ok"])
        self.assertIn("Edge", out["summary"])

    def test_login_stops_before_writing(self) -> None:
        with mock.patch.object(sa.probe, "edge_path", return_value="msedge.exe"), \
             mock.patch.object(sa.probe, "launch_edge", return_value=mock.Mock()), \
             mock.patch.object(sa.probe, "stop_edge"), \
             mock.patch.object(sa.probe, "_devtools_port", return_value=9222), \
             mock.patch.object(sa.probe, "follow", return_value=("login", {})), \
             mock.patch.object(sa, "write_signature") as write:
            out = sa.run(PAYLOAD, self.dir)
        write.assert_not_called()
        self.assertFalse(out["ok"])
        self.assertIn("login", out["summary"])

    def test_combo_role(self) -> None:
        self.assertEqual(sa.combo_role("para novas mensagens"), "new")
        self.assertEqual(sa.combo_role("for replies/forwards"), "reply")
        self.assertEqual(sa.combo_role("para respostas/encaminhamentos"), "reply")
        self.assertEqual(sa.combo_role("selecione a assinatura"), "list")
        self.assertEqual(sa.combo_role("tamanho da fonte"), "other")

    def test_creates_new_and_sets_defaults(self) -> None:
        owa = FakeOwa(["Pessoal"])
        out: dict = {}
        sa.write_signature(owa, "Ativa", "<img>", self.dir, out)
        self.assertEqual(out["step"], "pronto")
        self.assertEqual(owa.defaults, {"new": "Ativa", "reply": "Ativa"})
        self.assertIn("Pessoal", owa.saved)  # a outra assinatura continua
        backup = json.loads((self.dir / sa.BACKUP_NAME).read_text())
        self.assertEqual(backup["default_new"], "Pessoal")

    def test_replaces_existing_and_keeps_backup(self) -> None:
        owa = FakeOwa(["Ativa", "Pessoal"], default="Ativa")
        sa.write_signature(owa, "Ativa", "<img>", self.dir, {})
        backup = json.loads((self.dir / sa.BACKUP_NAME).read_text())
        self.assertEqual(backup["previous_html"], "<p>Ativa</p>")
        self.assertEqual(owa.saved["Ativa"], "<img>")
        self.assertEqual(owa.page.typed, [])  # nao criou outra

    def test_image_refused(self) -> None:
        owa = FakeOwa(["Pessoal"], paste_images=0)
        with self.assertRaises(sa.Failed):
            sa.write_signature(owa, "Ativa", "<img>", self.dir, {})

    def test_default_not_confirmed_warns(self) -> None:
        owa = FakeOwa(["Pessoal"], keeps=False)
        out: dict = {}
        sa.write_signature(owa, "Ativa", "<img>", self.dir, out)
        self.assertEqual(out["step"], "pronto")
        self.assertIn("warning", out)
        self.assertEqual(out["check"]["new"], "Pessoal")

    def test_default_with_extra_text_ok(self) -> None:
        owa = FakeOwa(["Pessoal"])
        out: dict = {}
        sa.write_signature(owa, "Ativa", "<img>", self.dir, out)
        self.assertNotIn("warning", out)

    def test_new_option_after_reopen(self) -> None:
        owa = FakeOwa(["Pessoal"])
        real = owa.choose
        def late(combo, value):  # a escolha do padrao so ve a nova depois de reabrir a tela
            return owa.opened >= 2 and real(combo, value)
        owa.choose = late
        out: dict = {}
        with mock.patch.object(sa.time, "sleep"):
            sa.write_signature(owa, "Ativa", "<img>", self.dir, out)
        self.assertEqual(out["step"], "pronto")
        self.assertEqual(owa.defaults, {"new": "Ativa", "reply": "Ativa"})

    def test_option_never_appears(self) -> None:
        owa = FakeOwa(["Pessoal"])
        owa.choose = lambda combo, value: False
        owa.seen_options = ["Pessoal"]
        out: dict = {}
        with mock.patch.object(sa.time, "sleep"), self.assertRaises(sa.Failed):
            sa.write_signature(owa, "Ativa", "<img>", self.dir, out)
        self.assertEqual(out["options"], ["Pessoal"])

    def test_choose_fails_but_default_already_set(self) -> None:
        owa = FakeOwa(["Pessoal"])
        def fail_but_set(combo, value):  # a lista nao mostrou a opcao, mas o padrao ja ficou certo
            owa.defaults = {"new": "Ativa\n", "reply": "Ativa\n"}
            return False
        owa.choose = fail_but_set
        out: dict = {}
        with mock.patch.object(sa.time, "sleep"):
            sa.write_signature(owa, "Ativa", "<img>", self.dir, out)
        self.assertEqual(out["step"], "pronto")
        self.assertNotIn("options", out)

    def test_existing_default_skips_marking(self) -> None:
        owa = FakeOwa(["Ativa", "Pessoal"], default="Ativa\n\ue70d")  # seta da fonte de icones
        def never(combo, value):
            if combo["i"] in (1, 2):
                raise AssertionError("nao devia escolher o padrao de novo")
            owa.current = value
            return True
        owa.choose = never
        out: dict = {}
        with mock.patch.object(sa.time, "sleep"):
            sa.write_signature(owa, "Ativa", "<img>", self.dir, out)
        self.assertEqual(out["step"], "pronto")
        self.assertNotIn("padrao_combos", out)

    def test_norm_ignores_icon_glyphs(self) -> None:
        self.assertEqual(sa.probe_norm("Ativa\n\ue70d"), "ativa")
        self.assertEqual(sa.probe_norm("\u200bAtiva"), "ativa")

    def test_image_not_seen_on_reopen_no_warning(self) -> None:
        owa = FakeOwa(["Pessoal"])
        real = owa.js
        owa.js = lambda call, timeout=20: 0 if call == "images()" else real(call, timeout)

        def wait(check, seconds, what):  # como o real: sem resultado no prazo = Failed
            result = check()
            if not result:
                raise sa.Failed(what)
            return result
        owa.wait = wait
        out: dict = {}
        sa.write_signature(owa, "Ativa", "<img>", self.dir, out)
        self.assertNotIn("warning", out)
        self.assertFalse(out["check"]["image"])

    def test_fit_details_drops_big_parts_first(self) -> None:
        import ativa_workspace_entra as entra
        big = {"ok": False, "summary": "x", "controls": [{"label": "b" * 200}] * 400, "names": ["Ativa"]}
        fitted = entra.fit_details(big)
        self.assertNotIn("controls", fitted)
        self.assertEqual(fitted["names"], ["Ativa"])
        self.assertEqual(entra.fit_details({"ok": True}), {"ok": True})

    def test_service_apply_returns_details(self) -> None:
        api = mock.Mock()
        api.signature_payload.return_value = ({"html": "<img>"}, "")
        result = {"ok": False, "summary": "falhou", "options": ["Pessoal"]}
        prof = self.dir / "perfil"
        res_file = prof / "AppData" / "Local" / "AtivaLocacao" / sa.RESULT_NAME
        res_file.parent.mkdir(parents=True)
        res_file.write_text(json.dumps(result), encoding="utf-8")
        with mock.patch.object(sa.probe, "profile_dir", return_value=str(prof)), \
                mock.patch.object(sa.probe, "STATE_PATH", self.dir / "state.json"):
            ok, msg, details = sa.apply(api, {"id": 5}, [1], Path("x.exe"), mock.Mock(),
                                        lambda exe, log: Path("h.exe"), lambda *a, **k: 0, lambda s: "sid")
        self.assertFalse(ok)
        self.assertEqual(msg, "falhou")
        self.assertEqual(details["options"], ["Pessoal"])
        self.assertEqual(details["mode"], "apply")

    def test_service_apply_waiting_has_empty_details(self) -> None:
        self.assertEqual(sa.apply(mock.Mock(), {"id": 1}, [], Path("x"), mock.Mock(), None, None, None)[2], {})

    def read_owa(self, names, default):
        owa = FakeOwa(names, default=default)
        orig = owa.js

        def js(call, timeout=20):
            if call == "rows()":
                return []
            if call == "inlineHtml()":
                return owa.saved.get(owa.current, "")
            return orig(call, timeout)
        owa.js = js
        return owa

    def test_read_current_picks_default(self) -> None:
        owa = self.read_owa(["Pessoal", "Ativa \ue70d"], default="Ativa\n\ue70d")
        out: dict = {}
        sa.read_current(owa, out)
        self.assertEqual(out["web"]["name"], "Ativa")
        self.assertIn("Ativa", out["web"]["html"])
        self.assertEqual(out["step"], "pronto")

    def test_read_current_without_signature(self) -> None:
        owa = self.read_owa([], default="(sem assinatura)")
        out: dict = {}
        sa.read_current(owa, out)
        self.assertEqual(out["web"]["html"], "")
        self.assertEqual(out["web"]["names"], [])

    def test_service_read_uploads_and_hides_html(self) -> None:
        api = mock.Mock()
        api.signature_read.return_value = (True, "")
        result = {"ok": True, "summary": "lida", "web": {"name": "Ativa", "html": "<p>x</p>"},
                  "desktop": {"found": False}}
        prof = self.dir / "perfil"
        res_file = prof / "AppData" / "Local" / "AtivaLocacao" / sa.READ_NAME
        res_file.parent.mkdir(parents=True)
        res_file.write_text(json.dumps(result), encoding="utf-8")
        with mock.patch.object(sa.probe, "profile_dir", return_value=str(prof)):
            ok, msg, details = sa.read(api, {"id": 7, "params": {"email": "a@x.com"}}, [1], Path("x.exe"),
                                       mock.Mock(), lambda exe, log: Path("h.exe"), lambda *a, **k: 0,
                                       lambda s: "sid")
        self.assertTrue(ok)
        self.assertEqual(api.signature_read.call_args[0][1]["web"]["html"], "<p>x</p>")
        self.assertNotIn("html", details["web"])
        self.assertFalse(res_file.exists())

    def test_service_read_waits_without_session(self) -> None:
        ok, msg, _ = sa.read(mock.Mock(), {"id": 1}, [], Path("x"), mock.Mock(), None, None, None)
        self.assertFalse(ok)
        self.assertTrue(msg.startswith("AGUARDANDO"))

    def test_norm(self) -> None:
        self.assertEqual(sa.probe_norm("  Ativa  Locação "), "ativa locacao")


if __name__ == "__main__":
    unittest.main()

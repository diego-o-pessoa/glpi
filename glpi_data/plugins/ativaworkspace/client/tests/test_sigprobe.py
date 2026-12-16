import os
import sys
import unittest
from unittest import mock

sys.path.insert(0, os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
import ativa_workspace_sigprobe as sp  # noqa: E402


class SigProbeTests(unittest.TestCase):
    def test_parse_target(self) -> None:
        self.assertEqual(sp.parse_target("t1| c1 |Diego@X.com"), {"tenant": "t1", "client_id": "c1", "email": "diego@x.com", "mode": ""})
        self.assertEqual(sp.parse_target(""), {"tenant": "", "client_id": "", "email": "", "mode": ""})

    def test_shape_truncates(self) -> None:
        out = sp.shape({"a": "x" * 100, "b": list(range(8))})
        self.assertTrue(out["a"].endswith("...(100)"))
        self.assertEqual(out["b"][-1], "+3")

    def test_without_app(self) -> None:
        self.assertIn("nao configurado", sp.run(sp.parse_target("t||e@x.com"))["summary"])

    def test_token_refused_never_reads(self) -> None:
        with mock.patch.object(sp, "_token", return_value=("", "interaction_required: precisa de tela")), \
             mock.patch.object(sp, "_get") as get:
            out = sp.run(sp.parse_target("t|c|e@x.com"))
        get.assert_not_called()
        self.assertFalse(out["ok"])
        self.assertIn("sem janela", out["summary"])

    def test_read_ok(self) -> None:
        with mock.patch.object(sp, "_token", return_value=("SEGREDO123", "")), \
             mock.patch.object(sp, "_get", return_value=(200, '{"settings": [{"name": "x"}]}')):
            out = sp.run(sp.parse_target("t|c|e@x.com"))
        self.assertTrue(out["ok"])
        self.assertNotIn("SEGREDO123", str(out))


    def test_index_lists_all_and_keeps_signatures(self) -> None:
        items = [{"name": "n%d" % i, "value": "1", "type": "Int"} for i in range(40)]
        items.append({"name": "roaming_signature_list", "value": "x" * 7000, "type": "String"})
        out = sp.index(items)
        self.assertEqual(out["count"], 41)
        self.assertEqual(len(out["names"]), 41)
        self.assertEqual(out["signature_settings"][0]["name"], "roaming_signature_list")
        self.assertIn("...(7000)", out["signature_settings"][0]["value"])
        self.assertEqual(sp.index({"a": 1}), {})


    def test_explore_only_reads_and_hides_token(self) -> None:
        listing = '[{"name": "roaming_signature_list", "value": "assinatura", "type": "BlobArray"}]'
        with mock.patch.object(sp, "_token", return_value=("SEGREDO123", "")), \
             mock.patch.object(sp, "_get", return_value=(200, listing)) as get:
            out = sp.run(sp.parse_target("t|c|e@x.com"))
        self.assertEqual(get.call_count, 1 + len(sp.EXPLORE))
        self.assertEqual(len(out["attempts"][0]["explore"]), len(sp.EXPLORE))
        self.assertNotIn("SEGREDO123", str(out))


if __name__ == "__main__":
    unittest.main()


class BrowserCheckTests(unittest.TestCase):
    def test_mode_in_target(self) -> None:
        self.assertEqual(sp.parse_target("t|c|a@b.com|browser")["mode"], "browser")
        self.assertEqual(sp.parse_target("t|c|a@b.com")["mode"], "")

    def test_classify_tab(self) -> None:
        self.assertEqual(sp.classify_tab("https://login.microsoftonline.com/common/oauth2/authorize?x=1", "Entrar na sua conta"), "login")
        self.assertEqual(sp.classify_tab("https://outlook.office.com/mail/", "Email - Fulano - Outlook"), "ok")
        self.assertEqual(sp.classify_tab("https://outlook.office.com/mail/", ""), "wait")
        self.assertEqual(sp.classify_tab("https://outlook.cloud.microsoft/mail/", "Email – Fulano – Outlook"), "ok")
        self.assertEqual(sp.classify_tab("about:blank", ""), "wait")

    def test_short_url_drops_params(self) -> None:
        self.assertEqual(sp._short("https://login.microsoftonline.com/a?code=SEGREDO#x"), "https://login.microsoftonline.com/a")

    def test_browser_mode_skips_token(self) -> None:
        with mock.patch.object(sp, "browser_check", return_value={"ok": True}) as check, \
                mock.patch.object(sp, "_token") as token:
            self.assertTrue(sp.run(sp.parse_target("t|c|a@b.com|browser"))["ok"])
        check.assert_called_once()
        token.assert_not_called()

    def test_no_edge(self) -> None:
        with mock.patch.object(sp, "edge_path", return_value=""):
            out = sp.browser_check(sp.parse_target("t|c|a@b.com|browser"))
        self.assertFalse(out["ok"])
        self.assertIn("Edge", out["summary"])

    def _run_flow(self, pages):
        clock = iter(range(0, 10000, 3))
        seq = iter(pages)
        last = [pages[-1]]

        def tabs(_port):
            try:
                last[0] = next(seq)
            except StopIteration:
                pass
            return [{"type": "page", "url": "edge://sync-confirmation-dialog/", "title": "Sincronizando"},
                    {"type": "page", "url": last[0][0], "title": last[0][1]}]

        proc = mock.Mock()
        proc.poll.return_value = 0
        with mock.patch.object(sp, "edge_path", return_value="msedge.exe"), \
                mock.patch("subprocess.Popen", return_value=proc), \
                mock.patch.object(sp, "_devtools_port", return_value=9222), \
                mock.patch.object(sp, "_tabs", side_effect=tabs), \
                mock.patch.object(sp.time, "time", side_effect=lambda: next(clock)), \
                mock.patch.object(sp.time, "sleep"):
            return sp.browser_check(sp.parse_target("t|c|a@b.com|browser"))

    def test_flow_enters_outlook(self) -> None:
        out = self._run_flow([("about:blank", ""), ("https://outlook.office.com/mail/", "Email - Fulano - Outlook")])
        self.assertTrue(out["ok"])
        self.assertEqual(len(out["trail"]), 2)

    def test_flow_stops_on_login(self) -> None:
        out = self._run_flow([("https://login.microsoftonline.com/common/oauth2/authorize?code=x", "Entrar na sua conta")])
        self.assertFalse(out["ok"])
        self.assertIn("login", out["summary"])
        self.assertNotIn("code=x", str(out))

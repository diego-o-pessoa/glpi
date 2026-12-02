import os
import sys
import unittest

sys.path.insert(0, os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
import ativa_workspace_certinstall as ci  # noqa: E402


class PickSessionTests(unittest.TestCase):
    def test_normalize(self) -> None:
        self.assertEqual(ci.normalize("AzureAD\\Diego.Pessoa"), "diegopessoa")
        self.assertEqual(ci.normalize("diego.pessoa@ativalocacao.com.br"), "diegopessoa")
        self.assertEqual(ci.normalize("Diego Pessôa"), "diegopessoa")

    def test_match_by_hint(self) -> None:
        sessions = [(1, "maria.silva"), (2, "AzureAD\\DiegoPessoa")]
        self.assertEqual(ci.pick_session(sessions, ["diego.pessoa@ativa.com", "Diego Pessoa"]), 2)

    def test_other_user_waits(self) -> None:
        self.assertIsNone(ci.pick_session([(3, "maria")], ["diego.pessoa"]))
        self.assertEqual(ci.pick_session([(3, "maria")], []), 3)

    def test_ambiguous_waits(self) -> None:
        self.assertIsNone(ci.pick_session([(1, "a"), (2, "b")], ["diego"]))
        self.assertIsNone(ci.pick_session([], ["diego"]))


class VpnTests(unittest.TestCase):
    def test_vpn_user(self) -> None:
        self.assertEqual(ci.vpn_user("ativa-udp4-1194-diego.pessoa.ovpn"), "diegopessoa")
        self.assertEqual(ci.vpn_user("SIMP-ATI-VPN-01-UDP4-1195-atv.diego.pessoa"), "diegopessoa")
        self.assertEqual(ci.vpn_user("SIMP-ATI-VPN-01-UDP4-1195-atv.kayky.nascimento.ovpn"), "kaykynascimento")
        self.assertEqual(ci.vpn_user(r"C:\\x\\ativa-diego.pessoa2.ovpn"), "diegopessoa")

    def test_vpn_matches(self) -> None:
        self.assertTrue(ci.vpn_matches([], "diegopessoa", []))
        self.assertTrue(ci.vpn_matches(["ativa-udp4-1194-diego.pessoa"], "", ["Diego Pessoa"]))
        self.assertFalse(ci.vpn_matches(["ativa-udp4-1194-maria.silva"], "diegopessoa", ["diego.pessoa"]))


if __name__ == "__main__":
    unittest.main()

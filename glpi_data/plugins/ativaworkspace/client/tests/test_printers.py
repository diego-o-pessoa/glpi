import os
import sys
import unittest

sys.path.insert(0, os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
import ativa_workspace_printers as printers  # noqa: E402


class BuildTests(unittest.TestCase):
    def test_build(self) -> None:
        out = printers.build(
            [
                {"name": "HP M404 Financeiro", "driver": "HP Universal", "port": "IP_192.168.80.50"},
                {"name": "Brother", "driver": "Brother", "port": "brother_port"},
                {"name": "Microsoft Print to PDF", "driver": "x", "port": "PORTPROMPT:"},
                {"name": "HP copia", "driver": "HP", "port": "192.168.80.50_1"},
                {"name": "USB", "driver": "Epson", "port": "USB001"},
            ],
            {"brother_port": "192.168.0.20", "ip_192.168.80.50": "192.168.80.50"},
        )
        self.assertEqual([p["ip"] for p in out], ["192.168.80.50", "192.168.0.20"])
        self.assertEqual(out[1]["name"], "Brother")

    def test_ip_of(self) -> None:
        self.assertEqual(printers.ip_of("IP_10.0.0.5"), "10.0.0.5")
        self.assertEqual(printers.ip_of("8.8.8.8"), "")
        self.assertEqual(printers.ip_of("USB001"), "")


if __name__ == "__main__":
    unittest.main()

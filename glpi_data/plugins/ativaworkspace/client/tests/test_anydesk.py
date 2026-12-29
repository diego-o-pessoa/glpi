import os
import sys
import tempfile
import unittest

sys.path.insert(0, os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
import ativa_workspace_anydesk as anydesk  # noqa: E402


def write(path: str, text: str) -> None:
    os.makedirs(os.path.dirname(path), exist_ok=True)
    with open(path, "w", encoding="utf-8") as handle:
        handle.write(text)


class AnyDeskTests(unittest.TestCase):
    def test_parse(self) -> None:
        self.assertEqual(anydesk.parse("ad.x=1\r\nad.anynet.id=123456789\r\nad.anynet.alias=pc-01@ad\r\n"), ("123456789", "pc-01@ad"))
        self.assertEqual(anydesk.parse("ad.anynet.id=0\n"), ("", ""))
        self.assertEqual(anydesk.parse("ad.anynet.id=12\" onclick=\n"), ("", ""))
        self.assertEqual(anydesk.parse("ad.anynet.id=123456789\nad.anynet.alias=<b>\n"), ("123456789", ""))

    def test_build(self) -> None:
        with tempfile.TemporaryDirectory() as tmp:
            data = os.path.join(tmp, "ProgramData")
            ana, bia, caio = (os.path.join(tmp, n) for n in ("ana", "bia", "caio"))
            write(os.path.join(data, "AnyDesk", "system.conf"), "ad.anynet.id=111222333\n")
            write(os.path.join(data, "AnyDesk", "service.conf"), "ad.anynet.id=999999999\nad.anynet.pwd_hash=x\n")
            write(os.path.join(data, "AnyDesk", "ad_ativa", "system.conf"), "ad.anynet.id=1444555666\n")
            write(os.path.join(ana, "AppData", "Roaming", "AnyDesk", "system.conf"), "ad.anynet.id=777888999\n")
            write(os.path.join(bia, "AppData", "Roaming", "AnyDesk", "system.conf"), "ad.anynet.id=111222333\n")
            out = anydesk.build(data, [("ana", ana), ("bia", bia), ("caio", caio)])
        self.assertEqual([(a["id"], a["installed"], a["user"]) for a in out],
                         [("111222333", True, ""), ("1444555666", True, ""), ("777888999", False, "ana")])

    def test_without_anydesk(self) -> None:
        self.assertEqual(anydesk.build("/nao/existe", []), [])


if __name__ == "__main__":
    unittest.main()

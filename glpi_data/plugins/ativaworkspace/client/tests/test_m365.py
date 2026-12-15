import os
import sys
import tempfile
import unittest

sys.path.insert(0, os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
import ativa_workspace_m365 as m365  # noqa: E402


class FakeReg:
    """winreg minimo: arvore {caminho: {"_keys": [...], valor: dado}}."""

    def __init__(self, tree):
        self.tree = tree

    class _Key:
        def __init__(self, path):
            self.path = path

        def __enter__(self):
            return self

        def __exit__(self, *a):
            return False

    def OpenKey(self, root, path):  # noqa: N802
        if path not in self.tree:
            raise OSError(path)
        return self._Key(path)

    def EnumKey(self, key, index):  # noqa: N802
        keys = self.tree[key.path].get("_keys", [])
        if index >= len(keys):
            raise OSError("fim")
        return keys[index]

    def QueryValueEx(self, key, name):  # noqa: N802
        node = self.tree[key.path]
        if name not in node:
            raise OSError(name)
        return node[name], 1


class M365Tests(unittest.TestCase):
    def test_joins_and_emails(self) -> None:
        base = "S-1"
        ids = base + "\\" + m365.OFFICE_IDS
        od = base + "\\" + m365.ONEDRIVE
        join = base + "\\" + m365.USER_JOIN
        reg = FakeReg({
            join: {"_keys": ["ABC"]},
            join + "\\ABC": {"UserEmail": "Diego.Pessoa@ativalocacao.com.br", "TenantId": "T1"},
            ids: {"_keys": ["a", "b"]},
            ids + "\\a": {"ProviderId": "AD", "EmailAddress": "diego.pessoa@ativalocacao.com.br"},
            ids + "\\b": {"ProviderId": "MSA", "EmailAddress": "pessoal@outlook.com"},
            od: {"_keys": ["Business1", "Personal"]},
            od + "\\Business1": {"UserEmail": "diego.pessoa@ativalocacao.com.br"},
            od + "\\Personal": {"UserEmail": "pessoal@outlook.com"},
        })
        self.assertEqual(m365._joins(reg, None, join), [{"email": "diego.pessoa@ativalocacao.com.br", "tenant": "t1"}])
        self.assertEqual(m365._work_emails(reg, None, base), ["diego.pessoa@ativalocacao.com.br"])
        self.assertEqual(m365._joins(reg, None, "nada"), [])

    def test_wam_count(self) -> None:
        with tempfile.TemporaryDirectory() as tmp:
            self.assertEqual(m365.wam_count(tmp), 0)
            folder = os.path.join(tmp, *m365.WAM_DIR)
            os.makedirs(folder)
            for name in ("a.tbacct", "b.TBACCT", "c.txt"):
                open(os.path.join(folder, name), "w").close()
            self.assertEqual(m365.wam_count(tmp), 2)


if __name__ == "__main__":
    unittest.main()

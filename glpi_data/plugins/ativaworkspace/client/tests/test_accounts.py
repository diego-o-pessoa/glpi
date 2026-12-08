import os
import sys
import unittest

sys.path.insert(0, os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
import ativa_workspace_accounts as accounts  # noqa: E402


class MergeTests(unittest.TestCase):
    def test_merge(self) -> None:
        out = accounts.merge(
            ["A8020\\Ativa", "ATIVA\\diego"],
            ["Ativa", "Luiz Chaves", "DefaultAccount"],
            ["A8020\\Luiz Chaves", "ATIVA\\diego", "AzureAD\\Maria"],
        )
        self.assertEqual([a["name"] for a in out], ["Ativa", "diego", "Luiz Chaves", "Maria"])
        self.assertTrue(out[0]["admin"] and out[0]["local"])
        luiz = out[2]
        self.assertFalse(luiz["admin"])
        self.assertTrue(luiz["local"] and luiz["profile"])

    def test_short(self) -> None:
        self.assertEqual(accounts.short("DOM\\Lucas A"), "Lucas A")


if __name__ == "__main__":
    unittest.main()

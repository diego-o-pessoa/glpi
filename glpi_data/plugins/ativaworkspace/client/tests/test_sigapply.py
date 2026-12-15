import json
import os
import sys
import tempfile
import unittest
from pathlib import Path
from unittest import mock

sys.path.insert(0, os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
import ativa_workspace_sigapply as sa  # noqa: E402

PAYLOAD = {"tenant": "t", "client_id": "c", "email": "A@X.com", "name": "Ativa", "html": "<img>", "default": True}


class SigApplyTests(unittest.TestCase):
    def setUp(self) -> None:
        self.tmp = tempfile.TemporaryDirectory()
        self.dir = Path(self.tmp.name)

    def tearDown(self) -> None:
        self.tmp.cleanup()

    def test_missing_payload(self) -> None:
        self.assertFalse(sa.run({}, self.dir)["ok"])

    def test_no_silent_token_never_writes(self) -> None:
        with mock.patch.object(sa.probe, "_token", return_value=("", "interaction_required")), \
             mock.patch.object(sa, "_send") as send:
            out = sa.run(PAYLOAD, self.dir)
        send.assert_not_called()
        self.assertFalse(out["ok"])

    def test_format_pending_keeps_backup(self) -> None:
        with mock.patch.object(sa.probe, "_token", return_value=("SEGREDO", "")), \
             mock.patch.object(sa.probe, "_get", return_value=(200, '{"a": 1}')), \
             mock.patch.object(sa, "_send") as send:
            out = sa.run(PAYLOAD, self.dir)
        send.assert_not_called()
        self.assertFalse(out["ok"])
        self.assertIn("Formato", out["summary"])
        self.assertEqual(json.loads((self.dir / sa.BACKUP_NAME).read_text()), {"a": 1})

    def test_write_and_check(self) -> None:
        reads = iter([(200, '{"a": 1}'), (200, '{"name": "Ativa"}')])
        with mock.patch.object(sa.probe, "_token", return_value=("SEGREDO", "")), \
             mock.patch.object(sa.probe, "_get", side_effect=lambda *a: next(reads)), \
             mock.patch.object(sa, "build_patch", return_value={"x": 1}), \
             mock.patch.object(sa, "_send", return_value=(200, "{}")) as send:
            out = sa.run(PAYLOAD, self.dir)
        self.assertTrue(out["ok"])
        self.assertEqual(send.call_args[0][2], "a@x.com")
        self.assertNotIn("SEGREDO", json.dumps(out))


if __name__ == "__main__":
    unittest.main()

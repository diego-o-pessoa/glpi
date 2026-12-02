import base64
import os
import sys
import unittest

sys.path.insert(0, os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
import ativa_workspace_certificates as certs  # noqa: E402

# Certificado de teste autoassinado (openssl), sem chave privada.
DER = base64.b64decode("MIICoDCCAgmgAwIBAgIUcxofgU+1dX9C+4v80my4oPbvR7cwDQYJKoZIhvcNAQELBQAwYjELMAkGA1UEBhMCQlIxEzARBgNVBAoMCklDUC1CcmFzaWwxEjAQBgNVBAsMCUFDIFNPTFVUSTEqMCgGA1UEAwwhQVRJVkEgTE9DQUNBTyBMVERBOjEyMzQ1Njc4MDAwMTk5MB4XDTI2MTIwMTE5NTY0NVoXDTI4MDEwNTE5NTY0NVowYjELMAkGA1UEBhMCQlIxEzARBgNVBAoMCklDUC1CcmFzaWwxEjAQBgNVBAsMCUFDIFNPTFVUSTEqMCgGA1UEAwwhQVRJVkEgTE9DQUNBTyBMVERBOjEyMzQ1Njc4MDAwMTk5MIGfMA0GCSqGSIb3DQEBAQUAA4GNADCBiQKBgQDaQN1UJrn8jJ/SeyuqOIPAaNKcg2xB2uCt2vYIIhPauc3hHbR89FORs848zeenEU7AFaV7L/1wpnlBFLJWjtg0qWZsXIOePlk95X4N+DnEauikOy3qluXpEKgDwyLOY9GxREWINq/UmdLGS1l4vzDK7qZrJDZAnRXDIp9gz9ZgfwIDAQABo1MwUTAdBgNVHQ4EFgQUzNWnqZ0hvZsLDjmHfyo1QxDRxRQwHwYDVR0jBBgwFoAUzNWnqZ0hvZsLDjmHfyo1QxDRxRQwDwYDVR0TAQH/BAUwAwEB/zANBgkqhkiG9w0BAQsFAAOBgQBfylzxfjrb8+7FfC2U9ZyvS+q2mJhCi5mgmNgfcSHOs7B8r4G1SjFNI5vBtS4SDT+huTpjztLWL4XRzYd5xBCCk7UyCdvT1mjLGrK/zB/pw1zMUG3HSNgQLxcjZfA9C/RqOBfnE2T9uYwjXReRWFlkedcnz+OnS+FKS8M44cIohw==")


class ParseTests(unittest.TestCase):
    def test_parse_certificate(self) -> None:
        info = certs.parse_certificate(DER)
        self.assertEqual(info["subject"], "ATIVA LOCACAO LTDA:12345678000199")
        self.assertEqual(info["subject_org"], "ICP-Brasil")
        self.assertEqual(info["issuer"], "ATIVA LOCACAO LTDA:12345678000199")
        self.assertEqual(info["serial"], "731A1F814FB5757F42FB8BFCD26CB8A0F6EF47B7")
        self.assertEqual(info["thumbprint"], "C0A323944F5B39B1E0D584F7F72670A92346053C")
        self.assertEqual(info["valid_from"], "2026-12-01 19:56:45")
        self.assertEqual(info["valid_to"], "2028-01-05 19:56:45")

    def test_store_blob(self) -> None:
        def prop(pid: int, value: bytes) -> bytes:
            return pid.to_bytes(4, "little") + (1).to_bytes(4, "little") + len(value).to_bytes(4, "little") + value
        blob = prop(3, b"x" * 20) + prop(2, b"key") + prop(32, DER)
        der, has_key = certs.parse_store_blob(blob)
        self.assertEqual(der, DER)
        self.assertTrue(has_key)
        self.assertEqual(certs.parse_store_blob(prop(32, DER)), (DER, False))

    def test_read_folder(self) -> None:
        import tempfile

        def prop(pid: int, value: bytes) -> bytes:
            return pid.to_bytes(4, "little") + (1).to_bytes(4, "little") + len(value).to_bytes(4, "little") + value
        with tempfile.TemporaryDirectory() as folder:
            with open(os.path.join(folder, "C0A323944F5B39B1E0D584F7F72670A92346053C"), "wb") as fh:
                fh.write(prop(2, b"key") + prop(32, DER))
            with open(os.path.join(folder, "lixo"), "wb") as fh:
                fh.write(b"nada")
            found: dict = {}
            certs.read_folder(folder, "ATIVA\\diego", found)
            certs.read_folder(folder, "ATIVA\\maria", found)
        self.assertEqual(len(found), 1)
        entry = next(iter(found.values()))
        self.assertTrue(entry["has_key"])
        self.assertEqual(entry["users"], ["ATIVA\\diego", "ATIVA\\maria"])

    def test_invalid_der(self) -> None:
        with self.assertRaises((ValueError, IndexError)):
            certs.parse_certificate(b"0")


if __name__ == "__main__":
    unittest.main()

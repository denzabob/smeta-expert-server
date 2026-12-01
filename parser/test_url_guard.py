"""
Run: python3 -m unittest discover -s parser -p "test_url_guard.py"
"""
import unittest

from url_guard import UrlGuard

PUBLIC = ["93.184.216.34"]


class UrlGuardTest(unittest.TestCase):
    def test_forbidden_urls(self):
        guard = UrlGuard(resolver=lambda host: PUBLIC)
        blocked = {
            "file:///etc/passwd": "scheme",
            "ftp://example.com/": "scheme",
            "http://user:secret@example.com/": "credentials",
            "http://example.com:3306/": "port",
            "http://localhost/": "host",
            "http://web/up": "host",
            "http://127.0.0.1/": "private_address",
            "http://10.1.2.3/": "private_address",
            "http://100.64.0.1/": "private_address",
            "http://169.254.169.254/": "private_address",
            "http://[::1]/": "private_address",
            "http://[::ffff:10.0.0.1]/": "private_address",
            "ws://192.168.0.1/socket": "private_address",
            "http://example.com:99999/": "malformed",
        }
        for url, reason in blocked.items():
            self.assertEqual(reason, guard.block_reason(url), url)

    def test_allowed_urls(self):
        guard = UrlGuard(resolver=lambda host: PUBLIC)
        for url in (
            "https://shop.example.com/item?id=1",
            "http://93.184.216.34/",
            "https://[2606:4700::1111]/",
            "data:image/png;base64,AAAA",
        ):
            self.assertIsNone(guard.block_reason(url), url)

    def test_host_is_judged_by_its_addresses(self):
        self.assertEqual(
            "private_address",
            UrlGuard(resolver=lambda host: PUBLIC + ["127.0.0.1"]).block_reason("https://mixed.example.com/"),
        )
        self.assertEqual(
            "unresolved",
            UrlGuard(resolver=lambda host: []).block_reason("https://missing.example.com/"),
        )

    def test_connected_address_is_checked(self):
        guard = UrlGuard()
        self.assertIsNone(guard.connected_address_reason({"ipAddress": PUBLIC[0], "port": 443}))
        self.assertIsNone(guard.connected_address_reason(None))
        self.assertEqual("private_address", guard.connected_address_reason({"ipAddress": "127.0.0.1", "port": 80}))


if __name__ == "__main__":
    unittest.main()

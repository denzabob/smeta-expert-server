"""
Guard wiring of screenshot_by_url, without a browser.

Run: python3 -m unittest discover -s parser -p "test_*guard.py"
"""
import tempfile
import unittest
from pathlib import Path

import screenshot_by_url as script
from url_guard import UrlGuard


def public_guard():
    return UrlGuard(resolver=lambda host: ["93.184.216.34"])


class FakeRoute:
    def __init__(self, url, resource_type="document"):
        self.request = type("Request", (), {"url": url, "resource_type": resource_type})()
        self.outcome = None

    def abort(self):
        self.outcome = "abort"

    def continue_(self):
        self.outcome = "continue"


class FakeResponse:
    def __init__(self, url, address):
        self.url = url
        self._address = address

    def server_addr(self):
        return {"ipAddress": self._address, "port": 443}


class ScreenshotGuardTest(unittest.TestCase):
    def outcome(self, url, host="shop.example.com", resource_type="document"):
        route = FakeRoute(url, resource_type)
        script._make_route_handler(host, public_guard())(route)
        return route.outcome

    def test_internal_requests_are_aborted_even_when_they_look_first_party(self):
        self.assertEqual("continue", self.outcome("https://shop.example.com/item"))
        self.assertEqual("abort", self.outcome("http://127.0.0.1/?ref=shop.example.com", resource_type="image"))
        self.assertEqual("abort", self.outcome("file:///etc/passwd"))
        self.assertEqual("abort", self.outcome("http://db/", host="db"))

    def test_trackers_are_still_blocked(self):
        self.assertEqual("abort", self.outcome("https://mc.yandex.ru/watch", resource_type="script"))

    def test_redirect_target_and_connected_address_are_found(self):
        guard = public_guard()
        page = FakeResponse("https://shop.example.com/item", "93.184.216.34")

        self.assertIsNone(script._find_violation(guard, [page]))
        self.assertEqual(
            "private_address",
            script._find_violation(guard, [page, FakeResponse("http://10.0.0.1/secret", "10.0.0.1")]),
        )
        self.assertEqual(
            "private_address",
            script._find_violation(guard, [FakeResponse("https://rebind.example.com/", "127.0.0.1")]),
        )

    def test_forbidden_url_is_refused_before_the_browser_starts(self):
        with tempfile.TemporaryDirectory() as output:
            result = script.capture_generic("http://127.0.0.1/admin", "1", "RUB", 0, output)

            self.assertEqual("error", result["status"])
            self.assertEqual("url_not_allowed", result["meta"]["error"])
            self.assertEqual([], list(Path(output).rglob("*.jpg")))


if __name__ == "__main__":
    unittest.main()

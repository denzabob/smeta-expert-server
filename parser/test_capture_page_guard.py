"""
Guard proxy and text layout of capture_page, without a browser or the internet.

Run: python3 -m unittest discover -s parser -p "test_*guard.py"
"""
import socket
import threading
import unittest
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

import capture_page
import guard_proxy
from guard_proxy import GuardProxy, Refused


class Origin(BaseHTTPRequestHandler):
    seen = []

    def do_GET(self):
        Origin.seen.append((self.path, self.headers.get("Connection"), self.headers.get("Proxy-Connection")))
        body = b"price 140"
        self.send_response(200)
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)

    def log_message(self, *args):
        pass


def ask(proxy, request: bytes) -> bytes:
    host, port = proxy.url[len("http://"):].split(":")
    with socket.create_connection((host, int(port)), timeout=5) as client:
        client.sendall(request)
        received = b""
        while True:
            chunk = client.recv(4096)
            if not chunk:
                return received
            received += chunk


class GuardProxyTest(unittest.TestCase):
    """The local origin plays a public site: only the test's address check allows it."""

    def setUp(self):
        Origin.seen = []
        self.origin = ThreadingHTTPServer(("127.0.0.1", 0), Origin)
        threading.Thread(target=self.origin.serve_forever, daemon=True).start()
        self.port = self.origin.server_address[1]
        self.allowed = guard_proxy.ALLOWED_PORTS
        guard_proxy.ALLOWED_PORTS = {80, 443, self.port}

    def tearDown(self):
        guard_proxy.ALLOWED_PORTS = self.allowed
        self.origin.shutdown()
        self.origin.server_close()

    def proxy(self, addresses=("127.0.0.1",), allowed=("127.0.0.1",), **kwargs):
        return GuardProxy(resolver=lambda host: list(addresses), address_check=lambda a: a in allowed, **kwargs)

    def get(self, proxy, host="shop.example.com"):
        return ask(proxy, f"GET http://{host}:{self.port}/price?x=1 HTTP/1.1\r\nHost: {host}\r\n"
                          "Proxy-Connection: keep-alive\r\n\r\n".encode())

    def test_plain_request_reaches_an_allowed_site_once_and_closes(self):
        with self.proxy() as proxy:
            answer = self.get(proxy)

        self.assertIn(b"price 140", answer)
        self.assertEqual([("/price?x=1", "close", None)], Origin.seen)

    def test_tunnel_connects_only_to_the_checked_address(self):
        with self.proxy() as proxy:
            answer = ask(proxy, f"CONNECT shop.example.com:{self.port} HTTP/1.1\r\n\r\n".encode()
                         + b"GET /secure HTTP/1.0\r\n\r\n")

        self.assertIn(b"200 Connection Established", answer)
        self.assertIn(b"price 140", answer)

    def test_a_private_address_is_never_connected(self):
        for addresses in (["10.0.0.5"], ["127.0.0.1", "10.0.0.5"], []):
            with self.proxy(addresses=addresses) as proxy:
                self.assertIn(b"403", self.get(proxy))
                self.assertIn("shop.example.com", proxy.refused)
        self.assertEqual([], Origin.seen)

    def test_a_name_that_turns_private_later_is_refused_on_that_connection(self):
        answers = iter([["127.0.0.1"], ["10.0.0.5"]])
        with GuardProxy(resolver=lambda host: next(answers), address_check=lambda a: a == "127.0.0.1") as proxy:
            self.assertIn(b"price 140", self.get(proxy))
            self.assertIn(b"403", self.get(proxy))

        self.assertEqual(1, len(Origin.seen))

    def test_literal_addresses_local_names_and_other_ports_are_refused(self):
        real = GuardProxy()
        for host, port in (("127.0.0.1", 80), ("[::1]", 443), ("169.254.169.254", 80), ("db", 80),
                           ("shop.example.com", 22), ("10.1.2.3", 443)):
            with self.assertRaises(Refused, msg=f"{host}:{port}"):
                real.open_connection(host, port)

    def test_other_protocols_and_malformed_requests_are_refused(self):
        with self.proxy() as proxy:
            for request in (
                b"GET ftp://shop.example.com/ HTTP/1.1\r\n\r\n",
                b"GET /admin HTTP/1.1\r\n\r\n",
                b"GET http://user@shop.example.com/ HTTP/1.1\r\n\r\n",
                b"CONNECT shop.example.com:6379 HTTP/1.1\r\n\r\n",
                b"POST http://shop.example.com/ HTTP/1.1\r\nTransfer-Encoding: chunked\r\n\r\n",
            ):
                self.assertIn(b"403", ask(proxy, request), request)
        self.assertEqual([], Origin.seen)

    def test_connection_and_traffic_limits(self):
        with self.proxy(max_connections=1) as proxy:
            self.assertIn(b"price 140", self.get(proxy))
            self.assertIn(b"403", self.get(proxy))
        with self.proxy(max_bytes=10) as proxy:
            self.assertNotIn(b"price 140", self.get(proxy))


def piece(text, left, top, width=60, height=16, row=None, cell=None):
    return {"text": text, "left": left, "right": left + width, "top": top, "bottom": top + height,
            "row": row, "cell": cell}


class GroupLinesTest(unittest.TestCase):
    def test_table_rows_keep_their_cells_and_screen(self):
        lines, truncated = capture_page.group_lines([
            piece("140", 500, 108, row=1, cell=3),
            piece("Раскрой", 10, 100, row=1, cell=2),
            piece("ЛДСП | 16", 80, 100, row=1, cell=2),
            piece("Кромление", 10, 950, row=4, cell=5),
            piece("35,5", 500, 950, row=4, cell=6),
        ], 300, 60000)

        self.assertFalse(truncated)
        self.assertEqual([
            {"screen": 1, "cells": ["Раскрой ЛДСП / 16", "140"]},
            {"screen": 2, "cells": ["Кромление", "35,5"]},
        ], lines)

    def test_loose_text_is_grouped_by_height_and_gap(self):
        lines, _ = capture_page.group_lines([
            piece("1 200", 400, 41),
            piece("Фрезеровка", 10, 40, width=80),
            piece("паза", 96, 40, width=40),
            piece("Присадка", 10, 80),
        ], 300, 60000)

        self.assertEqual([["Фрезеровка паза", "1 200"], ["Присадка"]], [line["cells"] for line in lines])

    def test_a_layout_table_is_read_as_ordinary_text(self):
        lines, _ = capture_page.group_lines([
            piece("Услуга А", 10, 10, row=1, cell=1),
            piece("Услуга Б", 10, 600, row=1, cell=1),
        ], 300, 60000)

        self.assertEqual([["Услуга А"], ["Услуга Б"]], [line["cells"] for line in lines])

    def test_limits_cut_the_text_and_say_so(self):
        items = [piece(f"строка {i}", 10, 20 * i) for i in range(5)]

        self.assertEqual((3, True), (len(capture_page.group_lines(items, 3, 60000)[0]),
                                     capture_page.group_lines(items, 3, 60000)[1]))
        self.assertEqual(1, len(capture_page.group_lines(items, 300, 10)[0]))


class CaptureRefusalTest(unittest.TestCase):
    def test_forbidden_addresses_are_refused_before_the_browser_starts(self):
        for url in ("http://127.0.0.1/admin", "https://[::1]/", "http://db/", "file:///etc/passwd",
                    "ftp://example.com/", "http://example.com:8080/", "http://user:pass@example.com/",
                    "http://169.254.169.254/latest/meta-data/", "about:blank"):
            result = capture_page.capture(url, "unused-output")

            self.assertEqual("url_not_allowed", result.get("error"), url)


if __name__ == "__main__":
    unittest.main()

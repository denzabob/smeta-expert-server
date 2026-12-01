"""
A local forward proxy that lets the headless browser reach only public internet addresses.

Every connection of the browser goes through it: pages, redirects, images, scripts and
anything a page starts itself. The proxy resolves the name and connects to the very
address it has checked, so a name that changes between a check and the connection (DNS
rebinding) cannot lead inside.
"""
import ipaddress
import select
import socket
import socketserver
import threading
import time
from urllib.parse import urlsplit

from url_guard import ALLOWED_PORTS, is_public_address, resolve

MAX_HEAD_BYTES = 64 * 1024
# Headers that describe the connection to the proxy, not the request itself.
_HOP_HEADERS = {b"connection", b"proxy-connection", b"keep-alive", b"proxy-authorization"}


class Refused(Exception):
    def __init__(self, reason: str):
        super().__init__(reason)
        self.reason = reason


class _Server(socketserver.ThreadingTCPServer):
    daemon_threads = True

    def handle_error(self, request, client_address):
        pass


class GuardProxy:
    """Use as a context manager; `url` is the proxy address for the browser."""

    def __init__(self, resolver=resolve, address_check=is_public_address,
                 max_bytes=60 * 1024 * 1024, max_connections=500,
                 connect_timeout=10.0, idle_timeout=20.0):
        self._resolver = resolver
        self._address_check = address_check
        self._max_bytes = max_bytes
        self._max_connections = max_connections
        self._connect_timeout = connect_timeout
        self._idle_timeout = idle_timeout
        self._lock = threading.Lock()
        self._closed = threading.Event()
        self._server = None
        self.refused = {}  # host -> why it was not connected
        self.bytes_received = 0
        self.connections = 0

    def __enter__(self):
        proxy = self

        class Handler(socketserver.BaseRequestHandler):
            def handle(self):
                proxy._handle(self.request)

        self._server = _Server(("127.0.0.1", 0), Handler)
        threading.Thread(target=self._server.serve_forever, daemon=True).start()
        return self

    def __exit__(self, *exc):
        self._closed.set()
        self._server.shutdown()
        self._server.server_close()

    @property
    def url(self) -> str:
        return f"http://127.0.0.1:{self._server.server_address[1]}"

    def open_connection(self, host: str, port: int) -> socket.socket:
        """Connects to a checked address of the host, or raises Refused."""
        host = host.strip("[]").rstrip(".").lower()
        try:
            return self._connect(host, port)
        except Refused as refusal:
            self.refused[host] = refusal.reason
            raise

    def _connect(self, host: str, port: int) -> socket.socket:
        if port not in ALLOWED_PORTS:
            raise Refused("port")
        try:
            ipaddress.ip_address(host)
            addresses = [host]
        except ValueError:
            # A name without a dot is a local or container name ("localhost", "db", "web").
            if "." not in host:
                raise Refused("host")
            addresses = list(self._resolver(host))
        if not addresses:
            raise Refused("unresolved")
        if not all(self._address_check(address) for address in addresses):
            raise Refused("private_address")

        for address in addresses:
            try:
                return socket.create_connection((address, port), timeout=self._connect_timeout)
            except OSError:
                continue
        raise Refused("unreachable")

    def _handle(self, client: socket.socket):
        client.settimeout(self._idle_timeout)
        try:
            head, rest = self._read_head(client)
            if head is None:
                return
            lines = head.split(b"\r\n")
            method, target, _ = lines[0].decode("latin-1").split(" ", 2)
            with self._lock:
                self.connections += 1
                if self.connections > self._max_connections:
                    raise Refused("too_many_connections")
            if method.upper() == "CONNECT":
                self._tunnel(client, target, rest)
            else:
                self._forward(client, method, target, lines[1:], rest)
        except Refused:
            self._reply(client, b"403 Forbidden")
        except (OSError, ValueError):
            self._reply(client, b"502 Bad Gateway")

    @staticmethod
    def _read_head(client: socket.socket):
        data = b""
        while b"\r\n\r\n" not in data:
            chunk = client.recv(4096)
            if not chunk or len(data) + len(chunk) > MAX_HEAD_BYTES:
                return None, b""
            data += chunk
        head, rest = data.split(b"\r\n\r\n", 1)
        return head, rest

    @staticmethod
    def _reply(client: socket.socket, status: bytes):
        try:
            client.sendall(b"HTTP/1.1 " + status + b"\r\nContent-Length: 0\r\nConnection: close\r\n\r\n")
        except OSError:
            pass

    def _tunnel(self, client: socket.socket, target: str, rest: bytes):
        parts = urlsplit("//" + target)
        with self.open_connection(parts.hostname or "", parts.port or 443) as upstream:
            client.sendall(b"HTTP/1.1 200 Connection Established\r\n\r\n")
            if rest:
                upstream.sendall(rest)
            self._relay(client, upstream, both_ways=True)

    def _forward(self, client, method: str, target: str, headers: list, rest: bytes):
        """One plain HTTP request per connection, so the next one is checked again."""
        parts = urlsplit(target)
        if parts.scheme != "http" or not parts.hostname or parts.username is not None:
            raise Refused("malformed")

        kept, length = [], 0
        for header in headers:
            name, _, value = header.partition(b":")
            name = name.strip().lower()
            if name == b"transfer-encoding":
                raise Refused("chunked_request")
            if name == b"content-length":
                length = int(value.strip())
            if name not in _HOP_HEADERS:
                kept.append(header)

        path = (parts.path or "/") + (f"?{parts.query}" if parts.query else "")
        request = [f"{method} {path} HTTP/1.1".encode("latin-1"), *kept, b"Connection: close", b"", b""]

        with self.open_connection(parts.hostname, parts.port or 80) as upstream:
            upstream.sendall(b"\r\n".join(request) + rest[:length])
            missing = length - len(rest[:length])
            while missing > 0:
                chunk = client.recv(min(65536, missing))
                if not chunk:
                    return
                upstream.sendall(chunk)
                missing -= len(chunk)
            self._relay(client, upstream, both_ways=False)

    def _relay(self, client: socket.socket, upstream: socket.socket, both_ways: bool):
        sockets = [upstream, client] if both_ways else [upstream]
        last_data = time.monotonic()
        while not self._closed.is_set():
            ready, _, _ = select.select(sockets, [], [], 0.5)
            if not ready:
                if time.monotonic() - last_data > self._idle_timeout:
                    return
                continue
            for source in ready:
                data = source.recv(65536)
                if not data:
                    return
                if source is upstream:
                    with self._lock:
                        self.bytes_received += len(data)
                        if self.bytes_received > self._max_bytes:
                            return
                    client.sendall(data)
                else:
                    upstream.sendall(data)
                last_data = time.monotonic()

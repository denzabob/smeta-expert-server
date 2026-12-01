"""
Which addresses the headless browser may open.

Same rules as server/app/Support/Url/PublicUrlGuard.php (keep them in step): only
http/https on the standard ports, only public internet addresses.
"""
import ipaddress
import socket
from urllib.parse import urlparse

ALLOWED_PORTS = {80, 443}
# Content that is part of the page itself and opens no network connection.
INLINE_SCHEMES = {"data", "blob", "about"}
NETWORK_SCHEMES = {"http": 80, "https": 443, "ws": 80, "wss": 443}

_BLOCKED_IPV4 = [ipaddress.ip_network(n) for n in (
    "0.0.0.0/8", "10.0.0.0/8", "100.64.0.0/10", "127.0.0.0/8", "169.254.0.0/16",
    "172.16.0.0/12", "192.0.0.0/24", "192.0.2.0/24", "192.88.99.0/24", "192.168.0.0/16",
    "198.18.0.0/15", "198.51.100.0/24", "203.0.113.0/24", "224.0.0.0/4", "240.0.0.0/4",
)]
_PUBLIC_IPV6 = ipaddress.ip_network("2000::/3")
_BLOCKED_IPV6 = [ipaddress.ip_network(n) for n in (
    "2001::/23", "2001:db8::/32", "2002::/16", "3fff::/20",
)]


def is_public_address(value: str) -> bool:
    try:
        address = ipaddress.ip_address(value.strip("[]"))
    except ValueError:
        return False

    if address.version == 4:
        return not any(address in network for network in _BLOCKED_IPV4)

    return address in _PUBLIC_IPV6 and not any(address in network for network in _BLOCKED_IPV6)


def resolve(host: str) -> list:
    try:
        infos = socket.getaddrinfo(host, None, proto=socket.IPPROTO_TCP)
    except (OSError, UnicodeError):
        return []
    return sorted({info[4][0] for info in infos})


class UrlGuard:
    """Checks request URLs of one capture; host lookups are cached."""

    def __init__(self, resolver=resolve, address_check=is_public_address):
        self._resolver = resolver
        self._address_check = address_check
        self._hosts = {}

    def block_reason(self, url: str):
        """None when the URL may be opened, otherwise a short reason for the log."""
        try:
            parsed = urlparse(url)
            scheme = parsed.scheme.lower()
            if scheme in INLINE_SCHEMES:
                return None
            if scheme not in NETWORK_SCHEMES:
                return "scheme"
            if parsed.username is not None or parsed.password is not None:
                return "credentials"
            host = parsed.hostname
            port = parsed.port or NETWORK_SCHEMES[scheme]
        except ValueError:
            return "malformed"

        if not host or "\\" in url:
            return "malformed"
        if port not in ALLOWED_PORTS:
            return "port"

        host = host.rstrip(".")
        if host not in self._hosts:
            self._hosts[host] = self._host_reason(host)
        return self._hosts[host]

    def connected_address_reason(self, address):
        """Checks the address the browser really connected to (DNS may have changed)."""
        if address and not self._address_check(address.get("ipAddress", "")):
            return "private_address"
        return None

    def _host_reason(self, host: str):
        try:
            ipaddress.ip_address(host)
            return None if self._address_check(host) else "private_address"
        except ValueError:
            pass

        # A name without a dot is a local or container name ("localhost", "db", "web").
        if "." not in host:
            return "host"
        addresses = self._resolver(host)
        if not addresses:
            return "unresolved"
        if not all(self._address_check(address) for address in addresses):
            return "private_address"
        return None

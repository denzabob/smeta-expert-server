#!/usr/bin/env python3
"""
Page snapshot for AI price recognition, called by PricePageCapture.php.

Saves what a visitor sees - up to a few screens of the page - and the text of exactly that
area line by line, so every recognized price can be found both in the text and on a
screenshot. All traffic of the browser goes through GuardProxy.
"""
import argparse
import json
import math
import os
import signal
import sys
import threading
import time
from datetime import datetime, timezone
from pathlib import Path
from urllib.parse import urlsplit

from guard_proxy import GuardProxy
from url_guard import UrlGuard, is_public_address, resolve

VIEWPORT_WIDTH = 1280
SCREEN_HEIGHT = 900
# A paragraph is one piece of text however many lines it takes: a price may be far inside.
MAX_CELL_CHARS = 1000
# Two pieces of one visual line closer than this belong to the same cell.
CELL_GAP = 14
MAX_ROW_HEIGHT = 120
# Seconds past the time limit before the browser is killed; the caller waits longer still.
WATCHDOG_GRACE = 8

USER_AGENT = (
    "Mozilla/5.0 (Windows NT 10.0; Win64; x64) "
    "AppleWebKit/537.36 (KHTML, like Gecko) "
    "Chrome/120.0.0.0 Safari/537.36"
)
BROWSER_ARGS = [
    "--no-sandbox",
    "--disable-setuid-sandbox",
    "--disable-dev-shm-usage",
    "--disable-blink-features=AutomationControlled",
    # Nothing may go around the proxy: no QUIC, no WebRTC over UDP, no own name lookups.
    "--disable-quic",
    "--force-webrtc-ip-handling-policy=disable_non_proxied_udp",
    "--host-resolver-rules=MAP * ~NOTFOUND , EXCLUDE 127.0.0.1",
]
# Refusals that mean "this address is not allowed", unlike a site that is merely down.
FORBIDDEN = {"scheme", "credentials", "malformed", "port", "host", "private_address"}

# Visible text of the captured area with its position; table cells are kept apart.
EXTRACT_SCRIPT = """
([maxHeight, maxItems]) => {
  const ids = new Map();
  const id = (element) => {
    if (!element) return null;
    if (!ids.has(element)) ids.set(element, ids.size + 1);
    return ids.get(element);
  };
  const items = [];
  if (!document.body) return items;
  const walker = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT);
  const range = document.createRange();
  let node;
  while (items.length < maxItems && (node = walker.nextNode())) {
    const text = node.nodeValue.replace(/\\s+/g, ' ').trim();
    const element = node.parentElement;
    if (!text || !element || element.closest('script,style,noscript,template,svg,select')) continue;
    if (!element.checkVisibility({ opacityProperty: true, visibilityProperty: true })) continue;
    if (parseFloat(getComputedStyle(element).fontSize) < 6) continue;
    range.selectNodeContents(node);
    const box = range.getBoundingClientRect();
    if (box.width < 2 || box.height < 2) continue;
    const top = box.top + window.scrollY;
    const left = box.left + window.scrollX;
    if (top < 0 || top + box.height / 2 > maxHeight || left + box.width < 0 || left >= window.innerWidth) continue;
    items.push({
      text, left, right: left + box.width, top, bottom: top + box.height,
      row: id(element.closest('tr')), cell: id(element.closest('td,th')),
    });
  }
  return items;
}
"""


class CaptureError(Exception):
    def __init__(self, code: str, **details):
        super().__init__(code)
        self.code = code
        self.details = details


def _cell(parts) -> str:
    return " ".join(part["text"] for part in parts).replace("|", "/").strip()[:MAX_CELL_CHARS]


def _line(cells: list, top: float, bottom: float, left: float) -> dict:
    return {"cells": [c for c in cells if c], "top": top, "left": left, "mid": (top + bottom) / 2}


def group_lines(items: list, max_lines: int, max_chars: int, screen_height: int = SCREEN_HEIGHT):
    """
    Turns positioned pieces of text into lines: a table row is one line with its cells,
    other text is grouped by what stands on the same height. Returns (lines, truncated).
    """
    rows, free = {}, []
    for item in items:
        if item.get("row") is not None:
            rows.setdefault(item["row"], []).append(item)
        else:
            free.append(item)
    # A very tall row is page layout, not a line of a price table.
    for key in [k for k, parts in rows.items()
                if max(p["bottom"] for p in parts) - min(p["top"] for p in parts) > MAX_ROW_HEIGHT]:
        free.extend(rows.pop(key))

    lines = []
    for parts in rows.values():
        cells = {}
        for index, part in enumerate(parts):
            cells.setdefault(part.get("cell") or -index - 1, []).append(part)
        ordered = sorted(cells.values(), key=lambda group: min(p["left"] for p in group))
        lines.append(_line(
            [_cell(group) for group in ordered],
            min(p["top"] for p in parts), max(p["bottom"] for p in parts), min(p["left"] for p in parts),
        ))

    visual = []
    for item in sorted(free, key=lambda p: ((p["top"] + p["bottom"]) / 2, p["left"])):
        middle = (item["top"] + item["bottom"]) / 2
        height = item["bottom"] - item["top"]
        current = visual[-1] if visual else None
        if current and abs(middle - current["mid"]) <= max(3.0, min(height, current["height"]) * 0.5):
            current["parts"].append(item)
        else:
            visual.append({"mid": middle, "height": height, "parts": [item]})
    for group in visual:
        parts = sorted(group["parts"], key=lambda p: p["left"])
        cells = [[parts[0]]]
        for part in parts[1:]:
            if part["left"] - cells[-1][-1]["right"] <= CELL_GAP:
                cells[-1].append(part)
            else:
                cells.append([part])
        lines.append(_line(
            [_cell(cell) for cell in cells],
            min(p["top"] for p in parts), max(p["bottom"] for p in parts), parts[0]["left"],
        ))

    result, characters = [], 0
    for line in sorted((line for line in lines if line["cells"]), key=lambda l: (l["top"], l["left"])):
        characters += sum(len(cell) for cell in line["cells"])
        if len(result) >= max_lines or characters > max_chars:
            return result, True
        result.append({"screen": int(line["mid"] // screen_height) + 1, "cells": line["cells"]})
    return result, False


def _is_challenge(page) -> bool:
    try:
        title = (page.title() or "").lower()
        return ("just a moment" in title or "checking your browser" in title
                or page.query_selector("#challenge-running") is not None)
    except Exception:
        return False


def _forbidden_navigation(guard: UrlGuard, proxy: GuardProxy, navigations: list) -> bool:
    """True when the page, or a redirect from it, led to an address that is not allowed."""
    for url in navigations:
        host = (urlsplit(url).hostname or "").rstrip(".").lower()
        if proxy.refused.get(host) in FORBIDDEN or guard.block_reason(url) in FORBIDDEN:
            return True
    return False


def capture(url: str, output_dir: str, max_screens: int = 5, max_lines: int = 300,
            max_chars: int = 60000, timeout: float = 60.0, resolver=resolve,
            address_check=is_public_address, executable_path=None) -> dict:
    """resolver, address_check and executable_path exist for tests only."""
    # A page can keep its own thread busy for ever, and calls into it have no time limit:
    # when the time is up the browser is killed, which ends whatever is waiting for it.
    # The Playwright driver is left alive: without it even closing would wait for ever.
    expired = threading.Event()

    def stop_browser():
        expired.set()
        kill_descendants(os.getpid(), keep_children=True)

    watchdog = threading.Timer(timeout + WATCHDOG_GRACE, stop_browser)
    watchdog.daemon = True
    watchdog.start()
    try:
        return _capture(url, Path(output_dir), max_screens, max_lines, max_chars, timeout,
                        resolver, address_check, executable_path)
    except Exception as error:  # the caller only needs a code; details go to the log
        if expired.is_set():
            return {"status": "error", "error": "timeout"}
        if isinstance(error, CaptureError):
            return {"status": "error", "error": error.code, **error.details}
        message = str(error)
        code = "browser_missing" if "Executable doesn't exist" in message else "failed"
        return {"status": "error", "error": code, "detail": message[:500]}
    finally:
        watchdog.cancel()


def kill_descendants(pid: int, keep_children: bool = False):
    """
    Kills the processes started by this one: the driver (a child) and the browser (its
    descendants), or with keep_children only the latter. Linux only.
    """
    children = {}
    for entry in Path("/proc").glob("[0-9]*"):
        try:
            parent = int((entry / "stat").read_text().rsplit(")", 1)[1].split()[1])
        except (OSError, ValueError, IndexError):
            continue
        children.setdefault(parent, []).append(int(entry.name))

    waiting, found = [pid], []
    while waiting:
        for child in children.get(waiting.pop(), []):
            found.append(child)
            waiting.append(child)
    if keep_children:
        found = [process for process in found if process not in children.get(pid, [])]
    for child in reversed(found):
        try:
            os.kill(child, signal.SIGKILL)
        except OSError:
            pass


def _capture(url, output, max_screens, max_lines, max_chars, timeout, resolver, address_check, executable_path):
    guard = UrlGuard(resolver=resolver, address_check=address_check)
    if urlsplit(url).scheme.lower() not in ("http", "https"):
        raise CaptureError("url_not_allowed", detail="scheme")
    reason = guard.block_reason(url)
    if reason:
        raise CaptureError("url_not_allowed" if reason in FORBIDDEN else "unreachable", detail=reason)

    from playwright.sync_api import TimeoutError as PlaywrightTimeoutError, sync_playwright

    deadline = time.monotonic() + timeout

    def remaining_ms(limit_ms: int) -> int:
        left = int((deadline - time.monotonic()) * 1000)
        if left <= 0:
            raise CaptureError("timeout")
        return min(limit_ms, left)

    def route_request(route):
        request_url = route.request.url
        if guard.block_reason(request_url) or route.request.resource_type == "media":
            route.abort()
        else:
            route.continue_()

    with GuardProxy(resolver=resolver, address_check=address_check) as proxy, sync_playwright() as playwright:
        browser = playwright.chromium.launch(
            headless=True,
            args=BROWSER_ARGS,
            executable_path=executable_path,
            # "<-loopback>" removes the built-in bypass for local and link-local addresses.
            proxy={"server": proxy.url, "bypass": "<-loopback>"},
        )
        try:
            context = browser.new_context(
                viewport={"width": VIEWPORT_WIDTH, "height": SCREEN_HEIGHT},
                device_scale_factor=1,
                user_agent=USER_AGENT,
                locale="ru-RU",
                # The snapshot is evidence: a site with a broken certificate is not accepted.
                ignore_https_errors=False,
                service_workers="block",
                accept_downloads=False,
            )
            # WebSockets are not routed here: they go through the proxy like everything else.
            context.route("**/*", route_request)

            page = context.new_page()
            navigations = []
            page.on("request", lambda request: navigations.append(request.url)
                    if request.is_navigation_request() and request.frame == page.main_frame else None)

            def refuse_forbidden():
                if _forbidden_navigation(guard, proxy, navigations):
                    raise CaptureError("url_not_allowed", detail="redirect")

            try:
                response = page.goto(url, wait_until="domcontentloaded", timeout=remaining_ms(25000))
            except PlaywrightTimeoutError:
                refuse_forbidden()
                raise CaptureError("timeout")
            except CaptureError:
                raise
            except Exception as error:
                refuse_forbidden()
                raise CaptureError("unreachable", detail=str(error)[:300])
            refuse_forbidden()

            status = response.status if response else None
            if status in (401, 403, 429) or _is_challenge(page):
                raise CaptureError("blocked_by_site", http_status=status)
            if status is None or status >= 400:
                raise CaptureError("page_status", http_status=status)

            try:
                page.wait_for_load_state("networkidle", timeout=remaining_ms(10000))
            except PlaywrightTimeoutError:
                pass

            measure = "() => Math.max(document.documentElement.scrollHeight, document.body ? document.body.scrollHeight : 0)"
            # Scroll through the captured area so that lazy content appears.
            for index in range(max_screens):
                if index * SCREEN_HEIGHT >= page.evaluate(measure):
                    break
                page.evaluate("(y) => window.scrollTo(0, y)", index * SCREEN_HEIGHT)
                page.wait_for_timeout(remaining_ms(350))
            page.evaluate("() => window.scrollTo(0, 0)")
            page.wait_for_timeout(remaining_ms(500))

            refuse_forbidden()
            if _is_challenge(page):
                raise CaptureError("blocked_by_site", http_status=status)

            final_url = page.url
            if urlsplit(final_url).scheme not in ("http", "https") or guard.block_reason(final_url):
                raise CaptureError("url_not_allowed", detail="final_url")

            page_height = int(page.evaluate(measure))
            height = max(1, min(page_height, max_screens * SCREEN_HEIGHT))

            # Screenshots first, text right after them: both show the same state of the page.
            screens = []
            output.mkdir(parents=True, exist_ok=True)
            for index in range(math.ceil(height / SCREEN_HEIGHT)):
                top = index * SCREEN_HEIGHT
                name = f"screen-{index + 1}.jpg"
                page.screenshot(
                    path=str(output / name), type="jpeg", quality=80, full_page=True,
                    clip={"x": 0, "y": top, "width": VIEWPORT_WIDTH, "height": min(SCREEN_HEIGHT, height - top)},
                    timeout=remaining_ms(15000),
                )
                screens.append(name)

            items = page.evaluate(EXTRACT_SCRIPT, [height, 20000])
            lines, cut = group_lines(items, max_lines, max_chars)
            refuse_forbidden()
            if not lines:
                raise CaptureError("empty_page")
            for line in lines:
                line["screen"] = min(line["screen"], len(screens))

            return {
                "status": "ok",
                "final_url": final_url,
                "title": (page.title() or "")[:255],
                "captured_at": datetime.now(timezone.utc).isoformat(timespec="seconds"),
                "screens": screens,
                "lines": lines,
                # Part of the page stayed outside the screens or the text limits.
                "truncated": cut or page_height > height,
            }
        finally:
            browser.close()


def main():
    parser = argparse.ArgumentParser(description="Snapshot a price page")
    parser.add_argument("--url", required=True)
    parser.add_argument("--output-dir", required=True)
    parser.add_argument("--max-screens", type=int, default=5)
    parser.add_argument("--max-lines", type=int, default=300)
    parser.add_argument("--max-chars", type=int, default=60000)
    parser.add_argument("--timeout", type=float, default=60.0)
    args = parser.parse_args()

    answered = threading.Lock()

    def answer(result):
        # ASCII output does not depend on the locale of the calling process.
        if answered.acquire(blocking=False):
            print(json.dumps(result, ensure_ascii=True), flush=True)

    def give_up():
        # The last resort when even killing the browser did not end the capture.
        answer({"status": "error", "error": "timeout"})
        kill_descendants(os.getpid())
        os._exit(0)

    last_resort = threading.Timer(args.timeout + WATCHDOG_GRACE * 2, give_up)
    last_resort.daemon = True
    last_resort.start()

    answer(capture(args.url, args.output_dir, args.max_screens, args.max_lines, args.max_chars, args.timeout))
    sys.exit(0)


if __name__ == "__main__":
    main()

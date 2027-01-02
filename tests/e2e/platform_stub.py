"""A stand-in for NitroSpark's server in the tests: receives events the way the real one does.

Checks site id, signature and time, remembers events by id, and can fail at every point that matters.
"""
import gzip
import hashlib
import hmac
import json
import threading
import time
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

PORT = 8099


def signature(key, purpose, first, body):
    return hmac.new(key.encode(), f"{purpose}\n{first}\n{hashlib.sha256(body).hexdigest()}".encode(), hashlib.sha256).hexdigest()


def site_id(key):
    return hashlib.sha256(f"nitrospark-site\n{key}".encode()).hexdigest()[:32]


class Platform:
    def __init__(self, key):
        self.key = key
        self.lock = threading.Lock()
        self.reset()
        platform = self

        class Handler(BaseHTTPRequestHandler):
            def do_POST(self):
                platform.answer(self)

            def log_message(self, *args):
                pass

        self.server = ThreadingHTTPServer(("0.0.0.0", PORT), Handler)
        threading.Thread(target=self.server.serve_forever, daemon=True).start()

    def reset(self):
        self.mode = "ok"        # ok, down, lost (saves, then no answer), unsigned, clock, small (at most 3 events)
        self.events = {}        # id to the newest copy
        self.copies = 0         # every event that arrived, also a second time
        self.requests = []      # what each request looked like
        self.told, self.changes = {}, []
        self.during = None      # runs once, after saving and before answering
        self.busy = self.busiest = 0

    def answer(self, http):
        with self.lock:
            self.busy += 1
            self.busiest = max(self.busiest, self.busy)
        try:
            self._answer(http)
        finally:
            with self.lock:
                self.busy -= 1

    def _answer(self, http):
        raw = http.rfile.read(int(http.headers.get("Content-Length") or 0))
        sent_at, sent_signature = http.headers.get("X-NitroSpark-Time") or "", http.headers.get("X-NitroSpark-Signature") or ""
        seen = {"path": http.path, "bytes": len(raw), "headers": dict(http.headers), "status": 200, "body": {}}
        self.requests.append(seen)

        def refuse(status, **body):
            seen["status"] = status
            self.reply(http, status, json.dumps(body).encode())

        if self.mode == "down":
            return refuse(503)
        if http.headers.get("X-NitroSpark-Site") != site_id(self.key):
            return refuse(401, error="unknown_site")
        if not hmac.compare_digest(signature(self.key, "nitrospark-send-1", sent_at, raw), sent_signature):
            return refuse(401, error="bad_signature")
        now = int(time.time()) + (3600 if self.mode == "clock" else 0)
        if abs(now - int(sent_at)) > 600:
            return refuse(401, error="clock", time=now)
        text = gzip.decompress(raw) if http.headers.get("Content-Encoding") == "gzip" else raw
        seen["raw"], seen["unpacked"] = raw, len(text)
        seen["body"] = json.loads(text)
        events = seen["body"]["events"]
        if self.mode == "small" and len(events) > 3:
            return refuse(413, error="too_large")
        with self.lock:
            for event in events:
                self.copies += 1
                if event["seq"] >= self.events.get(event["id"], event)["seq"]:
                    self.events[event["id"]] = event
        during, self.during = self.during, None
        if during:
            during()
        if self.mode == "lost":
            seen["status"] = 0
            http.close_connection = True
            return None
        known = seen["body"]["settings"]
        changes = [c for c in self.changes if known.get(c["feature"], {}).get("changed_at", 0) < c["at"]]
        body = json.dumps({"schema": 1, "saved": [e["id"] for e in events], "discarded": [], "told": self.told, "changes": changes}).encode()
        sign = "0" * 64 if self.mode == "unsigned" else signature(self.key, "nitrospark-answer-1", sent_signature, body)
        return self.reply(http, 200, body, sign)

    @staticmethod
    def reply(http, status, body, sign=""):
        http.send_response(status)
        http.send_header("Content-Type", "application/json")
        http.send_header("Content-Length", str(len(body)))
        if sign:
            http.send_header("X-NitroSpark-Signature", sign)
        http.end_headers()
        http.wfile.write(body)

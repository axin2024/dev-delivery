"""Loopback CI deployment and metrics provider with durable operation receipts."""
import base64
import hashlib
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
import json
import sqlite3
from threading import Thread
from urllib.request import Request, urlopen
from urllib.error import HTTPError


TARGET = ("scope", "service", "deployment_key")
RUNTIME = ("deployment_id", "operation", "candidate_digest", "baseline_digest", "traffic_bps")


class CanaryFixture:
    def __init__(self, path, legacy, deploy_token, metric_token, port):
        self.path = path
        self.windows = {}
        self.drop_restore = set()
        self.lookups = []
        with sqlite3.connect(path) as db:
            db.executescript("""
                CREATE TABLE runtime (target TEXT PRIMARY KEY, record TEXT NOT NULL);
                CREATE TABLE operations (operation TEXT PRIMARY KEY, target TEXT NOT NULL, kind TEXT NOT NULL, record TEXT NOT NULL);
            """)
        fixture = self

        class Handler(BaseHTTPRequestHandler):
            def do_POST(self):
                action = self.path.removeprefix("/")
                token = metric_token if action == "canary-windows" else deploy_token
                if self.headers.get("Authorization") != "Bearer " + token:
                    self.reply(403, b'{"error":"unauthorized"}')
                    return
                raw = self.rfile.read(int(self.headers["Content-Length"]))
                if not action.startswith("canary-"):
                    request = Request(legacy + self.path, raw, dict(self.headers))
                    try:
                        with urlopen(request, timeout=5) as response:
                            self.reply(response.status, response.read())
                    except HTTPError as error:
                        self.reply(error.code, error.read())
                    return
                try:
                    result = fixture.handle(action, json.loads(raw))
                except (AssertionError, KeyError, ValueError) as error:
                    self.reply(422, json.dumps({"error": str(error)}).encode())
                    return
                if result is None:
                    self.close_connection = True
                else:
                    self.reply(200, json.dumps(result).encode())

            def reply(self, status, body):
                self.send_response(status)
                self.send_header("Content-Type", "application/json")
                self.send_header("Content-Length", str(len(body)))
                self.end_headers()
                self.wfile.write(body)

            def log_message(self, *_args):
                pass

        self.server = ThreadingHTTPServer(("127.0.0.1", port), Handler)
        self.url = f"http://127.0.0.1:{self.server.server_port}"
        self.server_thread = Thread(target=self.server.serve_forever, daemon=True)
        self.server_thread.start()

    def close(self):
        self.server.shutdown()
        self.server.server_close()
        self.server_thread.join()

    @staticmethod
    def key(target):
        return json.dumps([target[field] for field in TARGET])

    def seed(self, target, digest):
        value = dict(target, deployment_id="stable", operation="f" * 32, candidate_digest=None,
                     baseline_digest=digest, traffic_bps=0, candidate_replicas=0, baseline_replicas=10)
        with sqlite3.connect(self.path) as db:
            db.execute("INSERT INTO runtime VALUES (?,?)", (self.key(target), json.dumps(value)))

    def actual(self, target):
        return self.handle("canary-current", target)

    def operations(self, target):
        with sqlite3.connect(self.path) as db:
            return db.execute("SELECT operation,kind FROM operations WHERE target=? ORDER BY rowid", (self.key(target),)).fetchall()

    def handle(self, action, data):
        key = self.key(data)
        target = {field: data[field] for field in TARGET}
        if action == "canary-windows":
            return {"windows": self.windows.get(key, [])}
        with sqlite3.connect(self.path) as db:
            db.execute("BEGIN IMMEDIATE")
            row = db.execute("SELECT record FROM runtime WHERE target=?", (key,)).fetchone()
            assert row, "unknown deployment"
            actual = json.loads(row[0])
            if action == "canary-current":
                return actual
            operation = data["operation"]
            saved = db.execute("SELECT record FROM operations WHERE operation=? AND target=?", (operation, key)).fetchone()
            if action == "canary-result":
                self.lookups.append((key, operation, bool(saved)))
                return dict(target, operation=operation, found=bool(saved), receipt=json.loads(saved[0]) if saved else None)
            if saved:
                return json.loads(saved[0])
            assert action in ("canary-apply", "canary-restore")
            assert {field: actual[field] for field in RUNTIME} == data["expected"], "current revision changed"
            desired = data["desired"]
            if action == "canary-apply":
                assert hashlib.sha256(base64.b64decode(data["content_base64"], validate=True)).hexdigest() == desired["candidate_digest"]
            else:
                assert desired["candidate_digest"] is None and desired["traffic_bps"] == 0
                assert desired["baseline_digest"] == actual["baseline_digest"]
            replicas = desired["traffic_bps"] // 1000
            receipt = dict(target, **desired, operation=operation, deployment_id="deploy-" + operation,
                           candidate_replicas=replicas, baseline_replicas=10-replicas)
            blob = json.dumps(receipt)
            db.execute("UPDATE runtime SET record=? WHERE target=?", (blob, key))
            db.execute("INSERT INTO operations VALUES (?,?,?,?)", (operation, key, action, blob))
            if action == "canary-restore" and key in self.drop_restore:
                self.drop_restore.remove(key)
                return None
            return receipt

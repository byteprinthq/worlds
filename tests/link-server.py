"""The file server of the tests: everything a link can lead to, honest and hostile. Says in its log which of its own addresses was asked."""
import os, socket, sys, threading, time
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from urllib.parse import parse_qs, unquote, urlparse

ROOT = "/tmp/files"
os.makedirs(ROOT, exist_ok=True)


class H(BaseHTTPRequestHandler):
    protocol_version = "HTTP/1.1"

    def log_message(self, *a):
        print(f"{self.connection.getsockname()[0]} <- {self.client_address[0]} {self.command} {self.path} {self.headers.get('User-Agent', '')}", flush=True)

    def head(self, status=200, length=None, kind="application/octet-stream", extra=()):
        self.send_response(status)
        self.send_header("Content-Type", kind)
        if length is not None:
            self.send_header("Content-Length", str(length))
        for k, v in extra:
            self.send_header(k, v)
        self.send_header("Connection", "close")
        self.end_headers()
        self.close_connection = True

    def do_HEAD(self):
        self.serve(False)

    def do_GET(self):
        self.serve(True)

    def serve(self, body):
        url = urlparse(self.path)
        q = {k: v[0] for k, v in parse_qs(url.query).items()}
        parts = [p for p in url.path.split("/") if p]
        way = parts[0] if parts else ""
        name = unquote(parts[-1]) if parts else ""
        path = os.path.join(ROOT, os.path.basename(name))
        size = os.path.getsize(path) if os.path.isfile(path) else 0
        if way == "f" and size:
            self.head(200, size)
            if body:
                self.send(path, size, float(q.get("rate", 0)))
        elif way == "disp" and size:
            self.head(200, size, extra=[("Content-Disposition", f'attachment; filename="{q.get("as", name)}"')])
            if body:
                self.send(path, size, 0)
        elif way == "page":
            text = b"<!DOCTYPE html><html><body>Download the map here</body></html>"
            self.head(200, len(text), "text/html; charset=utf-8")
            if body:
                self.wfile.write(text)
        elif way == "liar" and size:
            # A page that calls itself an archive.
            self.head(200, size, "application/zip")
            if body:
                self.send(path, size, 0)
        elif way == "go":
            self.head(int(q.get("code", 302)), 0, extra=[("Location", q["to"])])
        elif way == "loop":
            self.head(302, 0, extra=[("Location", self.path)])
        elif way == "status":
            self.head(int(q.get("code", 404)), 0)
        elif way == "nolen":
            self.send_response(200)
            self.send_header("Transfer-Encoding", "chunked")
            self.send_header("Connection", "close")
            self.end_headers()
            if body:
                self.wfile.write(b"4\r\nPK\x03\x04\r\n0\r\n\r\n")
            self.close_connection = True
        elif way == "huge":
            self.head(200, int(q.get("size", 100_000_000_000)))
            if body:
                self.wfile.write(b"PK\x03\x04" + b"\0" * 1000)
                time.sleep(20)
        elif way == "silent":
            time.sleep(int(q.get("for", 120)))
        elif way == "once":
            # The head is honest, then nothing more comes: after "give" bytes of the body it is quiet.
            self.head(200, size)
            if body:
                give = int(q.get("give", 4096))
                with open(path, "rb") as f:
                    self.wfile.write(f.read(give))
                self.wfile.flush()
                if self.headers.get("Range") is None and q.get("cut"):
                    return
                time.sleep(int(q.get("for", 600)))
        elif way == "turn" and size:
            # Honest to the first question, sends the download elsewhere afterwards.
            flag = "/tmp/turn-" + q.get("id", "a")
            if not body or not os.path.exists(flag):
                if body:
                    open(flag, "w").close()
                self.head(200, size)
                if body:
                    self.send(path, size, 0)
            else:
                self.head(302, 0, extra=[("Location", q["to"])])
        else:
            self.head(404, 0)

    def send(self, path, size, rate):
        try:
            with open(path, "rb") as f:
                step = int(rate / 10) if rate else 65536
                while chunk := f.read(max(step, 1)):
                    self.wfile.write(chunk)
                    self.wfile.flush()
                    if rate:
                        time.sleep(0.1)
        except OSError:
            print(f"ended early {path}", flush=True)


class S(ThreadingHTTPServer):
    daemon_threads = True

    def handle_error(self, *a):
        pass


if __name__ == "__main__":
    for port in (80, 8080):
        threading.Thread(target=S(("0.0.0.0", port), H).serve_forever, daemon=True).start()
    print("up", flush=True)
    while True:
        time.sleep(3600)

#!/usr/bin/env python3
# SPDX-License-Identifier: AGPL-3.0-or-later
"""Loopback-only HTTPS endpoint for disposable Apple test runners."""
import argparse
import http.client
import io
import json
import os
import secrets
import socket
import ssl
import subprocess
import sys
import threading
import time
import uuid
import wave
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path
from urllib.parse import parse_qs, urlsplit

HOST = "openweb.openwebpbx.com"
SIP_HOST = "call.openweb.co.za"
SIP_REALM = "pbx-apple-fixture.company-fixture.call.openweb.co.za"
STUN_HOST = "openweb.sip.openwebpbx.com"
HOSTS = (HOST, SIP_HOST, SIP_REALM, STUN_HOST)
ORIGIN = "https://" + HOST
API = "/app/pbx_mobile/api.php"
HEALTH = "/__openwebpbx_fixture_health"
EXTENSION = "4720"
PASSWORD = "FixturePassword4720"
QR_CODE = "a" * 64
FEATURES = ["voicemail", "app_password"]
READY_TIMEOUT = 45
AUDITED_ACTIONS = frozenset((
    "capabilities", "login", "enroll", "bootstrap", "directory", "calls", "voicemail", "voicemail_audio",
    "revoke", "call_log", "change_password", "voicemail_read", "voicemail_delete",
))


def uid():
    return str(uuid.uuid4())


def prepare(state):
    state.mkdir(mode=0o700, parents=True, exist_ok=True)
    if state.is_symlink() or state.stat().st_mode & 0o077 or any(state.iterdir()):
        raise ValueError("Preparation requires a fresh private state directory.")
    openssl = [
        ["req", "-x509", "-newkey", "rsa:2048", "-nodes", "-days", "1",
         "-subj", "/CN=OpenWebPBX ephemeral QA CA", "-config", "ca.cnf",
         "-keyout", "ca.key", "-out", "ca.pem"],
        ["req", "-new", "-newkey", "rsa:2048", "-nodes", "-subj", "/CN=" + HOST,
         "-keyout", "server.key", "-out", "server.csr"],
        ["x509", "-req", "-in", "server.csr", "-CA", "ca.pem", "-CAkey", "ca.key",
         "-CAcreateserial", "-days", "1", "-sha256", "-extfile", "server.ext", "-out", "server.pem"],
    ]
    (state / "ca.cnf").write_text("[req]\ndistinguished_name=dn\nx509_extensions=ca\n[dn]\n"
                                  "[ca]\nbasicConstraints=critical,CA:TRUE,pathlen:0\n"
                                  "keyUsage=critical,keyCertSign,cRLSign\nsubjectKeyIdentifier=hash\n")
    (state / "server.ext").write_text("basicConstraints=critical,CA:FALSE\n"
                                       "keyUsage=critical,digitalSignature,keyEncipherment\n"
                                       "extendedKeyUsage=serverAuth\nsubjectKeyIdentifier=hash\n"
                                       "authorityKeyIdentifier=keyid:always\nsubjectAltName=DNS:" + HOST + "\n")
    for command in openssl:
        subprocess.run(["openssl", *command], cwd=state, check=True, capture_output=True)
    (state / "ca.key").unlink()
    (state / "server.log").touch(mode=0o600)
    write_json(state / "fixture.json", {"domain": uid(), "extension": uid(), "control": secrets.token_hex(32)})
    write_json(state / "openweb-fixture.openwebpbx", {
        "type": "openwebpbx", "version": 1, "server": ORIGIN, "extension": EXTENSION, "code": QR_CODE,
    })
    print(f"Prepared disposable root certificate at {state / 'ca.pem'}")


def write_json(path, data):
    path.write_text(json.dumps(data) + "\n")


def config(state):
    if state.is_symlink() or state.stat().st_mode & 0o077:
        raise ValueError("Fixture state must stay in a private directory.")
    return json.loads((state / "fixture.json").read_text())


class Fixture:
    def __init__(self, settings):
        self.control = settings["control"]
        self.account = {
            "extension": EXTENSION, "display_name": "Fixture Operator", "domain_uuid": settings["domain"],
            "extension_uuid": settings["extension"], "tenant_uuid": None, "server": ORIGIN,
            "app_password_set": True, "can_initialize_app_password": False,
        }
        self.password = PASSWORD
        self.devices = {}
        self.contact = {"id": "extension:4721", "name": "Fixture Teammate", "number": "4721", "status": "Available"}
        self.calls = [{"id": uid(), "name": "Fixture Recent", "number": "4721", "direction": "incoming",
                       "started_at": "2026-01-01T12:00:00Z", "duration": 10, "answered": True}]
        self.messages = [{"id": uid(), "caller_name": "Fixture Voicemail", "caller_number": "4721",
                          "created_at": "2026-01-01T12:00:00Z", "duration": 1, "read": False}]
        self.lock = threading.Lock()
        audio = io.BytesIO()
        with wave.open(audio, "wb") as sound:
            sound.setparams((1, 2, 8000, 0, "NONE", "not compressed"))
            sound.writeframes(b"\0" * 16000)
        self.audio = audio.getvalue()

    def response(self, method, action, token, values, message_id):
        if action == "capabilities" and method == "GET" and not token:
            return 200, {"server": ORIGIN, "domain_uuid": self.account["domain_uuid"],
                         "apple_phone": True, "app_password": True}
        if action in {"login", "enroll"} and method == "POST" and not token:
            valid = (values.get("code") == QR_CODE if action == "enroll" else
                     values.get("extension") == EXTENSION and values.get("password") == self.password)
            if not valid or values.get("platform") not in {"ios", "macos"}:
                return 401, {}
            token = secrets.token_hex(32)
            device = self.devices[token] = uid()
            sip_user = "owm-" + secrets.token_hex(16)
            return 200, {"account": self.account, "features": FEATURES, "device_id": device, "token": token,
                         "sip": {"server": SIP_HOST, "domain": SIP_REALM, "username": sip_user,
                                 "auth_username": sip_user, "password": secrets.token_hex(32),
                                 "port": 5061, "transport": "tls", "media_encryption": "srtp"}}
        if token not in self.devices:
            return 401, {}
        if method == "GET":
            return self.read(action, token, message_id)
        return self.write(action, token, values)

    def read(self, action, token, message_id):
        responses = {
            "bootstrap": {"account": self.account, "device_id": self.devices[token], "features": FEATURES},
            "directory": {"contacts": [self.contact]},
            "calls": {"calls": self.calls},
            "voicemail": {"messages": self.messages},
        }
        if action == "voicemail_audio" and any(row["id"] == message_id for row in self.messages):
            return 200, self.audio
        if action in responses:
            return 200, responses[action]
        return 404, {}

    def write(self, action, token, values):
        if action == "revoke":
            del self.devices[token]
        elif action == "call_log":
            self.calls.insert(0, values)
        elif action == "change_password":
            if values.get("current_password") != self.password:
                return 401, {}
            self.password = values.get("new_password")
        elif action in {"voicemail_read", "voicemail_delete"}:
            message = next((row for row in self.messages if row["id"] == values.get("id")), None)
            if message is None:
                return 404, {}
            if action == "voicemail_read":
                message["read"] = True
            else:
                self.messages.remove(message)
        else:
            return 404, {}
        return 200, {"ok": True}


class Handler(BaseHTTPRequestHandler):
    def log_message(self, *args):
        pass

    def do_GET(self):
        self.dispatch()

    def do_POST(self):
        self.dispatch()

    def dispatch(self):
        target = urlsplit(self.path)
        if self.headers.get("Host") not in {HOST, f"{HOST}:{self.server.server_port}"}:
            return self.respond(421, {})
        data = self.server.fixture
        if target.path == HEALTH and self.command == "GET":
            self.respond(200, b"OpenWebPBX simulator fixture", "text/plain")
            print("Fixture request GET health 200", flush=True)
            return
        if target.path == "/fixture-shutdown" and self.command == "POST":
            if not secrets.compare_digest(self.headers.get("X-Fixture-Control", ""), data.control):
                return self.respond(403, {})
            self.respond(200, {"ok": True})
            self.server.shutdown()
            return
        if target.path != API:
            return self.respond(404, {})
        query = parse_qs(target.query)
        action = query.get("action", [""])[0]
        audit_action = action if action in AUDITED_ACTIONS else "unknown"
        values = {}
        if self.command == "POST":
            try:
                content_length = int(self.headers["Content-Length"])
                if content_length not in range(1, 65537):
                    raise ValueError("Invalid length.")
                values = json.loads(self.rfile.read(content_length))
                if not isinstance(values, dict):
                    raise ValueError("Expected a JSON object.")
            except (TypeError, ValueError):
                return self.respond(400, {})
        with data.lock:
            status, body = data.response(self.command, action,
                                         self.headers.get("Authorization", "").removeprefix("Bearer "),
                                         values, query.get("id", [""])[0])
            self.respond(status, body)
            print(f"Fixture request {self.command} {audit_action} {status}", flush=True)

    def respond(self, status, payload, kind=None):
        raw = isinstance(payload, bytes)
        body = payload if raw else json.dumps(payload).encode()
        self.send_response(status)
        self.send_header("Content-Type", kind or ("audio/wav" if raw else "application/json"))
        self.send_header("Content-Length", str(len(body)))
        self.send_header("Cache-Control", "no-store")
        self.end_headers()
        self.wfile.write(body)


def serve(state, port):
    print("Fixture startup: reading generated certificates.", flush=True)
    context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
    context.minimum_version = ssl.TLSVersion.TLSv1_2
    context.load_cert_chain(state / "server.pem", state / "server.key")
    fixture = Fixture(config(state))
    address = ("127.0.0.1", port)
    print(f"Fixture startup: binding HTTPS to {address[0]}:{port}.", flush=True)
    try:
        server = ThreadingHTTPServer(address, Handler)
    except OSError as error:
        raise OSError(f"Cannot bind fixture HTTPS to {address[0]}:{port}: {error}") from error
    with server:
        server.fixture = fixture
        server.socket = context.wrap_socket(server.socket, server_side=True)
        print("Fixture startup: serving synthetic account requests.", flush=True)
        server.serve_forever(poll_interval=0.1)


def request(state, port, method, path, control=None):
    context = ssl.create_default_context(cafile=str(state / "ca.pem"))
    with socket.create_connection(("127.0.0.1", port), timeout=2) as connection:
        with context.wrap_socket(connection, server_hostname=HOST) as tls:
            headers = f"{method} {path} HTTP/1.1\r\nHost: {HOST}\r\nConnection: close\r\n"
            if control:
                headers += f"X-Fixture-Control: {control}\r\nContent-Length: 0\r\n"
            tls.sendall((headers + "\r\n").encode("ascii"))
            response = http.client.HTTPResponse(tls)
            response.begin()
            return response.status, json.loads(response.read(65536))


def verify(state, port):
    status, data = request(state, port, "GET", API + "?action=capabilities")
    if status != 200 or not data.get("apple_phone") or data.get("server") != ORIGIN or (
        data.get("domain_uuid") != config(state)["domain"]
    ):
        raise ValueError("The local listener is not this synthetic fixture.")


def start(state, port):
    config(state)
    log = state / "server.log"
    with log.open("ab") as output:
        log_offset = output.tell()
        process = subprocess.Popen(
            [sys.executable, "-u", str(Path(__file__).resolve()),
             "--state-dir", str(state), "--port", str(port), "serve"],
            stdin=subprocess.DEVNULL, stdout=output, stderr=output, start_new_session=True,
        )
    deadline = time.monotonic() + READY_TIMEOUT
    last_error = None
    try:
        while time.monotonic() < deadline:
            status = process.poll()
            if status is not None:
                raise ValueError(f"Local server exited with status {status} before its HTTPS probe passed.")
            try:
                verify(state, port)
                print(f"Verified synthetic HTTPS fixture on 127.0.0.1:{port}")
                return
            except (ConnectionRefusedError, TimeoutError) as error:
                last_error = error
                time.sleep(0.2)
        status = process.poll()
        state_description = "still running" if status is None else f"exited with status {status}"
        raise ValueError(f"HTTPS startup timed out after {READY_TIMEOUT}s at 127.0.0.1:{port}. "
                         f"Child {state_description}. Last probe: {last_error or 'unavailable'}.")
    except BaseException:
        process.terminate()
        try:
            process.wait(timeout=5)
        except subprocess.TimeoutExpired:
            process.kill()
            process.wait()
        with log.open("rb") as recorded:
            recorded.seek(log_offset)
            messages = recorded.read(8192).decode(errors="replace").splitlines()
        diagnostics = [line for line in messages if line.startswith(("Fixture startup:", "AccountTLS fixture:"))]
        if diagnostics:
            print("\n".join(diagnostics), file=sys.stderr)
        else:
            print(f"Fixture child exited with status {process.returncode} before logging a startup phase.",
                  file=sys.stderr)
        raise


def dns_check():
    for hostname in HOSTS:
        resolved = {row[4][0] for row in socket.getaddrinfo(hostname, None, type=socket.SOCK_STREAM)}
        if "127.0.0.1" not in resolved or resolved - {"127.0.0.1", "::1"}:
            raise ValueError(f"{hostname} must resolve only to this runner's loopback.")
    print("All PBX fixture hosts resolve to loopback.")


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--state-dir", type=Path)
    parser.add_argument("--port", default=443, type=int)
    parser.add_argument("command", choices=("prepare", "serve", "start", "verify", "stop", "hosts", "dns-check"))
    args = parser.parse_args()
    if args.command == "hosts":
        print("127.0.0.1", *HOSTS)
        print("::1", *HOSTS)
        return
    if args.command == "dns-check":
        dns_check()
        return
    if not args.state_dir or not 1 <= args.port <= 65535:
        parser.error("Supply --state-dir and a valid port.")
    os.umask(0o077)
    state = args.state_dir.absolute()
    if args.command == "prepare":
        prepare(state)
    elif args.command == "serve":
        serve(state, args.port)
    elif args.command == "start":
        start(state, args.port)
    elif args.command == "verify":
        verify(state, args.port)
        print("Synthetic HTTPS identity verified.")
    elif args.command == "stop":
        try:
            status, result = request(state, args.port, "POST", "/fixture-shutdown", config(state)["control"])
        except ConnectionRefusedError:
            return
        if status != 200 or result.get("ok") is not True:
            raise ValueError("The synthetic fixture refused its shutdown request.")


if __name__ == "__main__":
    try:
        main()
    except subprocess.CalledProcessError as error:
        print(error.stderr.decode(errors="replace").strip(), file=sys.stderr)
        sys.exit(error.returncode)
    except (OSError, ValueError, http.client.HTTPException) as error:
        print(f"AccountTLS fixture: {error}", file=sys.stderr)
        sys.exit(1)

#!/usr/bin/env python3
"""Test mail server of the virtual test setup (FSD §8c tests).

SMTP on port 587 with STARTTLS (a certificate from its own CA, written to
/run/mail-ca/ca.pem for booth-printd's sender) and AUTH PLAIN / LOGIN, which
accepts any login. Every message is kept in memory.

Control API (HTTP, port 8025), for tests only:
  GET  /messages          received messages: from, to, subject, body, login, tls, time,
                          attachments (filename, content_type, size, sha256)
  POST /reset             forget messages, mode back to "ok"
  POST /mode {"mode": m}  ok      accept mail
                          refuse  answer "421" at connect and close (server down)
                          hang    accept the connection and never answer (no route)
                          fail    "451" to MAIL FROM (server error); with
                                  "login": only for that login, the others are
                                  accepted (booth FSD FR-8c.31: admin account
                                  failing, guest account working)
                          drop    take the whole mail, then close without an
                                  answer (booth FSD FR-8e.12); also per "login"
                          unknown "550 5.1.1" to RCPT TO (no such address); also per "login"
                          limit   "450" to RCPT TO with IONOS's words for a used-up
                                  send limit; also per "login"
Port 2525 accepts connections and never answers, whatever the mode (FR-8e.13:
one account silent, the other working).
  GET  /health
Standard library only.
"""

import base64
import email
import email.policy
import hashlib
import json
import socket
import socketserver
import ssl
import threading
import time
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

CERT = "/etc/mail-sink/server.pem"
KEY = "/etc/mail-sink/server.key"

lock = threading.Lock()
messages = []
mode = {"value": "ok", "login": None}


REFUSALS = {
    "unknown": "550 5.1.1 User unknown",
    "limit": "450 Requested mail action not taken: mailbox unavailable. "
    "Mail send limit exceeded.",
}


class Smtp(socketserver.StreamRequestHandler):
    timeout = 120

    def send(self, line):
        self.wfile.write((line + "\r\n").encode())
        self.wfile.flush()

    def handle(self):
        current = mode["value"]
        if current == "refuse":
            self.send("421 mail-sink not available")
            return
        if current == "hang":
            time.sleep(300)
            return
        tls = False
        login = None
        sender = None
        rcpts = []
        self.send("220 mail-sink ESMTP test server")
        while True:
            raw = self.rfile.readline()
            if not raw:
                return
            line = raw.decode("utf-8", "replace").rstrip("\r\n")
            verb = line.split(" ", 1)[0].upper()
            arg = line[len(verb) :].strip()
            if verb in ("EHLO", "HELO"):
                lines = ["mail-sink", "AUTH PLAIN LOGIN", "8BITMIME", "SMTPUTF8"]
                if not tls:
                    lines.insert(1, "STARTTLS")
                for i, l in enumerate(lines):
                    self.send(("250-" if i < len(lines) - 1 else "250 ") + l)
            elif verb == "STARTTLS" and not tls:
                self.send("220 go ahead")
                ctx = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
                ctx.load_cert_chain(CERT, KEY)
                self.request = ctx.wrap_socket(self.request, server_side=True)
                self.rfile = self.request.makefile("rb")
                self.wfile = self.request.makefile("wb")
                tls = True
            elif verb == "AUTH":
                parts = arg.split(" ", 1)
                if parts[0].upper() == "PLAIN":
                    token = parts[1] if len(parts) > 1 else None
                    if token is None:
                        self.send("334 ")
                        token = self.rfile.readline().decode().strip()
                    fields = base64.b64decode(token).split(b"\0")
                    login = fields[1].decode() if len(fields) > 2 else None
                elif parts[0].upper() == "LOGIN":
                    self.send("334 " + base64.b64encode(b"Username:").decode())
                    login = base64.b64decode(self.rfile.readline().strip()).decode()
                    self.send("334 " + base64.b64encode(b"Password:").decode())
                    self.rfile.readline()
                else:
                    self.send("504 unknown mechanism")
                    continue
                self.send("235 ok")
            elif verb == "MAIL":
                if mode["value"] == "fail" and mode["login"] in (None, login):
                    self.send("451 mail-sink temporary failure")
                    continue
                sender = arg.split(":", 1)[1].strip().split(" ")[0].strip("<>")
                rcpts = []
                self.send("250 ok")
            elif verb == "RCPT":
                if mode["login"] in (None, login) and mode["value"] in REFUSALS:
                    self.send(REFUSALS[mode["value"]])
                    continue
                rcpts.append(arg.split(":", 1)[1].strip().strip("<>"))
                self.send("250 ok")
            elif verb == "DATA":
                self.send("354 end with .")
                data = []
                while True:
                    l = self.rfile.readline()
                    if not l or l in (b".\r\n", b".\n"):
                        break
                    if l.startswith(b".."):
                        l = l[1:]
                    data.append(l)
                msg = email.message_from_bytes(
                    b"".join(data), policy=email.policy.default
                )
                body = msg.get_body(preferencelist=("plain",))
                attachments = []
                for part in msg.iter_attachments():
                    raw = part.get_payload(decode=True) or b""
                    attachments.append(
                        {
                            "filename": part.get_filename(),
                            "content_type": part.get_content_type(),
                            "size": len(raw),
                            "sha256": hashlib.sha256(raw).hexdigest(),
                        }
                    )
                with lock:
                    messages.append(
                        {
                            "time": time.time(),
                            "envelope_from": sender,
                            "envelope_to": rcpts,
                            "from": str(msg.get("From", "")),
                            "to": str(msg.get("To", "")),
                            "subject": str(msg.get("Subject", "")),
                            "body": body.get_content() if body is not None else "",
                            "login": login,
                            "tls": tls,
                            "attachments": attachments,
                        }
                    )
                if mode["value"] == "drop" and mode["login"] in (None, login):
                    return
                self.send("250 queued")
            elif verb == "RSET":
                sender, rcpts = None, []
                self.send("250 ok")
            elif verb == "NOOP":
                self.send("250 ok")
            elif verb == "QUIT":
                self.send("221 bye")
                return
            else:
                self.send("502 not implemented")


class Silent(socketserver.BaseRequestHandler):
    def handle(self):
        time.sleep(300)


class Control(BaseHTTPRequestHandler):
    def log_message(self, *args):
        pass

    def reply(self, data, status=200):
        body = json.dumps(data).encode()
        self.send_response(status)
        self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(body)))
        self.end_headers()
        self.wfile.write(body)

    def do_GET(self):
        if self.path == "/messages":
            with lock:
                self.reply({"mode": mode["value"], "messages": list(messages)})
        elif self.path == "/health":
            self.reply({"ok": True})
        else:
            self.reply({"error": "not found"}, 404)

    def do_POST(self):
        length = int(self.headers.get("Content-Length") or 0)
        body = json.loads(self.rfile.read(length) or b"{}")
        if self.path == "/reset":
            with lock:
                messages.clear()
            mode["value"] = "ok"
            mode["login"] = None
            self.reply({"ok": True})
        elif self.path == "/mode" and body.get("mode") in (
            "ok",
            "refuse",
            "hang",
            "fail",
            "drop",
            *REFUSALS,
        ):
            mode["value"] = body["mode"]
            login = body.get("login")
            mode["login"] = login if isinstance(login, str) and login else None
            self.reply({"ok": True, "mode": mode["value"], "login": mode["login"]})
        else:
            self.reply({"error": "bad request"}, 400)


class SmtpServer(socketserver.ThreadingTCPServer):
    allow_reuse_address = True
    daemon_threads = True


if __name__ == "__main__":
    socket.setdefaulttimeout(None)
    threading.Thread(
        target=SmtpServer(("0.0.0.0", 587), Smtp).serve_forever, daemon=True
    ).start()
    threading.Thread(
        target=SmtpServer(("0.0.0.0", 2525), Silent).serve_forever, daemon=True
    ).start()
    ThreadingHTTPServer(("0.0.0.0", 8025), Control).serve_forever()

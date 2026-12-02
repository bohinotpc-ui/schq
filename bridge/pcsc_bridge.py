"""Local kiosk bridge. Inspect card presence through PC/SC without reading card records."""
import hashlib
import hmac
import json
import os
import re
import time
from http.server import BaseHTTPRequestHandler, HTTPServer
from urllib.parse import urlsplit

HOST = '127.0.0.1'
PORT = 8765


def signature(key, message):
    return hmac.new(key, message.encode(), hashlib.sha256).hexdigest()


def card_present():
    if os.environ.get('BRIDGE_SIMULATE') == '1':
        return True
    from smartcard.System import readers
    from smartcard.Exceptions import CardConnectionException, NoCardException
    candidates = readers()
    if len(candidates) != 1:
        return False
    connection = candidates[0].createConnection()
    try:
        connection.connect()
    except (CardConnectionException, NoCardException):
        return False
    connection.disconnect()
    return True


class Bridge(BaseHTTPRequestHandler):
    def setup(self):
        super().setup()
        self.connection.settimeout(4)

    def log_message(self, *args):
        pass

    def allowed(self):
        return (self.path == '/presence' and
                self.headers.get('Host') == f'{HOST}:{PORT}' and
                self.headers.get('Origin') == self.server.origin)

    def respond(self, status, value=None, cors=False):
        data = json.dumps(value).encode() if value is not None else b''
        self.send_response(status)
        if cors:
            self.send_header('Access-Control-Allow-Origin', self.server.origin)
            self.send_header('Vary', 'Origin')
            self.send_header('Access-Control-Allow-Methods', 'POST')
            self.send_header('Access-Control-Allow-Headers', 'Content-Type')
            if self.headers.get('Access-Control-Request-Private-Network') == 'true':
                self.send_header('Access-Control-Allow-Private-Network', 'true')
        self.send_header('Cache-Control', 'no-store')
        self.send_header('Content-Type', 'application/json')
        self.send_header('Content-Length', str(len(data)))
        self.end_headers()
        if data:
            self.wfile.write(data)

    def do_OPTIONS(self):
        if not self.allowed() or self.headers.get('Access-Control-Request-Method') != 'POST':
            self.respond(403)
            return
        self.respond(204, cors=True)

    def do_POST(self):
        if not self.allowed():
            self.respond(403)
            return
        try:
            length = int(self.headers.get('Content-Length', '0'))
            if not 0 < length <= 512 or self.headers.get_content_type() != 'application/json':
                raise ValueError()
            payload = json.loads(self.rfile.read(length))
            nonce, expires, supplied = (payload[k] for k in ('nonce', 'expires', 'signature'))
            if (not isinstance(nonce, str) or not re.fullmatch('[0-9a-f]{48}', nonce)
                    or type(expires) is not int or not time.time() <= expires <= time.time() + 95
                    or not isinstance(supplied, str) or not re.fullmatch('[0-9a-f]{64}', supplied)):
                raise ValueError()
            key = self.server.key
            if not hmac.compare_digest(signature(key, f'challenge|{nonce}|{expires}'), supplied):
                raise ValueError()
        except (OSError, ValueError, KeyError, TypeError):
            self.respond(400, {'ok': False}, cors=True)
            return
        try:
            present = card_present()
        except Exception:
            self.respond(503, {'ok': False}, cors=True)
            return
        if present:
            self.respond(200, {'proof': signature(key, f'present|{nonce}|{expires}')}, cors=True)
        else:
            self.respond(409, {'ok': False}, cors=True)


def main():
    key = os.environ.get('BRIDGE_KEY', '').encode()
    origin = os.environ.get('BRIDGE_ORIGIN', '')
    parsed = urlsplit(origin)
    if (len(key) < 32 or not parsed.hostname or parsed.path or parsed.query or parsed.fragment
            or parsed.username or not (parsed.scheme == 'https'
                or (parsed.scheme == 'http' and parsed.hostname in ('localhost', HOST)))):
        raise SystemExit('Set BRIDGE_KEY and an exact BRIDGE_ORIGIN (HTTPS or local HTTP).')
    with HTTPServer((HOST, PORT), Bridge) as server:
        server.key = key
        server.origin = origin
        print(f'Listening on {HOST}:{PORT}', flush=True)
        server.serve_forever()


if __name__ == '__main__':
    main()

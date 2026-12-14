"""One bounded request per Unix connection. Never record query, headers, body or IDs."""

import http.client
import json
import os
import re
import socket
import socketserver
import time
from collections import Counter
from urllib.parse import parse_qs, unquote

SOCKET = f'/run/user/{os.geteuid()}/podman/podman.sock'
BASE = '/v5.4.2/libpod/'


def require(condition, message):
    if not condition:
        raise RuntimeError(message)


def api(method, path, body=None, expected=(200,), *, status_only=False):
    """Independent fixture setup and readback, not part of the SDK trace."""
    conn = http.client.HTTPConnection('localhost')
    conn.sock = socket.socket(socket.AF_UNIX)
    conn.sock.settimeout(8)
    try:
        conn.sock.connect(SOCKET)
        content = None if body is None else json.dumps(body)
        conn.request(method, BASE + path, content, {'Content-Type': 'application/json'})
        response = conn.getresponse()
        require(response.status in expected, f'{method} {path}: HTTP {response.status}')
        raw = response.read()
        if status_only:
            return response.status
        return None if response.status == 404 else (json.loads(raw) if raw else True)
    finally:
        conn.close()


def route(method, target, images):
    path, _, query = target.partition('?')
    require(path.startswith(BASE), 'non-native request')
    path = unquote(path[len(BASE):])
    if method == 'GET' and path in ('info', 'version'):
        return path
    if method == 'GET' and path.startswith('images/'):
        image, action = path[7:].rsplit('/', 1)
        require(image in images and action in ('json', 'exists'), 'unexpected image')
        return f'images/:image/{action}'
    if method == 'POST' and path == 'images/pull':
        require(parse_qs(query).get('reference') == [images[-1]] and len(images) == 2, 'unexpected pull')
        return path
    if method == 'POST' and path in ('containers/create', 'networks/create', 'volumes/create'):
        return path
    match = re.fullmatch(r'(containers|exec|networks|volumes)/([a-zA-Z0-9_-]+)(/\w+)?', path)
    require(match, 'unexpected path')
    kind, _, suffix = match.groups(default='')
    allowed = {
        'GET': {'containers': ['/json', '/logs', '/exists'], 'exec': ['/json'],
                'volumes': ['/json', '/exists'], 'networks': ['', '/json', '/exists']},
        'POST': {'containers': ['/exec', '/start', '/restart', '/stop'], 'exec': ['/start']},
        'PUT': {'containers': ['/archive']},
        'DELETE': {'containers': [''], 'networks': [''], 'volumes': ['']},
    }
    require(suffix in allowed.get(method, {}).get(kind, []), 'unexpected operation')
    if method == 'DELETE' and kind != 'containers':
        require(query in ('', 'force=false', 'force=0'), 'force delete')
    return f'{kind}/:id{suffix}'


class Recorder(socketserver.ThreadingUnixStreamServer):
    def __init__(self, path, images, names):
        self.images, self.names = images, names
        self.routes = Counter()
        self.denied = 0
        self.labels = {}
        self.dropped = False
        super().__init__(path, Relay)

    def handle_error(self, request, client_address):
        self.denied += 1  # Suppress default tracebacks that may contain input data.


class Relay(socketserver.StreamRequestHandler):
    timeout = 15

    def handle(self):
        try:
            self.forward()
        except (ValueError, RuntimeError, http.client.HTTPException):
            self.server.denied += 1
            self.wfile.write(b'HTTP/1.1 403 Forbidden\r\nContent-Length: 0\r\n\r\n')

    def forward(self):
        method, target, version = self.rfile.readline(8192).decode('ascii').split()
        require(version == 'HTTP/1.1' and re.fullmatch(r'[!-~]+', target), 'invalid request')
        template = route(method, target, self.server.images)
        headers = http.client.parse_headers(self.rfile)
        require('Transfer-Encoding' not in headers and len(headers.get_all('Content-Length', [])) <= 1, 'framing')
        length = int(headers.get('Content-Length', '0'))
        require(0 <= length <= 1024 * 1024, 'body too large')
        if headers.get('Expect', '').lower() == '100-continue':
            self.wfile.write(b'HTTP/1.1 100 Continue\r\n\r\n')
        body = self.rfile.read(length)
        require(len(body) == length, 'truncated body')
        drop = False
        if template.endswith('/create'):
            spec = {key.lower(): value for key, value in json.loads(body).items()}
            key = (template.split('/')[0], spec.get('name'))
            require(key in self.server.names and spec.get('labels'), 'unexpected fixture')
            if key[0] == 'containers':
                require(spec.get('image') in self.server.images, 'unexpected container image')
            self.server.labels[key] = spec['labels']
            drop = key[1].endswith('-lost')
        elif method == 'DELETE' or (method == 'POST' and template.startswith('containers/')):
            kind, identifier = unquote(target[len(BASE):].split('?')[0]).split('/')[:2]
            if kind == 'containers':
                require(re.fullmatch('[a-f0-9]{64}', identifier), 'expected full ID')
                obj = api('GET', f'containers/{identifier}/json')
                name = obj['Name'].lstrip('/')
                require(obj['Config']['Labels'].get('php.acceptance') == name, 'unexpected owner')
            else:
                name = identifier
            require((kind, name) in self.server.names, 'unexpected target')
        head = [f'{method} {target} HTTP/1.1', 'Host: localhost', f'Content-Length: {length}']
        for field in ('Content-Type', 'X-Registry-Auth'):
            if field in headers:
                require(re.fullmatch(r'[ -~]*', headers[field]), 'invalid header')
                head.append(f'{field}: {headers[field]}')
        if headers.get('Upgrade', '').lower() == 'tcp':
            head.extend(['Connection: Upgrade', 'Upgrade: tcp'])
        else:
            head.append('Connection: close')
        self.server.routes[method + ' ' + BASE + template] += 1
        with socket.socket(socket.AF_UNIX) as upstream:
            upstream.settimeout(60)
            upstream.connect(SOCKET)
            upstream.sendall(('\r\n'.join(head) + '\r\n\r\n').encode('ascii') + body)
            if drop:
                # Simulate loss after the engine commits a real create, before the SDK gets the ID.
                with upstream.makefile('rb') as reply:
                    require(reply.readline(128).startswith(b'HTTP/1.1 201 '), 'create not committed')
                    self.server.dropped = True
                return
            # Preserve chunking and hijacked exec frames, but never tunnel a second request.
            end = time.monotonic() + 90
            while chunk := upstream.recv(65536):
                require(time.monotonic() < end, 'response deadline')
                self.wfile.write(chunk)

"""One bounded request per Unix connection. Never log query, headers, body or IDs."""

import http.client
import json
import os
import re
import socket
import socketserver
import sys
import threading
import time
from collections import Counter
from urllib.parse import parse_qs, unquote

SOCKET = f'/run/user/{os.geteuid()}/podman/podman.sock'
BASE = '/v5.4.2/libpod/'
GENERATED = r'tc-php-[0-7][0-9A-HJKMNP-TV-Z]{25}'
SESSION = 'org.testcontainers.php.session'
ALLOCATION = 'org.testcontainers.php.allocation'


def require(condition, message):
    if not condition:
        raise RuntimeError(message)


def api(method, path, body=None, expected=(200,), *, status_only=False, deadline=None):
    """Independent fixture setup and readback, not part of the SDK trace."""
    conn = http.client.HTTPConnection('localhost')
    conn.sock = socket.socket(socket.AF_UNIX)
    try:
        timeout = 8 if deadline is None else min(8, deadline - time.monotonic())
        if timeout <= 0:
            raise TimeoutError('fixture deadline')
        conn.sock.settimeout(timeout)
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
    if method == 'DELETE':
        require(query in ('', 'force=false', 'force=0'), 'force delete')
    return f'{kind}/:id{suffix}'


class Recorder(socketserver.ThreadingUnixStreamServer):
    def __init__(self, path, images, names):
        self.images, self.names = images, names
        self.routes = Counter()
        self.denied = 0
        self.failures = Counter()
        self.labels = {}
        self.identities = {}
        self.volume_deletes = set()
        self.emergency_deletes = set()
        self.dropped = set()
        self.lock = threading.Lock()
        super().__init__(path, Relay)

    def owned(self, key, obj):
        kind, name = key
        expected = self.labels.get(key)
        require(expected and expected.get(ALLOCATION) and (key not in self.names or expected.get(SESSION)),
                'no captured ownership labels')
        if kind == 'containers':
            labels = obj['Config']['Labels']
            # Images can contribute extra labels. All create labels must still match.
            require(obj['Name'].lstrip('/') == name and labels.get('php.acceptance') == name and
                    expected.items() <= labels.items(), 'container ownership mismatch')
            ref = obj['Id']
        else:
            require((obj.get('Name') or obj.get('name')) == name and
                    (obj.get('Labels') or obj.get('labels')) == expected, 'resource ownership mismatch')
            ref = obj['id'] if kind == 'networks' else obj['CreatedAt']
        require(isinstance(ref, str) and ref and (kind == 'volumes' or re.fullmatch('[a-f0-9]{64}', ref)),
                'invalid resource identity')
        with self.lock:
            require(self.identities.setdefault(key, ref) == ref, 'resource identity changed')
        return ref

    def reserve_volume_delete(self, key, *, emergency=False):
        # A disconnected client does not cancel engine work. Never clear this
        # journal, even on busy. Serialize reservations against late SDK calls.
        with self.lock:
            require(key not in self.emergency_deletes, 'emergency volume delete already attempted')
            if emergency:
                require(key not in self.volume_deletes, 'prior SDK volume delete; passive verification only')
                self.emergency_deletes.add(key)
            self.volume_deletes.add(key)

    def handle_error(self, request, client_address):
        # Never log exception text, which could contain request data.
        with self.lock:
            self.failures[sys.exc_info()[0].__name__] += 1


class Relay(socketserver.StreamRequestHandler):
    timeout = 15

    def handle(self):
        try:
            request, drop = self.prepare()
        except (ValueError, RuntimeError, http.client.HTTPException):
            with self.server.lock:
                self.server.denied += 1
            self.wfile.write(b'HTTP/1.1 403 Forbidden\r\nContent-Length: 0\r\n\r\n')
            return
        self.forward(request, drop)

    def readback(self, path, expected=(200,)):
        try:
            return api('GET', path, expected=expected)
        except (ValueError, RuntimeError, http.client.HTTPException) as error:
            raise OSError('invalid inspection response') from error

    def prepare(self):
        line = self.rfile.readline(8192)
        if not line:
            raise ConnectionError('client closed before request')
        method, target, version = line.decode('ascii').split()
        require(version == 'HTTP/1.1' and re.fullmatch(r'[!-~]+', target), 'invalid request')
        template = route(method, target, self.server.images)
        headers = http.client.parse_headers(self.rfile)
        allowed = {'host', 'accept', 'connection', 'content-type', 'content-length', 'expect', 'upgrade'}
        require(all(name.lower() in allowed for name in headers), 'unexpected native header')
        require(len(headers.get_all('Content-Length', [])) <= 1, 'framing')
        length = int(headers.get('Content-Length', '0'))
        require(0 <= length <= 1024 * 1024, 'body too large')
        if headers.get('Expect', '').lower() == '100-continue':
            self.wfile.write(b'HTTP/1.1 100 Continue\r\n\r\n')
        body = self.rfile.read(length)
        require(len(body) == length, 'truncated body')
        drop = None
        if template.endswith('/create'):
            spec = {key.lower(): value for key, value in json.loads(body).items()}
            key = (template.split('/')[0], spec.get('name'))
            labels = spec.get('labels') or {}
            require(re.fullmatch('[a-f0-9]{64}', labels.get(SESSION, '')) and
                    re.fullmatch('[a-f0-9]{48}', labels.get(ALLOCATION, '')), 'missing ownership labels')
            if key[0] == 'containers':
                require(key in self.server.names and labels.get('php.acceptance') == key[1], 'unexpected fixture')
                require(spec.get('image') in self.server.images, 'unexpected container image')
            else:
                require(re.fullmatch(GENERATED, key[1]), 'unexpected dependency name')
                with self.server.lock:
                    require(sum(kind == key[0] for kind, _ in self.server.names) < 2, 'extra dependency')
                    require(all(name != key[1] for _, name in self.server.names), 'duplicate name')
                    require(self.readback(f'{key[0]}/{key[1]}/json', (200, 404)) is None, 'fixture collision')
                    self.server.names.append(key)
            with self.server.lock:
                require(key not in self.server.labels, 'duplicate create')
                self.server.labels[key] = labels
            if key[1].endswith('-lost'):
                drop = key[1]
        elif method == 'DELETE' or (method == 'POST' and template.startswith('containers/')):
            kind, identifier = unquote(target[len(BASE):].split('?')[0]).split('/')[:2]
            if kind == 'containers':
                require(re.fullmatch('[a-f0-9]{64}', identifier), 'expected full ID')
            obj = self.readback(f'{kind}/{identifier}/json')
            name = obj['Name'].lstrip('/') if kind == 'containers' else identifier
            require((kind, name) in self.server.names, 'unexpected target')
            ref = self.server.owned((kind, name), obj)
            require(kind != 'containers' or ref == identifier, 'container ID mismatch')
        head = [f'{method} {target} HTTP/1.1', 'Host: localhost', f'Content-Length: {length}']
        if 'Content-Type' in headers:
            require(re.fullmatch(r'[ -~]*', headers['Content-Type']), 'invalid header')
            head.append(f"Content-Type: {headers['Content-Type']}")
        if headers.get('Upgrade', '').lower() == 'tcp':
            head.extend(['Connection: Upgrade', 'Upgrade: tcp'])
        else:
            head.append('Connection: close')
        if method == 'DELETE' and kind == 'volumes':
            self.server.reserve_volume_delete((kind, name))
        with self.server.lock:
            self.server.routes[method + ' ' + BASE + template] += 1
        return ('\r\n'.join(head) + '\r\n\r\n').encode('ascii') + body, drop

    def forward(self, request, drop):
        with socket.socket(socket.AF_UNIX) as upstream:
            upstream.settimeout(60)
            upstream.connect(SOCKET)
            upstream.sendall(request)
            if drop:
                # Simulate loss after the engine commits a real create, before the SDK gets the ID.
                with upstream.makefile('rb') as reply:
                    require(reply.readline(128).startswith(b'HTTP/1.1 201 '), 'create not committed')
                    self.server.dropped.add(drop)
                return
            # Preserve chunking and hijacked exec frames, but never tunnel a second request.
            end = time.monotonic() + 90
            chunk = upstream.recv(65536)
            if not chunk:
                raise ConnectionError('empty upstream response')
            while chunk:
                if time.monotonic() >= end:
                    raise TimeoutError('response deadline')
                self.wfile.write(chunk)
                chunk = upstream.recv(65536)

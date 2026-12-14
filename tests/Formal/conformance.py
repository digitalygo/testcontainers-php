"""Exercise the installed public client and real helper against a controlled Unix HTTP peer."""

import json
import os
import select
import signal
import socketserver
import subprocess
import tempfile
import threading
import time
from http.server import BaseHTTPRequestHandler
from pathlib import Path


ROOT = Path(__file__).resolve().parents[2]
PREFIX = '/v5.4.2/libpod/'
ID = 'c' * 64
CONFIRM = {'networks': f"networks/{'a' * 64}/json", 'volumes': 'volumes/volume/exists'}
INCOMPLETE = ('replacement', 'remounted', 'unknown', 'lookup', 'renamed')
PROGRAM = r'''
require 'vendor/autoload.php';
use Testcontainers\ContainerClient\PodmanSession;
use Testcontainers\Container\GenericContainer;
try {
    $s = PodmanSession::getInstance();
    if (getenv('TRIAL') === 'interrupted') {
        $other = proc_open([PHP_BINARY, '-r', '
            echo "ready\n";
            $end = microtime(true) + 60;
            while (!file_exists(getenv("RELEASE")) && microtime(true) < $end) { usleep(20000); }
        '], [['file','/dev/null','r'],['pipe','w'],['file','/dev/null','w']], $pipes);
        if (fgets($pipes[1]) !== "ready\n") { throw new RuntimeException('descendant not ready'); }
        echo proc_get_status($other)['pid'], "\n";
    } else {
        echo "ready\n";
    }
    fflush(STDOUT);
    if (fgets(STDIN) !== "go\n") { throw new RuntimeException('missing test release'); }
    $trial = getenv('TRIAL');
    if (in_array($trial, ['pending', 'unknown'], true)) {
        try {
            $s->createNetwork('network');
            throw new LogicException('uncertain create succeeded');
        } catch (RuntimeException $e) {
            if ($e->getCode() !== 1 || !str_contains($e->getMessage(), 'HTTP 503')) { throw $e; }
        }
        try {
            $s->createVolume('volume');
            throw new LogicException('second allocation admitted');
        } catch (RuntimeException $e) {
            if ($e->getCode() !== 1 || !str_contains($e->getMessage(), 'unresolved')) { throw $e; }
        }
    } elseif (in_array($trial, ['absent', 'lookup', 'renamed'], true)) {
        $s->createContainer('box', []);
    } else {
        $s->createNetwork('network');
        $s->createVolume('volume');
        (new GenericContainer('busybox'))->withNetwork('network')->withVolume('volume','/data')->withName('box')->start();
    }
    $s->close();
    $s->close();
    echo 'closed';
} catch (Throwable $e) {
    if (getenv('TRIAL') === 'remounted' && str_contains($e->getMessage(), 'changed during container creation')) {
        try { $s->close(); } catch (RuntimeException $cleanup) { $e = $cleanup; }
    }
    echo 'rejected: ', $e->getMessage(), "\n";
    exit(4);
}
'''


def require(condition, message):
    if not condition:
        raise RuntimeError(message)


class Peer(socketserver.UnixStreamServer):
    def __init__(self, path, trial):
        super().__init__(path, Handler)
        self.trial = trial
        self.created = threading.Event()
        self.resume = threading.Event()
        self.drained = threading.Event()
        self.requests = []
        self.objects = {}
        self.deleted = []
        self.stops = 0
        self.inspects = 0
        self.readbacks = 0
        self.misses = set()
        self.confirmations = []
        self.late = False
        self.failure = None

    def handle_error(self, request, client_address):
        self.failure = 'unexpected socket request'
        self.resume.set()
        self.drained.set()

    def dispatch(self, method, path, spec):
        self.requests.append((method, path))
        trial = self.trial
        if path == 'info':
            version = '5.4.2' if trial != 'version' else '5.3.0'
            return 200, {'version': {'Version': version, 'APIVersion': version, 'Os': 'linux'},
                         'host': {'security': {'rootless': trial != 'rootful' and not (trial == 'helper' and len(self.requests) == 2)}}}
        require(self.requests[:2] == [('GET', 'info')] * 2, 'allocation before handshake')
        if path.startswith('images/') and path.endswith('/exists'):
            return 204, None
        kind, key, *tail = path.split('/')
        if key == 'create':
            data = {k.lower(): v for k, v in spec.items()}
            labels = data['labels']
            require(len(labels['org.testcontainers.php.session']) == 64, 'missing ownership')
            if kind == 'networks':
                if trial == 'conflict':
                    self.objects[kind] = {'name': 'network', 'labels': {}, 'id': 'b' * 64}
                    return 409, {}
                obj = {'name': 'network', 'labels': labels, 'id': 'a' * 64}
                if trial != 'unknown':
                    self.objects[kind] = obj
                if trial in ('pending', 'unknown'):
                    return 503, {}
                return 200, obj
            if kind == 'volumes':
                obj = {'Name': 'volume', 'Labels': labels, 'CreatedAt': '2026-01-01T00:00:00Z'}
                self.objects[kind] = obj
                return 201, obj
            require(kind == 'containers', 'unexpected allocation')
            if trial == 'interrupted':
                self.created.set()
                require(self.resume.wait(5), 'caller did not die')
            obj = {'Name': 'box', 'Config': {'Labels': labels}, 'Id': ID, 'State': {'Status': 'running'}}
            self.objects[kind] = obj
            if trial == 'remounted':
                self.objects['volumes']['CreatedAt'] = '2026-01-02T00:00:00Z'
            if trial in ('lost', 'late'):
                self.late = trial == 'late'
                return None, None
            return 201, {'Id': ID}
        if path == CONFIRM.get(kind):
            require(method == 'GET', 'unexpected confirmation method')
            present = kind in self.objects
            probe = (kind, present)
            self.confirmations.append(probe)
            if present:
                return (200, self.objects[kind]) if kind == 'networks' else (204, None)
            if trial == 'negative' and self.confirmations.count(probe) == 1:
                return 503, {}
            return 404, {}
        if tail == ['json']:
            self.inspects += 1
            if trial == 'negative' and 'containers' in self.deleted and kind in CONFIRM and kind not in self.misses:
                self.misses.add(kind)
                return 404, {}
            if trial == 'pending' and self.inspects == 1:
                return 404, {}
            if trial in ('absent', 'lookup', 'renamed'):
                require(key == ID, 'inspection without captured ID')
                if self.inspects > 1:
                    if trial == 'lookup':
                        return 503, {}
                    if trial == 'absent':
                        self.objects.pop(kind, None)
                    else:
                        self.objects[kind]['Name'] = 'renamed'
        if kind not in self.objects:
            if trial == 'readback' and kind == 'containers':
                self.readbacks += 1
                if self.readbacks == 1:
                    return 503, {}
            return 404, {}
        obj = self.objects[kind]
        if tail == ['json']:
            if self.late and kind == 'containers':
                self.late = False
                return 404, {}
            return 200, obj
        if kind == 'containers':
            require(key == ID, 'mutation without full ID')
            if tail == ['start']:
                if trial == 'replacement':
                    self.objects['networks']['id'] = 'b' * 64
                    self.objects['volumes']['Labels'] = {'org.testcontainers.php.session': 'foreign'}
                return 204, None
            if tail == ['stop']:
                self.stops += 1
                if trial == 'retry' and self.stops == 1:
                    return 503, {}
                return 204, None
        require(method == 'DELETE' and not tail, 'unexpected mutation')
        require(kind == 'containers' or 'containers' not in self.objects, 'dependency barrier')
        self.deleted.append(kind)
        del self.objects[kind]
        if not self.objects:
            self.drained.set()
        return 200, []


class Handler(BaseHTTPRequestHandler):
    def handle_call(self):
        require(self.path.startswith(PREFIX) and 'force=' not in self.path, 'invalid route')
        payload = self.rfile.read(int(self.headers.get('Content-Length', 0)))
        status, reply = self.server.dispatch(self.command, self.path[len(PREFIX):].split('?')[0], json.loads(payload or b'{}'))
        if status is not None:
            self.send_response_only(status)
            self.end_headers()
            if reply is not None:
                self.wfile.write(json.dumps(reply).encode())

    do_GET = do_POST = do_DELETE = handle_call


def run(peer):
    trial = peer.trial
    release = Path(peer.server_address).with_name('release')
    env = dict(os.environ, TESTCONTAINERS_PROVIDER='podman', CONTAINER_HOST='unix://' + peer.server_address,
               TRIAL=trial, RELEASE=str(release))
    with subprocess.Popen(['php', '-r', PROGRAM], env=env, cwd=ROOT, stdin=subprocess.PIPE, stdout=subprocess.PIPE, text=True) as proc:
        # Process loading and the helper handshake are not part of the allocation budget.
        require(select.select([proc.stdout], [], [], 60)[0], f'{trial}: PHP startup timed out: {peer.requests}')
        first = proc.stdout.readline().rstrip('\n')
        started = time.monotonic()
        if first == 'ready' or first.isdecimal():
            proc.stdin.write('go\n')
            proc.stdin.flush()
        if trial == 'interrupted':
            descendant = int(first)
            require(peer.created.wait(5), 'no in-flight POST')
            fd = os.pidfd_open(proc.pid)
            try:
                require(proc.poll() is None and proc.pid != descendant, 'unexpected child identity')
                signal.pidfd_send_signal(fd, signal.SIGKILL)
            finally:
                os.close(fd)
            require(proc.wait(timeout=5) == -signal.SIGKILL, 'child survived')
            child = os.pidfd_open(descendant)
            try:
                peer.resume.set()
                require(peer.drained.wait(2), 'helper missed in-flight effect')
                require(not select.select([child], [], [], 0)[0], 'unrelated child did not outlive cleanup')
            finally:
                release.touch()
                exited = select.select([child], [], [], 5)[0]
                os.close(child)
            require(exited, 'unrelated child did not exit')
        else:
            stdout, _ = proc.communicate(timeout=45 if trial in INCOMPLETE else 10)
            if trial in ('version', 'rootful', 'helper'):
                stdout = first + stdout
            else:
                require(first == 'ready', f'{trial}: handshake failed: {first}')
            if trial in INCOMPLETE:
                require(proc.returncode == 4 and stdout.startswith('rejected: Podman cleanup incomplete:'),
                        f'{trial}: expected incomplete drain: {stdout}')
                require(peer.inspects > 2 and time.monotonic() - started >= 35, f'{trial}: premature drain failure')
            elif trial in ('version', 'rootful', 'helper', 'lost', 'late', 'conflict'):
                require(proc.returncode == 4 and stdout.startswith('rejected:'), f'expected failure: {stdout}')
            else:
                require(proc.returncode == 0 and stdout == 'closed', f'expected success: {stdout}')
    require(peer.failure is None, peer.failure)
    if trial in ('rootful', 'version', 'helper'):
        require(all(p == 'info' for _, p in peer.requests) and not peer.objects, 'not fail-closed')
    elif trial in ('pending', 'unknown'):
        require([p for m, p in peer.requests if m == 'POST'] == ['networks/create'], 'second POST admitted')
        require(peer.deleted == (['networks'] if trial == 'pending' else []) and not peer.objects, 'wrong compensation')
    elif trial in ('absent', 'lookup', 'renamed'):
        require(not peer.deleted and not peer.stops, 'mutation without positive ownership')
        require(set(peer.objects) == (set() if trial == 'absent' else {'containers'}), 'wrong inspection outcome')
    elif trial == 'conflict':
        require(not peer.deleted and set(peer.objects) == {'networks'}, 'existing resource removed')
    elif trial == 'remounted':
        require(('POST', f'containers/{ID}/start') not in peer.requests, 'started with replacement volume')
        require(peer.deleted == ['containers', 'networks'] and set(peer.objects) == {'volumes'}, 'replacement removed')
    elif trial == 'replacement':
        require(peer.deleted == ['containers'] and set(peer.objects) == {'networks', 'volumes'}, 'replacement removed')
    else:
        require(peer.deleted == ['containers', 'networks', 'volumes'] and not peer.objects, 'effects missing or duplicated')
        require(peer.stops == (2 if trial == 'retry' else 1), 'incorrect retry count')
        if trial == 'readback':
            require(peer.readbacks == 2, 'missing verification after failed readback')
        if trial == 'negative':
            for kind in CONFIRM:
                require([present for resource, present in peer.confirmations if resource == kind] == [True, False, False],
                        f'{kind}: missing independent confirmation or retry: {peer.confirmations}')
    print('PASS', trial)


def execute(case):
    with tempfile.TemporaryDirectory() as tmp, Peer(tmp + '/api.sock', case) as server:
        thread = threading.Thread(target=server.serve_forever, args=(0.02,), daemon=True)
        thread.start()
        try:
            run(server)
        finally:
            server.shutdown()
            thread.join()


if __name__ == '__main__':
    for case in ('version', 'rootful', 'helper', 'normal', 'conflict', 'retry', 'readback', 'negative', 'lost', 'late', 'interrupted', 'pending', 'absent'):
        execute(case)
    # Each persistent failure uses a separate peer and the real 35-second helper retry window.
    for case in INCOMPLETE:
        execute(case)

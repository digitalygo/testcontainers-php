"""Exercise the installed public client and real helper against a controlled Unix HTTP peer."""

import json
import os
import re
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
INCOMPLETE = ('replacement', 'remounted', 'unknown', 'lookup', 'renamed', 'delete-stalled')
BUSY = {'cause': 'volume is being used', 'message': 'volume in use: volume is being used', 'response': 409}
DELETE = {
    'delete-lost': (None, None),
    'delete-compensation': (None, None),
    'delete-unknown': (500, BUSY),
    'delete-stalled': (409, dict(BUSY, cause='unknown')),
    'delete-busy': (409, BUSY),
    'delete-accepted': (204, None),
}
# kind, expected POST count, verified create returned, matching effect compensated or closed
FACTORY = {
    'retry-network': ('networks', 3, True, True),
    'retry-volume': ('volumes', 2, True, True),
    'exhaust': ('volumes', 3, False, False),
    'explicit-volume': ('volumes', 1, False, False),
    'generic': ('volumes', 1, False, True),
    'wrong-status': ('volumes', 1, False, True),
    'wrong-kind': ('networks', 1, False, True),
    'uncertain': ('networks', 2, False, True),
    'inspect-conflict': ('networks', 1, False, True),
    'mismatch': ('volumes', 1, False, True),
}
ULID = re.compile(r'tc-php-[0-7][0-9A-HJKMNP-TV-Z]{25}')
PROGRAM = r'''
require 'vendor/autoload.php';
use Testcontainers\ContainerClient\PodmanSession;
use Testcontainers\Container\GenericContainer;
try {
    $s = PodmanSession::getInstance();
    if (in_array(getenv('TRIAL'), ['interrupted', 'cancel-retry'], true)) {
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
    if ($trial === 'cancel-retry') {
        $s->createVolume('volume');
        $s->createNetwork();
    } elseif (str_starts_with($trial, 'delete-')) {
        try {
            $s->createVolume('volume');
            if ($trial === 'delete-compensation') { throw new LogicException('lost POST succeeded'); }
        } catch (RuntimeException $error) {
            if ($trial !== 'delete-compensation' || $error->getCode() !== 1) { throw $error; }
        }
    } elseif (getenv('FACTORY')) {
        try {
            $name = getenv('FACTORY') === 'networks' ? $s->createNetwork()
                : ($trial === 'explicit-volume' ? $s->createVolume('exact.Volume-1') : $s->createVolume());
            echo $name, "\n";
        } catch (RuntimeException $error) {
            if ($error->getCode() !== 1) { throw $error; }
            echo "failed\n";
        }
    } elseif (in_array($trial, ['pending', 'unknown'], true)) {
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
        self.attempts = []
        self.start_ms = time.time_ns() // 1_000_000
        self.objects = {}
        self.deleted = []
        self.volume_deletes = 0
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
            if trial in FACTORY:
                expected, count, success, effect = FACTORY[trial]
                name = data['name']
                require(kind == expected and len(self.attempts) < count, 'unexpected retry')
                if trial == 'explicit-volume':
                    require(name == 'exact.Volume-1', 'explicit name changed')
                else:
                    require(ULID.fullmatch(name), 'noncanonical ULID')
                    stamp = 0
                    for digit in name[7:17]:
                        stamp = stamp * 32 + '0123456789ABCDEFGHJKMNPQRSTVWXYZ'.index(digit)
                    require(self.start_ms <= stamp <= time.time_ns() // 1_000_000, 'not Unix milliseconds')
                self.attempts.append((name, labels['org.testcontainers.php.session'], labels['org.testcontainers.php.allocation']))
                if len(self.attempts) < count or not effect:
                    return (409, {'cause': 'network already exists'}) if kind == 'networks' else (500, {'cause': 'volume already exists'})
                obj = {'name': name, 'labels': labels, 'id': 'a' * 64, 'CreatedAt': '2026-01-01T00:00:00Z'}
                self.objects[kind] = obj
                if trial == 'generic':
                    return 500, {'message': 'volume already exists', 'cause': 'volume already exists!'}
                if trial == 'wrong-status':
                    return 409, {'cause': 'volume already exists'}
                if trial == 'wrong-kind':
                    return 500, {'cause': 'volume already exists'}
                if trial == 'uncertain':
                    return None, None
                return (200 if kind == 'networks' else 201), obj
            if kind == 'networks':
                if trial == 'cancel-retry':
                    require(ULID.fullmatch(data['name']), 'missing generated network name')
                    self.created.set()
                    require(self.resume.wait(5), 'caller did not die')
                    return 409, {}
                require(data['name'] == 'network', 'explicit network name changed')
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
                require(data['name'] == 'volume', 'explicit volume name changed')
                obj = {'Name': 'volume', 'Labels': labels, 'CreatedAt': '2026-01-01T00:00:00Z'}
                self.objects[kind] = obj
                if trial in DELETE:
                    self.objects['control'] = {'Name': 'volume-independent', 'Labels': {}}
                    if trial == 'delete-compensation':
                        return None, None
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
        if trial in FACTORY:
            require(key == self.attempts[-1][0] or path == CONFIRM['networks'], 'touched rejected name')
            if not self.inspects and trial in ('inspect-conflict', 'mismatch'):
                self.inspects += 1
                return (409, {}) if trial == 'inspect-conflict' else (200, dict(self.objects[kind], labels={}))
        if trial in DELETE:
            require(kind == 'volumes' and key == 'volume', 'touched independent control')
            if method == 'DELETE':
                require(not tail, 'invalid DELETE route')
                self.volume_deletes += 1
                if self.volume_deletes == 1:
                    return DELETE[trial]
                # Record unexpected repeats without simulating any prefix mutation.
                if trial != 'delete-busy':
                    self.failure = f'{trial}: repeated volume DELETE without an in-use rejection'
            elif tail == ['json'] and self.volume_deletes == 1:
                self.readbacks += 1
                if self.readbacks == 3 and trial not in ('delete-stalled', 'delete-busy'):
                    del self.objects[kind]
                    self.deleted.append(kind)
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
        return (204, None) if kind == 'volumes' else (200, [])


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
               TRIAL=trial, RELEASE=str(release), FACTORY=FACTORY[trial][0] if trial in FACTORY else '')
    with subprocess.Popen(['php', '-r', PROGRAM], env=env, cwd=ROOT, stdin=subprocess.PIPE, stdout=subprocess.PIPE, text=True) as proc:
        # Process loading and the helper handshake are not part of the allocation budget.
        require(select.select([proc.stdout], [], [], 60)[0], f'{trial}: PHP startup timed out: {peer.requests}')
        first = proc.stdout.readline().rstrip('\n')
        started = time.monotonic()
        if first == 'ready' or first.isdecimal():
            proc.stdin.write('go\n')
            proc.stdin.flush()
        if trial in ('interrupted', 'cancel-retry'):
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
            if trial in FACTORY:
                kind, count, success, effect = FACTORY[trial]
                require(len(peer.attempts) == count, f'{trial}: expected {count} attempts, got {len(peer.attempts)}')
                names, sessions, allocations = zip(*peer.attempts)
                require(len(set(names)) == len(set(allocations)) == count and len(set(sessions)) == 1, 'stale intent')
                require(proc.returncode == 0 and stdout == (names[-1] if success else 'failed') + '\nclosed', trial)
                require(peer.deleted == ([kind] if effect else []) and not peer.objects, 'incorrect factory cleanup')
                require(peer.requests[2:2+count] == [('POST', kind + '/create')] * count, 'reconciled collision')
                require(effect or len(peer.requests) == 2 + count, 'touched collision')
                require(peer.failure is None, peer.failure)
                print('PASS', trial)
                return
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
    elif trial in DELETE:
        busy = trial == 'delete-busy'
        stalled = trial == 'delete-stalled'
        require(peer.volume_deletes == (2 if busy else 1), f'{trial}: {peer.volume_deletes} DELETE attempts')
        require(peer.readbacks >= (1 if busy else 3), f'{trial}: missing passive inspection')
        require(peer.objects.pop('control') == {'Name': 'volume-independent', 'Labels': {}}, 'control changed')
        require(set(peer.objects) == ({'volumes'} if stalled else set()), 'unexpected volume state')
        require(peer.confirmations == ([] if stalled else [('volumes', False)]), 'missing exact absence check')
    elif trial in ('pending', 'unknown'):
        require([p for m, p in peer.requests if m == 'POST'] == ['networks/create'], 'second POST admitted')
        require(peer.deleted == (['networks'] if trial == 'pending' else []) and not peer.objects, 'wrong compensation')
    elif trial in ('absent', 'lookup', 'renamed'):
        require(not peer.deleted and not peer.stops, 'mutation without positive ownership')
        require(set(peer.objects) == (set() if trial == 'absent' else {'containers'}), 'wrong inspection outcome')
    elif trial == 'cancel-retry':
        require([p for m, p in peer.requests if m == 'POST'] == ['volumes/create', 'networks/create'],
                'retry after caller death')
        require(peer.deleted == ['volumes'] and not peer.objects, 'missing earlier cleanup')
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
    for case in DELETE:
        if case not in INCOMPLETE:
            execute(case)
    for case in FACTORY:
        execute(case)
    for case in ('version', 'rootful', 'helper', 'normal', 'conflict', 'retry', 'readback', 'negative',
                 'lost', 'late', 'interrupted', 'cancel-retry', 'pending', 'absent'):
        execute(case)
    # Each persistent failure uses a separate peer and the real 35-second helper retry window.
    for case in INCOMPLETE:
        execute(case)

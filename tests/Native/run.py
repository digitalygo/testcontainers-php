"""Run `python3 -B tests/Native/run.py` after composer install.

Requires Linux /proc and pidfds, Python >=3.9 (stdlib only), PHP CLI, tar,
rootless Podman 5.4.2 with DNS at /run/user/<euid>/podman/podman.sock,
the pinned nginx:alpine digest cached and Docker Hub access for a cold tag.
Use --cached-only for offline development, not for full acceptance. Images
stay cached; no image tags are changed or removed to simulate cache misses.
If all defaults are cached, specify one absent official BusyBox version or
sha256 digest, e.g. python3 -B tests/Native/run.py --cold-image docker.io/library/busybox:1.35.0
"""

import argparse
import http.client
import os
import re
import secrets
import select
import signal
import socket
import subprocess
import tempfile
import threading
import time
from pathlib import Path

from libpod import ALLOCATION, BASE, GENERATED, SESSION, SOCKET, Recorder, api, require

CONSUMER = Path(__file__).with_name('consumer.php')
NGINX = re.search(r"const NGINX = '([^']+)';", CONSUMER.read_text()).group(1)


def busybox(value):
    if not re.fullmatch(r'docker\.io/library/busybox(?::[0-9]{1,3}\.[0-9]{1,3}\.[0-9]{1,3}'
                        r'(?:-musl|-uclibc|-glibc)?|@sha256:[0-9a-f]{64})', value):
        raise argparse.ArgumentTypeError('expected official BusyBox version or sha256 digest')
    return value


def images(cached_only, cold_image=None):
    require(api('GET', f'images/{NGINX}/exists', expected=(204,)), 'nginx missing')
    if cached_only:
        return [NGINX]
    candidates = [cold_image] if cold_image else [
        f'docker.io/library/busybox:{version}{variant}'
        for variant in ('', '-musl', '-uclibc', '-glibc') for version in ('1.37.0', '1.36.1')]
    for image in candidates:
        if api('GET', f'images/{image}/exists', expected=(204, 404), status_only=True) == 404:
            print('Cold image (404):', image)
            return [NGINX, image]
    raise RuntimeError('No absent fixture; choose another --cold-image, do not remove shared images')


def check_recorder(proxy):
    for path in ('/_ping', '/v1.41/info', '/libpod/info', '/v5.4.2/libpod/../info'):
        with socket.socket(socket.AF_UNIX) as sock:
            sock.settimeout(4)
            sock.connect(proxy.server_address)
            sock.sendall(f'GET {path} HTTP/1.1\r\nHost: localhost\r\n\r\n'.encode('ascii'))
            require(sock.recv(128).startswith(b'HTTP/1.1 403'), 'recorder failed open')
    require(proxy.denied == 4 and not proxy.routes, 'unexpected upstream traffic')
    print('PASS 4 negative controls denied before forwarding')
    proxy.denied = 0


def containers(name):
    return [('containers', name), ('containers', name + '-shared')]


def inspect(key, deadline=None):
    kind, name = key
    return api('GET', f'{kind}/{name}/json', expected=(200, 404), deadline=deadline)


def confirm_miss(proxy, key, deadline):
    kind, name = key
    if key not in proxy.identities:
        return  # Preflight and uncreated fixtures have no captured identity.
    if kind in ('containers', 'networks'):
        ref = proxy.identities[key]
        require(isinstance(ref, str) and re.fullmatch('[a-f0-9]{64}', ref), f'invalid {kind[:-1]} ID')
        path, present = f'{kind}/{ref}/json', 200
    else:
        path, present = f'volumes/{name}/exists', 204
    status = api('GET', path, expected=(present, 404), status_only=True, deadline=deadline)
    require(status == 404, f'inconsistent absence for {kind}/{name}: HTTP {status}')


def identity(proxy, key, deadline=None):
    obj = inspect(key, deadline)
    if obj is None:
        confirm_miss(proxy, key, deadline)
        return None
    return proxy.owned(key, obj)


def snapshot(proxy, keys):
    result = {key: identity(proxy, key) for key in keys}
    require(all(result.values()), 'missing resource')
    return result


def gone(proxy, keys, timeout=30):
    end = time.monotonic() + timeout
    pending = list(keys)
    while pending:
        # Podman may report 500 during a concurrent remove. Retry name lookups.
        remaining = []
        for index, (kind, name) in enumerate(pending):
            try:
                status = api('GET', f'{kind}/{name}/json', expected=(200, 404, 500), status_only=True, deadline=end)
                if status == 404:
                    confirm_miss(proxy, (kind, name), end)
            except Exception as error:
                detail = str(error) if isinstance(error, RuntimeError) else type(error).__name__
                raise RuntimeError(f'absence unverified for {kind}/{name}: {detail}; '
                                   f'pending: {remaining + pending[index:]}') from error
            if status != 404:
                remaining.append((kind, name))
        pending = remaining
        if pending:
            require(time.monotonic() < end, f'not removed: {pending}')
            time.sleep(0.25)
    print('404:', ' '.join('/'.join(key) for key in keys))


def cleanup(proxy, managed, external):
    # Give the SDK its own deadline first. Never turn emergency cleanup into a pass.
    problems = []
    try:
        gone(proxy, managed)
    except Exception as error:
        problems.append(f'SDK cleanup: {type(error).__name__}: {error}')
    end = time.monotonic() + 30

    def checked(key):
        try:
            return identity(proxy, key, end)
        except (OSError, http.client.HTTPException) as error:
            problems.append(f'{"/".join(key)} inspect: {type(error).__name__}; retrying once')
            return identity(proxy, key, end)

    for key in managed + external:
        if key not in proxy.labels:
            continue  # No create intent. Still verify absence below.
        kind, name = key
        stage = 'inspect'
        try:
            ref = checked(key)
            if not ref:
                continue
            if key in managed:
                problems.append(f'emergency cleanup needed for {kind}/{name}')
            if kind == 'containers':
                stage = 'stop'
                api('POST', f'containers/{ref}/stop?t=3', expected=(204, 304, 404), deadline=end)
            stage = 'recheck ownership'
            if checked(key) is None:
                continue
            # Podman checks network attachments by name. Both dependency types
            # require matching labels and a stable ID/CreatedAt before removal.
            stage = 'delete'
            target = ref if kind == 'containers' else name
            if kind == 'volumes':
                proxy.reserve_volume_delete(key, emergency=True)
            api('DELETE', f'{kind}/{target}', expected=(200, 204, 404), deadline=end)
        except Exception as error:
            detail = str(error) if isinstance(error, RuntimeError) else type(error).__name__
            problems.append(f'{kind}/{name} {stage}: {detail}')
    try:
        gone(proxy, managed + external, 5)
    except Exception as error:
        problems.append(f'final verification: {type(error).__name__}: {error}')
    require(not problems, '; '.join(problems))


def start_ticks(pid):
    # Field 22, after the parenthesized comm (which may itself contain spaces).
    return Path(f'/proc/{pid}/stat').read_text().rsplit(')', 1)[1].split()[19]


def handshake(proc, pattern):
    end = time.monotonic() + 120
    data = b''
    while True:
        remaining = end - time.monotonic()
        require(remaining > 0 and select.select([proc.stdout], [], [], remaining)[0], 'fixture timeout')
        chunk = os.read(proc.stdout.fileno(), 4096)
        if not chunk:
            raise RuntimeError(f'fixture exited before readiness: {proc.wait(timeout=5)}')
        data += chunk
        while b'\n' in data:
            line, data = data.split(b'\n', 1)
            text = line.decode('ascii')
            if text.startswith(('PASS ', 'FAIL ')):
                print(text)
                continue
            match = re.fullmatch(pattern, text)
            require(match, 'unexpected fixture handshake')
            return match


def run(proxy, directory, prefix, managed, external, extra):
    env = dict(os.environ, TESTCONTAINERS_PROVIDER='podman', CONTAINER_HOST='unix://' + proxy.server_address,
               DOCKER_HOST='unix:///nonexistent/docker.sock', NO_PROXY='localhost,127.0.0.1', no_proxy='localhost,127.0.0.1')
    children = {}
    resources = {}
    sessions = set()
    allocations = set()
    live, killed = prefix + '-live', prefix + '-kill'
    shared = prefix + '-external'
    try:
        for kind, name in external:
            labels = {'php.acceptance': name, ALLOCATION: secrets.token_hex(24)}
            proxy.labels[kind, name] = labels
            reply = api('POST', kind + '/create', {'name': name, 'labels': labels}, (200, 201))
            proxy.identities[kind, name] = reply['id'] if kind == 'networks' else reply['CreatedAt']
        before = snapshot(proxy, external)
        for name in (live, killed):
            pull = proxy.images[-1] if name == live and len(proxy.images) == 2 else '-'
            proc = subprocess.Popen(['php', str(CONSUMER), name, shared, str(directory / 'bind'), pull],
                                    env=env, stdin=subprocess.PIPE, stdout=subprocess.PIPE, stderr=subprocess.DEVNULL)
            children[name] = proc, start_ticks(proc.pid)
        # Both processes must allocate independently before either starts using its resources.
        for name, (proc, _) in children.items():
            network, volume = handshake(proc, rf'ALLOCATED {proc.pid} {name} ({GENERATED}) ({GENERATED})').groups()
            deps = [('networks', network), ('volumes', volume)]
            snapshot(proxy, deps)
            resources[name] = containers(name) + deps
            for key in deps:
                sessions.add(proxy.labels[key][SESSION])
                allocations.add(proxy.labels[key][ALLOCATION])
        require(len(sessions) == 2 and len(allocations) == 4, 'duplicate session or allocation')
        require(len({n for k, n in managed if k != 'containers'}) == 4, 'expected four distinct ULIDs')
        print('PASS concurrent independent ULID allocations')
        for proc, _ in children.values():
            proc.stdin.write(b'start\n')
            proc.stdin.flush()
        for name, (proc, ticks) in children.items():
            container = handshake(proc, rf'READY {proc.pid} {name} ([0-9a-f]{{64}})').group(1)
            current = snapshot(proxy, resources[name])
            require(len({proxy.labels[key][SESSION] for key in current}) == 1, 'session mismatch')
            require(current['containers', name] == container, 'container ID mismatch')
            server = inspect(('containers', name))
            for key, network, volume in [(('containers', name), resources[name][2][1], resources[name][3][1]),
                                         (('containers', name + '-shared'), shared, shared)]:
                obj = inspect(key)
                require(obj['State']['Running'] and network in obj['NetworkSettings']['Networks'], 'network not attached')
                require(any(m.get('Name') == volume for m in obj['Mounts']), 'volume not attached')
            binding = server['NetworkSettings']['Ports']['80/tcp'][0]
            require(binding['HostIp'] == '127.0.0.1' and int(binding['HostPort']) > 1023, 'unsafe port binding')
            if name == live:
                sibling = proc
                before.update(current)
                continue
            gone(proxy, extra, 5)
            require(proxy.dropped == {live + '-lost', killed + '-lost'}, 'lost replies not exercised')
            print('PASS dropped committed create responses and verified automatic removal')
            require(sibling.poll() is None and snapshot(proxy, before) == before, 'sibling not live')
            fd = os.pidfd_open(proc.pid)
            try:
                require(start_ticks(proc.pid) == ticks and proc.poll() is None, 'fixture identity changed')
                print('SIGKILL verified child:', name, proc.pid, ticks, container)
                signal.pidfd_send_signal(fd, signal.SIGKILL)
            finally:
                os.close(fd)
            require(proc.wait(timeout=5) == -signal.SIGKILL, 'child did not die from SIGKILL')
        gone(proxy, resources[killed])
        require(sibling.poll() is None and snapshot(proxy, before) == before, 'isolation failed')
        print('PASS sibling and external network/volume identities unchanged')
        sibling.stdin.write(b'close\n')
        sibling.stdin.flush()
        handshake(sibling, rf'CLOSED {sibling.pid} {live}')
        gone(proxy, managed, 5)
        require(sibling.poll() is None, 'fixture exited before close was verified')
        require(snapshot(proxy, external) == {key: before[key] for key in external}, 'external resources lost')
        print('PASS idempotent close before PHP shutdown, external resources survived both sessions')
        sibling.stdin.close()
        require(sibling.wait(timeout=5) == 0, 'sibling shutdown failed')
    finally:
        for child, _ in children.values():
            child.stdin.close()
        for child, _ in children.values():
            child.wait(timeout=45)
            child.stdout.close()


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    selection = parser.add_mutually_exclusive_group()
    selection.add_argument('--cached-only', action='store_true')
    selection.add_argument('--cold-image', type=busybox)
    args = parser.parse_args()
    prefix = 'tcphp-' + secrets.token_hex(12)
    print('Native attempt:', prefix, flush=True)
    info = api('GET', 'info')
    security = info['host']['security']
    require(security['rootless'] and info['version']['Version'] == '5.4.2', 'requires rootless Podman 5.4.2')
    print(SOCKET, '5.4.2 rootless; SELinux:', security['selinuxEnabled'])
    names = (prefix + '-live', prefix + '-kill')
    extra = [('containers', name + '-' + suffix) for name in names
             for suffix in ('peer', 'health', 'exec', 'exec-timeout', 'failed', 'cold', 'hot', 'lost', 'auto')]
    managed = containers(names[0]) + containers(names[1]) + extra
    external = [(kind, prefix + '-external') for kind in ('networks', 'volumes')]
    require(not any(inspect(key) for key in managed + external), 'fixture collision')
    with tempfile.TemporaryDirectory(prefix=prefix) as tmp:
        directory = Path(tmp)
        (directory / 'bind').mkdir()
        (directory / 'bind/file').write_text('bound')
        with Recorder(str(directory / 'recorder.sock'), images(args.cached_only, args.cold_image), managed) as proxy:
            worker = threading.Thread(target=proxy.serve_forever, daemon=True)
            worker.start()
            try:
                try:
                    check_recorder(proxy)
                    run(proxy, directory, prefix, managed, external, extra)
                finally:
                    cleanup(proxy, managed, external)
            finally:
                proxy.shutdown()
                worker.join()
                proxy.server_close()  # Join relay threads before judging late failures.
                for template, count in sorted(proxy.routes.items()):
                    print(count, template)
                print('Denied SDK requests:', proxy.denied)
                print('Recorder failures:', dict(proxy.failures))
            require(not proxy.denied, 'SDK request denied')
            require(not proxy.failures, 'recorder transport or handler failure')
            require(proxy.routes['POST ' + BASE + 'images/pull'] == int(not args.cached_only), 'wrong pull count')
            for method, paths in {
                'GET': ['info', 'containers/:id/json', 'containers/:id/logs', 'exec/:id/json'],
                'POST': ['containers/create', 'containers/:id/start', 'containers/:id/stop',
                         'containers/:id/restart', 'containers/:id/exec', 'exec/:id/start'],
                'PUT': ['containers/:id/archive'],
                'DELETE': ['containers/:id', 'networks/:id', 'volumes/:id'],
            }.items():
                for path in paths:
                    require(proxy.routes[method + ' ' + BASE + path], f'missing SDK traffic: {path}')
            print('PASS native public contract' + (' (cached only)' if args.cached_only else ''))


if __name__ == '__main__':
    main()

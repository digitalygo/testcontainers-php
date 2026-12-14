"""Run `python3 -B tests/Native/run.py` after composer install.

Requires Linux /proc and pidfds, Python >=3.9 (stdlib only), PHP CLI, tar,
rootless Podman 5.4.2 with DNS at /run/user/<euid>/podman/podman.sock,
the pinned nginx:alpine digest cached and Docker Hub access for a cold tag.
Use --cached-only for offline development, not for full acceptance. Images
stay cached; no image tags are changed or removed to simulate cache misses.
"""

import argparse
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

from libpod import BASE, SOCKET, Recorder, api, require

CONSUMER = Path(__file__).with_name('consumer.php')
NGINX = re.search(r"const NGINX = '([^']+)';", CONSUMER.read_text()).group(1)


def images(cached_only):
    require(api('GET', f'images/{NGINX}/exists', expected=(204,)), 'nginx missing')
    if cached_only:
        return [NGINX]
    for variant in ('', '-musl', '-uclibc', '-glibc'):
        for version in ('1.37.0', '1.36.1'):
            image = f'docker.io/library/busybox:{version}{variant}'
            if not api('GET', f'images/{image}/exists', expected=(204, 404)):
                print('Cold image (404):', image)
                return [NGINX, image]
    raise RuntimeError('No absent fixture tag; do not remove shared images')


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


def resources(name):
    return [('containers', name), ('containers', name + '-shared'),
            ('networks', name + '-net'), ('volumes', name + '-vol')]


def inspect(key):
    kind, name = key
    return api('GET', f'{kind}/{name}/json', expected=(200, 404))


def identity(proxy, key):
    kind, name = key
    obj = inspect(key)
    if obj is None:
        return None
    if kind == 'containers':
        require(obj['Name'].lstrip('/') == name and obj['Config']['Labels']['php.acceptance'] == name,
                'container ownership mismatch')
        return obj['Id']
    labels = obj.get('Labels') or obj.get('labels')
    require((obj.get('Name') or obj.get('name')) == name and labels == proxy.labels[key],
            'resource ownership mismatch')
    return obj['id'] if kind == 'networks' else obj['CreatedAt']


def snapshot(proxy, keys):
    result = {key: identity(proxy, key) for key in keys}
    require(all(result.values()), 'missing resource')
    return result


def gone(keys, timeout=30):
    end = time.monotonic() + timeout
    pending = list(keys)
    while pending:
        # Podman may report 500 during a concurrent remove. Only 404 proves absence.
        pending = [(kind, name) for kind, name in pending
                   if api('GET', f'{kind}/{name}/json', expected=(200, 404, 500), status_only=True) != 404]
        if pending:
            require(time.monotonic() < end, f'not removed: {pending}')
            time.sleep(0.25)
    print('404:', ' '.join('/'.join(key) for key in keys))


def cleanup(proxy, managed, external):
    # Give the SDK its own deadline first. Never turn emergency cleanup into a pass.
    problems = []
    try:
        gone(managed)
    except RuntimeError as error:
        problems.append(str(error))
    for key in managed + external:
        kind, name = key
        try:
            ref = identity(proxy, key)
            if not ref:
                continue
            if kind == 'containers':
                api('POST', f'containers/{ref}/stop?t=3', expected=(204, 304, 404))
            if kind != 'containers':
                require(ref == identity(proxy, key), 'external resource replaced')
                ref = name
            api('DELETE', f'{kind}/{ref}', expected=(200, 204, 404))
        except Exception as error:
            problems.append(f'{kind}/{name}: {type(error).__name__}')
    gone(managed + external, 5)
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
    children = []
    live, killed = prefix + '-live', prefix + '-kill'
    shared = prefix + '-external'
    try:
        for kind, name in external:
            labels = {'php.acceptance': name}
            api('POST', kind + '/create', {'name': name, 'labels': labels}, (200, 201))
            proxy.labels[kind, name] = labels
        before = snapshot(proxy, external)
        for name in (live, killed):
            pull = proxy.images[-1] if name == live and len(proxy.images) == 2 else '-'
            proc = subprocess.Popen(['php', str(CONSUMER), name, shared, str(directory / 'bind'), pull],
                                    env=env, stdin=subprocess.PIPE, stdout=subprocess.PIPE, stderr=subprocess.DEVNULL)
            children.append(proc)
            ticks = start_ticks(proc.pid)
            container = handshake(proc, rf'READY {proc.pid} {name} ([0-9a-f]{{64}})').group(1)
            current = snapshot(proxy, resources(name))
            require(current['containers', name] == container, 'container ID mismatch')
            server = inspect(('containers', name))
            require(server['State']['Running'], 'container not running')
            binding = server['NetworkSettings']['Ports']['80/tcp'][0]
            require(binding['HostIp'] == '127.0.0.1' and int(binding['HostPort']) > 1023, 'unsafe port binding')
            if name == live:
                sibling = proc
                before.update(current)
                gone(extra, 5)
                require(proxy.dropped, 'lost reply not exercised')
                print('PASS dropped a committed create response')
                continue
            fd = os.pidfd_open(proc.pid)
            try:
                require(start_ticks(proc.pid) == ticks and proc.poll() is None, 'fixture identity changed')
                print('SIGKILL verified child:', name, proc.pid, ticks, container)
                signal.pidfd_send_signal(fd, signal.SIGKILL)
            finally:
                os.close(fd)
            require(proc.wait(timeout=5) == -signal.SIGKILL, 'child did not die from SIGKILL')
        gone(resources(killed))
        require(sibling.poll() is None and snapshot(proxy, before) == before, 'isolation failed')
        print('PASS sibling and external network/volume identities unchanged')
        sibling.stdin.write(b'close\n')
        sibling.stdin.flush()
        handshake(sibling, rf'CLOSED {sibling.pid} {live}')
        gone(managed, 5)
        require(sibling.poll() is None, 'fixture exited before close was verified')
        require(snapshot(proxy, external) == {key: before[key] for key in external}, 'external resources lost')
        print('PASS idempotent close before PHP shutdown, external resources survived both sessions')
        sibling.stdin.close()
        require(sibling.wait(timeout=5) == 0, 'sibling shutdown failed')
    finally:
        for child in children:
            child.stdin.close()
            child.wait(timeout=45)
            child.stdout.close()


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--cached-only', action='store_true')
    args = parser.parse_args()
    info = api('GET', 'info')
    security = info['host']['security']
    require(security['rootless'] and info['version']['Version'] == '5.4.2', 'requires rootless Podman 5.4.2')
    print(SOCKET, '5.4.2 rootless; SELinux:', security['selinuxEnabled'])
    prefix = 'tcphp-' + secrets.token_hex(12)
    live = resources(prefix + '-live')
    killed = resources(prefix + '-kill')
    extra = [('containers', prefix + '-live-' + suffix)
             for suffix in ('peer', 'health', 'exec', 'exec-timeout', 'failed', 'cold', 'hot')]
    managed = live[:2] + extra + [('containers', prefix + '-live-lost')] + killed[:2] + live[2:] + killed[2:]
    external = [(kind, prefix + '-external') for kind in ('networks', 'volumes')]
    require(not any(inspect(key) for key in managed + external), 'fixture collision')
    with tempfile.TemporaryDirectory(prefix=prefix) as tmp:
        directory = Path(tmp)
        (directory / 'bind').mkdir()
        (directory / 'bind/file').write_text('bound')
        with Recorder(str(directory / 'recorder.sock'), images(args.cached_only), managed) as proxy:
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
                for template, count in sorted(proxy.routes.items()):
                    print(count, template)
                print('Denied SDK requests:', proxy.denied)
            require(not proxy.denied, 'SDK request denied')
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

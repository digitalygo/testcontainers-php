"""Offline harness checks: python3 -B tests/Native/test_harness.py -v"""

import argparse
import io
import socket
import tempfile
import threading
import unittest
from contextlib import redirect_stdout
from unittest.mock import patch

import libpod
import run


class HarnessTest(unittest.TestCase):
    def setUp(self):
        directory = tempfile.TemporaryDirectory()
        self.addCleanup(directory.cleanup)
        self.proxy = libpod.Recorder(directory.name + '/test.sock', [], [])
        self.addCleanup(self.proxy.server_close)
        upstream = patch.object(libpod, 'SOCKET', directory.name + '/no-engine.sock')
        upstream.start()
        self.addCleanup(upstream.stop)

    def test_attempt_precedes_preflight(self):
        output = io.StringIO()
        with patch('sys.argv', ['run.py']), redirect_stdout(output), patch.object(run, 'api', side_effect=TimeoutError):
            with self.assertRaises(TimeoutError):
                run.main()
        self.assertRegex(output.getvalue(), r'^Native attempt: tcphp-[0-9a-f]{24}\n$')

    def test_policy_denials_and_late_errors_are_separate(self):
        worker = threading.Thread(target=self.proxy.serve_forever, args=(0.01,))
        worker.start()
        try:
            run.check_recorder(self.proxy)
            with patch.object(libpod.Relay, 'forward', side_effect=[TimeoutError, BrokenPipeError]):
                for _ in range(2):
                    with socket.socket(socket.AF_UNIX) as sock:
                        sock.settimeout(2)
                        sock.connect(self.proxy.server_address)
                        sock.sendall(f'GET {libpod.BASE}info HTTP/1.1\r\n\r\n'.encode())
                        self.assertEqual(sock.recv(128), b'')
        finally:
            self.proxy.shutdown()
            worker.join()
            self.proxy.server_close()
        self.assertEqual(self.proxy.denied, 0)
        self.assertEqual(self.proxy.failures, {'TimeoutError': 1, 'BrokenPipeError': 1})

    def test_native_headers_are_checked_before_forwarding(self):
        relay = libpod.Relay.__new__(libpod.Relay)
        relay.server = self.proxy
        request = f'GET {libpod.BASE}info HTTP/1.1\r\nContent-Type: application/json\r\n'
        for name in ('X-Registry-Auth', 'x-registry-config', 'Authorization', 'Proxy-Authorization', 'Cookie'):
            with self.subTest(name=name), patch.object(relay, 'forward') as forward:
                relay.rfile = io.BytesIO(f'{request}{name}: fixture\r\n\r\n'.encode())
                relay.wfile = io.BytesIO()
                relay.handle()
                forward.assert_not_called()
                self.assertTrue(relay.wfile.getvalue().startswith(b'HTTP/1.1 403'))
        self.assertFalse(self.proxy.routes)
        relay.rfile = io.BytesIO(f'{request}\r\n'.encode())
        prepared, _ = relay.prepare()
        self.assertIn(b'Content-Type: application/json\r\n', prepared)

    def test_sdk_delete_is_journaled_before_dispatch_and_never_replayed_by_cleanup(self):
        key = ('volumes', 'fixture')
        self.proxy.names.append(key)
        labels = {libpod.SESSION: 'a' * 64, libpod.ALLOCATION: 'b' * 48}
        self.proxy.labels[key] = labels
        volume = {'Name': key[1], 'Labels': labels, 'CreatedAt': 'original'}
        relay = libpod.Relay.__new__(libpod.Relay)
        relay.server = self.proxy
        relay.rfile = io.BytesIO(f'DELETE {libpod.BASE}volumes/fixture HTTP/1.1\r\n\r\n'.encode())

        def unresolved(request, drop):
            self.assertIn(key, self.proxy.volume_deletes)
            raise TimeoutError

        with patch.object(relay, 'readback', return_value=volume), patch.object(relay, 'forward', unresolved):
            with self.assertRaises(TimeoutError):
                relay.handle()
        with patch.object(run, 'api', side_effect=[TimeoutError, volume, volume, 404, 404]) as api:
            with self.assertRaisesRegex(RuntimeError, 'TimeoutError.*prior SDK volume delete'):
                run.cleanup(self.proxy, [key], [])
        self.assertTrue(all(c.args[0] == 'GET' for c in api.call_args_list))
        self.assertEqual(api.call_args.args[1], 'volumes/fixture/exists')

    def test_emergency_reservation_blocks_late_sdk_delete(self):
        key = ('volumes', 'fixture')
        self.proxy.reserve_volume_delete(key, emergency=True)
        with self.assertRaisesRegex(RuntimeError, 'already attempted'):
            self.proxy.reserve_volume_delete(key)

    def test_absence_requires_both_misses_only_for_known_dependencies(self):
        keys = [('networks', 'network'), ('volumes', 'volume'), ('networks', 'unused'), ('volumes', 'unused')]
        ref = 'f' * 64
        self.proxy.identities.update({keys[0]: ref, keys[1]: 'created'})
        with patch.object(run, 'api', return_value=404) as api:
            run.gone(self.proxy, keys)
        self.assertEqual([c.args[1] for c in api.call_args_list], [
            'networks/network/json', f'networks/{ref}/json', 'volumes/volume/json', 'volumes/volume/exists',
            'networks/unused/json', 'volumes/unused/json'])
        self.assertEqual(len({c.kwargs['deadline'] for c in api.call_args_list}), 1)

    def test_container_miss_requires_full_id_only_when_known(self):
        key = ('containers', 'victim')
        ref = 'c' * 64
        self.proxy.identities[key] = ref
        with patch.object(run, 'api', return_value=404) as api:
            run.gone(self.proxy, [('containers', 'unused'), key])
        self.assertEqual([c.args for c in api.call_args_list], [
            ('GET', 'containers/unused/json'), ('GET', 'containers/victim/json'), ('GET', f'containers/{ref}/json')])
        api.assert_called_with('GET', f'containers/{ref}/json', expected=(200, 404), status_only=True,
                               deadline=api.call_args_list[1].kwargs['deadline'])
        self.proxy.identities[key] = ref[:12]
        with patch.object(run, 'api', return_value=404) as api:
            with self.assertRaisesRegex(RuntimeError, 'invalid container ID'):
                run.gone(self.proxy, [key])
            self.assertEqual(api.call_count, 1)

    def test_final_container_confirmation_rejects_presence_or_timeout(self):
        key = ('containers', 'victim')
        self.proxy.identities[key] = 'c' * 64
        self.proxy.labels[key] = {libpod.ALLOCATION: 'b' * 48}
        for result, message in [(200, 'inconsistent absence'), (TimeoutError, 'TimeoutError')]:
            with self.subTest(result=result):
                with patch.object(run, 'api', side_effect=[404, 404, None, 404, 404, result]) as api:
                    with self.assertRaisesRegex(RuntimeError, f'final verification: .*{message}'):
                        run.cleanup(self.proxy, [key], [])
                    self.assertTrue(all(c.args[0] == 'GET' for c in api.call_args_list))

    def test_inconsistent_or_timed_out_confirmation_fails_crash_and_emergency_checks(self):
        for kind, present in [('containers', 200), ('networks', 200), ('volumes', 204)]:
            key = (kind, 'shared')
            self.proxy.identities[key] = 'a' * 64
            self.proxy.labels[key] = {libpod.ALLOCATION: 'b' * 48}
            for result, message in [(present, 'inconsistent absence'), (TimeoutError, 'TimeoutError')]:
                with self.subTest(kind=kind, result=result):
                    with patch.object(run, 'api', side_effect=[404, result]):
                        with self.assertRaisesRegex(RuntimeError, message):
                            run.gone(self.proxy, [key])
                    replies = [None, result] + ([None, 404] if result is TimeoutError else []) + [404, 404]
                    with patch.object(run, 'api', side_effect=replies) as api:
                        with self.assertRaisesRegex(RuntimeError, f'{kind}/shared inspect: .*{message}'):
                            run.cleanup(self.proxy, [], [key])
                        self.assertTrue(all(c.args[0] == 'GET' for c in api.call_args_list))

    def test_final_confirmation_after_explicit_delete_is_mandatory(self):
        key = ('volumes', 'shared')
        labels = {libpod.ALLOCATION: 'a' * 48}
        self.proxy.labels[key] = labels
        volume = {'Name': key[1], 'Labels': labels, 'CreatedAt': 'original'}
        with patch.object(run, 'api', side_effect=[volume, volume, True, 404, TimeoutError]) as api:
            with self.assertRaisesRegex(RuntimeError, 'final verification: .*TimeoutError'):
                run.cleanup(self.proxy, [], [key])
        self.assertEqual([c.args[0] for c in api.call_args_list], ['GET', 'GET', 'DELETE', 'GET', 'GET'])
        self.assertEqual(api.call_args.args[1], 'volumes/shared/exists')

    def test_cold_fixture_allowlist_and_native_miss(self):
        base = 'docker.io/library/busybox'
        for invalid in ['busybox:1.35.0', 'example.org/library/busybox:1.35.0', base + ':latest',
                        base + ':1.35', base + ':1.35.0?x', base + '@sha256:' + 'f' * 63]:
            with self.assertRaises(argparse.ArgumentTypeError):
                run.busybox(invalid)
        for image in [base + ':1.35.0', base + ':1.35.0-musl', base + '@sha256:' + 'f' * 64]:
            with patch.object(run, 'api', side_effect=[True, 404]) as api:
                self.assertEqual(run.images(False, run.busybox(image)), [run.NGINX, image])
                api.assert_called_with('GET', f'images/{image}/exists', expected=(204, 404), status_only=True)
            with patch.object(run, 'api', side_effect=[True, 204]) as api:
                with self.assertRaisesRegex(RuntimeError, 'No absent fixture'):
                    run.images(False, image)
                self.assertEqual([c.args[0] for c in api.call_args_list], ['GET', 'GET'])
        with patch.object(run, 'api', side_effect=[True] + [204] * 8) as api:
            with self.assertRaisesRegex(RuntimeError, 'No absent fixture'):
                run.images(False)
            self.assertEqual(api.call_count, 9)
        with patch.object(run, 'api', side_effect=[True, TimeoutError]):
            with self.assertRaises(TimeoutError):
                run.images(False, image)

    def test_force_delete_is_never_forwarded(self):
        for kind in ('containers', 'networks', 'volumes'):
            with self.assertRaisesRegex(RuntimeError, 'force delete'):
                libpod.route('DELETE', f'{libpod.BASE}{kind}/fixture?force=true', [])

    def test_timeout_does_not_skip_owned_cleanup_or_turn_into_a_pass(self):
        key = ('containers', 'fixture')
        self.proxy.names.append(key)
        labels = {'php.acceptance': key[1], libpod.SESSION: 'a' * 64, libpod.ALLOCATION: 'b' * 48}
        self.proxy.labels[key] = labels
        ref = 'c' * 64
        owned = {'Name': key[1], 'Id': ref, 'Config': {'Labels': dict(labels, image='extra')}}
        other = ('containers', 'other')
        self.proxy.names.append(other)
        self.proxy.labels[other] = {**labels, 'php.acceptance': other[1]}
        foreign = {'Name': other[1], 'Id': 'e' * 64,
                   'Config': {'Labels': {**self.proxy.labels[other], libpod.ALLOCATION: 'd' * 48}}}
        with patch.object(run, 'api', side_effect=[TimeoutError, foreign, TimeoutError, owned, True, owned, True,
                                                   404, 404, 404]) as api:
            with self.assertRaisesRegex(RuntimeError, 'TimeoutError.*other inspect: container ownership mismatch'):
                run.cleanup(self.proxy, [other, key], [])
        writes = [c.args for c in api.call_args_list if c.args[0] != 'GET']
        self.assertEqual(writes, [('POST', f'containers/{ref}/stop?t=3'), ('DELETE', f'containers/{ref}')])

    def test_replaced_dependencies_are_not_deleted_and_final_error_is_retained(self):
        external = [('networks', 'shared'), ('volumes', 'shared')]
        labels = {'php.acceptance': 'shared', libpod.ALLOCATION: 'a' * 48}
        network = {'name': 'shared', 'labels': labels, 'id': '1' * 64}
        volume = {'Name': 'shared', 'Labels': labels, 'CreatedAt': 'original'}
        for key, obj in zip(external, (network, volume)):
            self.proxy.labels[key] = labels
            self.proxy.owned(key, obj)
        with patch.object(run, 'api', side_effect=[dict(network, id='2' * 64), volume,
                                                   dict(volume, CreatedAt='new'), TimeoutError]) as api:
            with self.assertRaisesRegex(RuntimeError, 'networks/shared inspect: resource identity changed.*'
                                        'volumes/shared recheck ownership: resource identity changed.*'
                                        'final verification: .*TimeoutError'):
                run.cleanup(self.proxy, [], external)
        self.assertTrue(all(c.args[0] == 'GET' for c in api.call_args_list))


if __name__ == '__main__':
    unittest.main()

<?php

declare(strict_types=1);

namespace Testcontainers\Tests\Unit\ContainerClient;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use Testcontainers\Container\GenericContainer;
use Testcontainers\ContainerClient\DockerContainerClient;
use Testcontainers\ContainerClient\Podman\Allocation;
use Testcontainers\ContainerClient\Podman\Libpod;

final class LibpodTest extends TestCase
{
    public function testExplicitTransportCannotFallBack(): void
    {
        $provider = getenv('TESTCONTAINERS_PROVIDER');
        $host = getenv('CONTAINER_HOST');
        try {
            putenv('TESTCONTAINERS_PROVIDER=podman');
            putenv('CONTAINER_HOST=tcp://localhost:9999');
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('CONTAINER_HOST');
            (new GenericContainer('alpine:3.23'))->start();
        } finally {
            putenv($provider === false ? 'TESTCONTAINERS_PROVIDER' : "TESTCONTAINERS_PROVIDER=$provider");
            putenv($host === false ? 'CONTAINER_HOST' : "CONTAINER_HOST=$host");
        }
    }

    public function testNativeModeCannotAcquireDockerSingleton(): void
    {
        $provider = getenv('TESTCONTAINERS_PROVIDER');
        try {
            putenv('TESTCONTAINERS_PROVIDER=podman');
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('unsupported');
            DockerContainerClient::getDockerClient();
        } finally {
            putenv($provider === false ? 'TESTCONTAINERS_PROVIDER' : "TESTCONTAINERS_PROVIDER=$provider");
        }
    }

    public function testSocketDiscoveryAndExplicitPrecedence(): void
    {
        $xdg = getenv('XDG_RUNTIME_DIR');
        $host = getenv('CONTAINER_HOST');
        try {
            putenv('CONTAINER_HOST');
            putenv('XDG_RUNTIME_DIR=/tmp/example/');
            self::assertSame('/tmp/example/podman/podman.sock', Libpod::socketPath());
            putenv('CONTAINER_HOST=unix:///tmp/explicit.sock');
            self::assertSame('/tmp/explicit.sock', Libpod::socketPath());
            putenv('CONTAINER_HOST=');
            $this->expectException(RuntimeException::class);
            Libpod::socketPath();
        } finally {
            putenv($host === false ? 'CONTAINER_HOST' : "CONTAINER_HOST=$host");
            putenv($xdg === false ? 'XDG_RUNTIME_DIR' : "XDG_RUNTIME_DIR=$xdg");
        }
    }

    public function testRegularFilesAreNotSockets(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unix socket');
        new Libpod(__FILE__);
    }

    public function testRejectsUntrustedSocketPathsBeforeConnecting(): void
    {
        $dir = sys_get_temp_dir() . '/tc-' . bin2hex(random_bytes(6));
        mkdir($dir, 0o700);
        $socket = "$dir/api.sock";
        $server = stream_socket_server("unix://$socket", $code, $message, STREAM_SERVER_BIND);
        self::assertIsResource($server);
        try {
            symlink($dir, "$dir/link");
            symlink($socket, "$dir/alias");
            chmod($socket, 0o600);
            foreach (["$dir/link/api.sock", "$dir/alias", "$dir/./api.sock", "$dir//api.sock", "$dir/../api.sock"] as $path) {
                self::assertUntrusted($path);
            }
            link($socket, "$dir/second");
            try {
                self::assertUntrusted($socket);
            } finally {
                unlink("$dir/second");
            }
            chmod($socket, 0o666);
            self::assertUntrusted($socket);
            chmod($socket, 0o600);
            chmod($dir, 0o770);
            self::assertUntrusted($socket);
            chmod($dir, 0o777);
            self::assertUntrusted($socket);
        } finally {
            chmod($dir, 0o700);
            fclose($server);
            unlink("$dir/link");
            unlink("$dir/alias");
            unlink($socket);
            rmdir($dir);
        }
    }

    private static function assertUntrusted(string $path): void
    {
        try {
            new Libpod($path);
            self::fail('Accepted an untrusted socket');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('trusted absolute Podman Unix socket', $error->getMessage());
        }
    }

    public function testPrivateSocketMetadataIsCheckedBeforeAndAfterRequests(): void
    {
        $dir = sys_get_temp_dir() . '/tc-' . bin2hex(random_bytes(6));
        mkdir($dir, 0o700);
        $socket = "$dir/api.sock";
        $peer = <<<'PHP'
            $server = stream_socket_server('unix://' . $argv[1]);
            chmod($argv[1], 0660);
            echo "ready\n";
            $body = '{"version":{"Version":"5.4.2","APIVersion":"5.4.2","Os":"linux"},"host":{"security":{"rootless":true}}}';
            for ($i = 0; $i < 2; ++$i) {
                $client = stream_socket_accept($server, 5);
                if (!$client) {
                    exit(1);
                }
                while (($line = fgets($client)) !== false && $line !== "\r\n") {
                    if (stripos($line, 'X-Registry-Auth:') === 0) {
                        exit(2);
                    }
                }
                if ($i === 1) {
                    chmod($argv[1], 0600);
                }
                fwrite($client, "HTTP/1.1 200 OK\r\nConnection: close\r\nContent-Length: " . strlen($body) . "\r\n\r\n" . $body);
                fclose($client);
            }
            PHP;
        $process = proc_open([PHP_BINARY, '-r', $peer, $socket], [1 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        try {
            self::assertSame("ready\n", fgets($pipes[1]));
            $api = new Libpod($socket);
            chmod($dir, 0o500);
            try {
                $api->request('POST', 'images/pull', [200]);
                self::fail('Accepted changed directory metadata');
            } catch (RuntimeException $error) {
                self::assertStringContainsString('identity changed', $error->getMessage());
            }
            chmod($dir, 0o700);
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('identity changed');
            $api->json('GET', 'info');
        } finally {
            chmod($dir, 0o700);
            fclose($pipes[1]);
            $status = proc_close($process);
            unlink($socket);
            rmdir($dir);
            self::assertSame(0, $status);
        }
    }

    public function testNamesCannotEscapeResourcePath(): void
    {
        $this->expectException(RuntimeException::class);
        Allocation::validateName('../other?force=true');
    }

    public function testNativeImageRequestsUseOnlyServiceAuthentication(): void
    {
        $tag = 'registry.example/team/image:1';
        $digest = 'registry.example/team/image@sha256:' . str_repeat('a', 64);
        $success = '{"images":["fixture"]}';
        $failure = '{"message":"daemon-detail","error":"daemon-detail","images":["fixture"]}';
        // Each row describes one ensureImage call, including an explicit retry after a failed pull.
        $cases = [
            [$tag, 204, null, '', true],
            [$tag, 503, null, '', false],
            [$tag, 404, 401, $failure, false],
            [$tag, 404, 200, $success, true],
            [$tag, 404, 307, $failure, false],
            [$tag, 404, 0, '', false],
            [$tag, 404, 200, $failure, false],
            [$tag, 404, 200, 'daemon-detail', false],
            [$tag, 404, 200, '{"images":[]}', false],
            [$digest, 404, 200, $success, true],
        ];
        $responses = [['GET', 'info', 200, '{"version":{"Version":"5.4.2","APIVersion":"5.4.2","Os":"linux"},"host":{"security":{"rootless":true}}}']];
        foreach ($cases as [$reference, $lookup, $pull, $body]) {
            $encoded = rawurlencode($reference);
            $responses[] = ['GET', "images/$encoded/exists", $lookup, $lookup === 503 ? '{"message":"lookup failed"}' : ''];
            if ($pull !== null) {
                $responses[] = ['POST', "images/pull?quiet=true&reference=$encoded", $pull, $body];
            }
        }
        $peer = <<<'PHP'
            $server = stream_socket_server('unix://' . $argv[1]);
            chmod($argv[1], 0600);
            echo "ready\n";
            foreach (json_decode($argv[2], true) as [$method, $path, $status, $body]) {
                $client = stream_socket_accept($server, 5);
                if (!$client || fgets($client) !== "$method /v5.4.2/libpod/$path HTTP/1.1\r\n") {
                    exit(1);
                }
                while (($line = fgets($client)) !== false && $line !== "\r\n") {
                    if (!in_array(strtolower(explode(':', $line, 2)[0]), ['host', 'accept', 'connection', 'content-type', 'content-length'], true)) {
                        exit(2);
                    }
                }
                if ($status) {
                    $redirect = $status === 307 ? "Location: /not-followed\r\n" : '';
                    fwrite($client, "HTTP/1.1 $status Fixture\r\n{$redirect}Connection: close\r\nContent-Length: " . strlen($body) . "\r\n\r\n" . $body);
                }
                fclose($client);
            }
            PHP;
        $dir = sys_get_temp_dir() . '/tc-' . bin2hex(random_bytes(6));
        mkdir($dir, 0o700);
        $socket = "$dir/api.sock";
        $file = "$dir/caller-only.json";
        $old = getenv('REGISTRY_AUTH_FILE');
        $process = proc_open([PHP_BINARY, '-r', $peer, $socket, json_encode($responses, JSON_THROW_ON_ERROR)], [1 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        try {
            self::assertSame("ready\n", fgets($pipes[1]));
            $auth = base64_encode('fixture:caller-value');
            file_put_contents($file, json_encode(['auths' => ['registry.example' => ['auth' => $auth]]], JSON_THROW_ON_ERROR));
            putenv("REGISTRY_AUTH_FILE=$file");
            $api = new Libpod($socket);
            foreach ($cases as [$reference, $lookup, $pull, , $ok]) {
                if ($reference === $digest) {
                    unlink($file); // A missing caller file must not block a service-owned pull.
                }
                try {
                    self::assertSame($reference, $api->ensureImage($reference));
                    self::assertTrue($ok);
                } catch (RuntimeException $error) {
                    self::assertFalse($ok);
                    if ($lookup === 503) {
                        self::assertSame(503, $error->getCode());
                        self::assertStringContainsString('lookup failed', $error->getMessage());
                        continue;
                    }
                    self::assertSame($pull === 200 ? 0 : $pull, $error->getCode());
                    self::assertNull($error->getPrevious());
                    self::assertStringContainsString('credentials for the rootless Podman service', $error->getMessage());
                    foreach (['daemon-detail', $file, 'caller-value', $auth] as $private) {
                        self::assertStringNotContainsString($private, $error->getMessage());
                    }
                }
            }
        } finally {
            putenv($old === false ? 'REGISTRY_AUTH_FILE' : "REGISTRY_AUTH_FILE=$old");
            fclose($pipes[1]);
            $status = proc_close($process);
            if (is_file($file)) {
                unlink($file);
            }
            unlink($socket);
            rmdir($dir);
            self::assertSame(0, $status);
        }
    }

    public function testBinaryFramesAndOrdering(): void
    {
        $output = pack('NN', 1 << 24, 3) . "a\0b" . pack('NN', 2 << 24, 2) . "x\n";
        self::assertSame("a\0bx", Libpod::frames($output));
        $this->expectException(RuntimeException::class);
        Libpod::frames(substr($output, 0, -1));
    }
}

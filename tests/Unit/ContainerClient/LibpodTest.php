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
                $api->request('POST', 'images/pull', [200], null, ['X-Registry-Auth: fixture']);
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

    public function testRegistryAuthIsScopedAndUsesUrlBase64(): void
    {
        $old = getenv('REGISTRY_AUTH_FILE');
        $file = tempnam(sys_get_temp_dir(), 'tc-auth-');
        self::assertIsString($file);
        try {
            $credentials = ['username' => 'example', 'password' => '???:>'];
            $auth = base64_encode(implode(':', $credentials));
            file_put_contents($file, json_encode(['auths' => ['registry.example' => ['auth' => $auth]]], JSON_THROW_ON_ERROR));
            putenv("REGISTRY_AUTH_FILE=$file");
            self::assertSame([], Libpod::authHeaders('other.example'));
            $header = Libpod::authHeaders('registry.example')[0];
            self::assertMatchesRegularExpression('/^X-Registry-Auth: [A-Za-z0-9_=-]+$/', $header);
            $data = base64_decode(strtr(substr($header, strlen('X-Registry-Auth: ')), '-_', '+/'), true);
            self::assertIsString($data);
            self::assertSame($credentials, json_decode($data, true, 4, JSON_THROW_ON_ERROR));
        } finally {
            unlink($file);
            putenv($old === false ? 'REGISTRY_AUTH_FILE' : "REGISTRY_AUTH_FILE=$old");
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

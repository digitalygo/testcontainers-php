<?php

declare(strict_types=1);

namespace Testcontainers\ContainerClient;

use RuntimeException;
use Testcontainers\ContainerClient\Podman\Libpod;
use Testcontainers\ContainerClient\Podman\Allocation;

final class PodmanSession
{
    private static ?self $instance = null;
    /** @var resource|null */
    private $process;
    /** @var resource|null */
    private $lock;
    /** @var array<int,resource> */
    private array $pipes = [];
    private readonly int $pid;
    private bool $busy = false;

    private function __construct(private readonly Libpod $api)
    {
        if (PHP_SAPI !== 'cli' || !function_exists('proc_open')) {
            throw new RuntimeException('Native Podman cleanup requires PHP CLI with proc_open enabled');
        }
        $this->pid = getmypid() ?: throw new RuntimeException('Cannot determine PHP process ID');
        $path = tempnam(sys_get_temp_dir(), 'tc-podman-');
        if (!$path) {
            throw new RuntimeException('Cannot allocate Podman liveness lock');
        }
        try {
            $lock = fopen($path, 'r+e'); // O_CLOEXEC: an unrelated exec must never keep this session alive.
            if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
                throw new RuntimeException('Cannot acquire Podman liveness lock');
            }
            $this->lock = $lock;
            $process = proc_open(
                [PHP_BINARY, __DIR__ . '/Podman/Cleanup.php', $path, (string) $this->pid, $api->socket],
                [['pipe', 'r'], ['pipe', 'w'], ['file', '/dev/null', 'a']],
                $pipes
            );
            if (!$process) {
                throw new RuntimeException('Cannot launch Podman cleanup helper');
            }
            $this->process = $process;
            $this->pipes = $pipes;
            if (!stream_set_blocking($pipes[0], false) || !stream_set_blocking($pipes[1], false) || $this->receive(25) !== 'ready') {
                throw new RuntimeException('Podman cleanup helper is not ready');
            }
        } catch (\Throwable $e) {
            $this->disconnect();
            throw $e;
        } finally {
            unlink($path);
        }
    }

    public static function getInstance(): self
    {
        if (getenv('TESTCONTAINERS_PROVIDER') !== 'podman') {
            throw new RuntimeException('Select TESTCONTAINERS_PROVIDER=podman first');
        }
        $socket = Libpod::socketPath();
        if (self::$instance === null || self::$instance->pid !== getmypid()) {
            self::$instance = new self(new Libpod($socket));
            register_shutdown_function(static function (): void {
                $session = self::$instance;
                if ($session !== null && $session->pid === getmypid()) {
                    try {
                        $session->close();
                    } catch (\Throwable $error) {
                        error_log('Podman shutdown: ' . $error->getMessage());
                    }
                }
            });
        }
        if ($socket !== self::$instance->api->socket) {
            throw new RuntimeException('Close the current Podman session before changing CONTAINER_HOST');
        }
        return self::$instance;
    }

    /** @internal */
    public function client(): Libpod
    {
        if ($this->pid !== getmypid() || !$this->process || !proc_get_status($this->process)['running']) {
            throw new RuntimeException('Podman session closed or cleanup helper unavailable');
        }
        return $this->api;
    }

    public function createNetwork(?string $name = null): string
    {
        return $this->send('networks', $name, ['dns_enabled' => true]);
    }

    public function createVolume(?string $name = null): string
    {
        return $this->send('volumes', $name);
    }

    /** @internal
     * @param array<string,mixed> $spec
     */
    public function createContainer(?string $name, array $spec): string
    {
        return Libpod::id($this->send('containers', $name, $spec));
    }

    /** @internal */
    public function stop(string $id): void
    {
        $this->send('stop', Libpod::id($id));
    }

    public function close(): void
    {
        if ($this->process === null || $this->pid !== getmypid()) {
            return;
        }
        try {
            if ($this->send('close') !== 'closed') {
                throw new RuntimeException('Podman cleanup not acknowledged');
            }
        } finally {
            $this->disconnect();
        }
    }

    /** @param array<string,mixed> $spec */
    private function send(string $kind, ?string $name = null, array $spec = []): string
    {
        $this->client();
        if ($this->busy) {
            throw new RuntimeException('A Podman session command is already pending');
        }
        if ($name === null && $kind === 'containers') {
            $name = 'tc-php-' . bin2hex(random_bytes(16));
        }
        if ($name !== null) {
            Allocation::validateName($name);
        }
        $line = json_encode(compact('kind', 'name', 'spec'), JSON_THROW_ON_ERROR) . "\n";
        if (strlen($line) > 8388608) {
            throw new RuntimeException('Podman allocation request exceeds 8 MiB');
        }
        $this->busy = true;
        try {
            $deadline = microtime(true) + 10;
            while ($line !== '') {
                $sent = @fwrite($this->pipes[0], $line);
                if ($sent === false || microtime(true) >= $deadline) {
                    throw new RuntimeException('Podman cleanup channel write failed');
                }
                if ($sent === 0) {
                    usleep(10000);
                }
                $line = substr($line, $sent);
            }
            // At most three POSTs, verification and four compensation calls at 20 seconds each.
            if ($name === null && in_array($kind, ['networks', 'volumes'], true)) {
                return $this->receive(165);
            }
            return $this->receive($kind === 'close' ? 100 : 85);
        } catch (\Throwable $e) {
            if ($e->getCode() !== 1) {
                $this->disconnect();
            }
            throw $e;
        } finally {
            $this->busy = false;
        }
    }

    private function receive(int $timeout): string
    {
        $read = [$this->pipes[1]];
        $write = $except = [];
        if (stream_select($read, $write, $except, $timeout) !== 1 || !($line = fgets($this->pipes[1], 8192))) {
            throw new RuntimeException('No response from Podman cleanup helper');
        }
        $reply = json_decode($line, true, 4, JSON_THROW_ON_ERROR);
        if (!is_array($reply) || !is_bool($reply[0] ?? null) || !is_string($reply[1] ?? null)) {
            throw new RuntimeException('Invalid Podman cleanup response');
        }
        if ($reply[0]) {
            throw new RuntimeException($reply[1], 1);
        }
        return $reply[1];
    }

    private function disconnect(): void
    {
        if (self::$instance === $this) {
            self::$instance = null;
        }
        foreach ($this->pipes as $pipe) {
            fclose($pipe);
        }
        $this->pipes = [];
        if ($this->lock) {
            fclose($this->lock);
            $this->lock = null;
        }
        if ($this->process) {
            // Never wait indefinitely for a stuck helper. Releasing the lock starts its own drain.
            $deadline = microtime(true) + 1;
            while (proc_get_status($this->process)['running'] && microtime(true) < $deadline) {
                usleep(10000);
            }
            if (!proc_get_status($this->process)['running']) {
                proc_close($this->process);
            }
            $this->process = null;
        }
    }
}

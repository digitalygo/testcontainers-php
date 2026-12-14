<?php

declare(strict_types=1);

namespace Testcontainers\ContainerClient\Podman;

use RuntimeException;
use Throwable;

// Standalone CLI entry point. Do not bootstrap an application's autoloader or shutdown hooks.
require_once __DIR__ . '/CreateConflict.php';
require_once __DIR__ . '/VolumeInUse.php';
require_once __DIR__ . '/Libpod.php';
require_once __DIR__ . '/Allocation.php';

/** @internal */
final class Cleanup
{
    /** @var array<int,Allocation> */
    private array $resources = [];
    private readonly string $token;

    /** @param resource $lock */
    private function __construct(private Libpod $api, private $lock, private string $parent)
    {
        $this->token = bin2hex(random_bytes(32));
    }

    private function alive(): bool
    {
        // Linux reparents us on parent death, including when a fork-only child inherited the lock.
        $status = @file_get_contents('/proc/self/status');
        return $status && preg_match('/^PPid:\s+(\d+)/m', $status, $match) && $match[1] === $this->parent
            && !flock($this->lock, LOCK_EX | LOCK_NB, $blocked) && $blocked === 1;
    }

    private static function reply(string $result, bool $error = false): bool
    {
        $data = json_encode([$error, substr($result, 0, 1024)], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
        return @fwrite(STDOUT, $data) === strlen($data);
    }

    private function serve(): void
    {
        if (!$this->alive() || !self::reply('ready')) {
            return;
        }
        $line = '';
        while ($this->alive() && !feof(STDIN)) {
            $read = [STDIN];
            $write = $except = [];
            if (stream_select($read, $write, $except, 0, 200000) !== 1) {
                continue;
            }
            $line .= fgets(STDIN, 65536);
            if (strlen($line) > 8388608) {
                break;
            }
            if (!str_ends_with($line, "\n")) {
                continue;
            }
            $command = Libpod::map(json_decode($line, true, 64, JSON_THROW_ON_ERROR));
            $line = '';
            $kind = Libpod::text($command['kind'] ?? null);
            if ($kind === 'close') {
                break;
            }
            try {
                if ($kind === 'stop') {
                    $result = $this->stop(Libpod::text($command['name'] ?? null));
                } else {
                    foreach ($this->resources as $prior) {
                        if ($prior->pending()) {
                            throw new RuntimeException('An earlier Podman allocation is unresolved; close the session');
                        }
                    }
                    $automatic = in_array($kind, ['networks', 'volumes'], true)
                        && array_key_exists('name', $command) && $command['name'] === null;
                    $name = $automatic ? null : Libpod::text($command['name'] ?? null);
                    $result = $this->allocate($kind, $name, Libpod::map($command['spec'] ?? []));
                }
                if (!self::reply($result)) {
                    break;
                }
            } catch (Throwable $e) {
                if (!self::reply($e->getMessage(), true)) {
                    break;
                }
            }
        }
    }

    /** @param array<string,mixed> $spec */
    private function allocate(string $kind, ?string $name, array $spec): string
    {
        $rejected = [];
        while ($this->alive()) {
            $candidate = $name ?? Allocation::generatedName();
            if (isset($rejected[$candidate])) {
                throw new RuntimeException('Repeated Podman allocation name');
            }
            // Register each independent intent before the helper itself executes the POST.
            $resource = new Allocation($this->api, $this->token, $kind, $candidate);
            $this->resources[] = $resource;
            $key = array_key_last($this->resources);
            try {
                return $resource->create($spec);
            } catch (CreateConflict $failure) {
                unset($this->resources[$key]);
                $rejected[$candidate] = true;
                if ($name !== null || count($rejected) >= 3) {
                    throw $failure;
                }
            } catch (Throwable $failure) {
                try {
                    if ($resource->remove()) {
                        unset($this->resources[$key]);
                    }
                } catch (Throwable) {
                    // Failed compensation is retried at shutdown.
                }
                throw $failure;
            }
        }
        throw new RuntimeException('Podman caller exited during allocation');
    }

    private function stop(string $id): string
    {
        foreach ($this->resources as $key => $resource) {
            if ($resource->matchesContainer($id)) {
                if (!$resource->remove()) {
                    throw new RuntimeException('Podman container still exists after removal');
                }
                unset($this->resources[$key]);
            }
        }
        return 'stopped';
    }

    private function drain(): bool
    {
        $deadline = microtime(true) + 35;
        do {
            foreach (['containers', 'networks', 'volumes'] as $kind) {
                foreach ($this->resources as $key => $resource) {
                    if ($resource->kind !== $kind) {
                        continue;
                    }
                    if (microtime(true) >= $deadline) {
                        return false;
                    }
                    try {
                        if ($resource->remove()) {
                            unset($this->resources[$key]);
                        }
                    } catch (Throwable) {
                        // Retain the intent and verify ownership afresh after a transient failure.
                    }
                }
                if ($kind === 'containers' && array_filter($this->resources, static fn (Allocation $item) => $item->kind === 'containers')) {
                    break;
                }
            }
            if (!$this->resources) {
                return true;
            }
            usleep(300000);
        } while (microtime(true) < $deadline);
        return false;
    }

    public static function run(string $path, string $parent, string $socket): void
    {
        // When available, isolate the helper from terminal interrupts sent to the whole foreground group.
        if (function_exists('posix_setsid')) {
            posix_setsid();
        }
        $lock = @fopen($path, 're');
        if (!$lock || !stream_set_blocking(STDIN, false) || !stream_set_blocking(STDOUT, false)) {
            throw new RuntimeException('Cannot initialize Podman cleanup channel');
        }
        $helper = new self(new Libpod($socket), $lock, $parent);
        try {
            $helper->serve();
        } finally {
            $ok = $helper->drain();
            self::reply($ok ? 'closed' : 'Podman cleanup incomplete: unresolved creation, ownership, removal or lookup', !$ok);
        }
    }
}

if (PHP_SAPI === 'cli' && isset($argv) && count($argv) === 4 && realpath($argv[0]) === __FILE__) {
    Cleanup::run($argv[1], $argv[2], $argv[3]);
}

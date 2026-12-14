<?php

declare(strict_types=1);

namespace Testcontainers\ContainerClient\Podman;

use RuntimeException;

/** @internal One allocation intent. Never adopt a resource on the strength of its name alone. */
final class Allocation
{
    public const SESSION = 'org.testcontainers.php.session';
    public const ALLOCATION = 'org.testcontainers.php.allocation';

    private ?string $identity = null;
    private readonly string $nonce;
    private ?float $uncertainUntil = null;

    public function __construct(
        private readonly Libpod $api,
        private readonly string $session,
        public readonly string $kind,
        public readonly string $name,
    ) {
        if (!in_array($kind, ['containers', 'networks', 'volumes'], true)) {
            throw new RuntimeException('Invalid Podman resource kind');
        }
        self::validateName($name);
        $this->nonce = bin2hex(random_bytes(24));
    }

    public static function validateName(string $name): void
    {
        if (!preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.-]*$/D', $name)) {
            throw new RuntimeException('Invalid Podman resource name');
        }
    }

    /** @param array<string,mixed> $spec */
    public function create(array $spec): string
    {
        $spec['name'] = $this->name;
        $spec['labels'] = [self::SESSION => $this->session, self::ALLOCATION => $this->nonce] + Libpod::map($spec['labels'] ?? []);
        if ($this->kind === 'volumes') {
            $spec = ['Name' => $this->name, 'Labels' => $spec['labels']];
        }
        try {
            $reply = $this->api->json('POST', "$this->kind/create", $spec, $this->kind === 'networks' ? 200 : 201);
            $this->identity = $this->identity($reply);
        } catch (\Throwable $e) {
            // A disconnected or timed-out POST can still commit. Keep its exact intent for reconciliation.
            if ($e->getCode() < 400 || $e->getCode() >= 500) {
                $this->uncertainUntil = microtime(true) + 20;
            }
            throw $e;
        }
        if (!$this->owned()) {
            throw new RuntimeException("Could not verify ownership of $this->kind/$this->name");
        }
        return $this->kind === 'containers' ? Libpod::id($this->identity) : $this->name;
    }

    public function matchesContainer(string $id): bool
    {
        return $this->kind === 'containers' && $this->identity === $id;
    }

    /** @param array<string,mixed> $data */
    private function identity(array $data): string
    {
        return match ($this->kind) {
            'containers' => Libpod::id($data['Id'] ?? $data['ID'] ?? null),
            'networks' => Libpod::id($data['id'] ?? null),
            default => Libpod::text($data['CreatedAt'] ?? null),
        };
    }

    private function path(): string
    {
        // NetworkRm checks attached containers by network NAME, not by ID, in 5.4.2.
        $key = $this->kind === 'containers' ? $this->identity ?? $this->name : $this->name;
        return "$this->kind/$key";
    }

    /** @phpstan-impure */
    private function owned(): bool
    {
        try {
            $info = $this->api->json('GET', $this->path() . '/json');
        } catch (RuntimeException $e) {
            if ($e->getCode() === 404) {
                return false;
            }
            throw $e;
        }
        $metadata = $this->kind === 'containers' ? Libpod::map($info['Config'] ?? null) : $info;
        $labels = Libpod::map($metadata['Labels'] ?? $metadata['labels'] ?? []);
        if (($labels[self::SESSION] ?? null) !== $this->session || ($labels[self::ALLOCATION] ?? null) !== $this->nonce) {
            return false;
        }
        $identity = $this->identity($info);
        if (($info['Name'] ?? $info['name'] ?? null) !== $this->name || ($this->identity !== null && $this->identity !== $identity)) {
            return false;
        }
        $this->identity = $identity;
        $this->uncertainUntil = null;
        return true;
    }

    /** Returns false if another reconciliation pass is needed. */
    public function remove(): bool
    {
        if (!$this->owned()) {
            return $this->uncertainUntil === null || microtime(true) >= $this->uncertainUntil;
        }
        $path = $this->path();
        if ($this->kind === 'containers') {
            $this->api->request('POST', "$path/stop?t=3", [204, 304, 404]);
            if (!$this->owned()) {
                return true;
            }
        }
        $this->api->request('DELETE', $path, [200, 204, 404]);
        // Some Libpod endpoints return 200 with a per-object removal error.
        return !$this->owned();
    }
}

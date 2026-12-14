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
    private bool $attempted = false;
    private bool $confirmed = false;
    private bool $volumeDeleteAttempted = false;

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

    public static function generatedName(): string
    {
        // Two leading zero bits, 48 big-endian Unix milliseconds, 80 random bits.
        $bytes = substr(pack('J', (int) floor(microtime(true) * 1000)), 2) . random_bytes(10);
        $bits = '00';
        foreach (str_split($bytes) as $byte) {
            $bits .= sprintf('%08b', ord($byte));
        }
        $name = 'tc-php-';
        foreach (str_split($bits, 5) as $group) {
            $name .= '0123456789ABCDEFGHJKMNPQRSTVWXYZ'[(int) bindec($group)];
        }
        return $name;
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
        $this->attempted = true;
        try {
            $reply = $this->api->json('POST', "$this->kind/create", $spec, $this->kind === 'networks' ? 200 : 201);
        } catch (CreateConflict $e) {
            $this->attempted = false;
            throw $e;
        }
        $this->identity = $this->identity($reply);
        if (!$this->owned()) {
            throw new RuntimeException("Could not verify ownership of $this->kind/$this->name");
        }
        $this->confirmed = true;
        return $this->kind === 'containers' ? Libpod::id($this->identity) : $this->name;
    }

    public function pending(): bool
    {
        return !$this->confirmed;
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

    /** Returns false only for HTTP 404. Mismatches and failed lookups are not absence.
     * @phpstan-impure
     */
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
            throw new RuntimeException("Podman ownership mismatch for $this->kind/$this->name");
        }
        $identity = $this->identity($info);
        if (($info['Name'] ?? $info['name'] ?? null) !== $this->name || ($this->identity !== null && $this->identity !== $identity)) {
            throw new RuntimeException("Podman name or identity mismatch for $this->kind/$this->name");
        }
        $this->identity = $identity;
        return true;
    }

    /** A name inspect miss alone cannot retire an intent. */
    private function confirmAbsence(): bool
    {
        if ($this->identity === null) {
            // An uncertain POST may still take effect.
            return false;
        }
        if ($this->kind === 'containers') {
            // The preceding inspect already used the full ID.
            return true;
        }
        try {
            if ($this->kind === 'networks') {
                $this->api->request('GET', "networks/$this->identity/json", [200]);
            } else {
                // HasVolume tests the exact name, not a prefix. There is no volume ID predicate.
                $this->api->request('GET', "volumes/$this->name/exists", [204]);
            }
        } catch (RuntimeException $e) {
            if ($e->getCode() === 404) {
                return true;
            }
            throw $e;
        }
        return false;
    }

    /** Returns false if another reconciliation pass is needed. */
    public function remove(): bool
    {
        if (!$this->attempted) {
            return true;
        }
        if (!$this->owned()) {
            return $this->confirmAbsence();
        }
        $path = $this->path();
        if ($this->kind === 'containers') {
            $this->api->request('POST', "$path/stop?t=3", [204, 304, 404]);
            if (!$this->owned()) {
                return true;
            }
        }
        if ($this->kind === 'volumes') {
            // A prior DELETE may still commit. LookupVolume can then match a longer name.
            if ($this->volumeDeleteAttempted) {
                return false;
            }
            $this->volumeDeleteAttempted = true;
            try {
                $this->api->request('DELETE', $path, [204]);
            } catch (VolumeInUse) {
                $this->volumeDeleteAttempted = false;
                return false;
            }
        } else {
            $this->api->request('DELETE', $path, [200, 204, 404]);
        }
        // Some Libpod endpoints return 200 with a per-object removal error.
        return !$this->owned() && $this->confirmAbsence();
    }
}

<?php

declare(strict_types=1);

namespace Testcontainers\ContainerClient\Podman;

use RuntimeException;
use Testcontainers\Utils\DockerImageName;

/** @internal The only transport used by the native provider, including its cleanup process. */
final class Libpod
{
    private const PREFIX = 'http://localhost/v5.4.2/libpod/';
    private const MAX_BYTES = 33554432;

    /** @var list<list<int>> */
    private readonly array $identity;

    public function __construct(public readonly string $socket)
    {
        if (PHP_OS_FAMILY !== 'Linux' || !defined('CURLOPT_UNIX_SOCKET_PATH')) {
            throw new RuntimeException('Native Podman requires Linux and Unix socket support in ext-curl');
        }
        $this->identity = $this->socketIdentity();
        $info = $this->json('GET', 'info');
        $version = self::map($info['version'] ?? null);
        $security = self::map(self::map($info['host'] ?? null)['security'] ?? null);
        if (($version['Version'] ?? null) !== '5.4.2' || ($version['APIVersion'] ?? null) !== '5.4.2' || ($version['Os'] ?? null) !== 'linux') {
            throw new RuntimeException('Expected a Linux Libpod 5.4.2 server and API');
        }
        if (($security['rootless'] ?? null) !== true) {
            throw new RuntimeException('Podman must be rootless');
        }
    }

    public static function socketPath(): string
    {
        $host = getenv('CONTAINER_HOST');
        if ($host !== false) {
            if (!str_starts_with($host, 'unix:///')) {
                throw new RuntimeException('CONTAINER_HOST must be an absolute unix:///path/to/podman.sock');
            }
            return substr($host, 7);
        }
        $dir = getenv('XDG_RUNTIME_DIR');
        if ($dir === false || $dir === '') {
            $dir = '/run/user/' . self::effectiveUid();
        }
        return rtrim($dir, '/') . '/podman/podman.sock';
    }

    private static function effectiveUid(): int
    {
        $status = @file_get_contents('/proc/self/status');
        if (!$status || !preg_match('/^Uid:\s+\d+\s+(\d+)/m', $status, $matches)) {
            throw new RuntimeException('Cannot determine effective user for rootless Podman');
        }
        return (int) $matches[1];
    }

    /** @return list<list<int>> */
    private function socketIdentity(): array
    {
        $error = 'Expected a trusted absolute Podman Unix socket (check CONTAINER_HOST and directory permissions)';
        if (strlen($this->socket) > 107 || !preg_match('~^/[^?#%\x00-\x1f]+$~D', $this->socket) || str_contains($this->socket, '//') || str_ends_with($this->socket, '/')) {
            throw new RuntimeException($error);
        }
        $uid = self::effectiveUid();
        $identity = [];
        $private = $sticky = false;
        $path = '';
        clearstatcache(true);
        foreach (explode('/', $this->socket) as $component) {
            if ($component === '.' || $component === '..') {
                throw new RuntimeException($error);
            }
            $path = rtrim($path, '/') . '/' . $component;
            $stat = @lstat($path);
            if (!$stat || !in_array($stat['uid'], [0, $uid], true)) {
                throw new RuntimeException($error);
            }
            $mode = $stat['mode'];
            $identity[] = [$stat['dev'], $stat['ino'], $stat['uid'], $stat['gid'], $mode];
            if ($path === $this->socket) {
                // A systemd user socket can be 0660 inside a private runtime directory.
                $unsafeWrites = $private ? 0o002 : 0o022;
                if (($mode & 0o170000) !== 0o140000 || $stat['uid'] !== $uid || $stat['nlink'] !== 1 || $sticky || ($mode & $unsafeWrites)) {
                    throw new RuntimeException($error);
                }
                $identity[] = [$stat['ctime']];
                break;
            }
            $ownedPrivate = $stat['uid'] === $uid && ($mode & 0o077) === 0;
            if (($mode & 0o170000) !== 0o040000 || ($sticky && !$ownedPrivate)) {
                throw new RuntimeException($error);
            }
            $private = $private || $ownedPrivate;
            // Allow /tmp only when its next component is a caller-private directory.
            $sticky = $stat['uid'] === 0 && ($mode & 0o1000) !== 0;
            if (($mode & 0o022) && !$sticky) {
                throw new RuntimeException($error);
            }
        }
        return $identity;
    }

    private function checkSocket(): void
    {
        if ($this->socketIdentity() !== $this->identity) {
            throw new RuntimeException('Podman Unix socket or directory identity changed');
        }
    }

    /** @return array<string, mixed> */
    public static function map(mixed $value): array
    {
        if (!is_array($value)) {
            throw new RuntimeException('Malformed Libpod response: expected an object');
        }
        $result = [];
        foreach ($value as $key => $entry) {
            if (!is_string($key)) {
                throw new RuntimeException('Unexpected numeric key in Libpod response object');
            }
            $result[$key] = $entry;
        }
        return $result;
    }

    /** @return non-empty-string */
    public static function text(mixed $value): string
    {
        if (!is_string($value) || $value === '') {
            throw new RuntimeException('Missing string in Libpod response');
        }
        return $value;
    }

    public static function id(mixed $value): string
    {
        if (!is_string($value) || !preg_match('/^[a-f0-9]{64}$/D', $value)) {
            throw new RuntimeException('Expected a full Libpod ID');
        }
        return $value;
    }

    /** @param array<string, mixed>|null $data
     * @return array<string,mixed>
     */
    public function json(string $method, string $path, ?array $data = null, int $status = 200): array
    {
        $body = $data === null ? null : json_encode($data, JSON_THROW_ON_ERROR);
        return self::map(json_decode($this->request($method, $path, [$status], $body), true, 64, JSON_THROW_ON_ERROR));
    }

    /**
     * @param list<int> $expected
     * @param list<string> $headers
     */
    public function request(string $method, string $path, array $expected, ?string $body = null, array $headers = [], int $timeout = 20): string
    {
        if (preg_match('~(?:^|/)\.\.(?:/|$|\?)~', rawurldecode($path)) || str_starts_with($path, '/') || $timeout < 1) {
            throw new RuntimeException('Invalid Libpod path');
        }
        $curl = curl_init(self::PREFIX . $path);
        if ($curl === false) {
            throw new RuntimeException('Cannot initialize Libpod transport');
        }
        $output = '';
        $options = [
            CURLOPT_UNIX_SOCKET_PATH => self::text($this->socket),
            CURLOPT_PROXY => '',
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CUSTOMREQUEST => self::text($method),
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_HTTPHEADER => [...$headers, 'Expect:', 'Connection: close', $method === 'PUT' ? 'Content-Type: application/x-tar' : 'Content-Type: application/json'],
            CURLOPT_WRITEFUNCTION => static function (\CurlHandle $curl, string $chunk) use (&$output): int {
                if (strlen($output) + strlen($chunk) > self::MAX_BYTES) {
                    return 0;
                }
                $output .= $chunk;
                return strlen($chunk);
            },
        ];
        if ($body !== null) {
            $options[CURLOPT_POSTFIELDS] = $body;
        }
        if (!curl_setopt_array($curl, $options)) {
            throw new RuntimeException('Cannot configure Libpod transport');
        }
        // ext-curl connects by pathname, not by a verified peer descriptor.
        $this->checkSocket();
        $result = curl_exec($curl);
        $this->checkSocket();
        if ($result === false) {
            throw new RuntimeException("Libpod $method $path failed: " . curl_error($curl));
        }
        $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        if (!in_array($status, $expected, true)) {
            $error = json_decode($output, true);
            $message = !$headers && is_array($error) && is_string($error['message'] ?? null) ? substr($error['message'], 0, 512) : '';
            throw new RuntimeException("Libpod $method $path returned HTTP $status: $message", $status);
        }
        return $output;
    }

    public function volumeIdentity(string $name): string
    {
        Allocation::validateName($name);
        $volume = $this->json('GET', "volumes/$name/json");
        if (($volume['Name'] ?? null) !== $name) {
            throw new RuntimeException("Expected existing volume $name");
        }
        return self::text($volume['CreatedAt'] ?? null);
    }

    public function ensureImage(string $image): string
    {
        $parsed = DockerImageName::parse($image);
        $registry = $parsed->getRegistry() ?: 'docker.io';
        if (!preg_match('/^(?:[a-zA-Z0-9][a-zA-Z0-9.-]*|\[[a-fA-F0-9:]+\])(?::\d+)?$/D', $registry)) {
            throw new RuntimeException('Invalid Podman image registry');
        }
        $repo = $parsed->getRepository();
        if ($registry === 'docker.io' && !str_contains($repo, '/')) {
            $repo = 'library/' . $repo;
        }
        $digest = $parsed->getDigest();
        $reference = "$registry/$repo" . ($digest === null ? ':' . $parsed->getVersionPart() : '@' . $digest);
        try {
            $this->request('GET', 'images/' . rawurlencode($reference) . '/exists', [204]);
        } catch (RuntimeException $error) {
            if ($error->getCode() !== 404) {
                throw $error;
            }
            $path = 'images/pull?quiet=true&reference=' . rawurlencode($reference);
            $output = $this->request('POST', $path, [200], null, self::authHeaders($registry), 180);
            $report = self::map(json_decode($output, true, 64, JSON_THROW_ON_ERROR));
            if (!empty($report['error']) || !is_array($report['images'] ?? null) || !$report['images']) {
                throw new RuntimeException("Libpod could not pull $reference (check registry access and credentials)");
            }
        }
        return $reference;
    }

    /** @return list<string> */
    public static function authHeaders(string $registry): array
    {
        // Otherwise let the local service use its normal containers/image configuration.
        $file = getenv('REGISTRY_AUTH_FILE');
        if ($file === false || $file === '') {
            return [];
        }
        if (!is_file($file) || ($contents = @file_get_contents($file, false, null, 0, 1048576)) === false) {
            throw new RuntimeException('Cannot read Podman REGISTRY_AUTH_FILE');
        }
        $config = self::map(json_decode($contents, true, 64, JSON_THROW_ON_ERROR));
        $auths = self::map($config['auths'] ?? []);
        if (!isset($auths[$registry])) {
            return [];
        }
        $credentials = base64_decode(self::text(self::map($auths[$registry])['auth'] ?? null), true);
        if ($credentials === false || !str_contains($credentials, ':')) {
            throw new RuntimeException('Invalid Podman registry credentials');
        }
        [$username, $password] = explode(':', $credentials, 2);
        $auth = json_encode(compact('username', 'password'), JSON_THROW_ON_ERROR);
        return ['X-Registry-Auth: ' . strtr(base64_encode($auth), '+/', '-_')];
    }

    public static function frames(string $data): string
    {
        $out = '';
        $end = strlen($data);
        for ($offset = 0; $offset < $end;) {
            if ($end - $offset < 8 || !in_array(ord($data[$offset]), [1, 2], true) || substr($data, $offset + 1, 3) !== "\0\0\0") {
                throw new RuntimeException('Invalid Libpod multiplexed frame');
            }
            $header = unpack('Nsize', $data, $offset + 4);
            $size = $header['size'] ?? null;
            $offset += 8;
            if (!is_int($size) || $size < 0 || $size > $end - $offset) {
                throw new RuntimeException('Truncated Libpod multiplexed frame');
            }
            $out .= substr($data, $offset, $size);
            $offset += $size;
        }
        return rtrim($out, "\r\n");
    }
}

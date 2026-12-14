<?php

declare(strict_types=1);

namespace Testcontainers\Container;

use Docker\API\Model\ContainersIdJsonGetResponse200;
use Docker\API\Model\PortBinding;
use Docker\Docker;
use RuntimeException;
use Testcontainers\ContainerClient\Podman\Libpod;
use Testcontainers\ContainerClient\PodmanSession;
use Testcontainers\Exception\ContainerNotRunningException;

final class StartedPodmanContainer extends StartedGenericContainer implements RuntimeState
{
    private ?int $execExit = null;

    public function __construct(string $id, private readonly PodmanSession $session)
    {
        parent::__construct(Libpod::id($id));
    }

    public function getClient(): Docker
    {
        throw new RuntimeException('Docker getClient() is unsupported in native Podman mode');
    }

    protected function inspect(): ?ContainersIdJsonGetResponse200
    {
        throw new RuntimeException('Docker inspection is unsupported in native Podman mode');
    }

    /** @return array<string,mixed> */
    private function info(): array
    {
        return $this->session->client()->json('GET', "containers/$this->id/json");
    }

    /** @return array<string,mixed> */
    private function state(): array
    {
        return Libpod::map($this->info()['State'] ?? null);
    }

    public function isRunning(): bool
    {
        return ($this->state()['Status'] ?? null) === 'running';
    }

    public function getHealthStatus(): string
    {
        $health = Libpod::map($this->state()['Health'] ?? []);
        return Libpod::text($health['Status'] ?? 'none');
    }

    public function getExitCode(): ?int
    {
        $state = $this->state();
        return ($state['Running'] ?? null) === false && is_int($state['ExitCode'] ?? null) ? $state['ExitCode'] : null;
    }

    public function getLastExecExitCode(): ?int
    {
        return $this->execExit;
    }

    public function exec(array $command): string
    {
        $api = $this->session->client();
        $this->execExit = $this->lastExecId = null;
        if (!$this->isRunning()) {
            throw new ContainerNotRunningException('Podman container is not running', $this->id);
        }
        try {
            $reply = $api->json('POST', "containers/$this->id/exec", ['Cmd' => $command, 'AttachStdout' => true, 'AttachStderr' => true], 201);
            $id = $this->lastExecId = Libpod::id($reply['Id'] ?? null);
            // No Upgrade header: 5.4.2 hijacks with HTTP 200, framed output, and EOF.
            $output = Libpod::frames($api->request('POST', "exec/$id/start", [200], '{"Detach":false,"Tty":false}', timeout: 60));
            for ($attempt = 0; $attempt < 10; ++$attempt) {
                $status = $api->json('GET', "exec/$id/json");
                if (($status['Running'] ?? null) === false && is_int($status['ExitCode'] ?? null)) {
                    $this->execExit = $status['ExitCode'];
                    return $output;
                }
                usleep(20000);
            }
            throw new RuntimeException('No final Podman exec status');
        } catch (RuntimeException $error) {
            if ($error->getCode() === 409) {
                throw new ContainerNotRunningException($error->getMessage(), $this->id, $error);
            }
            throw $error;
        }
    }

    public function stop(): StoppedTestContainer
    {
        $this->session->stop($this->id);
        return new StoppedGenericContainer($this->id);
    }

    public function restart(): self
    {
        $this->session->client()->request('POST', "containers/$this->id/restart?t=3", [204]);
        return $this;
    }

    public function logs(): string
    {
        return Libpod::frames($this->session->client()->request('GET', "containers/$this->id/logs?stdout=true&stderr=true", [200]));
    }

    public function getHost(): string
    {
        return '127.0.0.1';
    }

    public function getName(): string
    {
        return Libpod::text($this->info()['Name'] ?? null);
    }

    public function getLabels(): array
    {
        $config = Libpod::map($this->info()['Config'] ?? null);
        return array_filter(Libpod::map($config['Labels'] ?? []), 'is_string');
    }

    /** @return array<string,mixed> */
    private function networks(): array
    {
        $settings = Libpod::map($this->info()['NetworkSettings'] ?? null);
        return Libpod::map($settings['Networks'] ?? []);
    }

    public function getNetworkNames(): array
    {
        return array_keys($this->networks());
    }

    public function getNetworkId(string $networkName): string
    {
        return Libpod::text(Libpod::map($this->networks()[$networkName] ?? null)['NetworkID'] ?? null);
    }

    public function getIpAddress(string $networkName): string
    {
        return Libpod::text(Libpod::map($this->networks()[$networkName] ?? null)['IPAddress'] ?? null);
    }

    public function getBoundPorts(): iterable
    {
        $settings = Libpod::map($this->info()['NetworkSettings'] ?? null);
        $ports = [];
        foreach (Libpod::map($settings['Ports'] ?? []) as $port => $bindings) {
            if (!is_array($bindings)) {
                continue;
            }
            foreach ($bindings as $binding) {
                $value = Libpod::map($binding);
                // Metadata DTO required by StartedTestContainer. Never used on the wire.
                $ports[$port][] = (new PortBinding())->setHostIp(Libpod::text($value['HostIp'] ?? null))->setHostPort(Libpod::text($value['HostPort'] ?? null));
            }
        }
        return $ports;
    }
}

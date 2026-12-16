<?php

declare(strict_types=1);

namespace Testcontainers\Tests\Unit\Container;

use Docker\API\Model\ContainersIdJsonGetResponse200;
use Docker\API\Model\ContainerState;
use Docker\API\Model\NetworkSettings;
use Docker\API\Model\PortBinding;
use Docker\Docker as DockerClient;
use Docker\Stream\DockerRawStream;
use Http\Discovery\Psr17FactoryDiscovery;
use PHPUnit\Framework\TestCase;
use Testcontainers\Container\StartedGenericContainer;
use Testcontainers\Wait\WaitForContainer;
use Testcontainers\Wait\WaitForLog;

/**
 * @covers \Testcontainers\Container\StartedGenericContainer
 */
class StartedGenericContainerTest extends TestCase
{
    /**
     * @uses \Testcontainers\Wait\BaseWaitStrategy
     * @uses \Testcontainers\Wait\WaitForContainer
     * @uses \Testcontainers\Wait\WaitForLog
     */
    public function testRunningContainerCanReturnEmptyLogsBeforeMarkerAppears(): void
    {
        $streams = Psr17FactoryDiscovery::findStreamFactory();
        $stderr = "starting\n";
        $stdout = "Hello from logs!\n";
        $starting = pack('CxxxN', 2, strlen($stderr)) . $stderr;
        $ready = $starting . pack('CxxxN', 1, strlen($stdout)) . $stdout;

        $docker = $this->createMock(DockerClient::class);
        $docker->expects(self::once())->method('containerInspect')->with('container-id')
            ->willReturn((new ContainersIdJsonGetResponse200())->setState((new ContainerState())->setStatus('running')));
        $docker->expects(self::exactly(5))->method('containerLogs')
            ->with('container-id', ['stdout' => true, 'stderr' => true])
            ->willReturnOnConsecutiveCalls(
                new DockerRawStream($streams->createStream('')),
                new DockerRawStream($streams->createStream('')),
                new DockerRawStream($streams->createStream($starting)),
                new DockerRawStream($streams->createStream($ready)),
                new DockerRawStream($streams->createStream($ready)),
            );
        $container = new StartedGenericContainer('container-id', $docker);

        (new WaitForContainer())->wait($container);
        self::assertSame('', $container->logs());

        (new WaitForLog('Hello from logs!', pollInterval: 0))->wait($container);
        self::assertSame("starting\nHello from logs!", $container->logs());
    }

    public function testDockerExitCodeReadsFreshStateWithoutReplacingInjectedClient(): void
    {
        $docker = $this->createMock(DockerClient::class);
        $docker->expects(self::exactly(2))->method('containerInspect')->with('container-id')
            ->willReturnOnConsecutiveCalls(
                (new ContainersIdJsonGetResponse200())->setState((new ContainerState())->setRunning(true)->setExitCode(0)),
                (new ContainersIdJsonGetResponse200())->setState((new ContainerState())->setRunning(false)->setExitCode(7)),
            );
        $container = new StartedGenericContainer('container-id', $docker);
        self::assertSame($docker, $container->getClient());
        self::assertNull($container->getLastExecExitCode());
        self::assertNull($container->getExitCode());
        self::assertSame(7, $container->getExitCode());
    }

    /**
     * @uses \Testcontainers\Utils\HostResolver
     */
    public function testGetHostWithoutOverrideUsesDockerEndpoint(): void
    {
        $container = new StartedGenericContainer('container-id', $this->createMock(DockerClient::class));
        $override = getenv('TESTCONTAINERS_HOST_OVERRIDE');
        $endpoint = getenv('DOCKER_HOST');
        try {
            self::assertTrue(putenv('TESTCONTAINERS_HOST_OVERRIDE'));
            self::assertTrue(putenv('DOCKER_HOST=tcp://docker.invalid:2375'));
            self::assertSame('docker.invalid', $container->getHost());

            self::assertTrue(putenv('DOCKER_HOST'));
            self::assertSame('127.0.0.1', $container->getHost());

            if (!file_exists('/.dockerenv')) {
                self::assertTrue(putenv('DOCKER_HOST=unix:///var/run/docker.sock'));
                self::assertSame('localhost', $container->getHost());
            }
        } finally {
            putenv($endpoint === false ? 'DOCKER_HOST' : 'DOCKER_HOST=' . $endpoint);
            putenv($override === false ? 'TESTCONTAINERS_HOST_OVERRIDE' : 'TESTCONTAINERS_HOST_OVERRIDE=' . $override);
        }
    }

    public function testRestartClearsCachedInspectResponse(): void
    {
        $docker = $this->createMock(DockerClient::class);
        $docker->expects(self::exactly(2))
            ->method('containerInspect')
            ->with('container-id')
            ->willReturnOnConsecutiveCalls(
                $this->createInspectResponse('32768'),
                $this->createInspectResponse('32769'),
            );
        $docker->expects(self::once())
            ->method('containerRestart')
            ->with('container-id');

        $container = new StartedGenericContainer('container-id', $docker);

        self::assertSame(32768, $container->getMappedPort(80));

        $container->restart();

        self::assertSame(32769, $container->getMappedPort(80));
    }

    private function createInspectResponse(string $hostPort): ContainersIdJsonGetResponse200
    {
        $portBinding = (new PortBinding())
            ->setHostIp('0.0.0.0')
            ->setHostPort($hostPort);

        $networkSettings = (new NetworkSettings())
            ->setPorts(['80/tcp' => [$portBinding]]);

        return (new ContainersIdJsonGetResponse200())
            ->setNetworkSettings($networkSettings);
    }
}

<?php

declare(strict_types=1);

namespace Testcontainers\Tests\Unit\Container;

use Docker\API\Model\ContainersCreatePostBody;
use Docker\Docker as DockerClient;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Testcontainers\Container\GenericContainer;
use Testcontainers\ContainerClient\DockerContainerClient;
use Testcontainers\Utils\PortGenerator\FixedPortGenerator;
use Testcontainers\Utils\PortGenerator\PortGenerator;

/**
 * @covers \Testcontainers\Container\GenericContainer
 * @uses \Testcontainers\Container\InternetProtocol
 * @uses \Testcontainers\ContainerClient\DockerContainerClient
 * @uses \Testcontainers\Utils\DockerImageName
 * @uses \Testcontainers\Utils\PortGenerator\FixedPortGenerator
 * @uses \Testcontainers\Utils\PortGenerator\RandomUniquePortGenerator
 * @uses \Testcontainers\Utils\PortNormalizer
 * @uses \Testcontainers\Wait\BaseWaitStrategy::__construct
 */
class GenericContainerTest extends TestCase
{
    protected function tearDown(): void
    {
        (new \ReflectionClass(DockerContainerClient::class))->getProperty('dockerClient')->setValue(null, null);
        parent::tearDown();
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function invalidImageNames(): array
    {
        return [
            'uppercase repository' => ['MyImage:1.0', 'MyImage is not a valid Docker image name (in MyImage:1.0)'],
            'invalid tag' => ['nginx:-bad', '-bad is not a valid image versioning identifier (in nginx:-bad)'],
            'invalid registry port' => [
                'localhost:99999/app:1.0',
                'localhost:99999 is not a valid registry address (in localhost:99999/app:1.0)',
            ],
        ];
    }

    /**
     * The image name is validated before the Docker client is used, so no daemon is needed here.
     *
     * @dataProvider invalidImageNames
     */
    public function testRejectsInvalidImageName(string $image, string $expectedMessage): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($expectedMessage);

        new GenericContainer($image);
    }

    /**
     * @return array<string, array{bool, bool}>
     */
    public static function portGenerators(): array
    {
        return [
            'docker allocates by default' => [false, false],
            'port generator' => [false, true],
            'loopback dynamic' => [true, false],
            'loopback fixed' => [true, true],
        ];
    }

    /**
     * @dataProvider portGenerators
     */
    public function testHostPortOfExposedPort(bool $loopback, bool $fixed): void
    {
        $created = null;
        $docker = $this->createMock(DockerClient::class);
        $docker->method('containerCreate')->willReturnCallback(
            static function (ContainersCreatePostBody $body) use (&$created): never {
                $created = $body;
                throw new RuntimeException('created');
            }
        );
        DockerContainerClient::setDockerClient($docker);
        $container = (new GenericContainer('nginx'))->withExposedPorts(80, '53/udp');
        if ($fixed) {
            $container->withPortGenerator(new FixedPortGenerator([8080, 8053]));
        }
        if ($loopback) {
            self::assertSame($container, $container->withLoopbackBinding());
        }

        try {
            $container->start();
        } catch (RuntimeException) {
        }

        self::assertInstanceOf(ContainersCreatePostBody::class, $created);
        $bindings = $created->getHostConfig()?->getPortBindings() ?? [];
        self::assertSame(['80/tcp', '53/udp'], array_keys($bindings));
        foreach (['80/tcp' => '8080', '53/udp' => '8053'] as $port => $hostPort) {
            self::assertCount(1, $bindings[$port]);
            $binding = $bindings[$port][0];
            self::assertSame($loopback ? '127.0.0.1' : '0.0.0.0', $binding->getHostIp());
            self::assertSame($fixed, $binding->isInitialized('hostPort'));
            self::assertSame($fixed ? $hostPort : null, $binding->getHostPort());
        }
    }

    public function testSubclassCanUseProtectedPortGeneratorProperty(): void
    {
        $created = null;
        $docker = $this->createMock(DockerClient::class);
        $docker->method('containerCreate')->willReturnCallback(
            static function (ContainersCreatePostBody $body) use (&$created): never {
                $created = $body;
                throw new RuntimeException('created');
            }
        );
        DockerContainerClient::setDockerClient($docker);

        $container = new class ('nginx') extends GenericContainer {
            protected PortGenerator $portGenerator;

            public function __construct(string $image)
            {
                parent::__construct($image);
                $this->withExposedPorts(80);
                $this->portGenerator = new FixedPortGenerator([8081]);
            }
        };

        try {
            $container->start();
        } catch (RuntimeException) {
        }

        self::assertInstanceOf(ContainersCreatePostBody::class, $created);
        $binding = $created->getHostConfig()?->getPortBindings()['80/tcp'][0] ?? null;
        self::assertNotNull($binding);
        self::assertSame('8081', $binding->getHostPort());
    }
}

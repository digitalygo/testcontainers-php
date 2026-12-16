<?php

declare(strict_types=1);

namespace Testcontainers\Tests\Unit\Container;

use Docker\API\Exception\ContainerCreateNotFoundException;
use Docker\API\Exception\ContainerDeleteNotFoundException;
use Docker\API\Exception\ContainerInspectNotFoundException;
use Docker\API\Model\ContainerCreateResponse;
use Docker\API\Model\ContainersCreatePostBody;
use Docker\API\Model\ContainersIdJsonGetResponse200;
use Docker\API\Model\ErrorResponse;
use Docker\Docker;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Testcontainers\Container\GenericContainer;
use Testcontainers\Container\StartedTestContainer;
use Testcontainers\ContainerClient\DockerContainerClient;
use Testcontainers\Wait\WaitStrategy;
use Throwable;

/**
 * @covers \Testcontainers\Container\GenericContainer
 * @uses \Testcontainers\Container\InternetProtocol
 * @uses \Testcontainers\Container\StartedGenericContainer
 * @uses \Testcontainers\ContainerClient\DockerContainerClient
 * @uses \Testcontainers\Utils\DockerImageName
 * @uses \Testcontainers\Utils\PortGenerator\RandomUniquePortGenerator
 * @uses \Testcontainers\Utils\PortNormalizer
 * @uses \Testcontainers\Utils\TarBuilder
 * @uses \Testcontainers\Wait\BaseWaitStrategy::__construct
 */
final class DockerStartupTest extends TestCase
{
    protected function tearDown(): void
    {
        (new \ReflectionClass(DockerContainerClient::class))->getProperty('dockerClient')->setValue(null, null);
        parent::tearDown();
    }

    /** @return array<string, array{string, string}> */
    public static function stages(): array
    {
        return [
            'ready' => ['success', 'none'],
            'upload threw' => ['copy', 'removed'],
            'upload rejected' => ['http', 'removed'],
            'missing upload response' => ['missing', 'removed'],
            'archive already removed' => ['unlink', 'removed'],
            'start threw' => ['start', 'removed'],
            'readiness threw' => ['wait', 'removed'],
            'auto-removed before inspect' => ['wait', 'gone'],
            'name resolves to another ID' => ['wait', 'mismatch'],
            'inspect without ID' => ['wait', 'no-id'],
            'missing inspect response' => ['wait', 'null'],
            'raw inspect response' => ['wait', 'raw'],
            'inspect failed' => ['wait', 'inspect-error'],
            'auto-removed after inspect' => ['wait', 'absent'],
            'delete failed' => ['wait', 'error'],
        ];
    }

    /** @dataProvider stages */
    public function testStartup(string $stage, string $cleanup): void
    {
        $id = str_repeat('a', 64);
        $autoRemove = in_array($cleanup, ['gone', 'absent', 'mismatch'], true);
        $failure = new \Error('startup');
        $docker = $this->createMock(Docker::class);
        DockerContainerClient::setDockerClient($docker);
        $docker->expects(self::never())->method(self::logicalNot(self::matchesRegularExpression(
            '/^(containerCreate|putContainerArchive|containerStart|containerInspect|containerDelete)$/'
        )));
        $docker->expects(self::once())->method('containerCreate')->with(
            self::callback(static fn (ContainersCreatePostBody $body) => $body->getHostConfig()?->getAutoRemove() === $autoRemove),
            ['name' => 'fixture']
        )->willReturn((new ContainerCreateResponse())->setId($id));

        $upload = $this->createMock(ResponseInterface::class);
        $upload->method('getStatusCode')->willReturn($stage === 'http' ? 500 : 200);
        $archive = null;
        $stream = null;
        $docker->expects(self::once())->method('putContainerArchive')
            ->with($id, self::isType('resource'), ['path' => '/'], Docker::FETCH_RESPONSE)
            ->willReturnCallback(static function (string $target, mixed $handle) use (&$archive, &$stream, $stage, $failure, $upload): ?ResponseInterface {
                self::assertIsResource($handle);
                $stream = $handle;
                $archive = stream_get_meta_data($handle)['uri'] ?? null;
                if ($stage === 'unlink') {
                    self::assertIsString($archive);
                    fclose($handle);
                    unlink($archive);
                    throw $failure;
                }
                if ($stage === 'copy') {
                    throw $failure;
                }
                return $stage === 'missing' ? null : $upload;
            });
        $start = $docker->expects(self::exactly(in_array($stage, ['start', 'wait', 'success'], true) ? 1 : 0))->method('containerStart')->with($id);
        if ($stage === 'start') {
            $start->willThrowException($failure);
        }
        $inspect = $docker->expects(self::exactly($cleanup === 'none' ? 0 : 1))->id('inspect')->method('containerInspect')->with($id);
        if ($cleanup === 'gone') {
            $response = $this->createMock(ResponseInterface::class);
            $response->method('getStatusCode')->willReturn(404);
            $inspect->willThrowException(new ContainerInspectNotFoundException(new ErrorResponse(), $response));
        } elseif ($cleanup === 'inspect-error') {
            $inspect->willThrowException(new \Error('lost inspect reply'));
        } else {
            $inspect->willReturn(match ($cleanup) {
                'null' => null,
                'raw' => $this->createMock(ResponseInterface::class),
                'no-id' => new ContainersIdJsonGetResponse200(),
                'mismatch' => (new ContainersIdJsonGetResponse200())->setId(str_repeat('b', 64)),
                default => (new ContainersIdJsonGetResponse200())->setId($id),
            });
        }
        $authorized = in_array($cleanup, ['removed', 'absent', 'error'], true);
        $delete = $docker->expects(self::exactly($authorized ? 1 : 0))->method('containerDelete')->with($id, self::identicalTo(['force' => true]));
        if ($authorized) {
            $delete->after('inspect');
        }
        if ($cleanup === 'absent') {
            $response = $this->createMock(ResponseInterface::class);
            $response->method('getStatusCode')->willReturn(404);
            $delete->willThrowException(new ContainerDeleteNotFoundException(new ErrorResponse(), $response));
        } elseif ($cleanup === 'error') {
            $delete->willThrowException(new \Error('lost delete reply'));
        }

        $wait = $this->createMock(WaitStrategy::class);
        $builder = (new GenericContainer('alpine'))->withName('fixture')->withWait($wait)
            ->withExposedPorts(80)->withLoopbackBinding()->withAutoRemove($autoRemove)
            ->withCopyContentToContainer([['content' => 'test', 'target' => '/fixture']]);
        $wait->expects(self::exactly(in_array($stage, ['success', 'wait'], true) ? 1 : 0))->method('wait')
            ->willReturnCallback(static function (StartedTestContainer $started) use ($id, $builder, $stage, $failure): void {
                self::assertSame($id, $started->getId());
                if ($stage === 'wait') {
                    // A callback can change the builder. Rollback must still target the create reply.
                    (new \ReflectionProperty($builder, 'id'))->setValue($builder, str_repeat('b', 64));
                    throw $failure;
                }
            });

        $caught = null;
        try {
            $started = $builder->start();
            self::assertSame($id, $started->getId());
        } catch (Throwable $error) {
            $caught = $error;
        }
        if ($stage === 'http' || $stage === 'missing') {
            self::assertInstanceOf(RuntimeException::class, $caught);
            self::assertSame('Docker archive upload failed: ' . ($stage === 'http' ? 'HTTP 500' : 'no response'), $caught->getMessage());
        } else {
            self::assertSame($stage === 'success' ? null : $failure, $caught);
        }
        self::assertIsString($archive);
        self::assertFileDoesNotExist($archive);
        self::assertFalse(is_resource($stream));
    }

    /** @return iterable<string, array{ContainerCreateResponse|Throwable|null}> */
    public static function invalidCreates(): iterable
    {
        yield 'rejected' => [new RuntimeException('name conflict')];
        yield 'null reply' => [null];
        foreach ([null, '', 'caller-owned', 'abc123456789', str_repeat('a', 63), str_repeat('b', 65), str_repeat('a', 64) . "\n", str_repeat('z', 64)] as $index => $id) {
            yield "invalid ID $index" => [(new ContainerCreateResponse())->setId($id)];
        }
    }

    /** @dataProvider invalidCreates */
    public function testReuseDoesNotAuthorizeCleanup(ContainerCreateResponse|Throwable|null $reply): void
    {
        $prior = str_repeat('c', 64);
        $docker = $this->createMock(Docker::class);
        DockerContainerClient::setDockerClient($docker);
        $docker->expects(self::never())->method(self::logicalNot(self::matchesRegularExpression('/^(containerCreate|containerStart)$/')));
        $docker->expects(self::exactly(2))->method('containerCreate')->willReturnOnConsecutiveCalls(
            (new ContainerCreateResponse())->setId($prior),
            $reply instanceof Throwable ? self::throwException($reply) : $reply
        );
        $docker->expects(self::once())->method('containerStart')->with($prior);
        $wait = $this->createMock(WaitStrategy::class);
        $wait->expects(self::once())->method('wait');
        $builder = (new GenericContainer('alpine'))->withWait($wait);
        self::assertSame($prior, $builder->start()->getId());
        try {
            $builder->withName('caller-owned')->start();
            self::fail('Expected create failure');
        } catch (RuntimeException $error) {
            if ($reply instanceof Throwable) {
                self::assertSame($reply, $error);
            } else {
                self::assertSame('Docker create did not return a full container ID', $error->getMessage());
            }
        }
    }

    /** @return array<string, array{int, Throwable|null}> */
    public static function missingImageFailures(): array
    {
        return [
            'pull failed' => [1, new \Error('pull')],
            'image still missing after pull' => [2, null],
        ];
    }

    /** @dataProvider missingImageFailures */
    public function testMissingImageDoesNotAuthorizeCleanup(int $creates, ?Throwable $pullFailure): void
    {
        $docker = $this->createMock(Docker::class);
        DockerContainerClient::setDockerClient($docker);
        $missing = new ContainerCreateNotFoundException(new ErrorResponse(), $this->createMock(ResponseInterface::class));
        $docker->expects(self::never())->method(self::logicalNot(self::equalTo('containerCreate')));
        $docker->expects(self::exactly($creates))->method('containerCreate')->willThrowException($missing);

        $builder = $this->getMockBuilder(GenericContainer::class)
            ->setConstructorArgs(['alpine'])->onlyMethods(['pullImage'])->getMock();
        $pull = $builder->expects(self::once())->method('pullImage');
        if ($pullFailure !== null) {
            $pull->willThrowException($pullFailure);
        }

        $caught = null;
        try {
            $builder->start();
        } catch (Throwable $error) {
            $caught = $error;
        }
        if ($pullFailure !== null) {
            self::assertSame($pullFailure, $caught);
        } else {
            self::assertInstanceOf(RuntimeException::class, $caught);
            self::assertSame('Failed to start container after pulling image.', $caught->getMessage());
        }
    }

    public function testOnlySuccessfulPullRetryOwnsAnId(): void
    {
        $docker = $this->createMock(Docker::class);
        DockerContainerClient::setDockerClient($docker);
        $missing = new ContainerCreateNotFoundException(new ErrorResponse(), $this->createMock(ResponseInterface::class));
        $id = str_repeat('d', 64);
        $docker->expects(self::exactly(2))->method('containerCreate')->willReturnOnConsecutiveCalls(
            self::throwException($missing),
            (new ContainerCreateResponse())->setId($id)
        );
        $failure = new RuntimeException('start');
        $docker->expects(self::once())->method('containerStart')->with($id)->willThrowException($failure);
        $docker->expects(self::once())->method('containerInspect')->with($id)->willReturn((new ContainersIdJsonGetResponse200())->setId($id));
        $docker->expects(self::once())->method('containerDelete')->with($id, ['force' => true]);
        $builder = new class ('alpine') extends GenericContainer {
            public int $pulls = 0;

            protected function pullImage(): void
            {
                $this->pulls++;
            }
        };
        try {
            $builder->start();
            self::fail('Expected start failure');
        } catch (RuntimeException $error) {
            self::assertSame($failure, $error);
            self::assertSame(1, $builder->pulls);
        }
    }
}

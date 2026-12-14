<?php

declare(strict_types=1);

namespace Testcontainers\Tests\Integration;

use Testcontainers\Modules\MySQLContainer;

class MySQLContainerTest extends ContainerTestCase
{
    public function setUp(): void
    {
        $this->container = (new MySQLContainer())
            ->withMySQLDatabase('foo')
            ->withMySQLUser('bar', 'baz')
            ->withLoopbackBinding()
            ->start();
    }

    public function testMySQLContainer(): void
    {
        $host = $this->container->getHost();
        $pdo = new \PDO(
            sprintf(
                'mysql:host=%s;port=%d',
                $host === 'localhost' ? '127.0.0.1' : $host,
                $this->container->getFirstMappedPort()
            ),
            'bar',
            'baz',
        );

        $query = $pdo->query('SHOW databases');

        $this->assertInstanceOf(\PDOStatement::class, $query);

        $databases = $query->fetchAll(\PDO::FETCH_COLUMN);

        $this->assertContains('foo', $databases);
    }
}

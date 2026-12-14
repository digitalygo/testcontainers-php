<?php

declare(strict_types=1);

namespace Testcontainers\Container;

/** Optional live introspection for waits that cannot use a Docker client. */
interface RuntimeState
{
    public function isRunning(): bool;

    public function getHealthStatus(): string;

    public function getLastExecExitCode(): ?int;
}

<?php

declare(strict_types=1);

namespace Testcontainers\ContainerClient\Podman;

use RuntimeException;

/** @internal A native create rejection with no committed effect. */
final class CreateConflict extends RuntimeException
{
}

<?php

declare(strict_types=1);

namespace Testcontainers\ContainerClient\Podman;

use RuntimeException;

/** @internal A completed native volume removal rejection with no committed effect. */
final class VolumeInUse extends RuntimeException
{
}

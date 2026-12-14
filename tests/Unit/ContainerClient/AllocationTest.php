<?php

declare(strict_types=1);

namespace Testcontainers\Tests\Unit\ContainerClient;

use PHPUnit\Framework\TestCase;
use Testcontainers\ContainerClient\Podman\Allocation;

final class AllocationTest extends TestCase
{
    public function testGeneratedNamesContainCanonicalUlidsWithIndependentRandomParts(): void
    {
        $before = floor(microtime(true) * 1000);
        $random = [];
        for ($i = 0; $i < 32; ++$i) {
            $name = Allocation::generatedName();
            self::assertMatchesRegularExpression('/^tc-php-([0-7][0-9A-HJKMNP-TV-Z]{25})$/D', $name);
            $timestamp = 0;
            foreach (str_split(substr($name, 7, 10)) as $digit) {
                $timestamp = 32 * $timestamp + (int) strpos('0123456789ABCDEFGHJKMNPQRSTVWXYZ', $digit);
            }
            self::assertGreaterThanOrEqual($before, $timestamp);
            self::assertLessThanOrEqual(floor(microtime(true) * 1000), $timestamp);
            $random[] = substr($name, -16);
        }
        self::assertCount(32, array_unique($random));
    }
}

<?php
declare(strict_types = 1);

namespace Slothsoft\Server\SnowGlobe\Assets;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * TerrainParameterFilterTest
 *
 * @see TerrainParameterFilter
 *
 * @internal
 *
 * @todo auto-generated
 */
#[CoversClass(TerrainParameterFilter::class)]
final class TerrainParameterFilterTest extends TestCase {
    
    #[Test]
    public function testClassExists(): void {
        $this->assertTrue(class_exists(TerrainParameterFilter::class), 'Failed to load class ' . TerrainParameterFilter::class . '.');
    }
}
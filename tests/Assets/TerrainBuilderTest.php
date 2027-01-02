<?php
declare(strict_types = 1);

namespace Slothsoft\Server\SnowGlobe\Assets;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * TerrainBuilderTest
 *
 * @see TerrainBuilder
 *
 * @internal
 *
 * @todo auto-generated
 */
#[CoversClass(TerrainBuilder::class)]
final class TerrainBuilderTest extends TestCase {
    
    #[Test]
    public function testClassExists(): void {
        $this->assertTrue(class_exists(TerrainBuilder::class), 'Failed to load class ' . TerrainBuilder::class . '.');
    }
}
<?php
declare(strict_types = 1);

namespace Slothsoft\Server\SnowGlobe\Terrain;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * TileStoreTest
 *
 * @see TileStore
 *
 * @internal
 *
 * @todo auto-generated
 */
#[CoversClass(TileStore::class)]
final class TileStoreTest extends TestCase {
    
    #[Test]
    public function testClassExists(): void {
        $this->assertTrue(class_exists(TileStore::class), 'Failed to load class ' . TileStore::class . '.');
    }
}
<?php
declare(strict_types = 1);

namespace Slothsoft\Server\SnowGlobe\Terrain;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * TerrainQueueTest
 *
 * @see TerrainQueue
 *
 * @internal
 *
 * @todo auto-generated
 */
#[CoversClass(TerrainQueue::class)]
final class TerrainQueueTest extends TestCase {
    
    #[Test]
    public function testClassExists(): void {
        $this->assertTrue(class_exists(TerrainQueue::class), 'Failed to load class ' . TerrainQueue::class . '.');
    }
}
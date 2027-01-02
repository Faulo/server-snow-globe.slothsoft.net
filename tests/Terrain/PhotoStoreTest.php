<?php
declare(strict_types = 1);

namespace Slothsoft\Server\SnowGlobe\Terrain;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * PhotoStoreTest
 *
 * @see PhotoStore
 *
 * @internal
 *
 * @todo auto-generated
 */
#[CoversClass(PhotoStore::class)]
final class PhotoStoreTest extends TestCase {
    
    #[Test]
    public function testClassExists(): void {
        $this->assertTrue(class_exists(PhotoStore::class), 'Failed to load class ' . PhotoStore::class . '.');
    }
}
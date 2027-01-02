<?php
declare(strict_types = 1);

namespace Slothsoft\Server\SnowGlobe;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * BugStoreTest
 *
 * @see BugStore
 *
 * @internal
 *
 * @todo auto-generated
 */
#[CoversClass(BugStore::class)]
final class BugStoreTest extends TestCase {
    
    #[Test]
    public function testClassExists(): void {
        $this->assertTrue(class_exists(BugStore::class), 'Failed to load class ' . BugStore::class . '.');
    }
}
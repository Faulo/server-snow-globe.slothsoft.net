<?php
declare(strict_types = 1);

namespace Slothsoft\Server\SnowGlobe\Assets;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * BugsBuilderTest
 *
 * @see BugsBuilder
 *
 * @internal
 *
 * @todo auto-generated
 */
#[CoversClass(BugsBuilder::class)]
final class BugsBuilderTest extends TestCase {
    
    #[Test]
    public function testClassExists(): void {
        $this->assertTrue(class_exists(BugsBuilder::class), 'Failed to load class ' . BugsBuilder::class . '.');
    }
}
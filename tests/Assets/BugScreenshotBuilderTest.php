<?php
declare(strict_types = 1);

namespace Slothsoft\Server\SnowGlobe\Assets;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * BugScreenshotBuilderTest
 *
 * @see BugScreenshotBuilder
 *
 * @internal
 *
 * @todo auto-generated
 */
#[CoversClass(BugScreenshotBuilder::class)]
final class BugScreenshotBuilderTest extends TestCase {
    
    #[Test]
    public function testClassExists(): void {
        $this->assertTrue(class_exists(BugScreenshotBuilder::class), 'Failed to load class ' . BugScreenshotBuilder::class . '.');
    }
}
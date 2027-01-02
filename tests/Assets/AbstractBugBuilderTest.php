<?php
declare(strict_types = 1);

namespace Slothsoft\Server\SnowGlobe\Assets;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * AbstractBugBuilderTest
 *
 * @see AbstractBugBuilder
 *
 * @internal
 *
 * @todo auto-generated
 */
#[CoversClass(AbstractBugBuilder::class)]
final class AbstractBugBuilderTest extends TestCase {
    
    #[Test]
    public function testClassExists(): void {
        $this->assertTrue(class_exists(AbstractBugBuilder::class), 'Failed to load class ' . AbstractBugBuilder::class . '.');
    }
}
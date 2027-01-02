<?php
declare(strict_types = 1);

namespace Slothsoft\Server\SnowGlobe\Assets;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * BugParameterFilterTest
 *
 * @see BugParameterFilter
 *
 * @internal
 *
 * @todo auto-generated
 */
#[CoversClass(BugParameterFilter::class)]
final class BugParameterFilterTest extends TestCase {
    
    #[Test]
    public function testClassExists(): void {
        $this->assertTrue(class_exists(BugParameterFilter::class), 'Failed to load class ' . BugParameterFilter::class . '.');
    }
}
<?php
declare(strict_types = 1);

namespace Slothsoft\Server\SnowGlobe\Assets;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * ReportBugBuilderTest
 *
 * @see ReportBugBuilder
 *
 * @internal
 *
 * @todo auto-generated
 */
#[CoversClass(ReportBugBuilder::class)]
final class ReportBugBuilderTest extends TestCase {
    
    #[Test]
    public function testClassExists(): void {
        $this->assertTrue(class_exists(ReportBugBuilder::class), 'Failed to load class ' . ReportBugBuilder::class . '.');
    }
}
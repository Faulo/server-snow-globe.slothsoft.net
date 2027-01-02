<?php
declare(strict_types = 1);

namespace Slothsoft\Server\SnowGlobe\Assets;

use Slothsoft\Core\IO\Sanitizer\StringSanitizer;
use Slothsoft\Farah\Module\Asset\ParameterFilterStrategy\AbstractMapParameterFilter;

final class BugParameterFilter extends AbstractMapParameterFilter {

    protected function createValueSanitizers(): array {
        return ['id' => new StringSanitizer()];
    }
}

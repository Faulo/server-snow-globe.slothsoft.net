<?php
declare(strict_types = 1);

namespace Slothsoft\Server\SnowGlobe\Assets;

use Slothsoft\Core\IO\Sanitizer\StringSanitizer;
use Slothsoft\Farah\Module\Asset\ParameterFilterStrategy\AbstractMapParameterFilter;

final class TerrainParameterFilter extends AbstractMapParameterFilter {

    protected function createValueSanitizers(): array {
        return [
            'tile' => new StringSanitizer(),
            'layer' => new StringSanitizer(),
            'size' => new StringSanitizer(),
            'offset' => new StringSanitizer(),
            'revision' => new StringSanitizer()
        ];
    }
}

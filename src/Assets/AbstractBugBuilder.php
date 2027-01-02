<?php
declare(strict_types = 1);

namespace Slothsoft\Server\SnowGlobe\Assets;

use Slothsoft\Core\ServerEnvironment;
use Slothsoft\Farah\Configuration\InjectConfig;
use Slothsoft\Farah\Module\Asset\ExecutableBuilderStrategy\ExecutableBuilderStrategyInterface;
use Slothsoft\Server\SnowGlobe\BugStore;
use Symfony\Component\Filesystem\Path;

abstract class AbstractBugBuilder implements ExecutableBuilderStrategyInterface {

    public function __construct(#[InjectConfig('slothsoft.snow-globe.bugs.directory')] private readonly string $directory) {}

    protected function createStore(): BugStore {
        return new BugStore(Path::join(ServerEnvironment::getDataDirectory(), $this->directory));
    }
}

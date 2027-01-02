<?php
declare(strict_types = 1);

namespace Slothsoft\Server\SnowGlobe\Assets;

use InvalidArgumentException;
use Slothsoft\Farah\Exception\HttpStatusException;
use Slothsoft\Farah\FarahUrl\FarahUrlArguments;
use Slothsoft\Farah\Http\StatusCode;
use Slothsoft\Farah\Module\Asset\AssetArguments;
use Slothsoft\Farah\Module\Asset\AssetArgumentsInterface;
use Slothsoft\Farah\Module\Asset\AssetInterface;
use Slothsoft\Farah\Module\Executable\ExecutableStrategies;
use Slothsoft\Farah\Module\Executable\ResultBuilderStrategy\FileInfoResultBuilder;
use Slothsoft\Farah\Module\Executable\ResultBuilderStrategy\NullResultBuilder;

final class BugScreenshotBuilder extends AbstractBugBuilder {

    public function buildExecutableStrategies(AssetInterface $context, FarahUrlArguments $args, AssetArgumentsInterface $typedArgs): ExecutableStrategies {
        assert($typedArgs instanceof AssetArguments);
        $id = $typedArgs->get('id', '');
        if ($id === '') {
            return new ExecutableStrategies(new NullResultBuilder());
        }
        try {
            $file = $this->createStore()->screenshot($id);
        } catch (InvalidArgumentException $exception) {
            throw new HttpStatusException($exception->getMessage(), StatusCode::STATUS_BAD_REQUEST, $exception);
        }
        if ($file === null) {
            throw new HttpStatusException('Unknown screenshot.', StatusCode::STATUS_NOT_FOUND);
        }
        return new ExecutableStrategies(new FileInfoResultBuilder($file));
    }
}

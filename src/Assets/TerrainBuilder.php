<?php
declare(strict_types = 1);

namespace Slothsoft\Server\SnowGlobe\Assets;

use InvalidArgumentException;
use Slothsoft\Core\IO\Writable\Delegates\ChunkWriterFromChunksDelegate;
use Slothsoft\Core\ServerEnvironment;
use Slothsoft\Farah\Exception\HttpStatusException;
use Slothsoft\Farah\FarahUrl\FarahUrlArguments;
use Slothsoft\Farah\Http\StatusCode;
use Slothsoft\Farah\Module\Asset\AssetInterface;
use Slothsoft\Farah\Module\Asset\ExecutableBuilderStrategy\ExecutableBuilderStrategyInterface;
use Slothsoft\Farah\Module\Executable\ExecutableStrategies;
use Slothsoft\Farah\Module\Executable\ResultBuilderStrategy\ChunkWriterResultBuilder;
use Slothsoft\Farah\Module\Executable\ResultBuilderStrategy\FileInfoResultBuilder;
use Slothsoft\Server\SnowGlobe\Terrain\TileStore;

final class TerrainBuilder implements ExecutableBuilderStrategyInterface {

    public function buildExecutableStrategies(AssetInterface $context, FarahUrlArguments $args): ExecutableStrategies {
        $store = new TileStore(ServerEnvironment::getDataDirectory() . '/terrain/v1');
        $tile = $args->get('tile', '');
        $layer = $args->get('layer', '');
        $revision = $args->get('revision', '');
        if ($tile === '' && $layer === '' && $revision === '') {
            $writer = new ChunkWriterFromChunksDelegate(static function () use ($store): iterable {
                yield json_encode($store->catalog(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            });
            return new ExecutableStrategies(new ChunkWriterResultBuilder($writer, 'terrain.json'));
        }

        try {
            $file = $store->find($tile, $layer, $revision);
        } catch (InvalidArgumentException $exception) {
            throw new HttpStatusException($exception->getMessage(), StatusCode::STATUS_BAD_REQUEST, $exception);
        }
        if ($file === null) {
            throw new HttpStatusException('Terrain tile unavailable.', StatusCode::STATUS_NOT_FOUND);
        }
        return new ExecutableStrategies(new FileInfoResultBuilder($file));
    }
}

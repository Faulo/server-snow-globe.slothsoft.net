<?php
declare(strict_types = 1);

namespace Slothsoft\Server\SnowGlobe\Assets;

use InvalidArgumentException;
use SplFileInfo;
use Slothsoft\Core\IO\Writable\Delegates\ChunkWriterFromChunksDelegate;
use Slothsoft\Core\ServerEnvironment;
use Slothsoft\Farah\Exception\HttpStatusException;
use Slothsoft\Farah\FarahUrl\FarahUrlArguments;
use Slothsoft\Farah\Http\StatusCode;
use Slothsoft\Farah\Module\Asset\AssetArguments;
use Slothsoft\Farah\Module\Asset\AssetArgumentsInterface;
use Slothsoft\Farah\Module\Asset\AssetInterface;
use Slothsoft\Farah\Module\Asset\ExecutableBuilderStrategy\ExecutableBuilderStrategyInterface;
use Slothsoft\Farah\Module\Executable\ExecutableStrategies;
use Slothsoft\Farah\Module\Executable\ResultBuilderStrategy\ChunkWriterResultBuilder;
use Slothsoft\Farah\Module\Executable\ResultBuilderStrategy\FileInfoResultBuilder;
use Slothsoft\Server\SnowGlobe\Terrain\TerrainQueue;
use Slothsoft\Server\SnowGlobe\Terrain\PhotoStore;
use Slothsoft\Server\SnowGlobe\Terrain\TileStore;

final class TerrainBuilder implements ExecutableBuilderStrategyInterface {

    public function buildExecutableStrategies(AssetInterface $context, FarahUrlArguments $args, AssetArgumentsInterface $typedArgs): ExecutableStrategies {
        assert($typedArgs instanceof AssetArguments);
        $root = ServerEnvironment::getDataDirectory() . '/terrain';
        $store = new TileStore("$root/v1");
        $tile = $typedArgs->get('tile', '');
        $layer = $typedArgs->get('layer', '');
        $revision = $typedArgs->get('revision', '');
        try {
            if (in_array($layer, ['horizon', 'horizon-image', 'structures', 'structures-mesh'], true) && $revision === '') {
                $queue = new TerrainQueue($root);
                $offset = $typedArgs->get('offset', '');
                [$status, $path] = str_starts_with($layer, 'structures')
                    ? $queue->structures($tile, $offset, $layer === 'structures-mesh')
                    : $queue->horizon($tile, $typedArgs->get('size', ''), $offset);
                if ($status !== 200 || $path === null) {
                    $this->unavailable($status);
                }
                $file = new SplFileInfo($path);
                if ($layer === 'horizon-image') {
                    $file = (new PhotoStore(ServerEnvironment::getCacheDirectory() . '/photos'))->ground($file);
                }
                return new ExecutableStrategies(new FileInfoResultBuilder($file));
            }
            if (in_array($layer, ['ground', 'ground-image'], true) && $revision === '') {
                $status = (new TerrainQueue($root))->ground($tile);
                if ($status !== 200) {
                    $this->unavailable($status);
                }
                $file = new SplFileInfo("$root/ground/$tile.bin");
                if ($layer === 'ground-image') {
                    $photos = new PhotoStore(ServerEnvironment::getCacheDirectory() . '/photos');
                    $file = $photos->ground($file);
                }
                return new ExecutableStrategies(new FileInfoResultBuilder($file));
            }
            if ($layer === 'photo' && $revision === '') {
                $photos = new PhotoStore(ServerEnvironment::getCacheDirectory() . '/photos');
                $file = $photos->get($tile, $typedArgs->get('size', ''));
                if ($file === null) {
                    throw new HttpStatusException('Outside aerial coverage.', StatusCode::STATUS_NOT_FOUND);
                }
                return new ExecutableStrategies(new FileInfoResultBuilder($file));
            }
            if ($layer === '' && $revision === '') {
                $catalog = $store->catalog($tile);
                if ($tile === '' || in_array($tile, array_column($catalog['blocks'][0]['tiles'] ?? [], 'id'), true)) {
                    $writer = new ChunkWriterFromChunksDelegate(static function () use ($catalog): iterable {
                        yield json_encode($catalog, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
                    });
                    return new ExecutableStrategies(new ChunkWriterResultBuilder($writer, 'terrain.json'));
                }
            } else {
                $file = $store->find($tile, $layer, $revision);
                if ($file !== null) {
                    return new ExecutableStrategies(new FileInfoResultBuilder($file));
                }
            }
        } catch (InvalidArgumentException $exception) {
            throw new HttpStatusException($exception->getMessage(), StatusCode::STATUS_BAD_REQUEST, $exception);
        }
        if ($revision === '') {
            $this->unavailable((new TerrainQueue($root))->request($tile));
        }
        throw new HttpStatusException('Terrain tile unavailable.', StatusCode::STATUS_NOT_FOUND);
    }

    private function unavailable(int $status): never {
        if ($status === 404) {
            throw new HttpStatusException('Terrain tile unavailable.', StatusCode::STATUS_NOT_FOUND);
        }
        throw new HttpStatusException($status === 202 ? 'Preparing terrain.' : 'Terrain temporarily unavailable.', $status, headers: [
            'Retry-After' => $status === 202 ? '3' : '60',
            'Cache-Control' => 'no-store',
            'Content-Type' => 'text/plain; charset=UTF-8'
        ]);
    }
}

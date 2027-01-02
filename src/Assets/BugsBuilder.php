<?php
declare(strict_types = 1);

namespace Slothsoft\Server\SnowGlobe\Assets;

use Slothsoft\Core\IO\Writable\Delegates\ChunkWriterFromChunksDelegate;
use Slothsoft\Farah\FarahUrl\FarahUrlArguments;
use Slothsoft\Farah\Kernel;
use Slothsoft\Farah\Module\Asset\AssetArgumentsInterface;
use Slothsoft\Farah\Module\Asset\AssetInterface;
use Slothsoft\Farah\Module\Executable\ExecutableStrategies;
use Slothsoft\Farah\Module\Executable\ResultBuilderStrategy\ChunkWriterResultBuilder;

final class BugsBuilder extends AbstractBugBuilder {

    public function buildExecutableStrategies(AssetInterface $context, FarahUrlArguments $args, AssetArgumentsInterface $typedArgs): ExecutableStrategies {
        $screenshot = $context->createUrl()->withPath('/api/bug-screenshot');
        $reports = $this->createStore()->reports();
        foreach ($reports as $index => $report) {
            $query = FarahUrlArguments::createFromValueList(['id' => $report['id']]);
            $reports[$index]['screenshotUrl'] = (string) Kernel::createPublicAssetUrl($screenshot->withQueryArguments($query));
        }
        $writer = new ChunkWriterFromChunksDelegate(static function () use ($reports): iterable {
            yield json_encode($reports, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        });
        return new ExecutableStrategies(new ChunkWriterResultBuilder($writer, 'bugs.json'));
    }
}

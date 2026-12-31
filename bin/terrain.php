<?php
declare(strict_types = 1);

use Slothsoft\Core\ServerEnvironment;
use Slothsoft\Server\SnowGlobe\Terrain\GeoSn;
use Slothsoft\Server\SnowGlobe\Terrain\TileCompiler;
use Slothsoft\Server\SnowGlobe\Terrain\TileStore;

require dirname(__DIR__) . '/vendor/autoload.php';

$args = array_slice($argv, 1);
$refresh = end($args) === '--refresh';
if ($refresh) {
    array_pop($args);
}
if (count($args) === 3 && $args[0] === '--at' && is_numeric($args[1]) && is_numeric($args[2])) {
    [$east, $north] = GeoSn::project((float) $args[1], (float) $args[2]);
    $source = new GeoSn(TileStore::blockKm($east), TileStore::blockKm($north));
    printf("Tile %d_%d\n", $east - $east % TileStore::SIZE, $north - $north % TileStore::SIZE);
} elseif (count($args) === 2 && preg_match('/^\d{3}$/D', $args[0]) && preg_match('/^\d{4}$/D', $args[1])) {
    $source = new GeoSn((int) $args[0], (int) $args[1]);
} else {
    fwrite(STDERR, "Usage: php bin/terrain.php {354 5586 | --at 50.429 12.954} [--refresh]\n");
    exit(2);
}

$compiler = new TileCompiler(ServerEnvironment::getCacheDirectory(), ServerEnvironment::getDataDirectory());
$result = $compiler->compile($source, $refresh);
printf("%s @ %s: %d tiles, %d buildings\n", $result['block'], $result['revision'], count($result['tiles']), array_sum(array_column($result['tiles'], 'buildingCount')));

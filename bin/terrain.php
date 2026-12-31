<?php
declare(strict_types = 1);

use Slothsoft\Core\ServerEnvironment;
use Slothsoft\Server\SnowGlobe\Terrain\TerrainQueue;

require dirname(__DIR__) . '/vendor/autoload.php';

$args = array_slice($argv, 1);
$refresh = end($args) === '--refresh';
if ($refresh) {
    array_pop($args);
}
if (count($args) === 3 && $args[0] === '--at' && is_numeric($args[1]) && is_numeric($args[2])) {
    $request = ['at' => [(float) $args[1], (float) $args[2]]];
} elseif (count($args) === 2 && preg_match('/^\d{3}$/D', $args[0]) && preg_match('/^\d{4}$/D', $args[1])) {
    $request = ['block' => [(int) $args[0], (int) $args[1]]];
} else {
    fwrite(STDERR, "Usage: php bin/terrain.php {354 5586 | --at 50.429 12.954} [--refresh]\n");
    exit(2);
}

$queue = new TerrainQueue(ServerEnvironment::getDataDirectory() . '/terrain');
$result = $queue->import($request + ['refresh' => $refresh]);
if (isset($result['tile'])) {
    printf("Tile %s\n", $result['tile']);
}
printf("%s @ %s: %d tiles, %d buildings\n", $result['block'], $result['revision'], $result['tiles'], $result['buildings']);

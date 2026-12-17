<?php

declare(strict_types=1);

use Symfony\Component\Yaml\Yaml;

// Use the autoloader from the StaticPHP checkout, which provides Symfony YAML.
require 'vendor/autoload.php';

$pins = require __DIR__ . '/dependency-pins.php';
foreach ($pins as $path => $pin) {
    $config = $pin(Yaml::parseFile($path));
    file_put_contents($path, Yaml::dump($config, 10));
}

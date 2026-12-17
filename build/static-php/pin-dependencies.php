<?php

declare(strict_types=1);

use Symfony\Component\Yaml\Yaml;

require 'vendor/autoload.php';

// Pin release archives directly so anonymous builds do not depend on GitHub API quotas.
foreach ([
    'libyaml' => 'https://pyyaml.org/download/libyaml/yaml-0.2.5.tar.gz',
    'zlib' => 'https://github.com/madler/zlib/releases/download/v1.3.1/zlib-1.3.1.tar.gz',
    'xz' => 'https://github.com/tukaani-project/xz/releases/download/v5.8.5/xz-5.8.5.tar.xz',
    'libxml2' => 'https://github.com/GNOME/libxml2/archive/refs/tags/v2.15.4.tar.gz',
] as $name => $url) {
    $path = "config/pkg/lib/$name.yml";
    $config = Yaml::parseFile($path);
    $config[$name]['artifact']['source'] = ['type' => 'url', 'url' => $url];
    file_put_contents($path, Yaml::dump($config, 10));
}

$path = 'config/pkg/tool/upx.yml';
$config = Yaml::parseFile($path);
foreach (['linux-x86_64' => 'amd64_linux.tar.xz', 'windows-x86_64' => 'win64.zip'] as $platform => $archive) {
    $config['upx']['artifact']['binary'][$platform] = [
        'type' => 'url',
        'url' => "https://github.com/upx/upx/releases/download/v5.3.1/upx-5.3.1-$archive",
        'extract' => $config['upx']['artifact']['binary'][$platform]['extract'],
    ];
}
file_put_contents($path, Yaml::dump($config, 10));

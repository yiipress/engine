<?php

declare(strict_types=1);

namespace YiiPress\Tests\Unit\Packaging;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class DependencyPinningTest extends TestCase
{
    #[Test]
    public function pinsLibrarySourcesAndPreservesPackageSettings(): void
    {
        $pins = require dirname(__DIR__, 3) . '/build/static-php/dependency-pins.php';
        $sources = [
            'libyaml' => 'https://pyyaml.org/download/libyaml/yaml-0.2.5.tar.gz',
            'zlib' => 'https://github.com/madler/zlib/releases/download/v1.3.1/zlib-1.3.1.tar.gz',
            'xz' => 'https://github.com/tukaani-project/xz/releases/download/v5.8.5/xz-5.8.5.tar.xz',
            'libxml2' => 'https://github.com/GNOME/libxml2/archive/refs/tags/v2.15.4.tar.gz',
        ];
        $library = [
            'type' => 'library',
            'artifact' => [
                'source' => ['type' => 'ghrel', 'repo' => 'example/library'],
                'metadata' => ['license-files' => ['LICENSE']],
            ],
            'headers' => ['library.h'],
        ];
        foreach ($sources as $name => $url) {
            $expected = $library;
            $expected['artifact']['source'] = ['type' => 'url', 'url' => $url];
            $pin = $pins["config/pkg/lib/$name.yml"];
            self::assertSame([$name => $expected], $pin([$name => $library]));
        }
    }

    #[Test]
    public function pinsUpxBinariesAndPreservesExtractionMapsAndOtherPlatforms(): void
    {
        $pins = require dirname(__DIR__, 3) . '/build/static-php/dependency-pins.php';
        $upx = [
            'upx' => [
                'type' => 'tool',
                'artifact' => [
                    'binary' => [
                        'linux-x86_64' => ['type' => 'ghrel', 'extract' => ['upx' => '{pkg_root_path}/bin/upx']],
                        'windows-x86_64' => ['type' => 'ghrel', 'extract' => ['upx.exe' => '{pkg_root_path}/bin/upx.exe']],
                        'linux-aarch64' => ['type' => 'ghrel', 'repo' => 'upx/upx'],
                    ],
                ],
                'tool' => ['provides' => ['upx']],
            ],
        ];
        $actual = $pins['config/pkg/tool/upx.yml']($upx);

        $baseUrl = 'https://github.com/upx/upx/releases/download/v5.3.1/upx-5.3.1-';
        $upx['upx']['artifact']['binary']['linux-x86_64'] = [
            'type' => 'url',
            'url' => $baseUrl . 'amd64_linux.tar.xz',
            'extract' => ['upx' => '{pkg_root_path}/bin/upx'],
        ];
        $upx['upx']['artifact']['binary']['windows-x86_64'] = [
            'type' => 'url',
            'url' => $baseUrl . 'win64.zip',
            'extract' => ['upx.exe' => '{pkg_root_path}/bin/upx.exe'],
        ];
        self::assertSame($upx, $actual);
    }
}

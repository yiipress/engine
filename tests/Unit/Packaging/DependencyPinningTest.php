<?php

declare(strict_types=1);

namespace YiiPress\Tests\Unit\Packaging;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;
use Yiisoft\Files\FileHelper;

final class DependencyPinningTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/yiipress-static-php-' . uniqid();
        mkdir($this->root . '/config/pkg/lib', recursive: true);
        mkdir($this->root . '/config/pkg/tool');
        mkdir($this->root . '/vendor');
        symlink(dirname(__DIR__, 3) . '/vendor/autoload.php', $this->root . '/vendor/autoload.php');
    }

    protected function tearDown(): void
    {
        FileHelper::removeDirectory($this->root);
    }

    #[Test]
    public function pinsReleaseArchivesAndPreservesPackageSettings(): void
    {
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
        foreach (array_keys($sources) as $name) {
            file_put_contents("$this->root/config/pkg/lib/$name.yml", Yaml::dump([$name => $library], 10));
        }

        $upxPath = $this->root . '/config/pkg/tool/upx.yml';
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
        file_put_contents($upxPath, Yaml::dump($upx, 10));

        $this->runPinningScript();

        foreach ($sources as $name => $url) {
            $library['artifact']['source'] = ['type' => 'url', 'url' => $url];
            self::assertSame([$name => $library], Yaml::parseFile("$this->root/config/pkg/lib/$name.yml"));
        }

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
        self::assertSame($upx, Yaml::parseFile($upxPath));
    }

    private function runPinningScript(): void
    {
        $previous = getcwd();
        self::assertIsString($previous);
        try {
            chdir($this->root);
            require dirname(__DIR__, 3) . '/build/static-php/pin-dependencies.php';
        } finally {
            chdir($previous);
        }
    }
}

<?php

declare(strict_types=1);

namespace YiiPress\Tests\Unit\Packaging;

use Composer\Autoload\ClassLoader;
use Composer\InstalledVersions;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use YiiPress\Build\PharArchiveValidator;
use Yiisoft\Files\FileHelper;
use YiiPress\Content\Model\Entry;
use YiiPress\Content\Model\SiteConfig;
use YiiPress\Processor\AssetProcessorInterface;
use YiiPress\Processor\ContentProcessorInterface;
use YiiPress\Processor\RootPathAwareProcessorInterface;
use YiiPress\Processor\SiteConfigAwareProcessorInterface;

final class PluginApiTest extends TestCase
{
    public function testProcessorContractsResolveFromThePackageAlone(): void
    {
        $path = InstalledVersions::getInstallPath('yiipress/plugin-api');
        self::assertNotNull($path);
        $package = json_decode(file_get_contents($path . '/composer.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertArrayNotHasKey('yiipress/engine', $package['require']);

        $loader = new ClassLoader();
        foreach ($package['autoload']['psr-4'] as $namespace => $directory) {
            $loader->addPsr4($namespace, $path . '/' . $directory);
        }

        foreach ([
            ContentProcessorInterface::class,
            AssetProcessorInterface::class,
            RootPathAwareProcessorInterface::class,
            SiteConfigAwareProcessorInterface::class,
            Entry::class,
            SiteConfig::class,
        ] as $class) {
            $file = $loader->findFile($class);
            self::assertNotFalse($file, $class);
            self::assertSame(realpath($file), new ReflectionClass($class)->getFileName());
        }
    }

    public function testPharIncludesPluginApiWithoutTraversingComposerJunctions(): void
    {
        $root = sys_get_temp_dir() . '/yiipress-plugin-api-' . uniqid();
        $project = dirname(__DIR__, 3);
        try {
            foreach (['build', 'src', 'themes', 'vendor/yiipress/plugin-api'] as $directory) {
                FileHelper::ensureDirectory("$root/$directory");
            }
            foreach (['package-phar', 'PharArchiveFilter', 'PharArchiveValidator', 'PhpDocStripper'] as $script) {
                copy("$project/build/$script.php", "$root/build/$script.php");
            }
            touch("$root/yii");
            foreach (PharArchiveValidator::REQUIRED_PATHS as $path) {
                $source = str_replace('vendor/yiipress/plugin-api/', 'packages/plugin-api/', $path);
                FileHelper::ensureDirectory(dirname("$root/$source"));
                file_put_contents("$root/$source", $source);
            }

            $archive = "$root/test.phar";
            exec(
                escapeshellarg(PHP_BINARY) . ' -d phar.readonly=0 ' . escapeshellarg("$root/build/package-phar.php")
                . ' ' . escapeshellarg($archive) . ' 2>&1',
                $output,
                $status,
            );
            self::assertSame(0, $status, implode("\n", $output));
            $path = 'src/Processor/ContentProcessorInterface.php';
            self::assertSame(
                "packages/plugin-api/$path",
                file_get_contents("phar://$archive/vendor/yiipress/plugin-api/$path"),
            );
        } finally {
            FileHelper::removeDirectory($root);
        }
    }
}

<?php

declare(strict_types=1);

namespace YiiPress\Tests\Unit\Packaging;

use Composer\Autoload\ClassLoader;
use Composer\InstalledVersions;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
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
}

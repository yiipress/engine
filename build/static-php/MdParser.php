<?php

declare(strict_types=1);

namespace YiiPress\StaticBuild;

use Package\Target\php;
use StaticPHP\Attribute\Package\BeforeStage;
use StaticPHP\Attribute\Package\Extension;
use StaticPHP\Package\PhpExtensionPackage;
use StaticPHP\Util\FileSystem;
use RuntimeException;

#[Extension('mdparser')]
final class MdParser extends PhpExtensionPackage
{
    #[BeforeStage('php', [php::class, 'buildconfForUnix'], 'ext-mdparser')]
    #[BeforeStage('php', [php::class, 'buildconfForWindows'], 'ext-mdparser')]
    public function prepareSource(): void
    {
        $source = getenv('MDPARSER_SOURCE');
        if ($source === false || $source === '') {
            throw new RuntimeException('MDPARSER_SOURCE is required.');
        }

        $destination = SOURCE_PATH . '/php-src/ext/mdparser';
        if (is_dir($destination)) {
            FileSystem::removeDir($destination);
        }
        FileSystem::copyDir($source, $destination);

        $mdparserWindowsConfig = $destination . '/config.w32';
        if (!is_file($mdparserWindowsConfig)) {
            throw new RuntimeException('mdparser config.w32 was not found.');
        }

        $mdparserWindowsConfigContents = file_get_contents($mdparserWindowsConfig);
        if ($mdparserWindowsConfigContents === false) {
            throw new RuntimeException('Unable to read mdparser config.w32.');
        }

        $mdparserWindowsConfigContents = str_replace(
            'EXTENSION("mdparser", wrapper_sources);',
            'EXTENSION("mdparser", wrapper_sources, false);',
            $mdparserWindowsConfigContents,
            $mdparserWindowsConfigReplacementCount,
        );

        if ($mdparserWindowsConfigReplacementCount !== 1) {
            if (!str_contains($mdparserWindowsConfigContents, 'EXTENSION("mdparser", wrapper_sources, false);')) {
                throw new RuntimeException('Unable to patch mdparser config.w32 extension mode.');
            }
        }

        file_put_contents($mdparserWindowsConfig, $mdparserWindowsConfigContents);
    }
}

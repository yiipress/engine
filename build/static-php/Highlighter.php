<?php

declare(strict_types=1);

namespace YiiPress\StaticBuild;

use Package\Target\php;
use StaticPHP\Attribute\Package\BeforeStage;
use StaticPHP\Attribute\Package\Extension;
use StaticPHP\Package\PhpExtensionPackage;
use StaticPHP\Util\FileSystem;
use StaticPHP\Util\GlobalEnvManager;
use RuntimeException;

#[Extension('highlighter')]
final class Highlighter extends PhpExtensionPackage
{
    #[BeforeStage('php', [php::class, 'buildconfForUnix'], 'ext-highlighter')]
    #[BeforeStage('php', [php::class, 'buildconfForWindows'], 'ext-highlighter')]
    public function prepareSource(): void
    {
        $source = getenv('HIGHLIGHTER_SOURCE');
        if ($source === false || $source === '') {
            throw new RuntimeException('HIGHLIGHTER_SOURCE is required.');
        }

        $destination = SOURCE_PATH . '/php-src/ext/highlighter';
        if (is_dir($destination)) {
            FileSystem::removeDir($destination);
        }
        FileSystem::copyDir($source, $destination);

        $highlighterWindowsConfig = $destination . '/config.w32';
        $highlighterWindowsConfigContents = file_get_contents($highlighterWindowsConfig);
        if ($highlighterWindowsConfigContents === false) {
            throw new RuntimeException('Unable to read highlighter config.w32.');
        }

        if (!str_contains($highlighterWindowsConfigContents, 'ARG_ENABLE("highlighter"')) {
            $highlighterWindowsConfigContents = <<<JS
        ARG_ENABLE("highlighter", "highlighter", "no");

        if (PHP_HIGHLIGHTER == "yes") {
        {$highlighterWindowsConfigContents}
        }
        JS;
        }

        $highlighterWindowsConfigContents = str_replace(
            'EXTENSION("highlighter", "highlighter.c", true);',
            'EXTENSION("highlighter", "highlighter.c", false);',
            $highlighterWindowsConfigContents,
            $highlighterWindowsConfigReplacementCount,
        );

        if ($highlighterWindowsConfigReplacementCount !== 1) {
            if (!str_contains($highlighterWindowsConfigContents, 'EXTENSION("highlighter", "highlighter.c", false);')) {
                throw new RuntimeException('Unable to patch highlighter config.w32 extension mode.');
            }
        }

        file_put_contents($highlighterWindowsConfig, $highlighterWindowsConfigContents);

        $highlighterConfig = $destination . '/config.m4';
        $highlighterConfigContents = file_get_contents($highlighterConfig);
        if ($highlighterConfigContents === false) {
            throw new RuntimeException('Unable to read highlighter config.m4.');
        }

        // Keep the extension's Cargo build and version detection. Its shared-library
        // flags would leak into PHP's subsequent configure probes in a static build.
        $shared = strpos($highlighterConfigContents, 'ext_shared=yes');
        if ($shared === false) {
            throw new RuntimeException('Unable to locate highlighter shared build configuration.');
        }
        $highlighterConfigContents = substr($highlighterConfigContents, 0, $shared)
            . 'PHP_NEW_EXTENSION([highlighter], [highlighter.c], [no])' . "\n";

        file_put_contents($highlighterConfig, $highlighterConfigContents);
    }

    #[BeforeStage('php', [php::class, 'makeForUnix'], 'ext-highlighter')]
    public function linkRustLibrary(): void
    {
        $library = getenv('HIGHLIGHTER_SOURCE') . '/target/' . getenv('CARGO_BUILD_TARGET') . '/release/libhighlighter.a';
        if (!is_file($library)) {
            throw new RuntimeException("Missing Rust highlighter library: $library");
        }

        // StaticPHP sets EXTRA_LIBS on the make command line, overriding config.m4.
        GlobalEnvManager::putenv('SPC_EXTRA_LIBS=' . $library . ' ' . getenv('SPC_EXTRA_LIBS'));
    }
}

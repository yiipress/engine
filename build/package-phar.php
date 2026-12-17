<?php

declare(strict_types=1);

use YiiPress\Build\PharArchiveFilter;
use YiiPress\Build\PharArchiveValidator;
use YiiPress\Build\PhpDocStripper;

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "This script must run from CLI.\n");
    exit(1);
}

$root = dirname(__DIR__);
require_once __DIR__ . '/PharArchiveFilter.php';
require_once __DIR__ . '/PharArchiveValidator.php';
require_once __DIR__ . '/PhpDocStripper.php';

$target = $argv[1] ?? $root . '/dist/yiipress.phar';
$targetDirectory = dirname($target);
$commit = strtolower(getenv('YIIPRESS_COMMIT') ?: '');

if ($commit !== '' && preg_match('/^[0-9a-f]{40}$/', $commit) !== 1) {
    fwrite(STDERR, "YIIPRESS_COMMIT must be a full 40-character commit SHA.\n");
    exit(1);
}

if (!is_dir($targetDirectory) && !mkdir($targetDirectory, 0775, true) && !is_dir($targetDirectory)) {
    fwrite(STDERR, "Failed to create target directory: {$targetDirectory}\n");
    exit(1);
}

if (file_exists($target)) {
    unlink($target);
}

$phar = new Phar($target);
$phar->startBuffering();

$includeDirectories = [
    'config',
    'src',
    'themes',
    'vendor',
    'packages/plugin-api',
];

foreach ($includeDirectories as $directory) {
    $path = $root . '/' . $directory;
    if (!is_dir($path)) {
        fwrite(STDERR, "Required directory is missing: {$directory}\n");
        exit(1);
    }

    $iterator = new \RecursiveIteratorIterator(
        new \RecursiveDirectoryIterator($path, \RecursiveDirectoryIterator::SKIP_DOTS),
    );

    /** @var \SplFileInfo $file */
    foreach ($iterator as $file) {
        if (!$file->isFile()) {
            continue;
        }

        $fullPath = $file->getPathname();
        $localPath = str_replace('\\', '/', substr($fullPath, strlen($root) + 1));

        // Composer may install a symlink, a Windows junction, or a copy. Always
        // package the checkout once at the path used by Composer's autoloader.
        if (str_starts_with($localPath, 'vendor/yiipress/plugin-api/')) {
            continue;
        }
        if ($directory === 'packages/plugin-api') {
            $localPath = 'vendor/yiipress/plugin-api/' . substr($localPath, strlen('packages/plugin-api/'));
        }

        if (PharArchiveFilter::shouldExclude($localPath)) {
            continue;
        }

        if ($localPath === 'src/ApplicationInfo.php' && $commit !== '') {
            $contents = file_get_contents($fullPath);
            if ($contents === false) {
                fwrite(STDERR, "Failed to read file: {$localPath}\n");
                exit(1);
            }
            $contents = str_replace(
                "public const string COMMIT = '';",
                "public const string COMMIT = '{$commit}';",
                $contents,
                $replacementCount,
            );
            if ($replacementCount !== 1) {
                fwrite(STDERR, "Failed to embed the YiiPress commit in {$localPath}.\n");
                exit(1);
            }
            $phar->addFromString($localPath, $contents);
            continue;
        }

        if (PhpDocStripper::shouldStrip($localPath)) {
            $contents = file_get_contents($fullPath);
            if ($contents === false) {
                fwrite(STDERR, "Failed to read file: {$localPath}\n");
                exit(1);
            }

            $phar->addFromString($localPath, PhpDocStripper::strip($contents));
            continue;
        }

        $phar->addFile($fullPath, $localPath);
    }
}

$phar->addFile($root . '/yii', 'yii');
$phar->setStub(<<<'PHP'
#!/usr/bin/env php
<?php

Phar::mapPhar('yiipress.phar');
require 'phar://yiipress.phar/yii';
__HALT_COMPILER();
PHP);

if (!Phar::canCompress(Phar::GZ)) {
    fwrite(STDERR, "Gzip PHAR compression requires the zlib extension.\n");
    exit(1);
}

$phar->compressFiles(Phar::GZ);
$phar->stopBuffering();

try {
    PharArchiveValidator::validate(new Phar($target));
} catch (RuntimeException $exception) {
    fwrite(STDERR, $exception->getMessage() . "\n");
    exit(1);
}

chmod($target, 0755);

fwrite(STDOUT, "Built {$target}\n");

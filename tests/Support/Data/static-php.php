<?php

declare(strict_types=1);

// Only the StaticPHP services used by the hooks are needed in the isolated test process.

namespace StaticPHP\Package;

abstract class PhpExtensionPackage {}

namespace StaticPHP\Util;

use Yiisoft\Files\FileHelper;

final class FileSystem
{
    public static function copyDir(string $source, string $destination): void
    {
        FileHelper::copyDirectory($source, $destination);
    }

    public static function removeDir(string $path): void
    {
        FileHelper::removeDirectory($path);
    }
}

final class GlobalEnvManager
{
    public static function putenv(string $value): void
    {
        putenv($value);
    }
}

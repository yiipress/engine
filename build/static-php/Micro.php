<?php

declare(strict_types=1);

namespace YiiPress\StaticBuild;

use Package\Target\php;
use StaticPHP\Attribute\Package\BeforeStage;
use StaticPHP\Util\FileSystem;

final class Micro
{
    #[BeforeStage('php', [php::class, 'buildconfForUnix'], 'php-micro')]
    public function omitDynamicExports(): void
    {
        if (PHP_OS_FAMILY !== 'Linux') {
            return;
        }

        // All extensions are static. Exporting PHP symbols keeps otherwise unused code in the binary.
        FileSystem::replaceFileStr(SOURCE_PATH . '/php-src/sapi/micro/config.m4', ' -export-dynamic ', ' ');
    }
}

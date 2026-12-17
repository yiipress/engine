<?php

declare(strict_types=1);

namespace YiiPress\Tests\Unit\Packaging;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Yiisoft\Files\FileHelper;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class HighlighterPackagingTest extends TestCase
{
    private string $source;
    private object $highlighter;

    protected function setUp(): void
    {
        require dirname(__DIR__, 2) . '/Support/Data/static-php.php';
        $directory = dirname(__DIR__, 3) . '/build/static-php/';
        $registry = yaml_parse_file($directory . 'spc.registry.yml');
        $class = 'YiiPress\\StaticBuild\\Highlighter';
        require $directory . $registry['package']['classes'][$class];

        $this->source = sys_get_temp_dir() . '/yiipress-highlighter-' . uniqid();
        mkdir($this->source);
        define('SOURCE_PATH', $this->source . '/build');
        putenv("HIGHLIGHTER_SOURCE=$this->source/upstream");
        putenv('CARGO_BUILD_TARGET=x86_64-unknown-linux-musl');
        mkdir($this->source . '/upstream');
        file_put_contents(
            $this->source . '/upstream/config.w32',
            'EXTENSION("highlighter", "highlighter.c", true);',
        );
        $this->highlighter = new $class();
    }

    protected function tearDown(): void
    {
        FileHelper::removeDirectory($this->source);
    }

    #[Test]
    public function preparesStaticExtensionsWithoutDroppingCargoOrVersionDetection(): void
    {
        $setup = <<<'M4'
cargo build --release
AC_DEFINE_UNQUOTED([HIGHLIGHTER_VERSION], ["$HIGHLIGHTER_VERSION"], [Version])

M4;
        $shared = <<<'M4'
ext_shared=yes
PHP_ADD_LIBRARY_WITH_PATH([highlighter], [$target_dir], [HIGHLIGHTER_SHARED_LIBADD])
PHP_NEW_EXTENSION([highlighter], [highlighter.c], [$ext_shared])
M4;
        file_put_contents($this->source . '/upstream/config.m4', $setup . $shared);

        $this->highlighter->prepareSource();

        $directory = SOURCE_PATH . '/php-src/ext/highlighter';
        self::assertSame(
            $setup . "PHP_NEW_EXTENSION([highlighter], [highlighter.c], [no])\n",
            file_get_contents($directory . '/config.m4'),
        );
        $windows = file_get_contents($directory . '/config.w32');
        self::assertStringContainsString('ARG_ENABLE("highlighter"', $windows);
        self::assertStringContainsString('EXTENSION("highlighter", "highlighter.c", false);', $windows);
    }

    #[Test]
    public function rejectsMissingSharedBuildMarker(): void
    {
        file_put_contents($this->source . '/upstream/config.m4', 'cargo build --release');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unable to locate highlighter shared build configuration.');
        $this->highlighter->prepareSource();
    }

    #[Test]
    public function prependsTheRustArchiveToExistingLibraries(): void
    {
        $directory = $this->source . '/upstream/target/x86_64-unknown-linux-musl/release';
        mkdir($directory, recursive: true);
        touch($directory . '/libhighlighter.a');
        putenv('SPC_EXTRA_LIBS=-lunwind -lm');

        $this->highlighter->linkRustLibrary();

        self::assertSame("$directory/libhighlighter.a -lunwind -lm", getenv('SPC_EXTRA_LIBS'));
    }

    #[Test]
    public function rejectsMissingRustArchive(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage(
            "Missing Rust highlighter library: $this->source/upstream/target/x86_64-unknown-linux-musl/release/libhighlighter.a",
        );
        $this->highlighter->linkRustLibrary();
    }
}

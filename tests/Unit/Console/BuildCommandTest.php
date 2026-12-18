<?php

declare(strict_types=1);

namespace YiiPress\Tests\Unit\Console;

use YiiPress\Build\BuildManifest;
use YiiPress\Build\TemplateResolver;
use YiiPress\Build\AssetFingerprintManifest;
use YiiPress\Build\FeedWorkerJob;
use YiiPress\Build\Theme;
use YiiPress\Build\ThemeRegistry;
use YiiPress\Console\BuildCommand;
use YiiPress\Content\Model\Collection;
use YiiPress\Content\Parser\ContentParser;
use YiiPress\Content\Parser\EntryParser;
use YiiPress\Content\Parser\FilenameParser;
use YiiPress\Content\Parser\FrontMatterParser;
use YiiPress\Content\Parser\SiteConfigParser;
use YiiPress\Hook\BuildFinishedEvent;
use YiiPress\Hook\BuildStartedEvent;
use YiiPress\Processor\ContentProcessorPipeline;
use YiiPress\Processor\MarkdownProcessor;
use YiiPress\Render\MarkdownRenderer;
use YiiPress\RuntimePaths;
use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Symfony\Component\Console\Tester\CommandTester;
use Yiisoft\EventDispatcher\Dispatcher\Dispatcher;
use Yiisoft\EventDispatcher\Provider\ListenerCollection;
use Yiisoft\EventDispatcher\Provider\Provider;
use Yiisoft\Yii\Console\ExitCode;

use function PHPUnit\Framework\assertDirectoryExists;
use function PHPUnit\Framework\assertFalse;
use function PHPUnit\Framework\assertFileExists;
use function PHPUnit\Framework\assertLessThan;
use function PHPUnit\Framework\assertNotFalse;
use function PHPUnit\Framework\assertSame;
use function PHPUnit\Framework\assertMatchesRegularExpression;
use function PHPUnit\Framework\assertStringContainsString;
use function PHPUnit\Framework\assertStringNotContainsString;
use function substr_count;

final class BuildCommandTest extends TestCase
{
    private string $outputDir;
    /** @var list<string> */
    private array $tempContentDirs = [];

    protected function setUp(): void
    {
        $this->outputDir = dirname(__DIR__, 2) . '/Support/Data/output';
    }

    protected function tearDown(): void
    {
        if (is_dir($this->outputDir)) {
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($this->outputDir, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST,
            );
            foreach ($iterator as $item) {
                /** @var SplFileInfo $item */
                if ($item->isDir()) {
                    rmdir($item->getPathname());
                } else {
                    unlink($item->getPathname());
                }
            }
            rmdir($this->outputDir);
        }

        foreach ($this->tempContentDirs as $tempContentDir) {
            $this->removeDir($tempContentDir);
        }

        $manifestPath = $this->manifestPath();
        if (is_file($manifestPath)) {
            unlink($manifestPath);
        }
        $sharedOutputPath = RuntimePaths::cachePath(dirname(__DIR__, 3))
            . '/shared-output-' . hash('xxh128', $this->outputDir) . '.json';
        if (is_file($sharedOutputPath)) {
            unlink($sharedOutputPath);
        }
    }

    public function testBuildGeneratesOutputFiles(): void
    {
        $yii = dirname(__DIR__, 3) . '/yii';
        $contentDir = dirname(__DIR__, 2) . '/Support/Data/content';

        exec(
            $yii . ' build'
            . ' --content-dir=' . escapeshellarg($contentDir)
            . ' --output-dir=' . escapeshellarg($this->outputDir)
            . ' 2>&1',
            $output,
            $exitCode,
        );

        $outputText = implode("\n", $output);

        assertSame(0, $exitCode, "Build failed: $outputText");
        assertMatchesRegularExpression('/Build complete in \d+(?:\.\d+)?(?:ms|s)\. Peak memory: \d+(?:\.\d+)? MiB\./', $outputText);
        assertDirectoryExists($this->outputDir);
        assertFileExists($this->outputDir . '/.yiipress-build');
    }

    public function testBuildHooksAreDispatched(): void
    {
        $tempDir = sys_get_temp_dir() . '/yiipress-build-hooks-test-' . uniqid();
        $contentDir = $tempDir . '/content';
        $outputDir = $tempDir . '/output';
        mkdir($contentDir, 0o755, true);
        $this->tempContentDirs[] = $tempDir;

        file_put_contents($contentDir . '/config.yaml', "title: Hook Site\nbase_url: https://example.com\nlanguages: [en]\n");
        file_put_contents($contentDir . '/index.md', "---\ntitle: Home\n---\n\nHello.\n");

        $events = [];
        $listenerCollection = new ListenerCollection()
            ->add(static function (BuildStartedEvent $event) use (&$events): void {
                $events[] = 'build.started:' . $event->siteConfig->title;
            })
            ->add(static function (BuildFinishedEvent $event) use (&$events): void {
                $events[] = 'build.finished:' . $event->context->outputDir;
            });
        $eventDispatcher = new Dispatcher(new Provider($listenerCollection));

        $themeRegistry = new ThemeRegistry();
        $themeRegistry->register(new Theme('minimal', dirname(__DIR__, 3) . '/themes/minimal'));
        $templateResolver = new TemplateResolver($themeRegistry);
        $pipeline = new ContentProcessorPipeline(new MarkdownProcessor(new MarkdownRenderer()));
        $command = new BuildCommand(
            rootPath: dirname(__DIR__, 3),
            contentPipeline: $pipeline,
            feedPipeline: new ContentProcessorPipeline(new MarkdownProcessor(new MarkdownRenderer())),
            themeRegistry: $themeRegistry,
            templateResolver: $templateResolver,
            eventDispatcher: $eventDispatcher,
        );
        $tester = new CommandTester($command);

        $exitCode = $tester->execute([
            '--content-dir' => $contentDir,
            '--output-dir' => $outputDir,
            '--workers' => '1',
            '--no-cache' => true,
        ]);

        assertSame(0, $exitCode, $tester->getDisplay());
        assertSame(['build.started:Hook Site', 'build.finished:' . $outputDir], $events);
        assertFileExists($outputDir . '/index/index.html');
    }

    public function testLifecyclePluginsRunInOrderInWorkersAndTrackSupportFiles(): void
    {
        $files = [
            'config.yaml' => "title: Test\nbase_url: https://example.com\nlanguages: [en]\nlifecycle_plugins: [badge/main.php, final.php]\n",
            'blog/_collection.yaml' => "title: Blog\npermalink: /blog/:slug/\n",
            'events.yaml' => '',
            'lifecycle-plugins/disabled.php' => '<?php throw new RuntimeException("unexpected plugin");',
            'lifecycle-plugins/badge/label.txt' => 'First',
            'lifecycle-plugins/badge/main.php' => <<<'PLUGIN'
<?php
use YiiPress\Hook\BuildStartedEvent;
use YiiPress\Hook\BuildFinishedEvent;
use YiiPress\Hook\RenderStartedEvent;
use YiiPress\Hook\RenderFinishedEvent;

$log = dirname(__DIR__, 2) . '/events.yaml';
$label = file_get_contents(__DIR__ . '/label.txt');
return ['version' => 1, 'listeners' => [
    BuildStartedEvent::class => static fn() => file_put_contents($log, 'start', FILE_APPEND),
    BuildFinishedEvent::class => static fn() => file_put_contents($log, 'finish', FILE_APPEND),
    RenderStartedEvent::class => static function (RenderStartedEvent $event) use (&$current): void {
        $current = $event->permalink;
    },
    RenderFinishedEvent::class => static function (RenderFinishedEvent $event) use (&$current, $label): void {
        $event->setHtml($event->html() . "<p>$label $current</p>");
    },
]];
PLUGIN,
            'lifecycle-plugins/final.php' => <<<'PLUGIN'
<?php
use YiiPress\Hook\RenderFinishedEvent;

return ['version' => 1, 'listeners' => [
    RenderFinishedEvent::class => static function (RenderFinishedEvent $event): void {
        $event->setHtml(str_replace('<p>First ', '<p>Changed ', $event->html()));
    },
]];
PLUGIN,
        ];
        for ($i = 0; $i < 128; $i++) {
            $files["blog/post-$i.md"] = "---\ntitle: Page $i\ndate: 2024-01-01\n---\nPage.";
        }

        $contentDir = $this->createMinimalContent($files);
        $result = $this->runBuildResult($contentDir, '--workers=2');
        assertSame(0, $result['exitCode'], $result['output']);
        assertStringContainsString('2 workers', $result['output']);
        assertSame('startfinish', file_get_contents($contentDir . '/events.yaml'));
        self::assertDirectoryDoesNotExist($this->outputDir . '/lifecycle-plugins');
        foreach ([0, 127] as $index) {
            $html = file_get_contents($this->outputDir . "/blog/post-$index/index.html");
            assertStringContainsString("<p>Changed /blog/post-$index/</p>", $html);
        }

        $unchanged = $this->runBuildResult($contentDir, '--workers=1');
        assertStringContainsString('No changes detected', $unchanged['output']);
        assertSame('startfinish', file_get_contents($contentDir . '/events.yaml'));

        file_put_contents($contentDir . '/lifecycle-plugins/badge/label.txt', 'Second');
        $this->runBuild($contentDir, '--workers=1');
        $html = file_get_contents($this->outputDir . '/blog/post-0/index.html');
        assertStringContainsString('<p>Second /blog/post-0/</p>', $html);
        assertStringNotContainsString('Changed /blog/post-0/', $html);
    }

    public function testDisabledLifecyclePluginsAreExcludedFromCollectionInventory(): void
    {
        $contentDir = $this->createMinimalContent([
            'about.md' => "---\ntitle: About\n---\nAbout.",
            'lifecycle-plugins/_collection.yaml' => "title: Plugins\n",
            'lifecycle-plugins/old.md' => "---\ntitle: Old\n---\nOld.",
        ]);
        $this->runBuild($contentDir);
        $manifest = new BuildManifest($this->manifestPath());
        $manifest->load();
        $output = $this->outputDir . '/old.html';
        file_put_contents($output, 'Old');
        $manifest->record($contentDir . '/lifecycle-plugins/old.md', [$output]);
        $manifest->save();
        $sharedOutputPath = RuntimePaths::cachePath(dirname(__DIR__, 3))
            . '/shared-output-' . hash('xxh128', $this->outputDir) . '.json';
        $cache = json_decode((string) file_get_contents($sharedOutputPath), true, 512, JSON_THROW_ON_ERROR);
        $cache['version'] = 2;
        file_put_contents($sharedOutputPath, json_encode($cache, JSON_THROW_ON_ERROR));

        $this->runBuild($contentDir);
        self::assertFileDoesNotExist($output);

        file_put_contents($contentDir . '/lifecycle-plugins/_collection.yaml', "title: Ignored\n");
        $result = $this->runBuildResult($contentDir);
        assertStringContainsString('No changes detected', $result['output']);
    }

    public function testRejectsInvalidLifecyclePlugins(): void
    {
        $contentDir = $this->createMinimalContent([
            'lifecycle-plugins/bad.php' => '<?php return ["version" => 1, "listeners" => ["missing" => static fn() => null]];',
            'lifecycle-plugins/empty.php' => '<?php return ["version" => 1];',
            'lifecycle-plugins/new.php' => '<?php return ["version" => 2];',
            'lifecycle-plugins/valid.php' => '<?php return ["version" => 1, "listeners" => [YiiPress\Hook\BuildStartedEvent::class => static fn() => null]];',
        ]);
        foreach ([
            'bad.php' => 'must be a list',
            '[../outside.php]' => 'relative PHP paths',
            '[missing.php]' => 'inside lifecycle-plugins/',
            '[new.php]' => 'registration version 1',
            '[empty.php]' => 'must return an event map',
            '[bad.php]' => 'Invalid lifecycle listener',
            '[valid.php, valid.php]' => 'Duplicate lifecycle plugin',
        ] as $setting => $message) {
            file_put_contents($contentDir . '/config.yaml', "title: Test\nlanguages: [en]\nlifecycle_plugins: $setting\n");
            $result = $this->runBuildResult($contentDir);
            assertSame(ExitCode::DATAERR, $result['exitCode'], $result['output']);
            assertStringContainsString($message, $result['output']);
        }
    }

    public function testBuildAutoRegistersProjectThemes(): void
    {
        $tempDir = sys_get_temp_dir() . '/yiipress-build-project-theme-test-' . uniqid();
        $contentDir = $tempDir . '/content';
        $outputDir = $tempDir . '/output';
        $themeDir = $tempDir . '/themes/brand';
        mkdir($contentDir, 0o755, true);
        mkdir($themeDir, 0o755, true);
        $this->tempContentDirs[] = $tempDir;

        file_put_contents($contentDir . '/config.yaml', "title: Themed Site\nbase_url: https://example.com\nlanguages: [en]\ntheme: brand\n");
        file_put_contents($contentDir . '/index.md', "---\ntitle: Home\npermalink: /\n---\n\nProject theme content.\n");
        file_put_contents(
            $themeDir . '/entry.php',
            <<<'PHP'
<?php
declare(strict_types=1);
?>
<html><body class="brand-theme"><?= $content ?></body></html>
PHP,
        );

        $themeRegistry = new ThemeRegistry();
        $themeRegistry->register(new Theme('minimal', dirname(__DIR__, 3) . '/themes/minimal'));
        $templateResolver = new TemplateResolver($themeRegistry);
        $pipeline = new ContentProcessorPipeline(new MarkdownProcessor(new MarkdownRenderer()));
        $command = new BuildCommand(
            rootPath: $tempDir,
            contentPipeline: $pipeline,
            feedPipeline: new ContentProcessorPipeline(new MarkdownProcessor(new MarkdownRenderer())),
            themeRegistry: $themeRegistry,
            templateResolver: $templateResolver,
        );
        $tester = new CommandTester($command);

        $exitCode = $tester->execute([
            '--content-dir' => $contentDir,
            '--output-dir' => $outputDir,
            '--workers' => '1',
            '--no-cache' => true,
        ]);

        assertSame(0, $exitCode, $tester->getDisplay());
        $html = file_get_contents($outputDir . '/index.html');
        assertNotFalse($html);
        assertStringContainsString('class="brand-theme"', $html);
        assertStringContainsString('Project theme content.', $html);
    }

    public function testBuildAppliesProjectProcessors(): void
    {
        $tempDir = sys_get_temp_dir() . '/yiipress-build-project-processor-test-' . uniqid();
        $contentDir = $tempDir . '/content';
        $outputDir = $tempDir . '/output';
        mkdir($contentDir . '/processors', 0o755, true);
        $this->tempContentDirs[] = $tempDir;

        file_put_contents($contentDir . '/config.yaml', "title: Processor Site\nbase_url: https://example.com\nlanguages: [en]\n");
        file_put_contents($contentDir . '/index.md', "---\ntitle: Home\n---\n\nStatus: [badge]\n");
        file_put_contents(
            $contentDir . '/processors/badge.php',
            '<?php return static fn(string $content): string => str_replace("[badge]", "**Stable**", $content) . "\n\nProcessor marker.";',
        );

        $themeRegistry = new ThemeRegistry();
        $themeRegistry->register(new Theme('minimal', dirname(__DIR__, 3) . '/themes/minimal'));
        $templateResolver = new TemplateResolver($themeRegistry);
        $command = new BuildCommand(
            rootPath: $tempDir,
            contentPipeline: new ContentProcessorPipeline(new MarkdownProcessor(new MarkdownRenderer())),
            feedPipeline: new ContentProcessorPipeline(new MarkdownProcessor(new MarkdownRenderer())),
            themeRegistry: $themeRegistry,
            templateResolver: $templateResolver,
        );
        $tester = new CommandTester($command);

        $exitCode = $tester->execute([
            '--content-dir' => $contentDir,
            '--output-dir' => $outputDir,
            '--workers' => '1',
            '--no-cache' => true,
        ]);

        assertSame(0, $exitCode, $tester->getDisplay());

        $exitCode = $tester->execute([
            '--content-dir' => $contentDir,
            '--output-dir' => $outputDir,
            '--workers' => '1',
            '--no-cache' => true,
        ]);

        assertSame(0, $exitCode, $tester->getDisplay());
        $html = file_get_contents($outputDir . '/index/index.html');
        assertNotFalse($html);
        assertStringContainsString('<p>Status: <strong>Stable</strong></p>', $html);
        assertSame(1, substr_count($html, '<p>Processor marker.</p>'));
    }

    public function testBuildReportsInvalidSiteConfigWithoutTrace(): void
    {
        $tempDir = sys_get_temp_dir() . '/yiipress-build-invalid-config-test-' . uniqid();
        $contentDir = $tempDir . '/content';
        $outputDir = $tempDir . '/output';
        mkdir($contentDir, 0o755, true);
        mkdir($outputDir, 0o755, true);
        $this->tempContentDirs[] = $tempDir;

        file_put_contents($contentDir . '/config.yaml', "title: Broken Site\n");
        file_put_contents($contentDir . '/index.md', "---\ntitle: Home\n---\n\nHello.\n");
        file_put_contents($outputDir . '/existing.html', 'existing output');

        $yii = dirname(__DIR__, 3) . '/yii';
        exec(
            $yii . ' build'
            . ' --content-dir=' . escapeshellarg($contentDir)
            . ' --output-dir=' . escapeshellarg($outputDir)
            . ' --no-cache'
            . ' 2>&1',
            $output,
            $exitCode,
        );

        $outputText = implode("\n", $output);

        assertSame(ExitCode::DATAERR, $exitCode, $outputText);
        assertStringContainsString('Invalid content configuration', $outputText);
        assertStringContainsString('Problem: The "languages" option in site configuration must be a non-empty list of language codes.', $outputText);
        assertStringContainsString('languages: [en]', $outputText);
        assertStringContainsString('If you currently have i18n.languages, move it to the top-level languages option.', $outputText);
        assertStringNotContainsString('Stack trace:', $outputText);
        assertStringNotContainsString('RuntimeException:', $outputText);
        assertStringNotContainsString('#0 ', $outputText);
        assertFileExists($outputDir . '/existing.html');
    }

    public function testNoCacheBuildRefusesToClearUnmarkedNonEmptyOutputDirectory(): void
    {
        $tempDir = sys_get_temp_dir() . '/yiipress-build-output-safety-test-' . uniqid();
        $contentDir = $tempDir . '/content';
        $outputDir = $tempDir . '/public_html';
        mkdir($contentDir, 0o755, true);
        mkdir($outputDir, 0o755, true);
        $this->tempContentDirs[] = $tempDir;

        file_put_contents($contentDir . '/config.yaml', "title: Safe Site\nlanguages: [en]\n");
        file_put_contents($contentDir . '/index.md', "---\ntitle: Home\n---\n\nHello.\n");
        file_put_contents($outputDir . '/do-not-delete.html', 'important');

        $yii = dirname(__DIR__, 3) . '/yii';
        exec(
            $yii . ' build'
            . ' --content-dir=' . escapeshellarg($contentDir)
            . ' --output-dir=' . escapeshellarg($outputDir)
            . ' --no-cache'
            . ' 2>&1',
            $output,
            $exitCode,
        );

        $outputText = implode("\n", $output);

        assertSame(ExitCode::DATAERR, $exitCode, $outputText);
        assertStringContainsString('Refusing to replace output directory', $outputText);
        assertFileExists($outputDir . '/do-not-delete.html');
    }

    public function testBuildFailsForDuplicatePermalinks(): void
    {
        $tempDir = sys_get_temp_dir() . '/yiipress-build-duplicate-permalink-test-' . uniqid();
        $contentDir = $tempDir . '/content';
        $outputDir = $tempDir . '/output';
        mkdir($contentDir . '/blog', 0o755, true);
        $this->tempContentDirs[] = $tempDir;

        file_put_contents($contentDir . '/config.yaml', "title: Duplicate Site\nlanguages: [en]\n");
        file_put_contents($contentDir . '/blog/_collection.yaml', "title: Blog\npermalink: /blog/:slug/\n");
        file_put_contents($contentDir . '/blog/first.md', "---\ntitle: First\npermalink: /same/\n---\n\nFirst.\n");
        file_put_contents($contentDir . '/blog/second.md', "---\ntitle: Second\npermalink: /same/\n---\n\nSecond.\n");

        $yii = dirname(__DIR__, 3) . '/yii';
        exec(
            $yii . ' build'
            . ' --content-dir=' . escapeshellarg($contentDir)
            . ' --output-dir=' . escapeshellarg($outputDir)
            . ' --no-cache'
            . ' 2>&1',
            $output,
            $exitCode,
        );

        $outputText = implode("\n", $output);

        assertSame(ExitCode::DATAERR, $exitCode, $outputText);
        assertStringContainsString('Duplicate permalink "/same/"', $outputText);
        assertFalse(is_file($outputDir . '/same/index.html'));
    }

    public function testBuildFailsForUnsafePermalinkPathSegments(): void
    {
        $tempDir = sys_get_temp_dir() . '/yiipress-build-unsafe-permalink-test-' . uniqid();
        $contentDir = $tempDir . '/content';
        $outputDir = $tempDir . '/output';
        mkdir($contentDir . '/blog', 0o755, true);
        $this->tempContentDirs[] = $tempDir;

        file_put_contents($contentDir . '/config.yaml', "title: Unsafe Site\nlanguages: [en]\n");
        file_put_contents($contentDir . '/blog/_collection.yaml', "title: Blog\npermalink: /blog/:slug/\n");
        file_put_contents($contentDir . '/blog/post.md', "---\ntitle: Escape\npermalink: /../../outside/\n---\n\nEscape.\n");

        $yii = dirname(__DIR__, 3) . '/yii';
        exec(
            $yii . ' build'
            . ' --content-dir=' . escapeshellarg($contentDir)
            . ' --output-dir=' . escapeshellarg($outputDir)
            . ' --no-cache'
            . ' 2>&1',
            $output,
            $exitCode,
        );

        $outputText = implode("\n", $output);

        assertSame(ExitCode::DATAERR, $exitCode, $outputText);
        assertStringContainsString('Invalid permalink "/../../outside/"', $outputText);
        assertFalse(is_file($tempDir . '/outside/index.html'));
    }

    public function testBuildFailsOnDuplicateEntryPermalinksWithWorkers(): void
    {
        $tempDir = sys_get_temp_dir() . '/yiipress-build-duplicate-permalink-test-' . uniqid();
        $contentDir = $tempDir . '/content';
        $outputDir = $tempDir . '/output';
        mkdir($contentDir . '/blog', 0o755, true);
        $this->tempContentDirs[] = $tempDir;

        file_put_contents($contentDir . '/config.yaml', "title: Duplicate Site\nlanguages: [en]\n");
        file_put_contents($contentDir . '/blog/_collection.yaml', "title: Blog\npermalink: /blog/:slug/\n");
        file_put_contents($contentDir . '/blog/first.md', "---\ntitle: First\npermalink: /blog/same/\n---\n\nFirst.\n");
        file_put_contents($contentDir . '/blog/second.md', "---\ntitle: Second\npermalink: /blog/same/\n---\n\nSecond.\n");

        $yii = dirname(__DIR__, 3) . '/yii';
        exec(
            $yii . ' build'
            . ' --content-dir=' . escapeshellarg($contentDir)
            . ' --output-dir=' . escapeshellarg($outputDir)
            . ' --workers=2'
            . ' --no-cache'
            . ' 2>&1',
            $output,
            $exitCode,
        );
        $outputText = implode("\n", $output);

        assertSame(ExitCode::DATAERR, $exitCode, $outputText);
        assertStringContainsString('Duplicate permalink "/blog/same/"', $outputText);
        assertFalse(is_file($outputDir . '/blog/same/index.html'));
    }

    public function testBuildKeepsSoftBreaksByDefault(): void
    {
        $contentDir = $this->createMinimalContent([
            'index.md' => "---\ntitle: Home\n---\n\nfirst\nsecond\n",
        ]);

        $this->runBuild($contentDir, '--workers=1 --no-cache');

        $html = file_get_contents($this->outputDir . '/index/index.html');
        assertNotFalse($html);
        assertMatchesRegularExpression('~<p>first\s+second</p>~', $html);
    }

    public function testBuildAppliesMarkdownOptionsFromSiteConfig(): void
    {
        $contentDir = $this->createMinimalContent([
            'index.md' => "---\ntitle: Home\n---\n\nfirst\nsecond\n",
        ]);
        file_put_contents(
            $contentDir . '/config.yaml',
            "markdown:\n  hard_soft_breaks: true\n",
            FILE_APPEND,
        );

        $this->runBuild($contentDir, '--workers=1 --no-cache');

        $html = file_get_contents($this->outputDir . '/index/index.html');
        assertNotFalse($html);
        assertMatchesRegularExpression('~<p>first<br\s*/?>\s*second</p>~', $html);
    }

    public function testBuildRebasesRootRelativeMarkdownLinksForBaseUrlWithPath(): void
    {
        $contentDir = $this->createMinimalContent([
            'index.md' => "---\ntitle: Home\n---\n\nSee [withdrawn](/withdrawn/) and ![logo](/assets/logo.svg).\n",
            'withdrawn.md' => "---\ntitle: Withdrawn\n---\n\nGone.\n",
            'assets/logo.svg' => '<svg xmlns="http://www.w3.org/2000/svg"></svg>',
            'blog/_collection.yaml' => "title: Blog\npermalink: /blog/:slug/\nfeed: true\n",
            'blog/2024-01-01-post.md' => "---\ntitle: Post\n---\n\nSee [withdrawn](/withdrawn/).\n",
        ]);
        file_put_contents(
            $contentDir . '/config.yaml',
            "title: Test Site\nbase_url: https://example.github.io/site/\nlanguages: [en]\nassets:\n  fingerprint: false\n",
        );

        $this->runBuild($contentDir, '--workers=1 --no-cache');

        $html = file_get_contents($this->outputDir . '/index/index.html');
        assertNotFalse($html);
        assertStringContainsString('href="../withdrawn/"', $html);
        assertStringContainsString('src="../assets/logo.svg"', $html);
        assertStringNotContainsString('href="/withdrawn/"', $html);

        $post = file_get_contents($this->outputDir . '/blog/post/index.html');
        assertNotFalse($post);
        assertStringContainsString('href="../../withdrawn/"', $post);

        $feed = file_get_contents($this->outputDir . '/blog/feed.xml');
        assertNotFalse($feed);
        assertStringContainsString('href=&quot;https://example.github.io/site/withdrawn/&quot;', $feed);
    }

    public function testBuildRebasesRawHtmlLinksWithWhitespaceAroundEquals(): void
    {
        $contentDir = $this->createMinimalContent([
            'about.md' => "---\ntitle: About\n---\n\n"
                . '<a href = "/withdrawn/">withdrawn</a> <img src = "/assets/logo.svg">',
            'assets/logo.svg' => '<svg xmlns="http://www.w3.org/2000/svg"></svg>',
        ]);
        file_put_contents(
            $contentDir . '/config.yaml',
            "title: Test Site\nbase_url: https://example.github.io/site/\nlanguages: [en]\nassets:\n  fingerprint: false\n",
        );

        $this->runBuild($contentDir, '--workers=1 --no-cache');

        $html = file_get_contents($this->outputDir . '/about/index.html');
        assertNotFalse($html);
        assertStringContainsString('href = "../withdrawn/"', $html);
        assertStringContainsString('src = "../assets/logo.svg"', $html);
    }

    public function testBuildRebasesUnquotedRawHtmlLinks(): void
    {
        $contentDir = $this->createMinimalContent([
            'about.md' => "---\ntitle: About\n---\n\n"
                . '<a title="a > b" href=/withdrawn/>withdrawn</a> <img src = /assets/logo.svg alt=logo>',
            'blog/_collection.yaml' => "title: Blog\npermalink: /blog/:slug/\nfeed: true\n",
            'blog/post.md' => "---\ntitle: Post\ndate: 2024-01-01\n---\n\n"
                . '<a href=/withdrawn/>withdrawn</a> <img src=/assets/logo.svg>',
            'assets/logo.svg' => '<svg xmlns="http://www.w3.org/2000/svg"></svg>',
        ]);
        file_put_contents(
            $contentDir . '/config.yaml',
            "title: Test Site\nbase_url: https://example.github.io/site/\nlanguages: [en]\nassets:\n  fingerprint: false\n",
        );

        $this->runBuild($contentDir, '--workers=1 --no-cache');

        $html = file_get_contents($this->outputDir . '/about/index.html');
        assertNotFalse($html);
        assertStringContainsString('title="a > b"', $html);
        assertStringContainsString('href=../withdrawn/', $html);
        assertStringContainsString('src = ../assets/logo.svg alt=logo', $html);

        $feed = file_get_contents($this->outputDir . '/blog/feed.xml');
        assertNotFalse($feed);
        assertStringContainsString('href=https://example.github.io/site/withdrawn/', $feed);
        assertStringContainsString('src=https://example.github.io/site/assets/logo.svg', $feed);
    }

    public function testBuildFingerprintsRawHtmlImagesWithUnquotedAndSpacedAttributes(): void
    {
        $contentDir = $this->createMinimalContent([
            'about.md' => "---\ntitle: About\n---\n\n"
                . '<img src=/assets/logo.svg alt=unquoted> <img src = "/assets/logo.svg" alt=spaced>',
            'assets/logo.svg' => '<svg xmlns="http://www.w3.org/2000/svg"></svg>',
        ]);
        file_put_contents(
            $contentDir . '/config.yaml',
            "title: Test Site\nbase_url: https://example.github.io/site/\nlanguages: [en]\n",
        );

        $this->runBuild($contentDir, '--workers=1 --no-cache');

        $assets = glob($this->outputDir . '/assets/logo.*.svg');
        assertNotFalse($assets);
        self::assertCount(1, $assets);
        $filename = basename($assets[0]);
        $html = file_get_contents($this->outputDir . '/about/index.html');
        assertNotFalse($html);
        assertStringContainsString('src=../assets/' . $filename . ' alt=unquoted', $html);
        assertStringContainsString('src = "../assets/' . $filename . '" alt=spaced', $html);
        assertFileExists($this->outputDir . '/about/../assets/' . $filename);
    }

    public function testBuildFingerprintsFeedImagesWithDefaultConfiguration(): void
    {
        $contentDir = $this->createMinimalContent([
            'blog/_collection.yaml' => "title: Blog\npermalink: /blog/:slug/\nfeed: true\n",
            'blog/post.md' => "---\ntitle: Post\ndate: 2024-01-01\n---\n\n"
                . "![logo](/assets/logo.svg)\n\n<div><img src=/assets/logo.svg>"
                . ' <img src="/assets/logo.svg?q=1&amp;x=2#part">'
                . ' <img data-case="explicit-port" src="https://example.github.io:443/site/assets/logo.svg">'
                . ' <img src="https://cdn.example.com/assets/logo.svg"></div>',
            'assets/logo.svg' => '<svg xmlns="http://www.w3.org/2000/svg"></svg>',
        ]);
        file_put_contents(
            $contentDir . '/config.yaml',
            "title: Test Site\nbase_url: https://example.github.io/site/\nlanguages: [en]\n",
        );

        $this->runBuild($contentDir, '--workers=1 --no-cache');

        $assets = glob($this->outputDir . '/assets/logo.*.svg');
        assertNotFalse($assets);
        self::assertCount(1, $assets);
        $url = 'https://example.github.io/site/assets/' . basename($assets[0]);
        foreach (['blog/', ''] as $prefix) {
            foreach (['feed.xml', 'rss.xml', 'feed.json'] as $filename) {
                $feed = file_get_contents($this->outputDir . '/' . $prefix . $filename);
                assertNotFalse($feed);
                if ($filename === 'feed.json') {
                    $feed = json_decode($feed, true, 512, JSON_THROW_ON_ERROR)['items'][0]['content_html'];
                }
                assertStringContainsString($url, $feed);
                $query = $filename === 'feed.json' ? '?q=1&amp;x=2#part' : '?q=1&amp;amp;x=2#part';
                assertStringContainsString($url . $query, $feed);
                assertStringNotContainsString('https://example.github.io/site/assets/logo.svg', $feed);
                assertStringNotContainsString('https://example.github.io:443/', $feed);
                $explicitPortImage = '<img data-case="explicit-port" src="' . $url . '">';
                assertStringContainsString(
                    $filename === 'feed.json'
                        ? $explicitPortImage
                        : htmlspecialchars($explicitPortImage, ENT_QUOTES | ENT_XML1),
                    $feed,
                );
                assertStringContainsString('https://cdn.example.com/assets/logo.svg', $feed);
            }
        }
    }

    public function testBuildFingerprintsNormalizedAndEncodedFeedImages(): void
    {
        $contentDir = $this->createMinimalContent([
            'blog/_collection.yaml' => "title: Blog\npermalink: /blog/:slug/\nfeed: true\n",
            'blog/post.md' => "---\ntitle: Post\ndate: 2024-01-01\n---\n\n"
                . '<img data-case="dot" src="https://example.com/site/assets/./my%20logo.svg">'
                . '<img data-case="encoded" src="/assets/my%20logo.svg">',
            'assets/my logo.svg' => '<svg xmlns="http://www.w3.org/2000/svg"></svg>',
        ]);
        file_put_contents(
            $contentDir . '/config.yaml',
            "title: Test Site\nbase_url: https://example.com/site/\nlanguages: [en]\n",
        );

        $this->runBuild($contentDir, '--workers=1 --no-cache');

        $assets = glob($this->outputDir . '/assets/my logo.*.svg');
        assertNotFalse($assets);
        self::assertCount(1, $assets);
        $filename = rawurlencode(basename($assets[0]));
        foreach (['blog/', ''] as $prefix) {
            foreach (['feed.xml', 'rss.xml', 'feed.json'] as $feedName) {
                $feed = file_get_contents($this->outputDir . '/' . $prefix . $feedName);
                assertNotFalse($feed);
                if ($feedName === 'feed.json') {
                    $feed = json_decode($feed, true, 512, JSON_THROW_ON_ERROR)['items'][0]['content_html'];
                }
                foreach (['dot', 'encoded'] as $case) {
                    $image = '<img data-case="' . $case . '" src="https://example.com/site/assets/' . $filename . '">';
                    assertStringContainsString(
                        $feedName === 'feed.json' ? $image : htmlspecialchars($image, ENT_QUOTES | ENT_XML1),
                        $feed,
                    );
                }
            }
        }
        $page = file_get_contents($this->outputDir . '/blog/post/index.html');
        assertNotFalse($page);
        assertStringContainsString('<img data-case="encoded" src="../../assets/' . $filename . '">', $page);
    }

    public function testFeedWorkerFingerprintsImages(): void
    {
        $contentDir = $this->createMinimalContent([
            'blog/post.md' => "---\ntitle: Post\ndate: 2024-01-01\n---\n\n![logo](/assets/logo.svg)",
            'assets/logo.svg' => '<svg xmlns="http://www.w3.org/2000/svg"></svg>',
        ]);
        file_put_contents(
            $contentDir . '/config.yaml',
            "title: Test Site\nbase_url: https://example.com/site/\nlanguages: [en]\n",
        );
        $manifest = new AssetFingerprintManifest();
        $assetPath = $manifest->register('assets/logo.svg', $contentDir . '/assets/logo.svg');
        $config = new SiteConfigParser()->parse($contentDir . '/config.yaml');
        $entry = new EntryParser(new FrontMatterParser(), new FilenameParser())
            ->parse($contentDir . '/blog/post.md', 'blog');
        $collection = new Collection('blog', 'Blog', '', '/blog/:slug/', 'date', 'desc', 10, true, true);
        $job = new FeedWorkerJob(
            [['collectionName' => 'blog', 'collection' => $collection, 'entries' => [$entry]]],
            $config,
            $this->outputDir,
            $contentDir,
            [],
            false,
            $manifest,
        );
        file_put_contents($contentDir . '/feed-job', serialize($job));

        exec(
            escapeshellarg(dirname(__DIR__, 3) . '/yii') . ' worker '
                . escapeshellarg($contentDir . '/feed-job') . ' ' . escapeshellarg($contentDir . '/feed-result')
                . ' 2>&1',
            $output,
            $exitCode,
        );

        assertSame(0, $exitCode, implode("\n", $output));
        assertSame('1', file_get_contents($contentDir . '/feed-result'));
        foreach (['feed.xml', 'rss.xml', 'feed.json'] as $filename) {
            $feed = file_get_contents($this->outputDir . '/blog/' . $filename);
            assertNotFalse($feed);
            if ($filename === 'feed.json') {
                $feed = json_decode($feed, true, 512, JSON_THROW_ON_ERROR)['items'][0]['content_html'];
            }
            assertStringContainsString('https://example.com/site/' . $assetPath, $feed);
            assertStringNotContainsString('/assets/logo.svg', $feed);
        }
    }

    public function testParallelBuildFingerprintsFeedImages(): void
    {
        $files = [
            'assets/logo.svg' => '<svg xmlns="http://www.w3.org/2000/svg"></svg>',
        ];
        foreach (['blog', 'news'] as $collection) {
            $files[$collection . '/_collection.yaml'] = "title: $collection\npermalink: /$collection/:slug/\n"
                . "feed: true\nfeed_limit: 0\n";
            for ($i = 0; $i < 500; $i++) {
                $files[$collection . '/post-' . $i . '.md'] = "---\ntitle: Post $i\ndate: 2024-01-01\n---\n\n"
                    . '![logo](/assets/logo.svg)';
            }
        }
        $contentDir = $this->createMinimalContent($files);
        file_put_contents(
            $contentDir . '/config.yaml',
            "title: Test Site\nbase_url: https://example.com/site/\nlanguages: [en]\n",
        );

        $result = $this->runBuildResult($contentDir, '--workers=2 --no-cache');

        assertSame(0, $result['exitCode'], $result['output']);
        assertStringContainsString('2 workers', $result['output']);
        $assets = glob($this->outputDir . '/assets/logo.*.svg');
        assertNotFalse($assets);
        self::assertCount(1, $assets);
        foreach (['blog', 'news'] as $collection) {
            foreach (['feed.xml', 'rss.xml', 'feed.json'] as $filename) {
                $feed = file_get_contents($this->outputDir . '/' . $collection . '/' . $filename);
                assertNotFalse($feed);
                if ($filename === 'feed.json') {
                    $document = json_decode($feed, true, 512, JSON_THROW_ON_ERROR);
                    self::assertCount(500, $document['items']);
                    $feed = $document['items'][0]['content_html'];
                }
                assertStringContainsString('https://example.com/site/assets/' . basename($assets[0]), $feed);
                assertStringNotContainsString('https://example.com/site/assets/logo.svg', $feed);
            }
        }
    }

    public function testBuildUpdatesCachedFeedImagesAfterAssetChanges(): void
    {
        $contentDir = $this->createMinimalContent([
            'blog/_collection.yaml' => "title: Blog\npermalink: /blog/:slug/\nfeed: true\n",
            'blog/post.md' => "---\ntitle: Post\ndate: 2024-01-01\n---\n\n![logo](/assets/logo.svg)",
            'assets/logo.svg' => '<svg xmlns="http://www.w3.org/2000/svg"></svg>',
        ]);
        file_put_contents(
            $contentDir . '/config.yaml',
            "title: Test Site\nbase_url: https://example.com/site/\nlanguages: [en]\n",
        );
        $this->runBuild($contentDir, '--workers=1');
        $oldAssets = glob($this->outputDir . '/assets/logo.*.svg');
        assertNotFalse($oldAssets);
        self::assertCount(1, $oldAssets);
        $unchanged = $this->runBuildResult($contentDir, '--workers=1');
        assertSame(0, $unchanged['exitCode'], $unchanged['output']);
        assertStringContainsString('No changes detected, nothing to build.', $unchanged['output']);
        file_put_contents($contentDir . '/assets/logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"><title>New</title></svg>');

        $this->runBuild($contentDir, '--workers=1');

        $assets = glob($this->outputDir . '/assets/logo.*.svg');
        assertNotFalse($assets);
        self::assertCount(1, $assets);
        self::assertNotSame(basename($oldAssets[0]), basename($assets[0]));
        foreach (['blog/', ''] as $prefix) {
            foreach (['feed.xml', 'rss.xml', 'feed.json'] as $filename) {
                $feed = file_get_contents($this->outputDir . '/' . $prefix . $filename);
                assertNotFalse($feed);
                if ($filename === 'feed.json') {
                    $feed = json_decode($feed, true, 512, JSON_THROW_ON_ERROR)['items'][0]['content_html'];
                }
                assertStringContainsString('https://example.com/site/assets/' . basename($assets[0]), $feed);
                assertStringNotContainsString(basename($oldAssets[0]), $feed);
            }
        }
    }

    public function testBuildOutputContainsRenderedHtml(): void
    {
        $yii = dirname(__DIR__, 3) . '/yii';
        $contentDir = dirname(__DIR__, 2) . '/Support/Data/content';

        exec(
            $yii . ' build'
            . ' --content-dir=' . escapeshellarg($contentDir)
            . ' --output-dir=' . escapeshellarg($this->outputDir)
            . ' 2>&1',
            $output,
            $exitCode,
        );

        assertSame(0, $exitCode);

        $entryFile = $this->outputDir . '/blog/test-post/index.html';
        assertFileExists($entryFile);

        $html = file_get_contents($entryFile);
        assertStringContainsString('<!DOCTYPE html>', $html);
        assertStringContainsString('<title>Test Post', $html);
        assertStringContainsString('<p>This is the body of the test post.</p>', $html);
        assertStringContainsString('<p>It has multiple paragraphs.</p>', $html);
    }

    public function testBuildWithParallelWorkers(): void
    {
        $yii = dirname(__DIR__, 3) . '/yii';
        $contentDir = dirname(__DIR__, 2) . '/Support/Data/content';

        exec(
            $yii . ' build'
            . ' --content-dir=' . escapeshellarg($contentDir)
            . ' --output-dir=' . escapeshellarg($this->outputDir)
            . ' --workers=2'
            . ' 2>&1',
            $output,
            $exitCode,
        );

        $outputText = implode("\n", $output);

        assertSame(0, $exitCode, "Parallel build failed: $outputText");
        assertMatchesRegularExpression('/Build complete in \d+(?:\.\d+)?(?:ms|s)\. Peak memory: \d+(?:\.\d+)? MiB\./', $outputText);
        assertStringContainsString('2 workers', $outputText);

        $entryFile = $this->outputDir . '/blog/test-post/index.html';
        assertFileExists($entryFile);

        $html = file_get_contents($entryFile);
        assertStringContainsString('<!DOCTYPE html>', $html);
        assertStringContainsString('<p>This is the body of the test post.</p>', $html);
    }

    public function testBuildWithAutoWorkers(): void
    {
        $yii = dirname(__DIR__, 3) . '/yii';
        $contentDir = dirname(__DIR__, 2) . '/Support/Data/content';

        exec(
            $yii . ' build'
            . ' --content-dir=' . escapeshellarg($contentDir)
            . ' --output-dir=' . escapeshellarg($this->outputDir)
            . ' --workers=auto'
            . ' 2>&1',
            $output,
            $exitCode,
        );

        $outputText = implode("\n", $output);

        assertSame(0, $exitCode, "Auto worker build failed: $outputText");
        assertMatchesRegularExpression('/Build complete in \d+(?:\.\d+)?(?:ms|s)\. Peak memory: \d+(?:\.\d+)? MiB\./', $outputText);
        assertStringContainsString('Entries written:', $outputText);
        assertMatchesRegularExpression('/Entries written: .* using \d+ workers? \(auto\)/', $outputText);
        assertFileExists($this->outputDir . '/blog/test-post/index.html');
    }

    public function testBuildNoWriteRendersWithoutCreatingOutputDirectory(): void
    {
        $yii = dirname(__DIR__, 3) . '/yii';
        $contentDir = dirname(__DIR__, 2) . '/Support/Data/content';

        exec(
            $yii . ' build'
            . ' --content-dir=' . escapeshellarg($contentDir)
            . ' --output-dir=' . escapeshellarg($this->outputDir)
            . ' --workers=1'
            . ' --no-cache'
            . ' --no-write'
            . ' 2>&1',
            $output,
            $exitCode,
        );

        $outputText = implode("\n", $output);

        assertSame(0, $exitCode, "No-write build failed: $outputText");
        assertStringContainsString('Rendering without writing output', $outputText);
        assertStringContainsString('Entries rendered:', $outputText);
        assertStringContainsString('Feeds generated:', $outputText);
        assertStringContainsString('Sitemap generated.', $outputText);
        assertFalse(is_dir($this->outputDir), 'No-write build must not create the output directory.');
    }

    public function testBuildProfilePrintsPhaseTimings(): void
    {
        $yii = dirname(__DIR__, 3) . '/yii';
        $contentDir = dirname(__DIR__, 2) . '/Support/Data/content';

        exec(
            $yii . ' build'
            . ' --content-dir=' . escapeshellarg($contentDir)
            . ' --output-dir=' . escapeshellarg($this->outputDir)
            . ' --workers=1'
            . ' --no-cache'
            . ' --profile'
            . ' 2>&1',
            $output,
            $exitCode,
        );

        $outputText = implode("\n", $output);

        assertSame(0, $exitCode, "Profiled build failed: $outputText");
        assertStringContainsString('Build profile:', $outputText);
        assertMatchesRegularExpression('/prepare: .*\\(\\d+(?:\\.\\d+)?%\\)/', $outputText);
        assertMatchesRegularExpression('/parse content: .*\\(\\d+(?:\\.\\d+)?%\\)/', $outputText);
        assertMatchesRegularExpression('/write entries: .*\\(\\d+(?:\\.\\d+)?%\\)/', $outputText);
        assertMatchesRegularExpression('/Build complete in \\d+(?:\\.\\d+)?(?:ms|s)\\. Peak memory: \\d+(?:\\.\\d+)? MiB\\./', $outputText);
    }

    public function testBuildGeneratesFeedsForCollectionsWithFeedEnabled(): void
    {
        $yii = dirname(__DIR__, 3) . '/yii';
        $contentDir = dirname(__DIR__, 2) . '/Support/Data/content';

        exec(
            $yii . ' build'
            . ' --content-dir=' . escapeshellarg($contentDir)
            . ' --output-dir=' . escapeshellarg($this->outputDir)
            . ' 2>&1',
            $output,
            $exitCode,
        );

        $outputText = implode("\n", $output);

        assertSame(0, $exitCode, "Build failed: $outputText");
        assertStringContainsString('Feeds generated:', $outputText);

        $atomFile = $this->outputDir . '/blog/feed.xml';
        assertFileExists($atomFile);
        $atom = file_get_contents($atomFile);
        assertStringContainsString('<feed xmlns="http://www.w3.org/2005/Atom">', $atom);
        assertStringContainsString('<title>Blog</title>', $atom);
        assertStringContainsString('<title>Test Post</title>', $atom);
        assertStringContainsString('<content type="html">', $atom);

        $rssFile = $this->outputDir . '/blog/rss.xml';
        assertFileExists($rssFile);
        $rss = file_get_contents($rssFile);
        assertStringContainsString('<rss version="2.0"', $rss);
        assertStringContainsString('<title>Test Post</title>', $rss);
        assertStringContainsString('<content:encoded>', $rss);

        $jsonFile = $this->outputDir . '/blog/feed.json';
        assertFileExists($jsonFile);
        $json = (string) file_get_contents($jsonFile);
        $feed = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        assertSame('https://jsonfeed.org/version/1.1', $feed['version']);
        assertStringContainsString('"title":"Test Post"', $json);
        assertStringContainsString('This is the body of the test post.', $json);

        $siteAtomFile = $this->outputDir . '/feed.xml';
        assertFileExists($siteAtomFile);
        $siteAtom = file_get_contents($siteAtomFile);
        assertStringContainsString('<title>Test Site</title>', $siteAtom);
        assertStringContainsString('<link href="https://test.example.com/feed.xml" rel="self" type="application/atom+xml"/>', $siteAtom);
        assertStringContainsString('<title>Test Post</title>', $siteAtom);

        $siteRssFile = $this->outputDir . '/rss.xml';
        assertFileExists($siteRssFile);
        $siteRss = file_get_contents($siteRssFile);
        assertStringContainsString('<title>Test Site</title>', $siteRss);
        assertStringContainsString('<atom:link href="https://test.example.com/rss.xml" rel="self" type="application/rss+xml"/>', $siteRss);
        assertStringContainsString('<title>Test Post</title>', $siteRss);

        $siteJsonFile = $this->outputDir . '/feed.json';
        assertFileExists($siteJsonFile);
        $siteJson = (string) file_get_contents($siteJsonFile);
        $siteFeed = json_decode($siteJson, true, 512, JSON_THROW_ON_ERROR);
        assertSame('Test Site', $siteFeed['title']);
        assertSame('https://test.example.com/feed.json', $siteFeed['feed_url']);
        assertStringContainsString('"title":"Test Post"', $siteJson);
    }

    public function testFeedEntriesAreSortedChronologically(): void
    {
        $yii = dirname(__DIR__, 3) . '/yii';
        $contentDir = dirname(__DIR__, 2) . '/Support/Data/content';

        exec(
            $yii . ' build'
            . ' --content-dir=' . escapeshellarg($contentDir)
            . ' --output-dir=' . escapeshellarg($this->outputDir)
            . ' 2>&1',
            $output,
            $exitCode,
        );

        assertSame(0, $exitCode);

        $atom = file_get_contents($this->outputDir . '/blog/feed.xml');
        $secondPostPos = strpos($atom, '<title>Second Post</title>');
        $testPostPos = strpos($atom, '<title>Test Post</title>');

        assertNotFalse($secondPostPos);
        assertNotFalse($testPostPos);
        assertLessThan($testPostPos, $secondPostPos, 'Second Post (2024-05-20) should appear before Test Post (2024-03-15) in desc order');
    }

    public function testBuildGeneratesSitemap(): void
    {
        $yii = dirname(__DIR__, 3) . '/yii';
        $contentDir = dirname(__DIR__, 2) . '/Support/Data/content';

        exec(
            $yii . ' build'
            . ' --content-dir=' . escapeshellarg($contentDir)
            . ' --output-dir=' . escapeshellarg($this->outputDir)
            . ' 2>&1',
            $output,
            $exitCode,
        );

        $outputText = implode("\n", $output);

        assertSame(0, $exitCode, "Build failed: $outputText");
        assertStringContainsString('Sitemap generated.', $outputText);

        $sitemapFile = $this->outputDir . '/sitemap.xml';
        assertFileExists($sitemapFile);

        $xml = file_get_contents($sitemapFile);
        assertStringContainsString('https://test.example.com/', $xml);
        assertStringContainsString('https://test.example.com/blog/test-post/', $xml);
    }

    public function testBuildSkipsFeedForCollectionsWithFeedDisabled(): void
    {
        $yii = dirname(__DIR__, 3) . '/yii';
        $contentDir = dirname(__DIR__, 2) . '/Support/Data/content';

        exec(
            $yii . ' build'
            . ' --content-dir=' . escapeshellarg($contentDir)
            . ' --output-dir=' . escapeshellarg($this->outputDir)
            . ' 2>&1',
            $output,
            $exitCode,
        );

        assertSame(0, $exitCode);

        $pageFeed = $this->outputDir . '/page/feed.xml';
        assertFalse(is_file($pageFeed), 'Feed should not be generated for collections with feed: false');
    }

    public function testBuildExcludesDraftEntriesByDefault(): void
    {
        $yii = dirname(__DIR__, 3) . '/yii';
        $contentDir = dirname(__DIR__, 2) . '/Support/Data/content';

        exec(
            $yii . ' build'
            . ' --content-dir=' . escapeshellarg($contentDir)
            . ' --output-dir=' . escapeshellarg($this->outputDir)
            . ' 2>&1',
            $output,
            $exitCode,
        );

        assertSame(0, $exitCode);

        $draftFile = $this->outputDir . '/blog/custom-slug/index.html';
        assertFalse(is_file($draftFile), 'Draft entry should not be built by default');

        $publishedFile = $this->outputDir . '/blog/test-post/index.html';
        assertFileExists($publishedFile);

        $sitemap = file_get_contents($this->outputDir . '/sitemap.xml');
        assertStringNotContainsString('custom-slug', $sitemap);

        $atom = file_get_contents($this->outputDir . '/blog/feed.xml');
        assertStringNotContainsString('No Date Post', $atom);
    }

    public function testBuildIncludesDraftsWithFlag(): void
    {
        $yii = dirname(__DIR__, 3) . '/yii';
        $contentDir = dirname(__DIR__, 2) . '/Support/Data/content';

        exec(
            $yii . ' build'
            . ' --content-dir=' . escapeshellarg($contentDir)
            . ' --output-dir=' . escapeshellarg($this->outputDir)
            . ' --drafts'
            . ' 2>&1',
            $output,
            $exitCode,
        );

        assertSame(0, $exitCode);

        // Draft entry with redirect_to generates a redirect page, not a normal entry
        $draftFile = $this->outputDir . '/blog/custom-slug/index.html';
        assertFileExists($draftFile);
        $html = file_get_contents($draftFile);
        assertStringContainsString('http-equiv="refresh"', $html);

        // Redirect entries are excluded from sitemap and feeds
        $sitemap = file_get_contents($this->outputDir . '/sitemap.xml');
        assertStringNotContainsString('custom-slug', $sitemap);

        $atom = file_get_contents($this->outputDir . '/blog/feed.xml');
        assertStringNotContainsString('No Date Post', $atom);
    }

    public function testBuildGeneratesRedirectsForEntryAliases(): void
    {
        $tempDir = sys_get_temp_dir() . '/yiipress-build-alias-test-' . uniqid();
        $contentDir = $tempDir . '/content';
        $outputDir = $tempDir . '/output';
        mkdir($contentDir . '/blog', 0o755, true);
        $this->tempContentDirs[] = $tempDir;

        file_put_contents($contentDir . '/config.yaml', "title: Alias Site\nbase_url: https://example.com\nlanguages: [en]\n");
        file_put_contents($contentDir . '/blog/_collection.yaml', "title: Blog\npermalink: /blog/:slug/\n");
        file_put_contents($contentDir . '/blog/post.md', "---\ntitle: Post\naliases:\n  - /old-post/\n  - legacy/post\n---\n\nBody.\n");

        $yii = dirname(__DIR__, 3) . '/yii';
        exec(
            $yii . ' build'
            . ' --content-dir=' . escapeshellarg($contentDir)
            . ' --output-dir=' . escapeshellarg($outputDir)
            . ' --no-cache'
            . ' 2>&1',
            $output,
            $exitCode,
        );

        assertSame(0, $exitCode, implode("\n", $output));

        $oldPost = file_get_contents($outputDir . '/old-post/index.html');
        assertNotFalse($oldPost);
        assertStringContainsString('http-equiv="refresh"', $oldPost);
        assertStringContainsString('href="/blog/post/"', $oldPost);

        $legacy = file_get_contents($outputDir . '/legacy/post/index.html');
        assertNotFalse($legacy);
        assertStringContainsString('href="/blog/post/"', $legacy);

        $sitemap = file_get_contents($outputDir . '/sitemap.xml');
        assertNotFalse($sitemap);
        assertStringContainsString('/blog/post/', $sitemap);
        assertStringNotContainsString('/old-post/', $sitemap);
        assertStringNotContainsString('/legacy/post/', $sitemap);
    }

    public function testBuildGeneratesAliasRedirectsForRedirectEntries(): void
    {
        $tempDir = sys_get_temp_dir() . '/yiipress-build-redirect-alias-test-' . uniqid();
        $contentDir = $tempDir . '/content';
        $outputDir = $tempDir . '/output';
        mkdir($contentDir . '/blog', 0o755, true);
        $this->tempContentDirs[] = $tempDir;

        file_put_contents($contentDir . '/config.yaml', "title: Alias Redirect Site\nbase_url: https://example.com\nlanguages: [en]\n");
        file_put_contents($contentDir . '/blog/_collection.yaml', "title: Blog\npermalink: /blog/:slug/\n");
        file_put_contents($contentDir . '/blog/post.md', "---\ntitle: Post\nredirect_to: /new-post/\naliases:\n  - /old-post/\n---\n");

        $yii = dirname(__DIR__, 3) . '/yii';
        exec(
            $yii . ' build'
            . ' --content-dir=' . escapeshellarg($contentDir)
            . ' --output-dir=' . escapeshellarg($outputDir)
            . ' --no-cache'
            . ' 2>&1',
            $output,
            $exitCode,
        );

        assertSame(0, $exitCode, implode("\n", $output));

        $redirect = file_get_contents($outputDir . '/blog/post/index.html');
        assertNotFalse($redirect);
        assertStringContainsString('href="/new-post/"', $redirect);

        $alias = file_get_contents($outputDir . '/old-post/index.html');
        assertNotFalse($alias);
        assertStringContainsString('http-equiv="refresh"', $alias);
        assertStringContainsString('href="/new-post/"', $alias);
        assertStringNotContainsString('href="/blog/post/"', $alias);
    }

    public function testBuildExcludesFutureDatedEntriesByDefault(): void
    {
        $yii = dirname(__DIR__, 3) . '/yii';
        $contentDir = dirname(__DIR__, 2) . '/Support/Data/content';

        exec(
            $yii . ' build'
            . ' --content-dir=' . escapeshellarg($contentDir)
            . ' --output-dir=' . escapeshellarg($this->outputDir)
            . ' 2>&1',
            $output,
            $exitCode,
        );

        assertSame(0, $exitCode);

        $futureFile = $this->outputDir . '/blog/future-post/index.html';
        assertFalse(is_file($futureFile), 'Future-dated entry should not be built by default');

        $sitemap = file_get_contents($this->outputDir . '/sitemap.xml');
        assertStringNotContainsString('future-post', $sitemap);

        $atom = file_get_contents($this->outputDir . '/blog/feed.xml');
        assertStringNotContainsString('Future Post', $atom);
    }

    public function testBuildIncludesFutureEntriesWithFlag(): void
    {
        $yii = dirname(__DIR__, 3) . '/yii';
        $contentDir = dirname(__DIR__, 2) . '/Support/Data/content';

        exec(
            $yii . ' build'
            . ' --content-dir=' . escapeshellarg($contentDir)
            . ' --output-dir=' . escapeshellarg($this->outputDir)
            . ' --future'
            . ' 2>&1',
            $output,
            $exitCode,
        );

        assertSame(0, $exitCode);

        $futureFile = $this->outputDir . '/blog/future-post/index.html';
        assertFileExists($futureFile);

        $sitemap = file_get_contents($this->outputDir . '/sitemap.xml');
        assertStringContainsString('future-post', $sitemap);

        $atom = file_get_contents($this->outputDir . '/blog/feed.xml');
        assertStringContainsString('Future Post', $atom);
    }

    public function testBuildGeneratesPaginatedListingPages(): void
    {
        $yii = dirname(__DIR__, 3) . '/yii';
        $contentDir = dirname(__DIR__, 2) . '/Support/Data/content';

        exec(
            $yii . ' build'
            . ' --content-dir=' . escapeshellarg($contentDir)
            . ' --output-dir=' . escapeshellarg($this->outputDir)
            . ' 2>&1',
            $output,
            $exitCode,
        );

        $outputText = implode("\n", $output);

        assertSame(0, $exitCode, "Build failed: $outputText");
        assertStringContainsString('Listing pages:', $outputText);

        $listingFile = $this->outputDir . '/blog/index.html';
        assertFileExists($listingFile);

        $html = file_get_contents($listingFile);
        assertStringContainsString('Blog', $html);
        assertStringContainsString('Test Post', $html);
        assertStringContainsString('Second Post', $html);
    }

    public function testBuildGeneratesTaxonomyPages(): void
    {
        $yii = dirname(__DIR__, 3) . '/yii';
        $contentDir = dirname(__DIR__, 2) . '/Support/Data/content';

        exec(
            $yii . ' build'
            . ' --content-dir=' . escapeshellarg($contentDir)
            . ' --output-dir=' . escapeshellarg($this->outputDir)
            . ' 2>&1',
            $output,
            $exitCode,
        );

        $outputText = implode("\n", $output);

        assertSame(0, $exitCode, "Build failed: $outputText");
        assertStringContainsString('Taxonomy pages:', $outputText);

        $tagsIndex = $this->outputDir . '/tags/index.html';
        assertFileExists($tagsIndex);
        $tagsHtml = file_get_contents($tagsIndex);
        assertStringContainsString('Tags', $tagsHtml);
        assertStringContainsString('php', $tagsHtml);

        $phpTagPage = $this->outputDir . '/tags/php/index.html';
        assertFileExists($phpTagPage);
        $phpHtml = file_get_contents($phpTagPage);
        assertStringContainsString('php', $phpHtml);
        assertStringContainsString('Test Post', $phpHtml);

        $categoriesIndex = $this->outputDir . '/categories/index.html';
        assertFileExists($categoriesIndex);
    }

    public function testBuildRespectsExplicitCollectionOrder(): void
    {
        $yii = dirname(__DIR__, 3) . '/yii';
        $contentDir = dirname(__DIR__, 2) . '/Support/Data/content';

        exec(
            $yii . ' build'
            . ' --content-dir=' . escapeshellarg($contentDir)
            . ' --output-dir=' . escapeshellarg($this->outputDir)
            . ' 2>&1',
            $output,
            $exitCode,
        );

        assertSame(0, $exitCode);

        $listingHtml = file_get_contents($this->outputDir . '/page/index.html');
        $faqPos = strpos($listingHtml, 'FAQ');
        $aboutPos = strpos($listingHtml, 'About');
        assertNotFalse($faqPos);
        assertNotFalse($aboutPos);
        assertLessThan($aboutPos, $faqPos, 'FAQ should appear before About due to explicit order');
    }

    public function testBuildResolvesMarkdownFileLinks(): void
    {
        $yii = dirname(__DIR__, 3) . '/yii';
        $contentDir = dirname(__DIR__, 2) . '/Support/Data/content';

        exec(
            $yii . ' build'
            . ' --content-dir=' . escapeshellarg($contentDir)
            . ' --output-dir=' . escapeshellarg($this->outputDir)
            . ' 2>&1',
            $output,
            $exitCode,
        );

        assertSame(0, $exitCode);

        $html = file_get_contents($this->outputDir . '/blog/second-post/index.html');
        assertStringContainsString('href="../../blog/test-post/"', $html);
        assertStringContainsString('href="../../contact/"', $html);
        assertStringNotContainsString('.md', $html);
    }

    public function testBuildGeneratesDateArchivePages(): void
    {
        $yii = dirname(__DIR__, 3) . '/yii';
        $contentDir = dirname(__DIR__, 2) . '/Support/Data/content';

        exec(
            $yii . ' build'
            . ' --content-dir=' . escapeshellarg($contentDir)
            . ' --output-dir=' . escapeshellarg($this->outputDir)
            . ' 2>&1',
            $output,
            $exitCode,
        );

        $outputText = implode("\n", $output);

        assertSame(0, $exitCode, "Build failed: $outputText");
        assertStringContainsString('Archive pages:', $outputText);

        $yearlyPage = $this->outputDir . '/blog/2024/index.html';
        assertFileExists($yearlyPage);
        $yearlyHtml = file_get_contents($yearlyPage);
        assertStringContainsString('Blog', $yearlyHtml);
        assertStringContainsString('2024', $yearlyHtml);
        assertStringContainsString('Test Post', $yearlyHtml);
        assertStringContainsString('Second Post', $yearlyHtml);
        assertStringContainsString('data-ui-month="05"', $yearlyHtml);
        assertStringContainsString('data-ui-month="03"', $yearlyHtml);

        $monthlyPage = $this->outputDir . '/blog/2024/03/index.html';
        assertFileExists($monthlyPage);
        $monthlyHtml = file_get_contents($monthlyPage);
        assertStringContainsString('March', $monthlyHtml);
        assertStringContainsString('2024', $monthlyHtml);
        assertStringContainsString('Test Post', $monthlyHtml);

        $monthlyPage2 = $this->outputDir . '/blog/2024/05/index.html';
        assertFileExists($monthlyPage2);
        $monthlyHtml2 = file_get_contents($monthlyPage2);
        assertStringContainsString('May', $monthlyHtml2);
        assertStringContainsString('Second Post', $monthlyHtml2);
    }

    public function testBuildGeneratesAuthorPages(): void
    {
        $yii = dirname(__DIR__, 3) . '/yii';
        $contentDir = dirname(__DIR__, 2) . '/Support/Data/content';

        exec(
            $yii . ' build'
            . ' --content-dir=' . escapeshellarg($contentDir)
            . ' --output-dir=' . escapeshellarg($this->outputDir)
            . ' 2>&1',
            $output,
            $exitCode,
        );

        $outputText = implode("\n", $output);

        assertSame(0, $exitCode, "Build failed: $outputText");
        assertStringContainsString('Author pages:', $outputText);

        $authorsIndex = $this->outputDir . '/authors/index.html';
        assertFileExists($authorsIndex);
        $indexHtml = file_get_contents($authorsIndex);
        assertStringContainsString('Authors', $indexHtml);
        assertStringContainsString('John Doe', $indexHtml);
        assertStringContainsString('/authors/john-doe/', $indexHtml);

        $authorPage = $this->outputDir . '/authors/john-doe/index.html';
        assertFileExists($authorPage);
        $authorHtml = file_get_contents($authorPage);
        assertStringContainsString('John Doe', $authorHtml);
        assertStringContainsString('john@example.com', $authorHtml);
        assertStringContainsString('PHP developer', $authorHtml);
        assertStringContainsString('Test Post', $authorHtml);

        $sitemap = file_get_contents($this->outputDir . '/sitemap.xml');
        assertStringContainsString('/authors/', $sitemap);
        assertStringContainsString('/authors/john-doe/', $sitemap);
    }

    public function testBuildCanDisableAuthorPages(): void
    {
        $contentDir = $this->copyContentFixture();
        file_put_contents($contentDir . '/config.yaml', "\nauthor_pages: false\n", FILE_APPEND);

        $this->runBuild($contentDir, '--no-cache');

        assertFalse(is_dir($this->outputDir . '/authors'));

        $entryHtml = file_get_contents($this->outputDir . '/blog/test-post/index.html');
        assertStringContainsString('class="author"', $entryHtml);
        assertStringContainsString('John Doe', $entryHtml);
        assertStringNotContainsString('href="../../authors/john-doe/"', $entryHtml);

        $sitemap = file_get_contents($this->outputDir . '/sitemap.xml');
        assertStringNotContainsString('/authors/', $sitemap);
        assertStringNotContainsString('/authors/john-doe/', $sitemap);
    }

    public function testBuildRendersNavigationInOutput(): void
    {
        $yii = dirname(__DIR__, 3) . '/yii';
        $contentDir = dirname(__DIR__, 2) . '/Support/Data/content';

        exec(
            $yii . ' build'
            . ' --content-dir=' . escapeshellarg($contentDir)
            . ' --output-dir=' . escapeshellarg($this->outputDir)
            . ' 2>&1',
            $output,
            $exitCode,
        );

        assertSame(0, $exitCode);

        $entryHtml = file_get_contents($this->outputDir . '/blog/second-post/index.html');
        assertStringContainsString('<nav>', $entryHtml);
        assertStringContainsString('Test Site', $entryHtml);
        assertStringContainsString('Blog', $entryHtml);
        assertStringContainsString('href="../../"', $entryHtml);
        assertStringContainsString('href="../../blog/"', $entryHtml);
        assertStringNotContainsString('class="docs-layout', $entryHtml);

        assertStringContainsString('<footer', $entryHtml);
        assertStringContainsString('Privacy', $entryHtml);

        $listingHtml = file_get_contents($this->outputDir . '/blog/index.html');
        assertStringContainsString('Test Site', $listingHtml);
        assertStringContainsString('href="../blog/"', $listingHtml);

        $tagsHtml = file_get_contents($this->outputDir . '/tags/index.html');
        assertStringContainsString('Test Site', $tagsHtml);

        $contactHtml = file_get_contents($this->outputDir . '/contact/index.html');
        assertStringContainsString('Test Site', $contactHtml);

        $aboutHtml = file_get_contents($this->outputDir . '/about/index.html');
        assertStringContainsString('class="docs-layout docs-layout-with-toc"', $aboutHtml);
        assertStringContainsString('class="docs-sidebar"', $aboutHtml);
        assertStringContainsString('class="toc-sidebar toc-sidebar-right"', $aboutHtml);
        assertStringContainsString('aria-current="page">About</a>', $aboutHtml);
    }

    public function testBuildRendersStandalonePages(): void
    {
        $yii = dirname(__DIR__, 3) . '/yii';
        $contentDir = dirname(__DIR__, 2) . '/Support/Data/content';

        exec(
            $yii . ' build'
            . ' --content-dir=' . escapeshellarg($contentDir)
            . ' --output-dir=' . escapeshellarg($this->outputDir)
            . ' 2>&1',
            $output,
            $exitCode,
        );

        $outputText = implode("\n", $output);

        assertSame(0, $exitCode, "Build failed: $outputText");
        assertStringContainsString('Standalone pages:', $outputText);

        $contactFile = $this->outputDir . '/contact/index.html';
        assertFileExists($contactFile);

        $html = file_get_contents($contactFile);
        assertStringContainsString('Contact', $html);
        assertStringContainsString('Get in touch', $html);

        $sitemap = file_get_contents($this->outputDir . '/sitemap.xml');
        assertStringContainsString('/contact/', $sitemap);
    }

    public function testBuildFailsWithMissingContentDir(): void
    {
        $yii = dirname(__DIR__, 3) . '/yii';

        exec(
            $yii . ' build'
            . ' --content-dir=/nonexistent/path'
            . ' --output-dir=' . escapeshellarg($this->outputDir)
            . ' 2>&1',
            $output,
            $exitCode,
        );

        assertSame(65, $exitCode);
        assertStringContainsString('Content directory not found', implode("\n", $output));
    }

    public function testDryRunListsFilesWithoutWriting(): void
    {
        $yii = dirname(__DIR__, 3) . '/yii';
        $contentDir = dirname(__DIR__, 2) . '/Support/Data/content';

        exec(
            $yii . ' build'
            . ' --content-dir=' . escapeshellarg($contentDir)
            . ' --output-dir=' . escapeshellarg($this->outputDir)
            . ' --dry-run'
            . ' 2>&1',
            $output,
            $exitCode,
        );

        $outputText = implode("\n", $output);

        assertSame(0, $exitCode, "Dry run failed: $outputText");
        assertStringContainsString('Dry run', $outputText);
        assertStringContainsString('index.html', $outputText);
        assertStringContainsString('/feed.xml', $outputText);
        assertStringContainsString('/rss.xml', $outputText);
        assertStringContainsString('/feed.json', $outputText);
        assertStringContainsString('sitemap.xml', $outputText);
        assertStringContainsString('Total:', $outputText);
        assertFalse(is_dir($this->outputDir));
    }

    public function testDryRunListsPaginatedTaxonomyFiles(): void
    {
        $tempDir = sys_get_temp_dir() . '/yiipress-dry-run-taxonomy-test-' . uniqid();
        $contentDir = $tempDir . '/content';
        $outputDir = $tempDir . '/output';
        mkdir($contentDir . '/blog', 0o755, true);
        $this->tempContentDirs[] = $tempDir;

        file_put_contents($contentDir . '/config.yaml', "title: Taxonomy Site\nlanguages: [en]\nentries_per_page: 2\ntaxonomies: [tags]\n");
        file_put_contents($contentDir . '/blog/_collection.yaml', "title: Blog\npermalink: /blog/:slug/\n");
        file_put_contents($contentDir . '/blog/first.md', "---\ntitle: First\ntags: [php]\n---\n\nFirst.\n");
        file_put_contents($contentDir . '/blog/second.md', "---\ntitle: Second\ntags: [php]\n---\n\nSecond.\n");
        file_put_contents($contentDir . '/blog/third.md', "---\ntitle: Third\ntags: [php]\n---\n\nThird.\n");

        $yii = dirname(__DIR__, 3) . '/yii';
        exec(
            $yii . ' build'
            . ' --content-dir=' . escapeshellarg($contentDir)
            . ' --output-dir=' . escapeshellarg($outputDir)
            . ' --dry-run'
            . ' 2>&1',
            $output,
            $exitCode,
        );
        $outputText = implode("\n", $output);

        assertSame(0, $exitCode, "Dry run failed: $outputText");
        assertStringContainsString('/tags/php/index.html', $outputText);
        assertStringContainsString('/tags/php/page/2/index.html', $outputText);
        assertFalse(is_dir($outputDir));
    }

    public function testDryRunPrefixesLocalizedStandalonePage(): void
    {
        $contentDir = $this->createMinimalContent([
            'pt-BR/about.md' => "---\ntitle: Sobre\n---\n\nSobre.\n",
        ]);
        $config = file_get_contents($contentDir . '/config.yaml');
        assertNotFalse($config);
        file_put_contents(
            $contentDir . '/config.yaml',
            str_replace('languages: [en]', 'languages: [en, pt-BR]', $config),
        );

        $result = $this->runBuildResult($contentDir, '--dry-run');

        assertSame(0, $result['exitCode'], $result['output']);
        assertStringContainsString('/pt-BR/about/index.html', $result['output']);
        assertStringNotContainsString($this->outputDir . '/about/index.html', $result['output']);
        assertFalse(is_dir($this->outputDir));
    }

    public function testIncrementalBuildSkipsUnchangedEntries(): void
    {
        $yii = dirname(__DIR__, 3) . '/yii';
        $contentDir = dirname(__DIR__, 2) . '/Support/Data/content';
        $manifestPath = $this->manifestPath();

        if (is_file($manifestPath)) {
            unlink($manifestPath);
        }

        exec(
            $yii . ' build'
            . ' --content-dir=' . escapeshellarg($contentDir)
            . ' --output-dir=' . escapeshellarg($this->outputDir)
            . ' 2>&1',
            $firstOutput,
            $firstExitCode,
        );

        $firstOutputText = implode("\n", $firstOutput);
        assertSame(0, $firstExitCode, "First build failed: $firstOutputText");
        assertStringContainsString('Build complete', $firstOutputText);
        unlink($this->outputDir . '/.yiipress-build');

        $secondOutput = [];
        exec(
            $yii . ' build'
            . ' --content-dir=' . escapeshellarg($contentDir)
            . ' --output-dir=' . escapeshellarg($this->outputDir)
            . ' 2>&1',
            $secondOutput,
            $secondExitCode,
        );

        $secondOutputText = implode("\n", $secondOutput);
        assertSame(0, $secondExitCode, "Second build failed: $secondOutputText");
        assertStringContainsString('No changes detected', $secondOutputText);
        assertFileExists($this->outputDir . '/.yiipress-build');

        if (is_file($manifestPath)) {
            unlink($manifestPath);
        }
    }

    public function testBuildRefreshesOutputFromBeforeParserVersionTracking(): void
    {
        $contentDir = $this->createMinimalContent([
            'about.md' => "---\ntitle: About\n---\n\n| A | B | C |\n|---|---|---|\n| first || third |\n",
        ]);
        $options = '--drafts --future --workers=1';
        $this->runBuild($contentDir, $options);

        $path = $this->outputDir . '/about/index.html';
        $currentHtml = (string) file_get_contents($path);
        $currentRow = '<td>first</td><td></td><td>third</td>';
        $legacyRow = '<td>first</td><td>third</td><td></td>';
        assertStringContainsString($currentRow, $currentHtml);
        file_put_contents($path, str_replace($currentRow, $legacyRow, $currentHtml));

        $rootPath = dirname(__DIR__, 3);
        $sharedOutputPath = RuntimePaths::cachePath($rootPath)
            . '/shared-output-' . hash('xxh128', $this->outputDir) . '.json';
        $cache = json_decode((string) file_get_contents($sharedOutputPath), true, 512, JSON_THROW_ON_ERROR);
        $cache['scope'] = hash('xxh128', serialize([
            $contentDir, new ContentParser()->parseSiteConfig($contentDir), true, true, [$rootPath . '/themes/minimal'],
        ]));
        file_put_contents($sharedOutputPath, json_encode($cache, JSON_THROW_ON_ERROR));

        $this->runBuild($contentDir, $options);

        assertStringContainsString($currentRow, (string) file_get_contents($path));
        $unchanged = $this->runBuildResult($contentDir, $options);
        assertSame(0, $unchanged['exitCode'], $unchanged['output']);
        assertStringContainsString('No changes detected', $unchanged['output']);
    }

    public function testBuildRefreshesCodeBlocksFromParserOnlyCache(): void
    {
        $contentDir = $this->createMinimalContent([
            'about.md' => "---\ntitle: About\n---\n\n```php\necho 1; // [!code ++]\n```\n",
        ]);
        $options = '--workers=1';
        $this->runBuild($contentDir, $options);

        $path = $this->outputDir . '/about/index.html';
        file_put_contents($path, '<pre>echo 1; // [!code ++]</pre>');
        $rootPath = dirname(__DIR__, 3);
        $sharedOutputPath = RuntimePaths::cachePath($rootPath)
            . '/shared-output-' . hash('xxh128', $this->outputDir) . '.json';
        $cache = json_decode((string) file_get_contents($sharedOutputPath), true, 512, JSON_THROW_ON_ERROR);
        $cache['scope'] = hash('xxh128', serialize([
            $contentDir, new ContentParser()->parseSiteConfig($contentDir), false, false, [$rootPath . '/themes/minimal'],
            (string) phpversion('mdparser'),
        ]));
        file_put_contents($sharedOutputPath, json_encode($cache, JSON_THROW_ON_ERROR));

        $this->runBuild($contentDir, $options);
        assertStringContainsString('class="code-line added"', (string) file_get_contents($path));
        $unchanged = $this->runBuildResult($contentDir, $options);
        assertSame(0, $unchanged['exitCode'], $unchanged['output']);
        assertStringContainsString('No changes detected', $unchanged['output']);
    }

    public function testBuildRemovesProcessorOutputsFromLegacyCache(): void
    {
        $contentDir = $this->createMinimalContent([
            'about.md' => "---\ntitle: About\n---\n\nAbout.\n",
            'processors/badge.php' => '<?php return static fn(string $content): string => $content;',
            'processors/lib/words.json' => '{"label":"Stable"}',
        ]);
        $this->runBuild($contentDir);

        // Recreate the output inventory written before processors/ was excluded from assets.
        $manifest = new BuildManifest($this->manifestPath());
        $manifest->load();
        mkdir($this->outputDir . '/processors/lib', 0o755, true);
        $legacyOutputs = [];
        $legacyPaths = ['badge.php' => 'badge.0123456789ab.php', 'lib/words.json' => 'lib/words.0123456789ab.json'];
        foreach ($legacyPaths as $relativePath => $outputPath) {
            $source = $contentDir . '/processors/' . $relativePath;
            $target = $this->outputDir . '/processors/' . $outputPath;
            copy($source, $target);
            $manifest->record($source, [$target]);
            $legacyOutputs[] = $target;
        }
        $manifest->save();
        $sharedOutputPath = RuntimePaths::cachePath(dirname(__DIR__, 3))
            . '/shared-output-' . hash('xxh128', $this->outputDir) . '.json';
        $cache = json_decode((string) file_get_contents($sharedOutputPath), true, 512, JSON_THROW_ON_ERROR);
        $cache['version'] = 1;
        file_put_contents($sharedOutputPath, json_encode($cache, JSON_THROW_ON_ERROR));

        $result = $this->runBuildResult($contentDir);

        assertSame(0, $result['exitCode'], $result['output']);
        foreach ($legacyOutputs as $legacyOutput) {
            self::assertFileDoesNotExist($legacyOutput);
        }
        assertFileExists($contentDir . '/processors/badge.php');
        assertFileExists($this->outputDir . '/about/index.html');
        $unchanged = $this->runBuildResult($contentDir);
        assertSame(0, $unchanged['exitCode'], $unchanged['output']);
        assertStringContainsString('No changes detected', $unchanged['output']);
    }

    public function testNewAssetDirectoryIsDetectedAfterUnchangedBuild(): void
    {
        $contentDir = $this->copyContentFixture();
        $this->runBuild($contentDir);
        $unchanged = $this->runBuildResult($contentDir);
        assertSame(0, $unchanged['exitCode'], $unchanged['output']);
        assertStringContainsString('No changes detected', $unchanged['output']);

        mkdir($contentDir . '/new-assets');
        file_put_contents($contentDir . '/new-assets/example.txt', 'new asset');
        // Directory mtimes have second precision; make the inventory change deterministic.
        touch($contentDir, time() + 2);
        $result = $this->runBuildResult($contentDir);
        assertSame(0, $result['exitCode'], $result['output']);
        assertStringNotContainsString('No changes detected', $result['output']);
        $assets = glob($this->outputDir . '/new-assets/example*.txt');
        assertNotFalse($assets);
        self::assertCount(1, $assets);
        assertSame('new asset', file_get_contents($assets[0]));

        $unchangedAgain = $this->runBuildResult($contentDir);
        assertSame(0, $unchangedAgain['exitCode'], $unchangedAgain['output']);
        assertStringContainsString('No changes detected', $unchangedAgain['output']);
    }

    public function testIncrementalBuildRecreatesMissingOutputFiles(): void
    {
        $yii = dirname(__DIR__, 3) . '/yii';
        $contentDir = dirname(__DIR__, 2) . '/Support/Data/content';
        $manifestPath = $this->manifestPath();

        if (is_file($manifestPath)) {
            unlink($manifestPath);
        }

        exec(
            $yii . ' build'
            . ' --content-dir=' . escapeshellarg($contentDir)
            . ' --output-dir=' . escapeshellarg($this->outputDir)
            . ' 2>&1',
            $firstOutput,
            $firstExitCode,
        );

        $firstOutputText = implode("\n", $firstOutput);
        assertSame(0, $firstExitCode, "First build failed: $firstOutputText");

        $entryFile = $this->outputDir . '/blog/test-post/index.html';
        assertFileExists($entryFile);
        unlink($entryFile);
        assertFalse(is_file($entryFile));

        exec(
            $yii . ' build'
            . ' --content-dir=' . escapeshellarg($contentDir)
            . ' --output-dir=' . escapeshellarg($this->outputDir)
            . ' 2>&1',
            $secondOutput,
            $secondExitCode,
        );

        $secondOutputText = implode("\n", $secondOutput);
        assertSame(0, $secondExitCode, "Second build failed: $secondOutputText");
        assertStringContainsString('Incremental build', $secondOutputText);
        assertFileExists($entryFile);

        if (is_file($manifestPath)) {
            unlink($manifestPath);
        }
    }

    public function testIncrementalBuildRebuildsChangedEntry(): void
    {
        $yii = dirname(__DIR__, 3) . '/yii';
        $contentDir = dirname(__DIR__, 2) . '/Support/Data/content';
        $manifestPath = $this->manifestPath();

        if (is_file($manifestPath)) {
            unlink($manifestPath);
        }

        exec(
            $yii . ' build'
            . ' --content-dir=' . escapeshellarg($contentDir)
            . ' --output-dir=' . escapeshellarg($this->outputDir)
            . ' 2>&1',
            $firstOutput,
            $firstExitCode,
        );

        assertSame(0, $firstExitCode, 'First build failed: ' . implode("\n", $firstOutput));

        $entryFile = $contentDir . '/blog/2024-03-15-test-post.md';
        $originalContent = file_get_contents($entryFile);
        assertNotFalse($originalContent);

        file_put_contents($entryFile, $originalContent . "\n<!-- touched -->");

        try {
            $secondOutput = [];
            exec(
                $yii . ' build'
                . ' --content-dir=' . escapeshellarg($contentDir)
                . ' --output-dir=' . escapeshellarg($this->outputDir)
                . ' 2>&1',
                $secondOutput,
                $secondExitCode,
            );

            $secondOutputText = implode("\n", $secondOutput);
            assertSame(0, $secondExitCode, "Incremental build failed: $secondOutputText");
            assertStringContainsString('Incremental build', $secondOutputText);
        } finally {
            file_put_contents($entryFile, $originalContent);
            if (is_file($manifestPath)) {
                unlink($manifestPath);
            }
        }
    }

    public function testConfigChangeInvalidatesCachedEntryHtml(): void
    {
        $contentDir = $this->copyContentFixture();
        file_put_contents(
            $contentDir . '/templates/entry.php',
            <<<'PHP'
<?php
declare(strict_types=1);
?>
<html><head><title><?= $h($entryTitle) ?> — <?= $h($siteTitle) ?></title></head><body><?= $content ?></body></html>
PHP,
        );

        $this->runBuild($contentDir);
        $html = file_get_contents($this->outputDir . '/blog/test-post/index.html');
        assertNotFalse($html);
        assertStringContainsString('Test Post — Test Site', $html);

        $config = file_get_contents($contentDir . '/config.yaml');
        assertNotFalse($config);
        file_put_contents($contentDir . '/config.yaml', str_replace('title: "Test Site"', 'title: "Changed Site"', $config));

        $this->runBuild($contentDir);
        $html = file_get_contents($this->outputDir . '/blog/test-post/index.html');
        assertNotFalse($html);
        assertStringContainsString('Test Post — Changed Site', $html);
        assertStringNotContainsString('Test Post — Test Site', $html);
    }

    public function testAssetChangeRewritesFingerprintedEntryHtml(): void
    {
        $contentDir = $this->copyContentFixture();
        mkdir($contentDir . '/assets', 0o755, true);
        file_put_contents($contentDir . '/assets/site.css', 'body{color:red}');
        file_put_contents(
            $contentDir . '/templates/entry.php',
            <<<'PHP'
<?php
declare(strict_types=1);
?>
<html><head><link rel="stylesheet" href="/assets/site.css"></head><body><?= $content ?></body></html>
PHP,
        );

        $this->runBuild($contentDir);
        $html = file_get_contents($this->outputDir . '/blog/test-post/index.html');
        assertNotFalse($html);
        assertMatchesRegularExpression('~/assets/site\.[a-f0-9]{12}\.css~', $html);
        preg_match('~/assets/site\.([a-f0-9]{12})\.css~', $html, $firstMatches);
        $firstHash = $firstMatches[1] ?? '';
        assertNotFalse($firstHash !== '');

        file_put_contents($contentDir . '/assets/site.css', 'body{color:blue}');

        $this->runBuild($contentDir);
        $html = file_get_contents($this->outputDir . '/blog/test-post/index.html');
        assertNotFalse($html);
        preg_match('~/assets/site\.([a-f0-9]{12})\.css~', $html, $secondMatches);
        $secondHash = $secondMatches[1] ?? '';

        assertNotFalse($secondHash !== '');
        assertStringNotContainsString('/assets/site.' . $firstHash . '.css', $html);
        assertFileExists($this->outputDir . '/assets/site.' . $secondHash . '.css');
        assertFalse(is_file($this->outputDir . '/assets/site.' . $firstHash . '.css'));
    }

    public function testNonFingerprintedAssetChangeStaysIncremental(): void
    {
        $yii = dirname(__DIR__, 3) . '/yii';
        $contentDir = $this->copyContentFixture();
        mkdir($contentDir . '/assets', 0o755, true);
        file_put_contents($contentDir . '/assets/site.css', 'body{color:red}');
        file_put_contents($contentDir . '/config.yaml', file_get_contents($contentDir . '/config.yaml') . "\nassets:\n  fingerprint: false\n");

        exec(
            $yii . ' build'
            . ' --content-dir=' . escapeshellarg($contentDir)
            . ' --output-dir=' . escapeshellarg($this->outputDir)
            . ' 2>&1',
            $firstOutput,
            $firstExitCode,
        );

        assertSame(0, $firstExitCode, 'First build failed: ' . implode("\n", $firstOutput));
        assertFileExists($this->outputDir . '/assets/site.css');

        file_put_contents($contentDir . '/assets/site.css', 'body{color:blue}');

        exec(
            $yii . ' build'
            . ' --content-dir=' . escapeshellarg($contentDir)
            . ' --output-dir=' . escapeshellarg($this->outputDir)
            . ' 2>&1',
            $secondOutput,
            $secondExitCode,
        );

        $secondOutputText = implode("\n", $secondOutput);
        assertSame(0, $secondExitCode, "Second build failed: $secondOutputText");
        assertStringContainsString('Incremental build', $secondOutputText);
        assertStringNotContainsString('Full rebuild', $secondOutputText);
        assertStringContainsString('body{color:blue}', (string) file_get_contents($this->outputDir . '/assets/site.css'));
    }

    public function testI18nEntryPermalinksAreConsistentAcrossGeneratedIndexes(): void
    {
        $contentDir = $this->copyContentFixture();
        $config = file_get_contents($contentDir . '/config.yaml');
        assertNotFalse($config);
        $config = str_replace('languages: ["en"]', 'languages: ["en", "ru"]', $config);
        $config .= "\ni18n:\n  languages: [\"en\", \"ru\"]\n  default_language: \"en\"\n";
        file_put_contents($contentDir . '/config.yaml', $config);

        $entryPath = $contentDir . '/blog/2024-03-15-test-post.md';
        $entry = file_get_contents($entryPath);
        assertNotFalse($entry);
        file_put_contents($entryPath, str_replace("title: \"Test Post\"\n", "title: \"Test Post\"\nlanguage: \"ru\"\n", $entry));

        $this->runBuild($contentDir, '--no-cache');

        assertFileExists($this->outputDir . '/ru/blog/test-post/index.html');
        $listing = file_get_contents($this->outputDir . '/blog/index.html');
        assertNotFalse($listing);
        assertStringContainsString('../ru/blog/test-post/', $listing);

        $atom = file_get_contents($this->outputDir . '/blog/feed.xml');
        assertNotFalse($atom);
        assertStringContainsString('https://test.example.com/ru/blog/test-post/', $atom);

        $sitemap = file_get_contents($this->outputDir . '/sitemap.xml');
        assertNotFalse($sitemap);
        assertStringContainsString('https://test.example.com/ru/blog/test-post/', $sitemap);
    }

    public function testLocalizedEntryDirectorySetsLanguageAndParticipatesInIncrementalBuilds(): void
    {
        $contentDir = $this->copyContentFixture();
        $config = file_get_contents($contentDir . '/config.yaml');
        assertNotFalse($config);
        file_put_contents(
            $contentDir . '/config.yaml',
            str_replace('languages: ["en"]', 'languages: ["en", "pt-BR"]', $config),
        );

        mkdir($contentDir . '/blog/pt-BR');
        $entryPath = $contentDir . '/blog/pt-BR/2024-03-15-test-post.md';
        rename($contentDir . '/blog/2024-03-15-test-post.md', $entryPath);

        $this->runBuild($contentDir);

        $outputPath = $this->outputDir . '/pt-BR/blog/test-post/index.html';
        assertFileExists($outputPath);

        $entry = file_get_contents($entryPath);
        assertNotFalse($entry);
        file_put_contents($entryPath, str_replace('Test Post', 'Updated Brazilian Post', $entry));

        $result = $this->runBuildResult($contentDir);
        $html = file_get_contents($outputPath);

        assertSame(0, $result['exitCode'], $result['output']);
        assertStringContainsString('Incremental build', $result['output']);
        assertNotFalse($html);
        assertStringContainsString('Updated Brazilian Post', $html);
    }

    public function testBuildReportsInvalidEntryDateWithFilePath(): void
    {
        $contentDir = $this->createMinimalContent([
            'index.md' => "---\ntitle: Home\ndate: not-a-real-date\n---\n\nHello.\n",
        ]);

        $result = $this->runBuildResult($contentDir);

        assertSame(65, $result['exitCode'], $result['output']);
        assertStringContainsString('Invalid content configuration', $result['output']);
        assertStringContainsString('File:', $result['output']);
        assertStringContainsString($contentDir . '/index.md', $result['output']);
        assertStringContainsString('Invalid date in front matter', $result['output']);
    }

    public function testBuildRejectsDuplicatePermalinks(): void
    {
        $contentDir = $this->createMinimalContent([
            'index.md' => "---\ntitle: Home\npermalink: /same/\n---\n\nHello.\n",
            'about.md' => "---\ntitle: About\npermalink: /same/\n---\n\nAbout.\n",
        ]);

        $result = $this->runBuildResult($contentDir);

        assertSame(65, $result['exitCode'], $result['output']);
        assertStringContainsString('Duplicate permalink "/same/"', $result['output']);
    }

    public function testBuildIgnoresDuplicateDraftPermalinksWhenDraftsAreExcluded(): void
    {
        $contentDir = $this->createMinimalContent([
            'index.md' => "---\ntitle: Home\npermalink: /\n---\n\nHello.\n",
            'draft-one.md' => "---\ntitle: Draft One\ndraft: true\npermalink: /draft/\n---\n\nDraft.\n",
            'draft-two.md' => "---\ntitle: Draft Two\ndraft: true\npermalink: /draft/\n---\n\nDraft.\n",
        ]);

        $result = $this->runBuildResult($contentDir);

        assertSame(0, $result['exitCode'], $result['output']);
        assertFileExists($this->outputDir . '/index.html');
        assertFalse(is_file($this->outputDir . '/draft/index.html'));
    }

    public function testBuildRejectsDuplicateDraftPermalinksWhenDraftsAreIncluded(): void
    {
        $contentDir = $this->createMinimalContent([
            'index.md' => "---\ntitle: Home\npermalink: /\n---\n\nHello.\n",
            'draft-one.md' => "---\ntitle: Draft One\ndraft: true\npermalink: /draft/\n---\n\nDraft.\n",
            'draft-two.md' => "---\ntitle: Draft Two\ndraft: true\npermalink: /draft/\n---\n\nDraft.\n",
        ]);

        $result = $this->runBuildResult($contentDir, '--drafts');

        assertSame(65, $result['exitCode'], $result['output']);
        assertStringContainsString('Duplicate permalink "/draft/"', $result['output']);
    }

    public function testBuildRejectsAliasThatDuplicatesPermalink(): void
    {
        $contentDir = $this->createMinimalContent([
            'index.md' => "---\ntitle: Home\npermalink: /\naliases:\n  - /about/\n---\n\nHello.\n",
            'about.md' => "---\ntitle: About\npermalink: /about/\n---\n\nAbout.\n",
        ]);

        $result = $this->runBuildResult($contentDir);

        assertSame(65, $result['exitCode'], $result['output']);
        assertMatchesRegularExpression('/Duplicate (?:alias|permalink) "\/about\/"/', $result['output']);
    }

    public function testBuildRejectsDuplicateAliases(): void
    {
        $contentDir = $this->createMinimalContent([
            'index.md' => "---\ntitle: Home\npermalink: /\naliases:\n  - /old/\n---\n\nHello.\n",
            'about.md' => "---\ntitle: About\npermalink: /about/\naliases:\n  - old\n---\n\nAbout.\n",
        ]);

        $result = $this->runBuildResult($contentDir);

        assertSame(65, $result['exitCode'], $result['output']);
        assertStringContainsString('Duplicate alias "/old/"', $result['output']);
    }

    public function testBuildRejectsTraversingPermalink(): void
    {
        $contentDir = $this->createMinimalContent([
            'index.md' => "---\ntitle: Home\npermalink: /../../outside/\n---\n\nHello.\n",
        ]);

        $result = $this->runBuildResult($contentDir);

        assertSame(65, $result['exitCode'], $result['output']);
        assertStringContainsString('Invalid permalink "/../../outside/"', $result['output']);
        assertFalse(is_file(dirname($this->outputDir) . '/outside/index.html'));
    }

    public function testBuildRejectsPermalinkWithoutTrailingSlash(): void
    {
        $contentDir = $this->createMinimalContent([
            'index.md' => "---\ntitle: Home\npermalink: /about\n---\n\nHello.\n",
        ]);

        $result = $this->runBuildResult($contentDir);

        assertSame(65, $result['exitCode'], $result['output']);
        assertStringContainsString('Invalid permalink "/about"', $result['output']);
        assertFalse(is_file($this->outputDir . '/aboutindex.html'));
    }

    public function testBuildRejectsPermalinkWithRepeatedSlashes(): void
    {
        $contentDir = $this->createMinimalContent([
            'index.md' => "---\ntitle: Home\npermalink: /about//team/\n---\n\nHello.\n",
        ]);

        $result = $this->runBuildResult($contentDir);

        assertSame(65, $result['exitCode'], $result['output']);
        assertStringContainsString('Invalid permalink "/about//team/"', $result['output']);
        assertFalse(is_file($this->outputDir . '/about/team/index.html'));
    }

    public function testBuildRejectsPermalinkWithBackslash(): void
    {
        $contentDir = $this->createMinimalContent([
            'index.md' => "---\ntitle: Home\npermalink: /..\\outside/\n---\n\nHello.\n",
        ]);

        $result = $this->runBuildResult($contentDir);

        assertSame(65, $result['exitCode'], $result['output']);
        assertStringContainsString('Invalid permalink "/..\\outside/"', $result['output']);
        assertFalse(is_file(dirname($this->outputDir) . '/outside/index.html'));
    }

    public function testFailedNoCacheBuildRemovesTemporaryOutputDirectory(): void
    {
        $contentDir = $this->createMinimalContent([
            'index.md' => "---\ntitle: Home\npermalink: /broken\n---\n\nHello.\n",
        ]);
        mkdir($this->outputDir, 0o755, true);
        file_put_contents($this->outputDir . '/.yiipress-build', "YiiPress build output\n");
        file_put_contents($this->outputDir . '/existing.txt', 'keep');
        $tempPattern = dirname($this->outputDir) . '/.' . basename($this->outputDir) . '.tmp-*';

        foreach (glob($tempPattern) ?: [] as $tempDir) {
            $this->removeDir($tempDir);
        }

        $result = $this->runBuildResult($contentDir, '--no-cache');

        assertSame(65, $result['exitCode'], $result['output']);
        assertSame([], glob($tempPattern) ?: []);
        assertStringContainsString('keep', (string) file_get_contents($this->outputDir . '/existing.txt'));
    }

    public function testNoCacheReplacementPreservesSymlinkedOutputTarget(): void
    {
        $contentDir = $this->createMinimalContent([
            'index.md' => "---\ntitle: Home\npermalink: /\n---\n\nNew output.\n",
        ]);
        $previous = sys_get_temp_dir() . '/yiipress-previous-output-' . uniqid();
        mkdir($previous);
        $this->tempContentDirs[] = $previous;
        file_put_contents($previous . '/.yiipress-build', "YiiPress build output\n");
        file_put_contents($previous . '/keep.txt', 'keep');
        if (!function_exists('symlink') || !@symlink($previous, $this->outputDir)) {
            self::markTestSkipped('Creating symlinks is not supported.');
        }

        try {
            $result = $this->runBuildResult($contentDir, '--no-cache');
            assertSame(0, $result['exitCode'], $result['output']);
            assertFalse(is_link($this->outputDir));
            assertFileExists($this->outputDir . '/index.html');
            assertSame('keep', file_get_contents($previous . '/keep.txt'));
            assertSame([], glob(dirname($this->outputDir) . '/.' . basename($this->outputDir) . '.old-*') ?: []);
        } finally {
            if (is_link($this->outputDir)) {
                unlink($this->outputDir);
            }
        }
    }

    public function testNoCacheBuildRefusesToReplaceUnmarkedOutputDirectory(): void
    {
        $contentDir = $this->createMinimalContent([
            'index.md' => "---\ntitle: Home\n---\n\nHello.\n",
        ]);
        mkdir($this->outputDir, 0o755, true);
        file_put_contents($this->outputDir . '/existing.txt', 'keep');

        $result = $this->runBuildResult($contentDir, '--no-cache');

        assertSame(65, $result['exitCode'], $result['output']);
        assertStringContainsString('Refusing to replace output directory', $result['output']);
        assertStringContainsString('keep', (string) file_get_contents($this->outputDir . '/existing.txt'));
    }

    public function testBuildUsesCustomLayoutFromFrontMatter(): void
    {
        $yii = dirname(__DIR__, 3) . '/yii';
        $contentDir = dirname(__DIR__, 2) . '/Support/Data/content';

        exec(
            $yii . ' build'
            . ' --content-dir=' . escapeshellarg($contentDir)
            . ' --output-dir=' . escapeshellarg($this->outputDir)
            . ' --no-cache'
            . ' 2>&1',
            $output,
            $exitCode,
        );

        assertSame(0, $exitCode, implode("\n", $output));

        $entryFile = $this->outputDir . '/blog/layout-test/index.html';
        assertFileExists($entryFile);

        $html = file_get_contents($entryFile);
        assertNotFalse($html);
        assertStringContainsString('minimal-layout', $html);
        assertStringContainsString('<h1>Layout Test</h1>', $html);
        assertStringContainsString('This entry uses a custom layout.', $html);
    }

    public function testBuildWithNoCacheDoesNotCreateManifest(): void
    {
        $yii = dirname(__DIR__, 3) . '/yii';
        $contentDir = dirname(__DIR__, 2) . '/Support/Data/content';
        $manifestPath = $this->manifestPath();

        exec(
            $yii . ' build'
            . ' --content-dir=' . escapeshellarg($contentDir)
            . ' --output-dir=' . escapeshellarg($this->outputDir)
            . ' --no-cache'
            . ' 2>&1',
            $output,
            $exitCode,
        );

        assertSame(0, $exitCode, implode("\n", $output));
        assertFalse(is_file($manifestPath));
    }

    public function testBuildWritesRedirectHtmlForRedirectEntries(): void
    {
        $yii = dirname(__DIR__, 3) . '/yii';
        $contentDir = dirname(__DIR__, 2) . '/Support/Data/content';

        exec(
            $yii . ' build'
            . ' --content-dir=' . escapeshellarg($contentDir)
            . ' --output-dir=' . escapeshellarg($this->outputDir)
            . ' --no-cache'
            . ' 2>&1',
            $output,
            $exitCode,
        );

        assertSame(0, $exitCode, implode("\n", $output));

        $redirectFile = $this->outputDir . '/blog/old-url-post/index.html';
        assertFileExists($redirectFile);

        $html = file_get_contents($redirectFile);
        assertNotFalse($html);
        assertStringContainsString('http-equiv="refresh"', $html);
        assertStringContainsString('https://example.com/new-location/', $html);
        assertStringContainsString('window.location.replace', $html);

        $sitemap = file_get_contents($this->outputDir . '/sitemap.xml');
        assertStringNotContainsString('old-url-post', $sitemap);

        $atom = file_get_contents($this->outputDir . '/blog/feed.xml');
        assertStringNotContainsString('Old URL Post', $atom);
    }

    public function testBuildPrefixesRedirectTargetWithBaseUrlPath(): void
    {
        $tempDir = sys_get_temp_dir() . '/yiipress-build-project-redirect-test-' . uniqid();
        $contentDir = $tempDir . '/content';
        $outputDir = $tempDir . '/output';
        mkdir($contentDir, 0o755, true);
        mkdir($contentDir . '/blog', 0o755, true);
        $this->tempContentDirs[] = $tempDir;

        file_put_contents($contentDir . '/config.yaml', "title: Project Site\nbase_url: https://samdark.github.io/blog/\nlanguages: [en]\n");
        file_put_contents($contentDir . '/blog/_collection.yaml', "title: Blog\npermalink: /blog/:slug/\n");
        file_put_contents($contentDir . '/index.md', "---\ntitle: Home\npermalink: /\nredirect_to: /blog/\n---\n");

        $yii = dirname(__DIR__, 3) . '/yii';
        exec(
            $yii . ' build'
            . ' --content-dir=' . escapeshellarg($contentDir)
            . ' --output-dir=' . escapeshellarg($outputDir)
            . ' --no-cache'
            . ' 2>&1',
            $output,
            $exitCode,
        );

        assertSame(0, $exitCode, implode("\n", $output));

        $html = file_get_contents($outputDir . '/index.html');
        assertNotFalse($html);
        assertStringContainsString('href="/blog/blog/"', $html);
        assertStringContainsString('url=/blog/blog/', $html);
    }

    public function testBuildRewritesRootRelativeContentImageForSubdirectoryDeployment(): void
    {
        $tempDir = sys_get_temp_dir() . '/yiipress-build-project-image-test-' . uniqid();
        $contentDir = $tempDir . '/content';
        $outputDir = $tempDir . '/output';
        mkdir($contentDir . '/blog/assets', 0o755, true);
        $this->tempContentDirs[] = $tempDir;

        file_put_contents($contentDir . '/config.yaml', "title: Project Site\nbase_url: https://samdark.github.io/blog/\nlanguages: [en]\n");
        file_put_contents($contentDir . '/blog/_collection.yaml', "title: Blog\npermalink: /blog/:slug/\n");
        file_put_contents($contentDir . '/blog/assets/photo.jpg', 'jpg');
        file_put_contents($contentDir . '/blog/post.md', "---\ntitle: Post\nimage: /blog/assets/photo.jpg\n---\n\n![](/blog/assets/photo.jpg)\n");

        $yii = dirname(__DIR__, 3) . '/yii';
        exec(
            $yii . ' build'
            . ' --content-dir=' . escapeshellarg($contentDir)
            . ' --output-dir=' . escapeshellarg($outputDir)
            . ' --no-cache'
            . ' 2>&1',
            $output,
            $exitCode,
        );

        assertSame(0, $exitCode, implode("\n", $output));

        $html = file_get_contents($outputDir . '/blog/post/index.html');
        assertNotFalse($html);
        assertMatchesRegularExpression('~<img src="../../blog/assets/photo\.[a-f0-9]{12}\.jpg" alt="" ?/>~', $html);
        assertStringContainsString('content="https://samdark.github.io/blog/blog/assets/photo.jpg"', $html);
    }

    public function testBuildUsesUniformInternalUrlsForSubdirectoryDeployment(): void
    {
        $tempDir = sys_get_temp_dir() . '/yiipress-build-project-url-test-' . uniqid();
        $contentDir = $tempDir . '/content';
        $outputDir = $tempDir . '/output';
        mkdir($contentDir . '/blog', 0o755, true);
        mkdir($contentDir . '/authors', 0o755, true);
        $this->tempContentDirs[] = $tempDir;

        file_put_contents(
            $contentDir . '/config.yaml',
            "title: Project Site\n"
            . "base_url: https://samdark.github.io/blog/\n"
            . "languages: [en]\n"
            . "author_pages: true\n"
            . "search: true\n"
            . "taxonomies:\n"
            . "  - tags\n"
            . "  - categories\n",
        );
        file_put_contents($contentDir . '/blog/_collection.yaml', "title: Blog\npermalink: /blog/:slug/\nfeed: true\n");
        file_put_contents($contentDir . '/authors/john-doe.md', "---\ntitle: John Doe\n---\n\nAuthor bio.\n");
        file_put_contents(
            $contentDir . '/blog/post.md',
            "---\n"
            . "title: Post\n"
            . "date: 2024-03-15\n"
            . "tags: [php, yii]\n"
            . "categories: [performance]\n"
            . "authors: [john-doe]\n"
            . "---\n\n"
            . "Inline #php tag.\n",
        );

        $yii = dirname(__DIR__, 3) . '/yii';
        exec(
            $yii . ' build'
            . ' --content-dir=' . escapeshellarg($contentDir)
            . ' --output-dir=' . escapeshellarg($outputDir)
            . ' --no-cache'
            . ' 2>&1',
            $output,
            $exitCode,
        );

        assertSame(0, $exitCode, implode("\n", $output));

        $entryHtml = file_get_contents($outputDir . '/blog/post/index.html');
        assertNotFalse($entryHtml);
        assertStringContainsString('href="../../"', $entryHtml);
        assertStringContainsString('data-root="../../"', $entryHtml);
        assertStringContainsString('href="../../authors/john-doe/"', $entryHtml);
        assertStringContainsString('href="../../tags/php/" class="tag-link">#php</a>', $entryHtml);
        assertStringContainsString('href="../../tags/yii/" class="tag-link">#yii</a>', $entryHtml);
        assertStringContainsString('href="../../categories/performance/" class="category">performance</a>', $entryHtml);
        assertStringNotContainsString('href="/tags/', $entryHtml);
        assertStringNotContainsString('href="/categories/', $entryHtml);
        assertStringNotContainsString('href="/authors/', $entryHtml);

        $listingHtml = file_get_contents($outputDir . '/blog/index.html');
        assertNotFalse($listingHtml);
        assertStringContainsString('href="../blog/archive/"', $listingHtml);
        assertStringContainsString('href="../blog/rss.xml"', $listingHtml);
        assertStringContainsString('href="../blog/feed.xml"', $listingHtml);

        $tagsIndexHtml = file_get_contents($outputDir . '/tags/index.html');
        assertNotFalse($tagsIndexHtml);
        assertStringContainsString('href="../tags/php/"', $tagsIndexHtml);
        assertStringContainsString('href="../tags/yii/"', $tagsIndexHtml);

        $authorsIndexHtml = file_get_contents($outputDir . '/authors/index.html');
        assertNotFalse($authorsIndexHtml);
        assertStringContainsString('href="../authors/john-doe/"', $authorsIndexHtml);

        $feed = file_get_contents($outputDir . '/blog/feed.xml');
        assertNotFalse($feed);
        assertStringContainsString('https://samdark.github.io/blog/blog/post/', $feed);
        assertStringContainsString('href=&quot;https://samdark.github.io/blog/tags/php/&quot;', $feed);
        assertStringNotContainsString('href=&quot;/tags/php/&quot;', $feed);

        $sitemap = file_get_contents($outputDir . '/sitemap.xml');
        assertNotFalse($sitemap);
        assertStringContainsString('https://samdark.github.io/blog/blog/post/', $sitemap);
        assertStringContainsString('https://samdark.github.io/blog/authors/john-doe/', $sitemap);
    }

    private function manifestPath(): string
    {
        return RuntimePaths::cachePath(dirname(__DIR__, 3)) . '/build-manifest-' . hash('xxh128', $this->outputDir) . '.json';
    }

    private function runBuild(string $contentDir, string $extraOptions = ''): void
    {
        $result = $this->runBuildResult($contentDir, $extraOptions);

        assertSame(0, $result['exitCode'], 'Build failed: ' . $result['output']);
    }

    /**
     * @return array{exitCode: int, output: string}
     */
    private function runBuildResult(string $contentDir, string $extraOptions = ''): array
    {
        $yii = dirname(__DIR__, 3) . '/yii';
        exec(
            $yii . ' build'
            . ' --content-dir=' . escapeshellarg($contentDir)
            . ' --output-dir=' . escapeshellarg($this->outputDir)
            . ($extraOptions !== '' ? ' ' . $extraOptions : '')
            . ' 2>&1',
            $output,
            $exitCode,
        );

        return [
            'exitCode' => $exitCode,
            'output' => implode("\n", $output),
        ];
    }

    /**
     * @param array<string, string> $files
     */
    private function createMinimalContent(array $files): string
    {
        $contentDir = sys_get_temp_dir() . '/yiipress-minimal-content-' . uniqid();
        mkdir($contentDir, 0o755, true);
        file_put_contents($contentDir . '/config.yaml', "title: Test Site\nbase_url: https://example.com\nlanguages: [en]\n");
        foreach ($files as $relativePath => $contents) {
            $filePath = $contentDir . '/' . $relativePath;
            $dir = dirname($filePath);
            if (!is_dir($dir)) {
                mkdir($dir, 0o755, true);
            }
            file_put_contents($filePath, $contents);
        }
        $this->tempContentDirs[] = $contentDir;

        return $contentDir;
    }

    private function copyContentFixture(): string
    {
        $sourceDir = dirname(__DIR__, 2) . '/Support/Data/content';
        $targetDir = sys_get_temp_dir() . '/yiipress-content-test-' . uniqid();
        $this->copyDir($sourceDir, $targetDir);
        $this->tempContentDirs[] = $targetDir;

        return $targetDir;
    }

    private function copyDir(string $sourceDir, string $targetDir): void
    {
        mkdir($targetDir, 0o755, true);
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($sourceDir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST,
        );

        foreach ($iterator as $item) {
            /** @var SplFileInfo $item */
            $targetPath = $targetDir . '/' . $iterator->getSubPathName();
            if ($item->isDir()) {
                mkdir($targetPath, 0o755, true);
                continue;
            }
            copy($item->getPathname(), $targetPath);
        }
    }

    private function removeDir(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $item) {
            /** @var SplFileInfo $item */
            if ($item->isDir()) {
                rmdir($item->getPathname());
            } else {
                unlink($item->getPathname());
            }
        }
        rmdir($path);
    }
}

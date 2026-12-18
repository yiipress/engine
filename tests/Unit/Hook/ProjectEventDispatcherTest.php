<?php

declare(strict_types=1);

namespace YiiPress\Tests\Unit\Hook;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use YiiPress\Content\Model\SiteConfig;
use YiiPress\Content\Parser\EntryParser;
use YiiPress\Content\Parser\FilenameParser;
use YiiPress\Content\Parser\FrontMatterParser;
use YiiPress\Content\Parser\InvalidContentConfigException;
use YiiPress\Content\Parser\SiteConfigParser;
use YiiPress\Hook\ProjectEventDispatcher;
use YiiPress\Hook\RenderFinishedEvent;
use Yiisoft\Files\FileHelper;

final class ProjectEventDispatcherTest extends TestCase
{
    private string $content;

    protected function setUp(): void
    {
        $this->content = sys_get_temp_dir() . '/yiipress-listeners-' . uniqid();
        mkdir($this->content . '/lifecycle-plugins', recursive: true);
    }

    protected function tearDown(): void
    {
        FileHelper::removeDirectory($this->content);
    }

    public function testEmptyListPreservesApplicationDispatcher(): void
    {
        $application = $this->createStub(EventDispatcherInterface::class);
        self::assertSame($application, ProjectEventDispatcher::load($this->content, [], $application));
        self::assertNull(ProjectEventDispatcher::load($this->content, [], null));
    }

    public function testApplicationRunsBeforeProjectListenersInConfiguredOrder(): void
    {
        $config = $this->parseConfig('[second.php, first.php]');
        foreach (['first.php', 'second.php'] as $file) {
            file_put_contents($this->content . '/lifecycle-plugins/' . $file, <<<'PLUGIN'
<?php
use YiiPress\Hook\RenderFinishedEvent;

return [
    'version' => 1,
    'listeners' => [
        RenderFinishedEvent::class => static function (RenderFinishedEvent $event): void {
            $event->setHtml($event->html() . ' ' . basename(__FILE__));
        },
    ],
];
PLUGIN);
        }
        $application = $this->createMock(EventDispatcherInterface::class);
        $application->expects(self::once())->method('dispatch')->willReturnCallback(
            static function (RenderFinishedEvent $event): object {
                $event->setHtml($event->html() . ' application');
                return $event;
            },
        );
        $dispatcher = ProjectEventDispatcher::load($this->content, $config->lifecyclePlugins, $application);
        self::assertNotNull($dispatcher);
        $path = $this->content . '/entry.md';
        file_put_contents($path, "---\ntitle: Entry\n---\nBody");
        $entry = new EntryParser(new FrontMatterParser(), new FilenameParser())->parse($path, 'blog');
        $event = new RenderFinishedEvent($config, $entry, '/entry/', 'initial');

        self::assertSame($event, $dispatcher->dispatch($event));
        self::assertSame('initial application second.php first.php', $event->html());
    }

    public static function invalidPlugins(): iterable
    {
        yield 'scalar' => ['plugin.php', '', 'must be a list'];
        yield 'parent directory' => ['[../plugin.php]', '', 'relative PHP paths'];
        yield 'missing file' => ['[missing.php]', '', 'inside lifecycle-plugins/'];
        yield 'unsupported version' => ['[plugin.php]', "['version' => 2]", 'registration version 1'];
        yield 'empty listeners' => ['[plugin.php]', "['version' => 1, 'listeners' => []]", 'must return an event map'];
        yield 'unknown event' => [
            '[plugin.php]',
            "['version' => 1, 'listeners' => ['unknown' => static fn() => null]]",
            'Invalid lifecycle listener',
        ];
        yield 'invalid callback' => [
            '[plugin.php]',
            "['version' => 1, 'listeners' => [YiiPress\\Hook\\RenderFinishedEvent::class => false]]",
            'Invalid lifecycle listener',
        ];
        yield 'same file twice' => [
            '[plugin.php, ./plugin.php]',
            "['version' => 1, 'listeners' => [YiiPress\\Hook\\RenderFinishedEvent::class => static fn() => null]]",
            'Duplicate lifecycle plugin',
        ];
    }

    #[DataProvider('invalidPlugins')]
    public function testInvalidRegistrationReportsConfigPath(string $plugins, string $registration, string $message): void
    {
        if ($registration !== '') {
            file_put_contents($this->content . '/lifecycle-plugins/plugin.php', "<?php return $registration;");
        }
        try {
            $config = $this->parseConfig($plugins);
            ProjectEventDispatcher::load($this->content, $config->lifecyclePlugins, null);
            self::fail('Expected an invalid lifecycle plugin configuration.');
        } catch (InvalidContentConfigException $e) {
            self::assertSame($this->content . '/config.yaml', $e->filePath());
            self::assertStringContainsString($message, $e->getMessage());
        }
    }

    private function parseConfig(string $plugins): SiteConfig
    {
        $path = $this->content . '/config.yaml';
        file_put_contents($path, "title: Test\nlanguages: [en]\nlifecycle_plugins: $plugins\n");
        return new SiteConfigParser()->parse($path);
    }
}

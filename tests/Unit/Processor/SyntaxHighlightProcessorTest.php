<?php

declare(strict_types=1);

namespace YiiPress\Tests\Unit\Processor;

use YiiPress\Content\Model\Entry;
use YiiPress\Content\Model\SiteConfig;
use YiiPress\Highlighter;
use YiiPress\Processor\SyntaxHighlightProcessor;
use YiiPress\Render\MarkdownRenderer;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

use function PHPUnit\Framework\assertSame;
use function PHPUnit\Framework\assertNotSame;
use function PHPUnit\Framework\assertNotFalse;
use function PHPUnit\Framework\assertStringContainsString;
use function PHPUnit\Framework\assertStringNotContainsString;
use function class_exists;

final class SyntaxHighlightProcessorTest extends TestCase
{
    public function testSkipsHighlightingWhenRenderedHtmlHasNoLanguageCodeBlock(): void
    {
        $processor = new SyntaxHighlightProcessor(new Highlighter());
        $content = '<p>Regular rendered HTML without code blocks.</p>';

        assertSame($content, $processor->process($content, $this->createEntry()));
    }

    public function testUsesConfiguredHighlightTheme(): void
    {
        $html = '<pre><code class="language-php">&lt;?php echo 1;</code></pre>';

        $defaultProcessor = new SyntaxHighlightProcessor(new Highlighter());
        $defaultResult = $defaultProcessor->process($html, $this->createEntry());

        $configuredProcessor = new SyntaxHighlightProcessor(new Highlighter());
        $configuredProcessor->applySiteConfig($this->createSiteConfig('Solarized (dark)'));
        $configuredResult = $configuredProcessor->process($html, $this->createEntry());

        assertNotSame($defaultResult, $configuredResult);
    }

    public function testPreservesNormalizedLanguageMetadataAroundHighlightedBlock(): void
    {
        $html = '<pre><code class="language-PHP">&lt;?php echo 1;</code></pre>';

        $result = new SyntaxHighlightProcessor(new Highlighter())->process($html, $this->createEntry());

        assertStringContainsString(
            '<div class="code-block" data-language="php"><span class="code-language-label">PHP</span><pre',
            $result,
        );
        assertStringContainsString('style=', $result);
        assertStringNotContainsString('language-PHP', $result);
    }

    public function testPreservesUnknownLanguageMetadataWhenHighlighterFallsBackToPlainText(): void
    {
        $html = '<pre><code class="language-custom-lang">some code</code></pre>';

        $result = new SyntaxHighlightProcessor(new Highlighter())->process($html, $this->createEntry());

        assertStringContainsString('data-language="custom-lang"', $result);
        assertStringContainsString('<span class="code-language-label">CUSTOM-LANG</span>', $result);
        assertStringContainsString('some code', $result);
    }

    public function testPreservesArbitrarilyLongLanguageIdentifier(): void
    {
        $language = 'custom-language-identifier-that-is-longer-than-the-label';
        $html = '<pre><code class="language-' . $language . '">some code</code></pre>';

        $result = new SyntaxHighlightProcessor(new Highlighter())->process($html, $this->createEntry());

        assertStringContainsString('data-language="' . $language . '"', $result);
        assertStringContainsString(
            '<span class="code-language-label">' . strtoupper($language) . '</span>',
            $result,
        );
    }

    public function testLeavesUnlabeledCodeBlockUnwrapped(): void
    {
        $html = '<pre><code>plain code</code></pre>';

        $result = new SyntaxHighlightProcessor(new Highlighter())->process($html, $this->createEntry());

        assertSame($html, $result);
    }

    public function testRendersAnnotatedMarkdownAndKeepsCleanCopyText(): void
    {
        $markdown = <<<'MD'
```php{1,3-4}
$message = "<hello> & привет"; // [!code focus]

/* comment
   continues */
echo 1; // [!code --]
echo 2; // [!code ++]
return; # [!code highlight]
```
MD;
        $html = new MarkdownRenderer()->render($markdown);
        $result = new SyntaxHighlightProcessor(new Highlighter())->process($html, $this->createEntry());

        assertStringContainsString('class="has-focused-lines"', $result);
        assertStringContainsString('aria-label="Line 1, focused, highlighted"', $result);
        assertStringContainsString('aria-label="Line 3, highlighted"', $result);
        assertStringContainsString('aria-label="Line 4, highlighted"', $result);
        assertStringContainsString('aria-label="Line 5, removed"', $result);
        assertStringContainsString('aria-label="Line 6, added"', $result);
        assertStringContainsString('aria-label="Line 7, highlighted"', $result);
        assertStringContainsString('font-style:italic', $result);
        assertSame(7, substr_count($result, 'class="code-line'));
        assertStringNotContainsString('[!code', $result);
        assertStringNotContainsString('<hello>', $result);
        $code = explode('</code>', explode('<code>', $result)[1])[0];
        assertSame(
            '$message = "<hello> & привет";' . "\n\n/* comment\n   continues */\necho 1;\necho 2;\nreturn;\n",
            html_entity_decode(strip_tags($code), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
        );
    }

    public function testLongRangeListHighlightsThroughTheLastRange(): void
    {
        $ranges = str_repeat('1-2,', 16_000) . '4';
        $html = '<pre><code class="language-php{' . $ranges . '}">' . "echo 1;\necho 2;\necho 3;\necho 4;</code></pre>";

        $result = new SyntaxHighlightProcessor(new Highlighter())->process($html, $this->createEntry());

        assertSame(3, substr_count($result, 'class="code-line highlighted"'));
        assertStringContainsString('aria-label="Line 4, highlighted"', $result);
    }

    public function testNonBreakingSpaceBeforeMarkerIsRemovedAsOneCharacter(): void
    {
        $html = '<pre><code class="language-php">' . "echo 1;\u{00A0}// [!code ++]</code></pre>";
        $result = new SyntaxHighlightProcessor(new Highlighter())->process($html, $this->createEntry());

        assertStringContainsString('class="code-line added"', $result);
        assertSame('PHPecho 1;', strip_tags($result));
    }

    public function testEscapedMarkerSuffixesStayLiteralInNowdocs(): void
    {
        $markdown = <<<'MD'
```php
$text = <<<'TXT'
hello // \[!code ++]
# \[!code focus]
TXT;
```
MD;
        $html = new MarkdownRenderer()->render($markdown);
        $result = new SyntaxHighlightProcessor(new Highlighter())->process($html, $this->createEntry());

        assertStringNotContainsString('has-focused-lines', $result);
        assertStringNotContainsString('code-line added', $result);
        $code = html_entity_decode(strip_tags($result), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        assertStringContainsString("hello // [!code ++]\n# [!code focus]\nTXT;", $code);
    }

    public function testKeepsLiteralMarkersAndScopesAnnotationsToTheirBlock(): void
    {
        $plain = '<pre><code class="language-php">echo "// [!code ++]";</code></pre>';
        $annotated = '<pre><code class="language-text{2-999999999}">a' . "\n" . 'b # [!code focus]</code></pre>';
        $processor = new SyntaxHighlightProcessor(new Highlighter());
        $entry = $this->createEntry();
        $ordinary = $processor->process($plain, $entry);
        assertStringNotContainsString('code-line', $ordinary);
        assertStringContainsString('[!code ++]', strip_tags($ordinary));
        $result = $processor->process($annotated . $plain, $entry);
        assertSame(1, substr_count($result, 'has-focused-lines'));
        assertStringContainsString('aria-label="Line 2, focused, highlighted"', $result);
        assertStringContainsString('</span></code></pre></div>' . $ordinary, $result);
    }

    private function createEntry(): Entry
    {
        $tmp = tempnam(sys_get_temp_dir(), 'yiipress_syntax_processor_test_');
        assertNotFalse($tmp);

        file_put_contents($tmp, "---\ntitle: Test\n---\nBody.");
        $this->tempFiles[] = $tmp;

        return new Entry(
            filePath: $tmp,
            collection: 'blog',
            slug: 'test',
            title: 'Test',
            date: new DateTimeImmutable('2024-01-01'),
            draft: false,
            tags: [],
            categories: [],
            authors: [],
            summary: '',
            permalink: '',
            layout: '',
            theme: '',
            weight: 0,
            language: '',
            redirectTo: '',
            extra: [],
            bodyOffset: 0,
            bodyLength: 0,
        );
    }

    /** @var list<string> */
    private array $tempFiles = [];

    protected function setUp(): void
    {
        if (!class_exists(Highlighter::class)) {
            $this->markTestSkipped('YiiPress\\Highlighter is not available.');
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
    }

    private function createSiteConfig(string $highlightTheme): SiteConfig
    {
        return new SiteConfig(
            title: 'Test',
            description: '',
            baseUrl: '',
            defaultLanguage: 'en',
            charset: 'UTF-8',
            defaultAuthor: '',
            dateFormat: 'Y-m-d',
            entriesPerPage: 10,
            permalink: '/:collection/:slug/',
            taxonomies: [],
            params: [],
            highlightTheme: $highlightTheme,
        );
    }
}

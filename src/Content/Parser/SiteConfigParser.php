<?php

declare(strict_types=1);

namespace YiiPress\Content\Parser;

use YiiPress\Content\Model\AssetConfig;
use YiiPress\Content\Model\I18nConfig;
use YiiPress\Content\Model\MarkdownConfig;
use YiiPress\Content\Model\ProcessorConfig;
use YiiPress\Content\Model\RelatedConfig;
use YiiPress\Content\Model\RobotsTxtConfig;
use YiiPress\Content\Model\RobotsTxtRule;
use YiiPress\Content\Model\SearchConfig;
use YiiPress\Content\Model\SiteConfig;

use function array_is_list;
use function basename;
use function dirname;
use function file_get_contents;
use function implode;
use function is_array;
use function is_string;
use function array_values;
use function trim;
use function yaml_parse;

final class SiteConfigParser
{
    public function parse(string $filePath): SiteConfig
    {
        $content = file_get_contents($filePath);
        if ($content === false) {
            throw new InvalidContentConfigException(
                "Cannot read site configuration file: $filePath",
                $filePath,
                'Check that the file exists and is readable by the build process.',
            );
        }

        $data = yaml_parse($content);
        if ($data === false) {
            throw new InvalidContentConfigException(
                "Invalid YAML in site configuration file: $filePath",
                $filePath,
                'Fix the YAML syntax in content/config.yaml, then run the build again.',
            );
        }

        if (!is_array($data) || array_is_list($data)) {
            throw new InvalidContentConfigException(
                'The site configuration file must contain YAML key-value pairs.',
                $filePath,
                implode("\n", [
                    'Use mappings such as:',
                    'title: My Site',
                    'languages: [en]',
                ]),
            );
        }

        $i18n = self::parseI18nConfig($data, $filePath);

        return new SiteConfig(
            title: ValueNormalizer::string($data['title'] ?? null),
            description: ValueNormalizer::string($data['description'] ?? null),
            baseUrl: ValueNormalizer::string($data['base_url'] ?? null),
            defaultLanguage: $i18n->defaultLanguage,
            charset: ValueNormalizer::string($data['charset'] ?? null, 'UTF-8'),
            defaultAuthor: ValueNormalizer::string($data['default_author'] ?? null),
            dateFormat: ValueNormalizer::string($data['date_format'] ?? null, 'Y-m-d'),
            entriesPerPage: ValueNormalizer::integer($data['entries_per_page'] ?? null, 10),
            permalink: ValueNormalizer::string($data['permalink'] ?? null, '/:collection/:slug/'),
            taxonomies: ValueNormalizer::stringList($data['taxonomies'] ?? null),
            params: ValueNormalizer::map($data['params'] ?? null),
            markdown: self::parseMarkdownConfig($data['markdown'] ?? []),
            theme: ValueNormalizer::string($data['theme'] ?? null),
            highlightTheme: ValueNormalizer::string($data['highlight_theme'] ?? null),
            image: ValueNormalizer::string($data['image'] ?? null),
            twitterSite: ValueNormalizer::string($data['twitter'] ?? null),
            robotsTxt: self::parseRobotsTxtConfig($data['robots_txt'] ?? null),
            toc: ValueNormalizer::boolean($data['toc'] ?? null, true),
            search: self::parseSearchConfig($data['search'] ?? null),
            assets: self::parseAssetConfig($data['assets'] ?? null),
            related: self::parseRelatedConfig($data['related'] ?? null),
            i18n: $i18n,
            lastUpdated: ValueNormalizer::boolean($data['last_updated'] ?? null, false),
            editPageUrl: self::parseOptionalString($data['edit_page'] ?? null),
            reportIssueUrl: self::parseOptionalString($data['report_issue'] ?? null),
            authorPages: ValueNormalizer::boolean($data['author_pages'] ?? null, false),
            minify: ValueNormalizer::boolean($data['minify'] ?? null, true),
            data: basename($filePath) === 'config.yaml'
                ? new SiteDataParser()->parse(dirname($filePath) . '/data')
                : [],
            processors: self::parseProcessorConfig($data['processors'] ?? null),
            lifecyclePlugins: self::parseLifecyclePlugins($data['lifecycle_plugins'] ?? [], $filePath),
            icons: new SiteIconFinder()->find(dirname($filePath)),
        );
    }

    /**
     * @return list<string>
     */
    private static function parseLifecyclePlugins(mixed $value, string $filePath): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            throw new InvalidContentConfigException('lifecycle_plugins must be a list of PHP files.', $filePath);
        }

        $plugins = [];
        foreach ($value as $path) {
            if (!is_string($path) || !preg_match('~^(?:[\w.-]+/)*[\w.-]+\.php$~D', $path) || in_array('..', explode('/', $path), true)) {
                throw new InvalidContentConfigException('Use relative PHP paths under lifecycle-plugins/ for lifecycle_plugins.', $filePath);
            }
            $plugins[] = $path;
        }

        return $plugins;
    }

    private static function parseOptionalString(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        $value = trim($value);
        return $value === '' ? null : $value;
    }

    private static function parseProcessorConfig(mixed $data): ProcessorConfig
    {
        if ($data === false) {
            return new ProcessorConfig(discover: false);
        }

        if ($data === null || $data === true) {
            return new ProcessorConfig();
        }

        if (!is_array($data)) {
            return new ProcessorConfig();
        }

        if (array_is_list($data)) {
            $paths = self::parseProcessorPathList($data);

            return new ProcessorConfig(
                discover: false,
                contentBeforeMarkdown: $paths,
                feedBeforeMarkdown: $paths,
            );
        }

        $content = isset($data['content']) && is_array($data['content']) ? $data['content'] : [];
        $feed = isset($data['feed']) && is_array($data['feed']) ? $data['feed'] : [];

        return new ProcessorConfig(
            discover: false,
            contentBeforeMarkdown: self::parseProcessorPathList($content['before_markdown'] ?? []),
            contentAfterMarkdown: self::parseProcessorPathList($content['after_markdown'] ?? []),
            feedBeforeMarkdown: self::parseProcessorPathList($feed['before_markdown'] ?? []),
            feedAfterMarkdown: self::parseProcessorPathList($feed['after_markdown'] ?? []),
        );
    }

    /**
     * @return list<string>
     */
    private static function parseProcessorPathList(mixed $data): array
    {
        if (is_string($data)) {
            $data = [$data];
        }

        if (!is_array($data)) {
            return [];
        }

        $paths = [];
        foreach ($data as $path) {
            if (is_string($path) && trim($path) !== '') {
                $paths[] = trim($path);
            }
        }

        return $paths;
    }

    /**
     * @param mixed|array<string, bool> $data
     * @return MarkdownConfig
     */
    private static function parseMarkdownConfig(mixed $data): MarkdownConfig
    {
        if (!is_array($data)) {
            return new MarkdownConfig();
        }

        $constructorArgs = [];

        if (array_key_exists('tables', $data)) {
            $constructorArgs['tables'] = (bool) $data['tables'];
        }
        if (array_key_exists('strikethrough', $data)) {
            $constructorArgs['strikethrough'] = (bool) $data['strikethrough'];
        }
        if (array_key_exists('tasklists', $data)) {
            $constructorArgs['tasklists'] = (bool) $data['tasklists'];
        }
        if (array_key_exists('url_autolinks', $data)) {
            $constructorArgs['urlAutolinks'] = (bool) $data['url_autolinks'];
        }
        if (array_key_exists('email_autolinks', $data)) {
            $constructorArgs['emailAutolinks'] = (bool) $data['email_autolinks'];
        }
        if (array_key_exists('www_autolinks', $data)) {
            $constructorArgs['wwwAutolinks'] = (bool) $data['www_autolinks'];
        }
        if (array_key_exists('collapse_whitespace', $data)) {
            $constructorArgs['collapseWhitespace'] = (bool) $data['collapse_whitespace'];
        }
        if (array_key_exists('latex_math', $data)) {
            $constructorArgs['latexMath'] = (bool) $data['latex_math'];
        }
        if (array_key_exists('wikilinks', $data)) {
            $constructorArgs['wikilinks'] = (bool) $data['wikilinks'];
        }
        if (array_key_exists('underline', $data)) {
            $constructorArgs['underline'] = (bool) $data['underline'];
        }
        if (array_key_exists('admonitions', $data)) {
            $constructorArgs['admonitions'] = (bool) $data['admonitions'];
        }
        if (array_key_exists('no_html_blocks', $data)) {
            $constructorArgs['noHtmlBlocks'] = (bool) $data['no_html_blocks'];
        }
        if (array_key_exists('no_html_spans', $data)) {
            $constructorArgs['noHtmlSpans'] = (bool) $data['no_html_spans'];
        }
        if (array_key_exists('permissive_atx_headers', $data)) {
            $constructorArgs['permissiveAtxHeaders'] = (bool) $data['permissive_atx_headers'];
        }
        if (array_key_exists('no_indented_code_blocks', $data)) {
            $constructorArgs['noIndentedCodeBlocks'] = (bool) $data['no_indented_code_blocks'];
        }
        if (array_key_exists('hard_soft_breaks', $data)) {
            $constructorArgs['hardSoftBreaks'] = (bool) $data['hard_soft_breaks'];
        }

        if (array_key_exists('insert', $data)) {
            $constructorArgs['insert'] = (bool) $data['insert'];
        }

        return new MarkdownConfig(...$constructorArgs);
    }

    private static function parseSearchConfig(mixed $data): ?SearchConfig
    {
        if ($data === null || $data === false) {
            return null;
        }

        if ($data === true) {
            return new SearchConfig();
        }

        if (!is_array($data)) {
            return new SearchConfig();
        }

        /** @var array{full_text?: mixed, results?: scalar} $data */

        return new SearchConfig(
            fullText: (bool) ($data['full_text'] ?? false),
            results: (int) ($data['results'] ?? 10),
        );
    }

    /**
     * @param array<mixed, mixed> $data
     */
    private static function parseI18nConfig(array $data, string $filePath): I18nConfig
    {
        if (!isset($data['languages'])) {
            throw self::invalidLanguages($filePath);
        }

        if (!is_array($data['languages']) || !array_is_list($data['languages'])) {
            throw self::invalidLanguages($filePath);
        }

        $languages = [];
        foreach ($data['languages'] as $language) {
            if (!is_string($language)) {
                throw self::invalidLanguages($filePath);
            }

            $language = trim($language);
            if ($language === '') {
                throw self::invalidLanguages($filePath);
            }

            $languages[] = $language;
        }

        $languages = array_values(array_unique($languages));
        if ($languages === []) {
            throw self::invalidLanguages($filePath);
        }

        return new I18nConfig(languages: $languages, defaultLanguage: $languages[0]);
    }

    private static function invalidLanguages(string $filePath): InvalidContentConfigException
    {
        return new InvalidContentConfigException(
            'The "languages" option in site configuration must be a non-empty list of language codes.',
            $filePath,
            implode("\n", [
                'Add at least one language to content/config.yaml:',
                'languages: [en]',
                'For multiple languages, put the default language first:',
                'languages: [en, ru]',
                'If you currently have i18n.languages, move it to the top-level languages option.',
            ]),
        );
    }

    private static function parseRelatedConfig(mixed $data): ?RelatedConfig
    {
        if ($data === null || $data === false) {
            return null;
        }

        if ($data === true) {
            return new RelatedConfig();
        }

        if (!is_array($data)) {
            return new RelatedConfig();
        }

        /** @var array{limit?: scalar, tag_weight?: scalar, category_weight?: scalar, same_collection_only?: mixed} $data */

        return new RelatedConfig(
            limit: (int) ($data['limit'] ?? 5),
            tagWeight: (int) ($data['tag_weight'] ?? 2),
            categoryWeight: (int) ($data['category_weight'] ?? 3),
            sameCollectionOnly: (bool) ($data['same_collection_only'] ?? true),
        );
    }

    private static function parseRobotsTxtConfig(mixed $data): RobotsTxtConfig
    {
        if ($data === null) {
            return new RobotsTxtConfig();
        }

        if (!is_array($data)) {
            return new RobotsTxtConfig(generate: (bool) $data);
        }

        $generate = (bool) ($data['generate'] ?? true);
        if (!$generate) {
            return new RobotsTxtConfig(generate: false);
        }

        /** @var array{generate?: mixed, rules?: mixed} $data */
        $rules = [];
        $rulesData = $data['rules'] ?? [];
        $rulesData = is_array($rulesData) ? $rulesData : [];
        foreach ($rulesData as $ruleData) {
            if (!is_array($ruleData)) {
                continue;
            }
            $allow = ValueNormalizer::stringList($ruleData['allow'] ?? null);
            $disallow = ValueNormalizer::stringList($ruleData['disallow'] ?? null);
            $userAgent = ValueNormalizer::string($ruleData['user_agent'] ?? '*', '*');
            $crawlDelay = $ruleData['crawl_delay'] ?? null;
            $rules[] = new RobotsTxtRule(
                userAgent: $userAgent,
                allow: $allow,
                disallow: $disallow,
                crawlDelay: is_scalar($crawlDelay) ? (int) $crawlDelay : null,
            );
        }

        return new RobotsTxtConfig(generate: true, rules: $rules);
    }

    private static function parseAssetConfig(mixed $data): AssetConfig
    {
        if ($data === null) {
            return new AssetConfig();
        }

        if (!is_array($data)) {
            return new AssetConfig(fingerprint: (bool) $data);
        }

        return new AssetConfig(
            fingerprint: (bool) ($data['fingerprint'] ?? true),
        );
    }
}

<?php

declare(strict_types=1);

namespace YiiPress\Content\Model;

final readonly class SiteConfig
{
    /**
     * @param list<string> $taxonomies
     * @param array<string, mixed> $params
     * @param array<string, mixed> $data
     * @param list<string> $lifecyclePlugins
     * @param list<SiteIcon> $icons
     */
    public function __construct(
        public string $title,
        public string $description,
        public string $baseUrl,
        public string $defaultLanguage,
        public string $charset,
        public string $defaultAuthor,
        public string $dateFormat,
        public int $entriesPerPage,
        public string $permalink,
        public array $taxonomies,
        public array $params,
        public MarkdownConfig $markdown = new MarkdownConfig(),
        public string $theme = '',
        public string $highlightTheme = '',
        public string $image = '',
        public string $twitterSite = '',
        public RobotsTxtConfig $robotsTxt = new RobotsTxtConfig(),
        public bool $toc = true,
        public ?SearchConfig $search = null,
        public AssetConfig $assets = new AssetConfig(),
        public ?RelatedConfig $related = null,
        public ?I18nConfig $i18n = null,
        public bool $lastUpdated = false,
        public ?string $editPageUrl = null,
        public ?string $reportIssueUrl = null,
        public bool $authorPages = false,
        public bool $minify = true,
        public array $data = [],
        public ProcessorConfig $processors = new ProcessorConfig(),
        public array $icons = [],
        public array $lifecyclePlugins = [],
    ) {}

    public function searchResults(): int
    {
        return $this->search->results ?? 10;
    }

    public function defaultContentLanguage(): string
    {
        return $this->i18n->defaultLanguage ?? $this->defaultLanguage;
    }

    /** @return list<string> */
    public function contentLanguages(): array
    {
        return $this->i18n->languages ?? [$this->defaultLanguage];
    }
}

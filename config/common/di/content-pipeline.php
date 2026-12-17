<?php

declare(strict_types=1);

use YiiPress\Build\TemplateResolver;
use YiiPress\Build\ThemeRegistry;
use YiiPress\Console\BuildCommand;
use YiiPress\Console\CheckCommand;
use YiiPress\Console\CleanCommand;
use YiiPress\Console\GetProcessorCommand;
use YiiPress\Console\GetThemeCommand;
use YiiPress\Console\InitContentCommand;
use YiiPress\Console\InitPluginCommand;
use YiiPress\Console\InitThemeCommand;
use YiiPress\Console\NewCommand;
use YiiPress\Console\RecoverExtensionsCommand;
use YiiPress\Console\RemoveProcessorCommand;
use YiiPress\Console\RemoveThemeCommand;
use YiiPress\Console\RestoreExtensionsCommand;
use YiiPress\Console\UpdateProcessorCommand;
use YiiPress\Console\UpdateThemeCommand;
use YiiPress\Console\WorkerCommand;
use YiiPress\Extension\Http\AvailableHttpClient;
use YiiPress\Processor\ContentProcessorPipeline;
use YiiPress\Processor\LatexMath\LatexMathProcessor;
use YiiPress\Processor\Mermaid\MermaidProcessor;
use YiiPress\Processor\OEmbed\OEmbedProcessor;
use YiiPress\Processor\Question\QuestionProcessor;
use YiiPress\Processor\Shortcode\CodeGroupProcessor;
use YiiPress\Processor\Shortcode\TweetProcessor;
use YiiPress\Processor\Shortcode\VimeoProcessor;
use YiiPress\Processor\Shortcode\YouTubeProcessor;
use YiiPress\Processor\MarkdownProcessor;
use YiiPress\Processor\RootRelativeLinkProcessor;
use YiiPress\Processor\SyntaxHighlightProcessor;
use YiiPress\Processor\TagLinkProcessor;
use YiiPress\Processor\Toc\TocProcessor;
use Psr\EventDispatcher\EventDispatcherInterface;
use Yiisoft\Definitions\Reference;

$workingDirectory = getcwd() ?: dirname(__DIR__, 3);

return [
    'questionRenderer' => static fn(QuestionProcessor $processor): QuestionProcessor => $processor->withRendering(),
    'codeGroupRenderer' => static fn(CodeGroupProcessor $processor): CodeGroupProcessor => $processor->withRendering(),
    OEmbedProcessor::class => [
        'class' => OEmbedProcessor::class,
        '__construct()' => [
            Reference::to(YouTubeProcessor::class),
            Reference::to(VimeoProcessor::class),
            Reference::to(TweetProcessor::class),
        ],
    ],
    'contentPipeline' => [
        'class' => ContentProcessorPipeline::class,
        '__construct()' => [
            Reference::to(YouTubeProcessor::class),
            Reference::to(VimeoProcessor::class),
            Reference::to(TweetProcessor::class),
            Reference::to(OEmbedProcessor::class),
            // Preserve code-group shortcode metadata before Markdown, then render it after syntax highlighting.
            Reference::to(CodeGroupProcessor::class),
            // Preserve question shortcode metadata before Markdown.
            Reference::to(QuestionProcessor::class),
            Reference::to(MarkdownProcessor::class),
            // Render preserved oEmbed HTML after Markdown.
            Reference::to(OEmbedProcessor::class),
            // Rebase root-relative links from Markdown and raw HTML onto the current page.
            Reference::to(RootRelativeLinkProcessor::class),
            Reference::to(LatexMathProcessor::class),
            Reference::to(TagLinkProcessor::class),
            Reference::to(MermaidProcessor::class),
            Reference::to(SyntaxHighlightProcessor::class),
            // Complete the second code-group pass using the rendered, highlighted code blocks.
            Reference::to('codeGroupRenderer'),
            // Render preserved question shortcodes after the later processors.
            Reference::to('questionRenderer'),
            Reference::to(TocProcessor::class),
        ],
    ],
    'feedPipeline' => [
        'class' => ContentProcessorPipeline::class,
        '__construct()' => [
            // Preserve question shortcode metadata before Markdown.
            Reference::to(QuestionProcessor::class),
            Reference::to(MarkdownProcessor::class),
            // Make root-relative links absolute with the base_url path.
            Reference::to(RootRelativeLinkProcessor::class),
            Reference::to(TagLinkProcessor::class),
            // Render preserved question shortcodes after the later processors.
            Reference::to('questionRenderer'),
        ],
    ],
    BuildCommand::class => [
        '__construct()' => [
            'rootPath' => $workingDirectory,
            'contentPipeline' => Reference::to('contentPipeline'),
            'feedPipeline' => Reference::to('feedPipeline'),
            'themeRegistry' => Reference::to(ThemeRegistry::class),
            'templateResolver' => Reference::to(TemplateResolver::class),
            'eventDispatcher' => Reference::to(EventDispatcherInterface::class),
        ],
    ],
    WorkerCommand::class => [
        '__construct()' => [
            'rootPath' => $workingDirectory,
            'contentPipeline' => Reference::to('contentPipeline'),
            'feedPipeline' => Reference::to('feedPipeline'),
            'themeRegistry' => Reference::to(ThemeRegistry::class),
            'templateResolver' => Reference::to(TemplateResolver::class),
            'eventDispatcher' => Reference::to(EventDispatcherInterface::class),
        ],
    ],
    CheckCommand::class => [
        '__construct()' => [
            'rootPath' => $workingDirectory,
        ],
    ],
    GetProcessorCommand::class => [
        '__construct()' => [
            'rootPath' => $workingDirectory,
            'http' => Reference::to(AvailableHttpClient::class),
        ],
    ],
    GetThemeCommand::class => [
        '__construct()' => [
            'rootPath' => $workingDirectory,
            'http' => Reference::to(AvailableHttpClient::class),
        ],
    ],
    RecoverExtensionsCommand::class => [
        '__construct()' => [
            'rootPath' => $workingDirectory,
        ],
    ],
    RestoreExtensionsCommand::class => [
        '__construct()' => [
            'rootPath' => $workingDirectory,
            'http' => Reference::to(AvailableHttpClient::class),
        ],
    ],
    UpdateProcessorCommand::class => [
        '__construct()' => [
            'rootPath' => $workingDirectory,
            'http' => Reference::to(AvailableHttpClient::class),
        ],
    ],
    UpdateThemeCommand::class => [
        '__construct()' => [
            'rootPath' => $workingDirectory,
            'http' => Reference::to(AvailableHttpClient::class),
        ],
    ],
    RemoveProcessorCommand::class => [
        '__construct()' => [
            'rootPath' => $workingDirectory,
        ],
    ],
    RemoveThemeCommand::class => [
        '__construct()' => [
            'rootPath' => $workingDirectory,
        ],
    ],
    CleanCommand::class => [
        '__construct()' => [
            'rootPath' => $workingDirectory,
        ],
    ],
    InitContentCommand::class => [
        '__construct()' => [
            'rootPath' => $workingDirectory,
        ],
    ],
    NewCommand::class => [
        '__construct()' => [
            'rootPath' => $workingDirectory,
        ],
    ],
    InitPluginCommand::class => [
        '__construct()' => [
            'rootPath' => $workingDirectory,
        ],
    ],
    InitThemeCommand::class => [
        '__construct()' => [
            'rootPath' => $workingDirectory,
            'themeRegistry' => Reference::to(ThemeRegistry::class),
        ],
    ],
];

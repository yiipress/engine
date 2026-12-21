<?php

declare(strict_types=1);

namespace YiiPress\Console;

use YiiPress\Build\AuthorPageWriter;
use YiiPress\Build\AssetFingerprintManifest;
use YiiPress\Build\BuildCache;
use YiiPress\Build\BuildManifest;
use YiiPress\Build\BuildDiagnostics;
use YiiPress\Build\BuildProfile;
use YiiPress\Build\AssetFileWriter;
use YiiPress\Build\CollectionListingWriter;
use YiiPress\Build\ContentAssetCopier;
use YiiPress\Build\DateArchiveWriter;
use YiiPress\Build\NotFoundPageWriter;
use YiiPress\Build\NavigationPager;
use YiiPress\Build\ProjectThemeDiscovery;
use YiiPress\Build\RedirectPageWriter;
use YiiPress\Build\RobotsTxtGenerator;
use YiiPress\Build\SearchIndexGenerator;
use YiiPress\Build\ThemeAssetCopier;
use YiiPress\Build\FeedGenerator;
use YiiPress\Build\FeedWorkerJob;
use YiiPress\Build\FeedWriter;
use YiiPress\Build\DirectoryRemover;
use YiiPress\Build\SharedOutputCache;
use YiiPress\Build\FileWriter;
use YiiPress\Build\ParallelEntryWriter;
use YiiPress\Build\ParallelTaskRunner;
use YiiPress\Build\SitemapGenerator;
use YiiPress\Build\TemplateResolver;
use YiiPress\Build\TaxonomyPageWriter;
use YiiPress\Build\Theme;
use YiiPress\Build\ThemeRegistry;
use YiiPress\Build\WorkerJobInterface;
use YiiPress\Content\CrossReferenceResolver;
use YiiPress\Content\EntrySorter;
use YiiPress\Content\Model\Author;
use YiiPress\Content\Model\Collection;
use YiiPress\Content\Model\Entry;
use YiiPress\Content\Model\Navigation;
use YiiPress\Content\Model\ProcessorConfig;
use YiiPress\Content\Model\SiteConfig;
use YiiPress\Content\I18n\TranslationIndex;
use YiiPress\Content\Parser\ContentParser;
use YiiPress\Content\Parser\InvalidContentConfigException;
use YiiPress\Content\PermalinkResolver;
use YiiPress\Content\Related\RelatedIndex;
use YiiPress\Content\TaxonomyCollector;
use YiiPress\Environment;
use YiiPress\Hook\BuildContext;
use YiiPress\Hook\BuildFinishedEvent;
use YiiPress\Hook\BuildStartedEvent;
use YiiPress\I18n\UiText;
use YiiPress\Hook\ProjectEventDispatcher;
use YiiPress\Processor\ContentProcessorPipeline;
use YiiPress\Processor\ProjectProcessorConfigurator;
use YiiPress\Processor\SyntaxHighlightProcessor;
use YiiPress\RuntimePaths;
use DateTimeImmutable;
use FilesystemIterator;
use FilesystemIterator as BaseFilesystemIterator;
use Psr\EventDispatcher\EventDispatcherInterface;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use UnexpectedValueException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Yiisoft\FriendlyException\FriendlyExceptionInterface;
use Yiisoft\Yii\Console\ExitCode;

use function count;
use function dirname;
use function array_keys;
use function array_filter;
use function array_unique;
use function array_values;
use function ctype_digit;
use function explode;
use function file_get_contents;
use function glob;
use function hash;
use function hrtime;
use function implode;
use function is_array;
use function is_file;
use function is_readable;
use function max;
use function memory_get_peak_usage;
use function min;
use function number_format;
use function pathinfo;
use function phpversion;
use function preg_match;
use function range;
use function realpath;
use function shell_exec;
use function round;
use function sort;
use function sprintf;
use function str_ends_with;
use function str_starts_with;
use function strtolower;
use function substr;
use function strlen;
use function trim;
use function usort;
use function yaml_parse;

#[AsCommand(
    name: 'build',
    description: 'Generates static HTML content from source files',
)]
final class BuildCommand extends Command
{
    private const int MAX_AUTO_WORKERS = 4;
    private const string OUTPUT_MARKER_FILE = '.yiipress-build';

    public function __construct(
        private readonly string $rootPath,
        private readonly ContentProcessorPipeline $contentPipeline,
        private readonly ContentProcessorPipeline $feedPipeline,
        private readonly ThemeRegistry $themeRegistry,
        private readonly TemplateResolver $templateResolver,
        private readonly ?EventDispatcherInterface $eventDispatcher = null,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addUsage('--content-dir=content --output-dir=output');
        $this->addOption(
            'content-dir',
            'c',
            InputOption::VALUE_REQUIRED,
            'Path to the content directory',
            'content',
        );
        $this->addOption(
            'output-dir',
            'o',
            InputOption::VALUE_REQUIRED,
            'Path to the output directory',
            'output',
        );
        $this->addOption(
            'workers',
            'w',
            InputOption::VALUE_REQUIRED,
            'Number of parallel workers or "auto"',
            'auto',
        );
        $this->addOption(
            'no-cache',
            null,
            InputOption::VALUE_NONE,
            'Disable build cache',
        );
        $this->addOption(
            'drafts',
            null,
            InputOption::VALUE_NONE,
            'Include draft entries in the build',
        );
        $this->addOption(
            'future',
            null,
            InputOption::VALUE_NONE,
            'Include future-dated entries in the build',
        );
        $this->addOption(
            'dry-run',
            null,
            InputOption::VALUE_NONE,
            'Show what would be generated without writing files',
        );
        $this->addOption(
            'no-write',
            null,
            InputOption::VALUE_NONE,
            'Render the build without writing output files',
        );
        $this->addOption(
            'profile',
            null,
            InputOption::VALUE_NONE,
            'Print phase timings for build optimization work',
        );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $startedAt = hrtime(true);
        $rootPath = $this->rootPath;

        /** @var string $contentDirOption */
        $contentDirOption = $input->getOption('content-dir');
        $contentDir = $this->resolvePath($contentDirOption, $rootPath);

        /** @var string $outputDirOption */
        $outputDirOption = $input->getOption('output-dir');
        $outputDir = $this->resolvePath($outputDirOption, $rootPath);
        $finalOutputDir = $outputDir;
        $atomicOutputDir = null;

        /** @var string $workersOption */
        $workersOption = $input->getOption('workers');
        $autoWorkers = strtolower(trim($workersOption)) === 'auto';
        $workerCount = $autoWorkers ? $this->detectAutoWorkerCount() : max(1, (int) $workersOption);
        $noCache = (bool) $input->getOption('no-cache');
        $includeDrafts = $input->getOption('drafts') !== false ? (bool) $input->getOption('drafts') : Environment::isDev();
        $includeFuture = $input->getOption('future') !== false ? (bool) $input->getOption('future') : Environment::isDev();
        $dryRun = (bool) $input->getOption('dry-run');
        $noWrite = (bool) $input->getOption('no-write');
        $profile = new BuildProfile((bool) $input->getOption('profile'));
        $profile->start('prepare');

        if (!is_dir($contentDir)) {
            $output->writeln("<error>Content directory not found: $contentDir</error>");
            return ExitCode::DATAERR;
        }

        new ProjectThemeDiscovery()->register($this->themeRegistry, $rootPath . '/themes');

        $localTemplatesDir = $contentDir . '/templates';
        if (is_dir($localTemplatesDir)) {
            $this->themeRegistry->register(new Theme('local', $localTemplatesDir));
        }

        $parser = new ContentParser();
        try {
            $siteConfig = $parser->parseSiteConfig($contentDir);
            $this->configureProjectProcessors($contentDir, $siteConfig);
            $eventDispatcher = ProjectEventDispatcher::load($contentDir, $siteConfig->lifecyclePlugins, $this->eventDispatcher);
        } catch (FriendlyExceptionInterface $e) {
            $this->writeFriendlyException($output, $e);
            $this->writeProfile($output, $profile);

            return ExitCode::DATAERR;
        }

        $contentAssetCopier = new ContentAssetCopier();
        $themeAssetCopier = new ThemeAssetCopier();
        $contentAssetMappings = $contentAssetCopier->mappings($contentDir);
        $themeAssetMappings = $themeAssetCopier->mappings($this->themeRegistry);
        $pipelineAssetMappings = $this->contentPipeline->collectAssetFiles();
        $allAssetMappings = $contentAssetMappings + $themeAssetMappings + $pipelineAssetMappings;
        $rendererVersion = phpversion('mdparser') . ':' . phpversion('highlighter')
            . ':' . SyntaxHighlightProcessor::OUTPUT_VERSION;
        $sharedScope = [
            $contentDir,
            $siteConfig,
            $includeDrafts,
            $includeFuture,
            $this->templateResolver->templateDirs(),
            $rendererVersion,
        ];
        $sharedOutputs = (!$dryRun && !$noWrite)
            ? new SharedOutputCache(RuntimePaths::cachePath($rootPath) . '/shared-output-' . hash('xxh128', $outputDir) . '.json', $outputDir)
            : null;
        // Without a trustworthy output inventory, use atomic full replacement to remove stale pages.
        $repairOutput = $sharedOutputs !== null && !$sharedOutputs->valid()
            && is_file($outputDir . '/.yiipress-build');
        $trackedDirectories = [];
        $manifest = null;
        $changedSourceFiles = null;
        $incremental = false;
        $configFiles = [];
        $allSourceFiles = [];

        if (!$dryRun && !$noWrite && !$noCache) {
            $manifestPath = RuntimePaths::cachePath($rootPath) . '/build-manifest-' . hash('xxh128', $outputDir) . '.json';
            $manifest = new BuildManifest($manifestPath);
            $manifest->load();
            $canUseManifestInventory = ($sharedOutputs?->matchesScope($sharedScope) ?? false) && $manifest->sourceFiles() !== [] && $manifest->hasTrackedDirectories() && !$manifest->trackedDirectoriesChanged();

            if ($canUseManifestInventory) {
                $configFiles = $manifest->configFiles();
                $allSourceFiles = $manifest->sourceFiles();
            } else {
                $sourceInventory = $this->collectSourceInventory(
                    $contentDir,
                    array_keys($allAssetMappings),
                    $siteConfig,
                );
                $configFiles = $sourceInventory['configFiles'];
                $allSourceFiles = $sourceInventory['allSourceFiles'];
            }

            $configChanged = $repairOutput || !$sharedOutputs?->matchesScope($sharedScope)
                || $configFiles !== $manifest->configFiles()
                || array_any($configFiles, fn($configFile) => $manifest->isChanged($configFile));
            $fullRebuildReason = 'config changed';

            if (!$configChanged) {
                $changedSourceFiles = array_values(array_unique([
                    ...$manifest->changedFiles($allSourceFiles),
                    ...$manifest->missingOutputFiles($allSourceFiles),
                ]));

                $assetSourceFileSet = array_fill_keys(array_keys($allAssetMappings), true);
                $assetChanged = array_any($changedSourceFiles, static fn(string $sourceFile): bool => isset($assetSourceFileSet[$sourceFile]));
                if ($assetChanged && $this->assetFingerprintEnabled($contentDir)) {
                    $changedSourceFiles = null;
                    $fullRebuildReason = 'assets changed';
                }
            }

            $staleOutputs = $manifest->removedOutputs($allSourceFiles);

            foreach ($staleOutputs as $staleFile) {
                $this->removeOutputFile($staleFile, $outputDir);
            }

            if ($changedSourceFiles === [] && $staleOutputs === [] && $sharedOutputs->complete()) {
                $output->writeln('<info>No changes detected, nothing to build.</info>');
                try {
                    $this->writeOutputMarker($outputDir);
                } catch (RuntimeException $e) {
                    $output->writeln('<error>' . OutputFormatter::escape($e->getMessage()) . '</error>');
                    $this->writeProfile($output, $profile);

                    return ExitCode::DATAERR;
                }
                $this->writeProfile($output, $profile);
                return ExitCode::OK;
            }

            $trackedDirectories = $this->collectTrackedDirectories($contentDir);
            foreach ($this->themeRegistry->all() as $theme) {
                $trackedDirectories += $this->collectTrackedDirectories($theme->path);
            }

            if ($changedSourceFiles !== null) {
                $incremental = true;
                $output->writeln(
                    '<info>Incremental build'
                    . $this->workerMessageSuffix($workerCount, false)
                    . ' (' . count($changedSourceFiles) . ' changed)...</info>',
                );
            } else {
                $output->writeln(
                    '<info>Full rebuild'
                    . $this->workerMessageSuffix($workerCount, false)
                    . ' (' . $fullRebuildReason . ')...</info>',
                );
            }

            if (!is_dir($outputDir) && !mkdir($outputDir, 0o755, true) && !is_dir($outputDir)) {
                throw new RuntimeException(sprintf('Directory "%s" was not created', $outputDir));
            }
        } elseif (!$dryRun) {
            $output->writeln(
                $noWrite
                ? '<info>Rendering without writing output' . $this->workerMessageSuffix($workerCount, false) . '...</info>'
                : '<info>Rendering and writing output' . $this->workerMessageSuffix($workerCount, false) . '...</info>',
            );
        }

        try {
            if ($manifest !== null && $allSourceFiles === []) {
                $sourceInventory = $this->collectSourceInventory(
                    $contentDir,
                    array_keys($allAssetMappings),
                    $siteConfig,
                );
                $configFiles = $sourceInventory['configFiles'];
                $allSourceFiles = $sourceInventory['allSourceFiles'];
            }

            $output->writeln('<info>Parsing content...</info>');
            $profile->switchTo('parse content');

            try {
                $navigation = $parser->parseNavigation($contentDir);
                $collections = $parser->parseCollections($contentDir);
                $rootCollection = $parser->parseRootCollection($contentDir);
                $authors = iterator_to_array($parser->parseAuthors($contentDir));
            } catch (FriendlyExceptionInterface $e) {
                $this->writeFriendlyException($output, $e);
                $this->writeProfile($output, $profile);

                return ExitCode::DATAERR;
            }

            $assetManifest = null;

            if ($siteConfig->assets->fingerprint) {
                $assetManifest = new AssetFingerprintManifest();
                foreach ($allAssetMappings as $sourcePath => $logicalPath) {
                    $assetManifest->register($logicalPath, $sourcePath);
                }
            }

            $output->writeln("  Site: <comment>$siteConfig->title</comment>");
            $output->writeln('  Collections: <comment>' . count($collections) . '</comment>');
            $output->writeln('  Authors: <comment>' . count($authors) . '</comment>');
            $output->writeln('  Menus: <comment>' . count($navigation->menuNames()) . '</comment>');

            if ($dryRun) {
                try {
                    $exitCode = $this->dryRun($output, $parser, $siteConfig, $collections, $authors, $contentDir, $outputDir, $includeDrafts, $includeFuture);
                } catch (FriendlyExceptionInterface $e) {
                    $this->writeFriendlyException($output, $e);
                    $this->writeProfile($output, $profile);

                    return ExitCode::DATAERR;
                }
                $this->writeProfile($output, $profile);
                return $exitCode;
            }

            if (!$noWrite && ($noCache || $repairOutput)) {
                try {
                    $atomicOutputDir = $this->prepareOutputDir($outputDir);
                    if ($atomicOutputDir !== null) {
                        $outputDir = $atomicOutputDir;
                    }
                } catch (RuntimeException $e) {
                    $output->writeln('<error>' . OutputFormatter::escape($e->getMessage()) . '</error>');
                    $this->writeProfile($output, $profile);
                    return ExitCode::DATAERR;
                }
            }

            $customDependencies = $siteConfig->lifecyclePlugins !== [] || $this->collectProjectProcessorFiles($contentDir, $siteConfig->processors) !== [];
            foreach ($this->templateResolver->templateDirs() as $templateDir) {
                if ($templateDir !== $rootPath . '/themes/minimal') {
                    $customDependencies = true;
                }
            }
            $sharedOutputs?->begin(
                $outputDir,
                $sharedScope,
                [$siteConfig, $navigation, $authors, $assetManifest?->signature()],
                $incremental && !$customDependencies,
            );
            if ($noCache) {
                // The source manifest is not updated in this mode. Leave shared state invalid
                // so a later normal build cannot mistake the old source inventory for this output.
                $sharedOutputs = null;
            }

            $buildContext = new BuildContext(
                rootPath: $rootPath,
                contentDir: $contentDir,
                outputDir: $outputDir,
                workerCount: $workerCount,
                noCache: $noCache,
                includeDrafts: $includeDrafts,
                includeFuture: $includeFuture,
                dryRun: $dryRun,
                noWrite: $noWrite,
            );

            $eventDispatcher?->dispatch(new BuildStartedEvent($buildContext, $siteConfig, $navigation, $collections, $authors));

            /** @var array<string, list<Entry>> $rawEntriesByCollection */
            $rawEntriesByCollection = [];
            $fileToPermalink = [];
            $permalinkSources = [];
            $aliasRedirectTasks = [];
            $aliasOutputsBySource = [];
            $now = new DateTimeImmutable();

            try {
                foreach ($collections as $collectionName => $collection) {
                    $collectionEntries = [];
                    foreach ($parser->parseEntries($contentDir, $collectionName) as $entry) {
                        $sourcePath = $entry->filePath;
                        if ($entry->title === '') {
                            $output->writeln('<error>  Skipping ' . $sourcePath . ': no title found</error>');
                            if ($manifest !== null) {
                                $this->removeStaleOutputs($manifest->replace($sourcePath, []), $outputDir);
                            }
                            continue;
                        }
                        $collectionEntries[] = $entry;
                        $relativePath = substr($sourcePath, strlen($contentDir) + 1);
                        $permalink = PermalinkResolver::resolve($entry, $collection, $siteConfig->i18n);
                        $this->validatePermalink($permalink, $sourcePath);
                        if ($this->shouldGenerateEntry($entry, $includeDrafts, $includeFuture, $now)) {
                            $this->registerPermalink($permalinkSources, $permalink, $sourcePath);
                            foreach ($entry->aliases as $alias) {
                                $this->registerAliasPermalink($permalinkSources, $this->normalizeAliasPermalink($alias), $sourcePath);
                            }
                        }
                        $fileToPermalink[$relativePath] = $permalink;
                    }
                    $rawEntriesByCollection[$collectionName] = $collectionEntries;
                }

                $standalonePages = [];
                foreach ($parser->parseStandalonePages($contentDir) as $page) {
                    $sourcePath = $page->filePath;
                    if ($page->title === '') {
                        $output->writeln('<error>  Skipping ' . $sourcePath . ': no title found</error>');
                        if ($manifest !== null) {
                            $this->removeStaleOutputs($manifest->replace($sourcePath, []), $outputDir);
                        }
                        continue;
                    }
                    $standalonePages[] = $page;
                    $relativePath = substr($sourcePath, strlen($contentDir) + 1);
                    $basePermalink = $page->permalink !== '' ? $page->permalink : '/' . $page->slug . '/';
                    $permalink = PermalinkResolver::applyLanguagePrefix($basePermalink, $page->language, $siteConfig->i18n);
                    $this->validatePermalink($permalink, $sourcePath);
                    if ($this->shouldGenerateEntry($page, $includeDrafts, $includeFuture, $now)) {
                        $this->registerPermalink($permalinkSources, $permalink, $sourcePath);
                        foreach ($page->aliases as $alias) {
                            $this->registerAliasPermalink($permalinkSources, $this->normalizeAliasPermalink($alias), $sourcePath);
                        }
                    }
                    $fileToPermalink[$relativePath] = $permalink;
                }
            } catch (FriendlyExceptionInterface $e) {
                $this->writeFriendlyException($output, $e);
                $this->writeProfile($output, $profile);

                return ExitCode::DATAERR;
            }

            $crossRefResolver = new CrossReferenceResolver($fileToPermalink);

            $profile->switchTo('diagnostics');
            $changedSet = $changedSourceFiles !== null ? array_flip($changedSourceFiles) : null;
            $diagnostics = new BuildDiagnostics($contentDir, $fileToPermalink, $siteConfig, $authors);
            foreach ($rawEntriesByCollection as $entries) {
                foreach ($entries as $entry) {
                    $sourcePath = $entry->filePath;
                    if ($changedSet !== null && !isset($changedSet[$sourcePath])) {
                        continue;
                    }
                    $diagnostics->check($entry);
                }
            }
            foreach ($standalonePages as $page) {
                $sourcePath = $page->filePath;
                if ($changedSet !== null && !isset($changedSet[$sourcePath])) {
                    continue;
                }
                $diagnostics->check($page);
            }
            foreach ($diagnostics->warnings() as $warning) {
                $output->writeln("<comment>  ⚠ $warning</comment>");
            }

            $profile->switchTo('prepare entry tasks');
            $allTasks = [];
            $redirectTasks = [];
            $entriesByCollection = [];
            $outputClaims = [];
            foreach ($collections as $collectionName => $collection) {
                $filtered = [];
                foreach ($rawEntriesByCollection[$collectionName] as $entry) {
                    if (!$includeDrafts && $entry->draft) {
                        continue;
                    }
                    if (!$includeFuture && $entry->date !== null && $entry->date > $now) {
                        continue;
                    }

                    $sourcePath = $entry->filePath;
                    $relativePath = substr($sourcePath, strlen($contentDir) + 1);
                    $permalink = $fileToPermalink[$relativePath];
                    try {
                        $filePath = $this->outputFilePath($outputDir, $permalink);
                    } catch (RuntimeException $e) {
                        $output->writeln('<error>' . OutputFormatter::escape($e->getMessage()) . '</error>');
                        $this->writeProfile($output, $profile);
                        return ExitCode::DATAERR;
                    }
                    $outputClaims[] = ['filePath' => $filePath, 'permalink' => $permalink, 'sourcePath' => $sourcePath];

                    if ($entry->redirectTo !== '') {
                        $redirectTasks[] = ['entry' => $entry, 'filePath' => $filePath, 'permalink' => $permalink, 'sourcePath' => $sourcePath];
                        foreach ($entry->aliases as $alias) {
                            $aliasPermalink = $this->normalizeAliasPermalink($alias);
                            $aliasFilePath = $this->aliasFilePath($outputDir, $aliasPermalink);
                            $aliasRedirectTasks[] = [
                                'entry' => $entry,
                                'filePath' => $aliasFilePath,
                                'permalink' => $aliasPermalink,
                                'sourcePath' => $sourcePath,
                            ];
                            $aliasOutputsBySource[$sourcePath][] = $aliasFilePath;
                        }
                        continue;
                    }

                    $filtered[] = $entry;
                    foreach ($entry->aliases as $alias) {
                        $aliasPermalink = $this->normalizeAliasPermalink($alias);
                        $aliasFilePath = $this->aliasFilePath($outputDir, $aliasPermalink);
                        $aliasRedirectTasks[] = [
                            'entry' => $entry->withRedirectTo($permalink),
                            'filePath' => $aliasFilePath,
                            'permalink' => $aliasPermalink,
                            'sourcePath' => $sourcePath,
                        ];
                        $aliasOutputsBySource[$sourcePath][] = $aliasFilePath;
                    }
                    $allTasks[] = [
                        'entry' => $entry,
                        'filePath' => $filePath,
                        'permalink' => $permalink,
                        'sourcePath' => $sourcePath,
                    ];
                }
                $entriesByCollection[$collectionName] = EntrySorter::sort($filtered, $collection);
            }

            foreach ($standalonePages as $page) {
                if (!$includeDrafts && $page->draft) {
                    continue;
                }
                if (!$includeFuture && $page->date !== null && $page->date > $now) {
                    continue;
                }

                $basePermalink = $page->permalink !== '' ? $page->permalink : '/' . $page->slug . '/';
                $permalink = PermalinkResolver::applyLanguagePrefix($basePermalink, $page->language, $siteConfig->i18n);
                $outputClaims[] = [
                    'filePath' => $outputDir . $permalink . 'index.html',
                    'permalink' => $permalink,
                    'sourcePath' => $page->filePath,
                ];
            }

            $duplicateOutputClaims = $this->duplicateOutputClaims($outputClaims, $contentDir);
            foreach ($duplicateOutputClaims as $message) {
                $output->writeln('<error>  ' . OutputFormatter::escape($message) . '</error>');
            }
            if ($duplicateOutputClaims !== []) {
                $this->writeProfile($output, $profile);
                return ExitCode::DATAERR;
            }

            foreach ($allTasks as $index => $task) {
                $collection = $collections[$task['entry']->collection] ?? null;
                if ($collection !== null) {
                    $allTasks[$index] = $this->withNavigationPager($task, $collection, $siteConfig, $navigation);
                }
            }

            $rebuildEntryDependencies = ($sharedOutputs?->referencesChanged($crossRefResolver->signature()) ?? false) || $customDependencies || $siteConfig->related !== null || count($siteConfig->contentLanguages()) > 1
                || array_any($collections, static fn(Collection $collection): bool => $collection->navigationPager)
                || ($staleOutputs ?? []) !== [];
            if ($rebuildEntryDependencies) {
                $changedSet = null;
            }

            $cache = null;
            if (!$noCache && !$noWrite && !$rebuildEntryDependencies) {
                $cacheDir = RuntimePaths::cachePath($rootPath) . '/build';
                $cache = new BuildCache($cacheDir, $this->templateResolver->templateDirs(), $rendererVersion);
            }

            $recordedSources = $manifest?->entries() ?? [];
            if ($changedSet !== null) {
                $tasksToWrite = array_values(array_filter(
                    $allTasks,
                    static fn(array $task) => isset($changedSet[$task['sourcePath']]) || ($recordedSources[$task['sourcePath']]['outputs'] ?? []) === [],
                ));
            } else {
                $tasksToWrite = $allTasks;
            }

            $indexedEntries = [];
            foreach ($entriesByCollection as $entries) {
                foreach ($entries as $entry) {
                    $relative = substr($entry->filePath, strlen($contentDir) + 1);
                    $indexedEntries[] = ['entry' => $entry, 'permalink' => $fileToPermalink[$relative] ?? ''];
                }
            }

            $relatedIndex = $siteConfig->related !== null
                ? new RelatedIndex($indexedEntries, $siteConfig->related)
                : null;

            $translationIndex = $siteConfig->i18n !== null
                ? new TranslationIndex($indexedEntries, $siteConfig->i18n)
                : null;

            $writer = new ParallelEntryWriter($this->contentPipeline, $this->templateResolver, $cache, $assetManifest, $relatedIndex, $translationIndex, $eventDispatcher);
            $effectiveEntryWorkerCount = $writer->workerCountFor(count($tasksToWrite), $workerCount);
            $profile->switchTo('write entries');
            $entriesWritten = $writer->write($siteConfig, $tasksToWrite, $contentDir, $workerCount, $navigation, $crossRefResolver, $authors, $noWrite);

            $output->writeln(
                '  Entries ' . ($noWrite ? 'rendered' : 'written') . ": <comment>$entriesWritten</comment>"
                . ($incremental ? ' (of ' . count($allTasks) . ' total)' : '')
                . ' using <comment>' . $effectiveEntryWorkerCount . '</comment> '
                . ($effectiveEntryWorkerCount === 1 ? 'worker' : 'workers')
                . ($autoWorkers ? ' (auto)' : ''),
            );

            $profile->switchTo('write redirects');
            /** @var RedirectPageWriter|null $redirectWriter */
            $redirectWriter = null;
            if ($redirectTasks !== []) {
                $redirectWriter = new RedirectPageWriter();
                foreach ($redirectTasks as $task) {
                    $language = $task['entry']->language !== '' ? $task['entry']->language : $siteConfig->defaultLanguage;
                    $redirectWriter->write(
                        $task['entry'],
                        $task['filePath'],
                        $language,
                        UiText::forTheme($siteConfig->defaultLanguage, $this->templateResolver, $siteConfig->theme, $siteConfig->defaultLanguage),
                        $noWrite,
                        $siteConfig,
                        $task['permalink'],
                    );
                }
            }

            if ($aliasRedirectTasks !== []) {
                $redirectWriter ??= new RedirectPageWriter();
                foreach ($aliasRedirectTasks as $task) {
                    $language = $task['entry']->language !== '' ? $task['entry']->language : $siteConfig->defaultLanguage;
                    $redirectWriter->write(
                        $task['entry'],
                        $task['filePath'],
                        $language,
                        UiText::forTheme($siteConfig->defaultLanguage, $this->templateResolver, $siteConfig->theme, $siteConfig->defaultLanguage),
                        $noWrite,
                        $siteConfig,
                        $task['permalink'],
                    );
                }
            }

            $redirectCount = count($redirectTasks) + count($aliasRedirectTasks);
            if ($redirectCount > 0) {
                $output->writeln('  Redirects ' . ($noWrite ? 'rendered' : 'written') . ': <comment>' . $redirectCount . '</comment>');
            }

            if ($manifest !== null) {
                foreach ($allTasks as $task) {
                    $outputs = [$task['filePath'], ...($aliasOutputsBySource[$task['sourcePath']] ?? [])];
                    $this->removeStaleOutputs($manifest->replace($task['sourcePath'], $outputs), $outputDir);
                }
                foreach ($redirectTasks as $task) {
                    $outputs = [$task['filePath'], ...($aliasOutputsBySource[$task['sourcePath']] ?? [])];
                    $this->removeStaleOutputs($manifest->replace($task['sourcePath'], $outputs), $outputDir);
                }
                foreach ($rawEntriesByCollection as $entries) {
                    foreach ($entries as $entry) {
                        $sourcePath = $entry->filePath;
                        if (!$this->shouldGenerateEntry($entry, $includeDrafts, $includeFuture, $now)) {
                            $this->removeStaleOutputs($manifest->replace($sourcePath, []), $outputDir);
                        }
                    }
                }
            }

            if (!$includeFuture && $sharedOutputs !== null) {
                foreach ($rawEntriesByCollection as $entries) {
                    $sharedOutputs->trackFutureEntries($entries, $now);
                }
                $sharedOutputs->trackFutureEntries($standalonePages, $now);
            }
            foreach ($standalonePages as $page) {
                if ($manifest !== null && !$this->shouldGenerateEntry($page, $includeDrafts, $includeFuture, $now)) {
                    $this->removeStaleOutputs($manifest->replace($page->filePath, []), $outputDir);
                }
            }
            if (!$includeDrafts) {
                $standalonePages = array_values(array_filter($standalonePages, static fn($e) => !$e->draft));
            }
            if (!$includeFuture) {
                $standalonePages = array_values(array_filter($standalonePages, static fn($e) => $e->date === null || $e->date <= $now));
            }
            $profile->switchTo('write standalone pages');
            $standaloneTasks = [];
            $standaloneRedirectTasks = [];
            $standaloneAliasRedirectTasks = [];
            foreach ($standalonePages as $page) {
                $sourcePath = $page->filePath;
                $basePermalink = $page->permalink !== '' ? $page->permalink : '/' . $page->slug . '/';
                $permalink = PermalinkResolver::applyLanguagePrefix($basePermalink, $page->language, $siteConfig->i18n);
                try {
                    $filePath = $this->outputFilePath($outputDir, $permalink);
                } catch (RuntimeException $e) {
                    $output->writeln('<error>' . OutputFormatter::escape($e->getMessage()) . '</error>');
                    $this->writeProfile($output, $profile);
                    return ExitCode::DATAERR;
                }

                if ($changedSet !== null && !isset($changedSet[$sourcePath]) && is_file($filePath)) {
                    $outputs = [$filePath];
                    foreach ($page->aliases as $alias) {
                        $outputs[] = $this->aliasFilePath($outputDir, $this->normalizeAliasPermalink($alias));
                    }
                    $manifest->record($sourcePath, $outputs);
                    continue;
                }

                if ($page->redirectTo !== '') {
                    $standaloneRedirectTasks[] = ['entry' => $page, 'filePath' => $filePath, 'permalink' => $permalink, 'sourcePath' => $sourcePath];
                    foreach ($page->aliases as $alias) {
                        $aliasPermalink = $this->normalizeAliasPermalink($alias);
                        $aliasFilePath = $this->aliasFilePath($outputDir, $aliasPermalink);
                        $standaloneAliasRedirectTasks[] = [
                            'entry' => $page,
                            'filePath' => $aliasFilePath,
                            'permalink' => $aliasPermalink,
                            'sourcePath' => $sourcePath,
                        ];
                        $aliasOutputsBySource[$sourcePath][] = $aliasFilePath;
                    }
                } else {
                    foreach ($page->aliases as $alias) {
                        $aliasPermalink = $this->normalizeAliasPermalink($alias);
                        $aliasFilePath = $this->aliasFilePath($outputDir, $aliasPermalink);
                        $standaloneAliasRedirectTasks[] = [
                            'entry' => $page->withRedirectTo($permalink),
                            'filePath' => $aliasFilePath,
                            'permalink' => $aliasPermalink,
                            'sourcePath' => $sourcePath,
                        ];
                        $aliasOutputsBySource[$sourcePath][] = $aliasFilePath;
                    }
                    $standaloneTask = [
                        'entry' => $page,
                        'filePath' => $filePath,
                        'permalink' => $permalink,
                        'sourcePath' => $sourcePath,
                    ];
                    $standaloneTasks[] = $this->withNavigationPager(
                        $standaloneTask,
                        $rootCollection,
                        $siteConfig,
                        $navigation,
                    );
                }
            }

            $standalonePagesWritten = $writer->write(
                $siteConfig,
                $standaloneTasks,
                $contentDir,
                $workerCount,
                $navigation,
                $crossRefResolver,
                $authors,
                $noWrite,
            );

            $redirectWriter ??= new RedirectPageWriter();
            foreach ($standaloneRedirectTasks as $task) {
                $language = $task['entry']->language !== '' ? $task['entry']->language : $siteConfig->defaultLanguage;
                $redirectWriter->write(
                    $task['entry'],
                    $task['filePath'],
                    $language,
                    UiText::forTheme($siteConfig->defaultLanguage, $this->templateResolver, $siteConfig->theme, $siteConfig->defaultLanguage),
                    $noWrite,
                    $siteConfig,
                    $task['permalink'],
                );
            }
            foreach ($standaloneAliasRedirectTasks as $task) {
                $language = $task['entry']->language !== '' ? $task['entry']->language : $siteConfig->defaultLanguage;
                $redirectWriter->write(
                    $task['entry'],
                    $task['filePath'],
                    $language,
                    UiText::forTheme($siteConfig->defaultLanguage, $this->templateResolver, $siteConfig->theme, $siteConfig->defaultLanguage),
                    $noWrite,
                    $siteConfig,
                    $task['permalink'],
                );
            }
            $standalonePagesWritten += count($standaloneRedirectTasks) + count($standaloneAliasRedirectTasks);

            if ($manifest !== null) {
                foreach ($standaloneTasks as $task) {
                    $outputs = [$task['filePath'], ...($aliasOutputsBySource[$task['sourcePath']] ?? [])];
                    $this->removeStaleOutputs($manifest->replace($task['sourcePath'], $outputs), $outputDir);
                }
                foreach ($standaloneRedirectTasks as $task) {
                    $outputs = [$task['filePath'], ...($aliasOutputsBySource[$task['sourcePath']] ?? [])];
                    $this->removeStaleOutputs($manifest->replace($task['sourcePath'], $outputs), $outputDir);
                }
            }

            if ($standalonePages !== []) {
                $output->writeln("  Standalone pages: <comment>$standalonePagesWritten</comment>" . ($incremental ? ' (of ' . count($standalonePages) . ' total)' : ''));
            }

            $profile->switchTo('copy assets');
            $assetsCopied = $contentAssetCopier->copy($contentDir, $outputDir, $assetManifest, $noWrite, $siteConfig->minify);
            $assetsCopied += $themeAssetCopier->copy($this->themeRegistry, $outputDir, $assetManifest, $noWrite, $siteConfig->minify);
            $assetWriter = new AssetFileWriter();

            foreach ($pipelineAssetMappings as $source => $target) {
                $resolvedTarget = $assetManifest?->resolve($target) ?? $target;
                if ($noWrite) {
                    $assetsCopied++;
                    continue;
                }
                $targetPath = $outputDir . '/' . $resolvedTarget;
                $targetDir = dirname($targetPath);
                if (!is_dir($targetDir) && !mkdir($targetDir, 0o755, true) && !is_dir($targetDir)) {
                    throw new RuntimeException(sprintf('Directory "%s" was not created', $targetDir));
                }
                if ($assetWriter->writeIfChanged($source, $targetPath, $siteConfig->minify)) {
                    $assetsCopied++;
                }
            }

            if ($manifest !== null) {
                foreach ($allAssetMappings as $sourcePath => $logicalPath) {
                    $resolvedTarget = $assetManifest?->resolve($logicalPath) ?? $logicalPath;
                    $this->removeStaleOutputs($manifest->replace($sourcePath, [$outputDir . '/' . $resolvedTarget]), $outputDir);
                }
            }

            if ($assetsCopied > 0) {
                $output->writeln('  Assets ' . ($noWrite ? 'processed' : 'copied') . ": <comment>$assetsCopied</comment>");
            }

            if ($assetManifest !== null && !$assetManifest->isEmpty()) {
                $output->writeln('  Asset fingerprints generated: <comment>' . count($assetManifest->all()) . '</comment>');
            }

            $standalonePages = array_values(array_filter(
                $standalonePages,
                fn(Entry $entry): bool => $entry->redirectTo === '' && $this->shouldGenerateEntry($entry, $includeDrafts, $includeFuture, $now),
            ));

            if ($manifest !== null) {
                $sharedOutputs?->useRecordedSources($manifest->entries());
            }

            $profile->switchTo('write feeds');
            /** @var list<array{collectionName: string, collection: Collection, entries: list<Entry>}> $feedTasks */
            $feedTasks = [];
            $siteFeedEntries = [];
            foreach ($collections as $collectionName => $collection) {
                if (!$collection->feed) {
                    continue;
                }

                $collectionEntries = $entriesByCollection[$collectionName] ?? [];
                $feedTasks[] = [
                    'collectionName' => $collectionName,
                    'collection' => $collection,
                    'entries' => $collectionEntries,
                ];
                array_push($siteFeedEntries, ...$collectionEntries);
            }

            $hasFeeds = $feedTasks !== [];
            if ($sharedOutputs !== null) {
                $feedTasks = array_values(array_filter($feedTasks, static function (array $task) use ($sharedOutputs): bool {
                    $collection = $task['collection'];
                    $entries = $collection->feedLimit > 0 ? array_slice($task['entries'], 0, $collection->feedLimit) : $task['entries'];
                    $prefix = $task['collectionName'] . '/';
                    return $sharedOutputs->needsWrite(
                        [$prefix . 'feed.xml', $prefix . 'rss.xml', $prefix . 'feed.json'],
                        [$collection, $sharedOutputs->entryKeys($entries)],
                    );
                }));
            }

            $feedWriter = new FeedWriter($this->feedPipeline, $authors, $assetManifest);
            $feedCount = new ParallelTaskRunner()->run(
                $feedTasks,
                $feedWriter->workerCountFor($feedTasks, $workerCount),
                fn(array $feedTask): int => $feedWriter->writeTask($feedTask, $siteConfig, $outputDir, $noWrite),
                fn(array $chunk): WorkerJobInterface => new FeedWorkerJob($chunk, $siteConfig, $outputDir, $contentDir, $authors, $noWrite, $assetManifest),
                minTasksPerWorker: 1,
            );

            if ($hasFeeds) {
                usort(
                    $siteFeedEntries,
                    static fn(Entry $a, Entry $b): int => ($b->date?->getTimestamp() ?? -PHP_INT_MAX)
                        <=> ($a->date?->getTimestamp() ?? -PHP_INT_MAX),
                );

                $writeSiteFeed = $sharedOutputs?->needsWrite(
                    ['feed.xml', 'rss.xml', 'feed.json'],
                    [$collections, $sharedOutputs->entryKeys(array_slice($siteFeedEntries, 0, Collection::DEFAULT_FEED_LIMIT))],
                ) ?? true;
                if ($writeSiteFeed) {
                    $feedGenerator = new FeedGenerator($this->feedPipeline, $authors, $assetManifest);
                    if ($noWrite) {
                        $feedGenerator->generateSiteAtom($siteConfig, $collections, $siteFeedEntries);
                        $feedGenerator->generateSiteRss($siteConfig, $collections, $siteFeedEntries);
                        $feedGenerator->generateSiteJson($siteConfig, $collections, $siteFeedEntries);
                    } else {
                        $feedGenerator->writeSiteAtomFile($outputDir . '/feed.xml', $siteConfig, $collections, $siteFeedEntries);
                        $feedGenerator->writeSiteRssFile($outputDir . '/rss.xml', $siteConfig, $collections, $siteFeedEntries);
                        $feedGenerator->writeSiteJsonFile($outputDir . '/feed.json', $siteConfig, $collections, $siteFeedEntries);
                    }
                    $feedCount++;
                }
            }

            if ($feedCount > 0) {
                $output->writeln("  Feeds generated: <comment>$feedCount</comment> (Atom + RSS + JSON)");
            }

            $profile->switchTo('write listings');
            $listingWriter = new CollectionListingWriter($this->templateResolver, $assetManifest, $sharedOutputs);
            $listingPageCount = 0;
            foreach ($collections as $collectionName => $collection) {
                if (!$collection->listing) {
                    continue;
                }
                $listingPageCount += $listingWriter->write(
                    $siteConfig,
                    $collection,
                    $entriesByCollection[$collectionName] ?? [],
                    $outputDir,
                    $contentDir,
                    $navigation,
                    $workerCount,
                    $noWrite,
                );
            }
            if ($listingPageCount > 0) {
                $output->writeln("  Listing pages: <comment>$listingPageCount</comment>");
            }

            $profile->switchTo('write archives');
            $archiveWriter = new DateArchiveWriter($this->templateResolver, $assetManifest, $sharedOutputs);
            $archivePageCount = 0;
            foreach ($collections as $collectionName => $collection) {
                if ($collection->sortBy !== 'date') {
                    continue;
                }
                $archivePageCount += $archiveWriter->write(
                    $siteConfig,
                    $collection,
                    $entriesByCollection[$collectionName] ?? [],
                    $outputDir,
                    $contentDir,
                    $navigation,
                    $workerCount,
                    $noWrite,
                );
            }
            if ($archivePageCount > 0) {
                $output->writeln("  Archive pages: <comment>$archivePageCount</comment>");
            }

            $profile->switchTo('write sitemap');
            $sitemapGenerator = new SitemapGenerator($sharedOutputs);
            $sitemapGenerator->generate(
                $siteConfig,
                $collections,
                $entriesByCollection,
                $outputDir,
                $standalonePages,
                $siteConfig->authorPages ? $authors : [],
                $noWrite,
            );
            $output->writeln('  Sitemap generated.');

            $profile->switchTo('write support files');
            $robotsGenerator = new RobotsTxtGenerator();
            $robots = $robotsGenerator->generate($siteConfig);
            if ($robots !== '' && ($sharedOutputs?->needsWrite(['robots.txt'], $robots) ?? true)) {
                if (!$noWrite) {
                    FileWriter::write($outputDir . '/robots.txt', $robots);
                }
                $output->writeln('  robots.txt generated.');
            }

            $notFoundWriter = new NotFoundPageWriter($this->templateResolver, $assetManifest);
            if ($sharedOutputs?->needsWrite(['404.html'], []) ?? true) {
                $notFoundWriter->write($siteConfig, $outputDir, $navigation, $noWrite);
                $output->writeln('  404 page generated.');
            }

            if ($siteConfig->search !== null && ($sharedOutputs?->needsWrite(
                ['search-index.json'],
                [$collections, $sharedOutputs->entryKeys(array_merge(...array_values($entriesByCollection))), $sharedOutputs->entryKeys($standalonePages)],
            ) ?? true)) {
                $searchGenerator = new SearchIndexGenerator();
                $searchGenerator->generate($siteConfig, $collections, $entriesByCollection, $outputDir, $standalonePages, $noWrite);
                $output->writeln('  Search index generated.');
            }

            if ($siteConfig->taxonomies !== []) {
                $profile->switchTo('write taxonomy pages');
                $allEntries = array_merge(...array_values($entriesByCollection));
                $taxonomyData = TaxonomyCollector::collect($siteConfig->taxonomies, $allEntries);
                $taxonomyWriter = new TaxonomyPageWriter($this->templateResolver, $assetManifest, $sharedOutputs);
                $taxonomyPageCount = $taxonomyWriter->write($siteConfig, $taxonomyData, $collections, $outputDir, $navigation, $noWrite);
                $output->writeln("  Taxonomy pages: <comment>$taxonomyPageCount</comment>");
            }

            if ($siteConfig->authorPages && $authors !== []) {
                $profile->switchTo('write author pages');
                $allEntries ??= array_merge(...array_values($entriesByCollection));
                $entriesByAuthor = [];
                foreach ($allEntries as $entry) {
                    foreach ($entry->authors as $authorSlug) {
                        $entriesByAuthor[$authorSlug][] = $entry;
                    }
                }
                $authorWriter = new AuthorPageWriter($this->templateResolver, $assetManifest, $sharedOutputs);
                $authorPageCount = $authorWriter->write($siteConfig, $authors, $entriesByAuthor, $collections, $outputDir, $navigation, $noWrite);
                $output->writeln("  Author pages: <comment>$authorPageCount</comment>");
            }

            $protectedOutputs = array_column($outputClaims, 'filePath');
            foreach ($aliasOutputsBySource as $paths) {
                array_push($protectedOutputs, ...$paths);
            }
            foreach ($allAssetMappings as $logicalPath) {
                $protectedOutputs[] = $outputDir . '/' . ($assetManifest?->resolve($logicalPath) ?? $logicalPath);
            }
            $sharedOutputs?->removeObsolete($protectedOutputs);

            $profile->switchTo('save manifest');
            if ($manifest !== null) {
                $manifest->setConfigFiles($configFiles);
                $manifest->setTrackedDirectories($trackedDirectories);
                foreach ($configFiles as $configFile) {
                    $configOutputs = isset($allAssetMappings[$configFile])
                        ? [$outputDir . '/' . ($assetManifest?->resolve($allAssetMappings[$configFile]) ?? $allAssetMappings[$configFile])]
                        : [];
                    $this->removeStaleOutputs($manifest->replace($configFile, $configOutputs), $outputDir);
                }
            }

            $builtOutputDir = $outputDir;
            if (!$noWrite) {
                try {
                    $this->writeOutputMarker($outputDir);

                    if ($atomicOutputDir !== null) {
                        $this->replaceOutputDir($atomicOutputDir, $finalOutputDir);
                        $outputDir = $finalOutputDir;
                        $atomicOutputDir = null;
                    }
                } catch (RuntimeException $e) {
                    $output->writeln('<error>' . OutputFormatter::escape($e->getMessage()) . '</error>');
                    $this->writeProfile($output, $profile);

                    return ExitCode::DATAERR;
                }
            }

            if ($manifest !== null) {
                if ($builtOutputDir !== $outputDir) {
                    $manifest->remapOutputDirectory($builtOutputDir, $outputDir);
                }
                $manifest->save();
            }
            $eventDispatcher?->dispatch(new BuildFinishedEvent($buildContext, $siteConfig));
            $sharedOutputs?->save();

            $profile->stop();
            $this->writeProfile($output, $profile);
            $output->writeln(
                '<info>Build complete in '
                . $this->formatElapsedTime((hrtime(true) - $startedAt) / 1_000_000_000)
                . '. Peak memory: '
                . $this->formatMemory(memory_get_peak_usage(true))
                . '.</info>',
            );

            return ExitCode::OK;
        } finally {
            if ($atomicOutputDir !== null) {
                DirectoryRemover::remove($atomicOutputDir);
            }
        }
    }

    private function formatElapsedTime(float $seconds): string
    {
        if ($seconds >= 1) {
            return sprintf('%.2fs', round($seconds, 2));
        }

        $milliseconds = $seconds * 1000;
        if ($milliseconds >= 10) {
            return sprintf('%.0fms', round($milliseconds));
        }

        return sprintf('%.1fms', round($milliseconds, 1));
    }

    private function writeFriendlyException(OutputInterface $output, FriendlyExceptionInterface $e): void
    {
        $output->writeln('<error>' . OutputFormatter::escape($e->getName()) . '</error>');

        if ($e instanceof InvalidContentConfigException) {
            $output->writeln('  <comment>File:</comment> ' . OutputFormatter::escape($e->filePath()));
        }

        $output->writeln('  <comment>Problem:</comment> ' . OutputFormatter::escape($e->getMessage()));

        $solution = $e->getSolution();
        if ($solution === null || trim($solution) === '') {
            return;
        }

        $output->writeln('  <comment>Solution:</comment>');
        foreach (explode("\n", trim($solution)) as $line) {
            $output->writeln('    ' . OutputFormatter::escape($line));
        }
    }

    private function writeProfile(OutputInterface $output, BuildProfile $profile): void
    {
        if (!$profile->enabled()) {
            return;
        }

        $profile->stop();
        $phases = $profile->phases();
        if ($phases === []) {
            return;
        }

        $totalSeconds = $profile->totalSeconds();
        $output->writeln('<info>Build profile:</info>');
        foreach ($phases as $phase => $seconds) {
            $percent = $totalSeconds > 0 ? ($seconds / $totalSeconds) * 100 : 0;
            $output->writeln(sprintf(
                '  %s: <comment>%s</comment> (%s%%)',
                $phase,
                $this->formatElapsedTime($seconds),
                number_format($percent, 1),
            ));
        }
    }

    private function formatMemory(int $bytes): string
    {
        $mebibytes = $bytes / (1024 * 1024);

        if ($mebibytes >= 10) {
            return sprintf('%.0f MiB', round($mebibytes));
        }

        return number_format(round($mebibytes, 1), 1) . ' MiB';
    }

    private function workerMessageSuffix(int $workerCount, bool $autoWorkers): string
    {
        if ($workerCount <= 1) {
            return '';
        }

        if ($autoWorkers) {
            return '';
        }

        return ' with ' . $workerCount . ' workers';
    }

    private function detectAutoWorkerCount(): int
    {
        $cpuCount = $this->detectCpuCount();

        return min(self::MAX_AUTO_WORKERS, max(1, $cpuCount));
    }

    private function detectCpuCount(): int
    {
        $cgroupV2 = $this->detectCpuCountFromCgroupV2();
        if ($cgroupV2 !== null) {
            return $cgroupV2;
        }

        $cgroupV1 = $this->detectCpuCountFromCgroupV1();
        if ($cgroupV1 !== null) {
            return $cgroupV1;
        }

        $allowedCpuCount = $this->detectCpuCountFromProcStatus();
        if ($allowedCpuCount !== null) {
            return $allowedCpuCount;
        }

        $windowsCpuCount = getenv('NUMBER_OF_PROCESSORS');
        if ($windowsCpuCount !== false && ctype_digit($windowsCpuCount) && (int) $windowsCpuCount > 0) {
            return (int) $windowsCpuCount;
        }

        $nproc = trim((string) shell_exec('nproc 2>/dev/null'));
        if (ctype_digit($nproc) && (int) $nproc > 0) {
            return (int) $nproc;
        }

        return 1;
    }

    private function detectCpuCountFromCgroupV2(): ?int
    {
        $contents = $this->readTrimmedFile('/sys/fs/cgroup/cpu.max');
        if ($contents === null) {
            return null;
        }

        [$quota, $period] = explode(' ', $contents) + [null, null];
        if ($quota === null || $period === null || $quota === 'max' || !ctype_digit($quota) || !ctype_digit($period)) {
            return null;
        }

        $quotaValue = (int) $quota;
        $periodValue = (int) $period;
        if ($quotaValue <= 0 || $periodValue <= 0) {
            return null;
        }

        return max(1, (int) ceil($quotaValue / $periodValue));
    }

    private function detectCpuCountFromCgroupV1(): ?int
    {
        $quota = $this->readTrimmedFile('/sys/fs/cgroup/cpu/cpu.cfs_quota_us');
        $period = $this->readTrimmedFile('/sys/fs/cgroup/cpu/cpu.cfs_period_us');
        if ($quota === null || $period === null || !ctype_digit($quota) || !ctype_digit($period)) {
            return null;
        }

        $quotaValue = (int) $quota;
        $periodValue = (int) $period;
        if ($quotaValue <= 0 || $periodValue <= 0) {
            return null;
        }

        return max(1, (int) ceil($quotaValue / $periodValue));
    }

    private function detectCpuCountFromProcStatus(): ?int
    {
        $status = $this->readTrimmedFile('/proc/self/status');
        if ($status === null || !preg_match('/^Cpus_allowed_list:\s+([0-9,\-]+)$/m', $status, $matches)) {
            return null;
        }

        return $this->countCpuList($matches[1]);
    }

    private function countCpuList(string $cpuList): ?int
    {
        $count = 0;
        foreach (explode(',', $cpuList) as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }

            if (ctype_digit($part)) {
                $count++;
                continue;
            }

            if (!preg_match('/^(\d+)-(\d+)$/', $part, $matches)) {
                return null;
            }

            $start = (int) $matches[1];
            $end = (int) $matches[2];
            if ($end < $start) {
                return null;
            }

            $count += count(range($start, $end));
        }

        return $count > 0 ? $count : null;
    }

    private function readTrimmedFile(string $path): ?string
    {
        if (!is_readable($path)) {
            return null;
        }

        $contents = file_get_contents($path);

        return $contents === false ? null : trim($contents);
    }

    /**
     * @param array<string, Collection> $collections
     * @param array<string, Author> $authors
     */
    private function dryRun(
        OutputInterface $output,
        ContentParser $parser,
        SiteConfig $siteConfig,
        array $collections,
        array $authors,
        string $contentDir,
        string $outputDir,
        bool $includeDrafts,
        bool $includeFuture,
    ): int {
        $output->writeln('<info>Dry run — files that would be generated:</info>');
        $now = new DateTimeImmutable();
        $files = [];
        $hasFeeds = false;

        foreach ($collections as $collectionName => $collection) {
            $entries = [];
            foreach ($parser->parseEntries($contentDir, $collectionName) as $entry) {
                if ($entry->title === '') {
                    continue;
                }
                if (!$includeDrafts && $entry->draft) {
                    continue;
                }
                if (!$includeFuture && $entry->date !== null && $entry->date > $now) {
                    continue;
                }
                $permalink = PermalinkResolver::resolve($entry, $collection, $siteConfig->i18n);
                $files[] = $outputDir . $permalink . 'index.html';
                foreach ($entry->aliases as $alias) {
                    $files[] = $this->aliasFilePath($outputDir, $this->normalizeAliasPermalink($alias));
                }
                if ($entry->redirectTo === '') {
                    $entries[] = $entry;
                }
            }

            if ($collection->feed) {
                $hasFeeds = true;
                $files[] = $outputDir . '/' . $collectionName . '/feed.xml';
                $files[] = $outputDir . '/' . $collectionName . '/rss.xml';
                $files[] = $outputDir . '/' . $collectionName . '/feed.json';
            }

            if ($collection->listing) {
                $perPage = $collection->entriesPerPage;
                if ($perPage <= 0) {
                    $perPage = count($entries) ?: 1;
                }
                $totalPages = $entries !== [] ? (int) ceil(count($entries) / $perPage) : 1;
                $files[] = $outputDir . '/' . $collectionName . '/index.html';
                for ($p = 2; $p <= $totalPages; $p++) {
                    $files[] = $outputDir . '/' . $collectionName . '/page/' . $p . '/index.html';
                }
            }

            if ($collection->sortBy === 'date') {
                $byYear = [];
                $byMonth = [];
                foreach ($entries as $entry) {
                    if ($entry->date === null) {
                        continue;
                    }
                    $year = $entry->date->format('Y');
                    $month = $entry->date->format('m');
                    $byYear[$year] = true;
                    $byMonth[$year . '/' . $month] = true;
                }
                foreach (array_keys($byYear) as $year) {
                    $files[] = $outputDir . '/' . $collectionName . '/' . $year . '/index.html';
                }
                foreach (array_keys($byMonth) as $yearMonth) {
                    $files[] = $outputDir . '/' . $collectionName . '/' . $yearMonth . '/index.html';
                }
            }
        }
        if ($hasFeeds) {
            $files[] = $outputDir . '/feed.xml';
            $files[] = $outputDir . '/rss.xml';
            $files[] = $outputDir . '/feed.json';
        }

        foreach ($parser->parseStandalonePages($contentDir) as $page) {
            if ($page->title === '') {
                continue;
            }
            if (!$includeDrafts && $page->draft) {
                continue;
            }
            if (!$includeFuture && $page->date !== null && $page->date > $now) {
                continue;
            }
            $basePermalink = $page->permalink !== '' ? $page->permalink : '/' . $page->slug . '/';
            $permalink = PermalinkResolver::applyLanguagePrefix(
                $basePermalink,
                $page->language,
                $siteConfig->i18n,
            );
            $files[] = $outputDir . $permalink . 'index.html';
            foreach ($page->aliases as $alias) {
                $files[] = $this->aliasFilePath($outputDir, $this->normalizeAliasPermalink($alias));
            }
        }

        $contentAssetCopier = new ContentAssetCopier();
        $themeAssetCopier = new ThemeAssetCopier();
        $assetMappings = $contentAssetCopier->mappings($contentDir)
            + $themeAssetCopier->mappings($this->themeRegistry)
            + $this->contentPipeline->collectAssetFiles();

        $assetManifest = null;
        if ($siteConfig->assets->fingerprint) {
            $assetManifest = new AssetFingerprintManifest();
            foreach ($assetMappings as $sourcePath => $logicalPath) {
                $assetManifest->register($logicalPath, $sourcePath);
            }
        }

        foreach ($assetMappings as $logicalPath) {
            $files[] = $outputDir . '/' . ($assetManifest?->resolve($logicalPath) ?? $logicalPath);
        }

        $files[] = $outputDir . '/sitemap.xml';

        if ($siteConfig->robotsTxt->generate) {
            $files[] = $outputDir . '/robots.txt';
        }

        $files[] = $outputDir . '/404.html';

        if ($siteConfig->search !== null) {
            $files[] = $outputDir . '/search-index.json';
        }

        if ($siteConfig->taxonomies !== []) {
            $allEntries = [];
            foreach ($collections as $collectionName => $collection) {
                foreach ($parser->parseEntries($contentDir, $collectionName) as $entry) {
                    if ($entry->title === '' || (!$includeDrafts && $entry->draft)) {
                        continue;
                    }
                    if (!$includeFuture && $entry->date !== null && $entry->date > $now) {
                        continue;
                    }
                    $allEntries[] = $entry;
                }
            }
            $taxonomyData = TaxonomyCollector::collect($siteConfig->taxonomies, $allEntries);
            foreach ($taxonomyData as $taxonomyName => $terms) {
                if ($terms === []) {
                    continue;
                }
                $files[] = $outputDir . '/' . $taxonomyName . '/index.html';
                foreach ($terms as $term => $termEntries) {
                    $files[] = $outputDir . '/' . $taxonomyName . '/' . $term . '/index.html';
                    $perPage = $siteConfig->entriesPerPage;
                    if ($perPage <= 0) {
                        $perPage = count($termEntries) ?: 1;
                    }
                    $totalPages = $termEntries !== [] ? (int) ceil(count($termEntries) / $perPage) : 1;
                    for ($p = 2; $p <= $totalPages; $p++) {
                        $files[] = $outputDir . '/' . $taxonomyName . '/' . $term . '/page/' . $p . '/index.html';
                    }
                }
            }
        }

        if ($siteConfig->authorPages && $authors !== []) {
            $files[] = $outputDir . '/authors/index.html';
            foreach (array_keys($authors) as $slug) {
                $files[] = $outputDir . '/authors/' . $slug . '/index.html';
            }
        }

        sort($files);
        foreach ($files as $file) {
            $output->writeln('  ' . $file);
        }

        $output->writeln('');
        $output->writeln('<info>Total: ' . count($files) . ' files</info>');

        return ExitCode::OK;
    }

    private function prepareOutputDir(string $outputDir): ?string
    {
        $this->assertReplaceableOutputDir($outputDir);

        if (!file_exists($outputDir)) {
            if (!mkdir($outputDir, 0o755, true) && !is_dir($outputDir)) {
                throw new RuntimeException(sprintf('Directory "%s" was not created', $outputDir));
            }

            return null;
        }

        if ($this->isEmptyDirectory($outputDir)) {
            return null;
        }

        $parentDir = dirname($outputDir);
        if (!is_dir($parentDir) && !mkdir($parentDir, 0o755, true) && !is_dir($parentDir)) {
            throw new RuntimeException(sprintf('Directory "%s" was not created', $parentDir));
        }

        $tempDir = $parentDir . '/.' . basename($outputDir) . '.tmp-' . bin2hex(random_bytes(6));
        if (!mkdir($tempDir, 0o755, true) && !is_dir($tempDir)) {
            throw new RuntimeException(sprintf('Directory "%s" was not created', $tempDir));
        }

        return $tempDir;
    }

    private function assertReplaceableOutputDir(string $outputDir): void
    {
        if (!file_exists($outputDir)) {
            return;
        }

        if (!is_dir($outputDir)) {
            throw new RuntimeException(sprintf('Output path exists and is not a directory: "%s".', $outputDir));
        }

        if ($this->isEmptyDirectory($outputDir) || is_file($outputDir . '/' . self::OUTPUT_MARKER_FILE)) {
            return;
        }

        throw new RuntimeException(sprintf(
            'Refusing to replace output directory "%s" because it does not contain a %s marker.',
            $outputDir,
            self::OUTPUT_MARKER_FILE,
        ));
    }

    private function replaceOutputDir(string $sourceDir, string $targetDir): void
    {
        if (!is_dir($sourceDir)) {
            throw new RuntimeException(sprintf('Output directory "%s" was not built.', $sourceDir));
        }

        if (!file_exists($targetDir)) {
            if (!rename($sourceDir, $targetDir)) {
                throw new RuntimeException(sprintf('Unable to move "%s" to "%s".', $sourceDir, $targetDir));
            }
            return;
        }

        $backupDir = dirname($targetDir) . '/.' . basename($targetDir) . '.old-' . bin2hex(random_bytes(6));
        if (!rename($targetDir, $backupDir)) {
            throw new RuntimeException(sprintf('Unable to move existing output directory "%s".', $targetDir));
        }

        if (!rename($sourceDir, $targetDir)) {
            rename($backupDir, $targetDir);
            throw new RuntimeException(sprintf('Unable to move "%s" to "%s".', $sourceDir, $targetDir));
        }

        DirectoryRemover::remove($backupDir);
    }

    private function writeOutputMarker(string $outputDir): void
    {
        FileWriter::write($outputDir . '/' . self::OUTPUT_MARKER_FILE, "YiiPress build output\n");
    }

    private function isEmptyDirectory(string $directory): bool
    {
        try {
            $iterator = new FilesystemIterator($directory, FilesystemIterator::SKIP_DOTS);
        } catch (UnexpectedValueException $e) {
            throw new RuntimeException(sprintf('Unable to inspect output directory "%s".', $directory), 0, $e);
        }

        return !$iterator->valid();
    }

    /**
     * @param array<string, string> $permalinkSources
     */
    private function registerPermalink(array &$permalinkSources, string $permalink, string $sourcePath): void
    {
        $normalized = $permalink === '/' ? '/' : rtrim($permalink, '/');
        if (isset($permalinkSources[$normalized])) {
            throw new InvalidContentConfigException(
                sprintf(
                    'Duplicate permalink "%s" in %s and %s.',
                    $permalink,
                    $permalinkSources[$normalized],
                    $sourcePath,
                ),
                $sourcePath,
                'Change one of the permalink values so each generated page has a unique output path.',
            );
        }

        $permalinkSources[$normalized] = $sourcePath;
    }

    /**
     * @param array<string, string> $permalinkSources
     */
    private function registerAliasPermalink(array &$permalinkSources, string $aliasPermalink, string $sourcePath): void
    {
        $normalized = $aliasPermalink === '/' ? '/' : rtrim($aliasPermalink, '/');
        if (isset($permalinkSources[$normalized])) {
            throw new InvalidContentConfigException(
                sprintf(
                    'Duplicate alias "%s" in %s and %s.',
                    $aliasPermalink,
                    $permalinkSources[$normalized],
                    $sourcePath,
                ),
                $sourcePath,
                'Change one of the alias or permalink values so each generated output path is unique.',
            );
        }

        $permalinkSources[$normalized] = $sourcePath;
    }

    private function validatePermalink(string $permalink, string $sourcePath): void
    {
        if ($permalink === '' || !str_starts_with($permalink, '/')) {
            throw new InvalidContentConfigException(
                sprintf('Invalid permalink "%s" in %s.', $permalink, $sourcePath),
                $sourcePath,
                'Permalinks must be root-relative paths, for example: permalink: /blog/my-post/',
            );
        }

        if ($permalink !== '/' && !str_ends_with($permalink, '/')) {
            throw new InvalidContentConfigException(
                sprintf('Invalid permalink "%s" in %s.', $permalink, $sourcePath),
                $sourcePath,
                'Permalinks must end with a trailing slash so YiiPress can write an index.html page.',
            );
        }

        if (str_contains($permalink, "\0") || str_contains($permalink, '\\') || str_contains($permalink, '//')) {
            throw new InvalidContentConfigException(
                sprintf('Invalid permalink "%s" in %s.', $permalink, $sourcePath),
                $sourcePath,
                'Permalinks must use single URL path separators and must not contain control characters.',
            );
        }

        foreach (explode('/', trim($permalink, '/')) as $segment) {
            if ($segment === '.' || $segment === '..') {
                throw new InvalidContentConfigException(
                    sprintf('Invalid permalink "%s" in %s.', $permalink, $sourcePath),
                    $sourcePath,
                    'Permalinks must stay inside the output directory and cannot contain "." or ".." path segments.',
                );
            }
        }
    }

    private function outputFilePath(string $outputDir, string $permalink): string
    {
        return $outputDir . '/' . $this->permalinkOutputPath($permalink) . 'index.html';
    }

    private function shouldGenerateEntry(Entry $entry, bool $includeDrafts, bool $includeFuture, DateTimeImmutable $now): bool
    {
        if (!$includeDrafts && $entry->draft) {
            return false;
        }

        return $includeFuture || $entry->date === null || $entry->date <= $now;
    }

    private function permalinkOutputPath(string $permalink): string
    {
        if (!str_starts_with($permalink, '/')) {
            throw new RuntimeException(sprintf('Permalink "%s" must start with "/".', $permalink));
        }

        if (str_contains($permalink, "\0") || str_contains($permalink, '\\')) {
            throw new RuntimeException(sprintf('Permalink "%s" contains an unsafe path segment.', $permalink));
        }

        if ($permalink === '/') {
            return '';
        }

        $segments = explode('/', trim($permalink, '/'));
        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                throw new RuntimeException(sprintf('Permalink "%s" contains an unsafe path segment.', $permalink));
            }
        }

        return implode('/', $segments) . '/';
    }

    private function resolvePath(string $path, string $rootPath): string
    {
        if (str_starts_with($path, '/')) {
            return $path;
        }

        return $rootPath . '/' . $path;
    }

    /**
     * @param list<string> $outputFiles
     */
    private function removeStaleOutputs(array $outputFiles, string $outputDir): void
    {
        foreach ($outputFiles as $outputFile) {
            $this->removeOutputFile($outputFile, $outputDir);
        }
    }

    private function removeOutputFile(string $outputFile, string $outputDir): void
    {
        $outputRoot = rtrim($outputDir, '/');
        if ($outputFile !== $outputRoot && !str_starts_with($outputFile, $outputRoot . '/')) {
            return;
        }

        if (is_file($outputFile)) {
            unlink($outputFile);
        }
    }

    private function normalizeAliasPermalink(string $alias): string
    {
        $alias = trim($alias);
        if ($alias === '') {
            throw new RuntimeException('Entry aliases must not be empty.');
        }

        if (str_contains($alias, '://') || str_starts_with($alias, '//') || str_contains($alias, '?') || str_contains($alias, '#')) {
            throw new RuntimeException(sprintf('Entry alias "%s" must be a site-root path.', $alias));
        }

        $alias = '/' . trim($alias, '/') . '/';
        $segments = explode('/', trim($alias, '/'));
        foreach ($segments as $segment) {
            if ($segment === '.' || $segment === '..') {
                throw new RuntimeException(sprintf('Entry alias "%s" must not contain "." or ".." path segments.', $alias));
            }
        }

        return $alias === '//' ? '/' : preg_replace('#/+#', '/', $alias) ?? $alias;
    }

    private function aliasFilePath(string $outputDir, string $aliasPermalink): string
    {
        if ($aliasPermalink === '/') {
            return $outputDir . '/index.html';
        }

        return $outputDir . rtrim($aliasPermalink, '/') . '/index.html';
    }

    private function assetFingerprintEnabled(string $contentDir): bool
    {
        $configPath = $contentDir . '/config.yaml';
        if (!is_file($configPath)) {
            return true;
        }

        $content = file_get_contents($configPath);
        if ($content === false) {
            return true;
        }

        $data = yaml_parse($content);
        if (!is_array($data)) {
            return true;
        }

        $assets = $data['assets'] ?? null;
        if (is_array($assets)) {
            return (bool) ($assets['fingerprint'] ?? true);
        }

        if ($assets !== null) {
            return (bool) $assets;
        }

        return true;
    }

    private function configureProjectProcessors(string $contentDir, SiteConfig $siteConfig): void
    {
        new ProjectProcessorConfigurator($this->contentPipeline, $this->feedPipeline)->configure($contentDir, $siteConfig);
    }

    /**
     * @param list<string> $assetSourceFiles
     * @return array{allSourceFiles: list<string>, configFiles: list<string>}
     */
    private function collectSourceInventory(
        string $contentDir,
        array $assetSourceFiles,
        SiteConfig $siteConfig,
    ): array {
        $configFiles = array_filter([
            $contentDir . '/config.yaml',
            $contentDir . '/_collection.yaml',
            $contentDir . '/navigation.yaml',
        ], is_file(...));
        foreach (glob($contentDir . '/authors/*.md', GLOB_NOSORT) ?: [] as $authorFile) {
            if (is_file($authorFile)) {
                $configFiles[] = $authorFile;
            }
        }

        $contentFiles = [];
        $iterator = new FilesystemIterator($contentDir, BaseFilesystemIterator::SKIP_DOTS);
        foreach ($iterator as $item) {
            /** @var SplFileInfo $item */
            if ($item->isDir()) {
                $name = $item->getFilename();
                if ($name === 'lifecycle-plugins') {
                    if ($siteConfig->lifecyclePlugins === []) {
                        continue;
                    }
                    $pluginFiles = new RecursiveIteratorIterator(
                        new RecursiveDirectoryIterator($item->getPathname(), RecursiveDirectoryIterator::SKIP_DOTS),
                    );
                    foreach ($pluginFiles as $pluginFile) {
                        /** @var SplFileInfo $pluginFile */
                        if ($pluginFile->isFile()) {
                            $configFiles[] = $pluginFile->getPathname();
                        }
                    }
                    continue;
                }
                if ($name === 'assets' || $name === 'authors' || $name === 'templates' || $name === 'data') {
                    if ($name === 'data') {
                        foreach ($this->collectDataFiles($item->getPathname()) as $dataFile) {
                            $configFiles[] = $dataFile;
                        }
                    }
                    continue;
                }

                $collectionConfig = $item->getPathname() . '/_collection.yaml';
                if (is_file($collectionConfig)) {
                    $configFiles[] = $collectionConfig;

                    $collectionIterator = new FilesystemIterator($item->getPathname(), BaseFilesystemIterator::SKIP_DOTS);
                    foreach ($collectionIterator as $collectionItem) {
                        /** @var SplFileInfo $collectionItem */
                        if ($collectionItem->isDir()) {
                            if (preg_match('/^[a-z]{2}(?:-[A-Z]{2})?$/D', $collectionItem->getFilename()) === 1) {
                                $languageIterator = new FilesystemIterator(
                                    $collectionItem->getPathname(),
                                    BaseFilesystemIterator::SKIP_DOTS,
                                );
                                foreach ($languageIterator as $languageItem) {
                                    /** @var SplFileInfo $languageItem */
                                    if (
                                        $languageItem->isFile()
                                        && strtolower($languageItem->getExtension()) === 'md'
                                    ) {
                                        $contentFiles[] = $languageItem->getPathname();
                                    }
                                }
                            }
                            continue;
                        }
                        if (strtolower($collectionItem->getExtension()) !== 'md') {
                            continue;
                        }
                        $contentFiles[] = $collectionItem->getPathname();
                    }
                }

                if (
                    !is_file($collectionConfig)
                    && preg_match('/^[a-z]{2}(?:-[A-Z]{2})?$/D', $name) === 1
                ) {
                    $languageIterator = new FilesystemIterator(
                        $item->getPathname(),
                        BaseFilesystemIterator::SKIP_DOTS,
                    );
                    foreach ($languageIterator as $languageItem) {
                        /** @var SplFileInfo $languageItem */
                        if ($languageItem->isFile() && strtolower($languageItem->getExtension()) === 'md') {
                            $contentFiles[] = $languageItem->getPathname();
                        }
                    }
                }

                continue;
            }

            if (strtolower($item->getExtension()) === 'md') {
                $contentFiles[] = $item->getPathname();
            }
        }

        $templateFiles = $this->collectTemplateFiles();
        $processorFiles = $this->collectProjectProcessorFiles($contentDir, $siteConfig->processors);
        $configFiles = array_values(array_unique([...$configFiles, ...$templateFiles, ...$processorFiles]));
        sort($configFiles);
        sort($contentFiles);
        sort($assetSourceFiles);

        return [
            'allSourceFiles' => [...$contentFiles, ...$assetSourceFiles, ...$configFiles],
            'configFiles' => $configFiles,
        ];
    }

    /**
     * @return list<string>
     */
    private function collectDataFiles(string $dataDir): array
    {
        $files = [];
        $iterator = new FilesystemIterator($dataDir, BaseFilesystemIterator::SKIP_DOTS);
        foreach ($iterator as $item) {
            /** @var SplFileInfo $item */
            if ($item->isDir()) {
                continue;
            }

            $extension = strtolower($item->getExtension());
            if ($extension === 'yaml' || $extension === 'yml') {
                $files[] = $item->getPathname();
            }
        }

        return $files;
    }

    /**
     * @param array{entry: Entry, filePath: string, permalink: string, sourcePath: string} $task
     * @return array{entry: Entry, filePath: string, permalink: string, sourcePath: string, navigationPager?: array{previous: array{title: string, url: string}|null, next: array{title: string, url: string}|null}|null}
     */
    private function withNavigationPager(array $task, Collection $collection, SiteConfig $siteConfig, Navigation $navigation): array
    {
        $entry = $task['entry'];
        $navigationPager = null;
        if ($collection->navigationPager) {
            $language = $entry->language !== ''
                ? $entry->language
                : $siteConfig->defaultContentLanguage();
            $navigationPager = NavigationPager::forUrl(
                $navigation,
                'sidebar',
                $task['permalink'],
                $language,
                $siteConfig->defaultLanguage,
            );
        }
        $navigationPager = NavigationPager::withOverrides(
            $navigationPager,
            $entry->previous,
            $entry->next,
        );

        if ($navigationPager !== null) {
            $task['navigationPager'] = $navigationPager;
        }

        return $task;
    }

    /**
     * @param list<array{filePath: string, permalink: string, sourcePath: string}> $claims
     * @return list<string>
     */
    private function duplicateOutputClaims(array $claims, string $contentDir): array
    {
        $claimsByOutput = [];
        foreach ($claims as $claim) {
            $claimsByOutput[$claim['filePath']][] = $claim;
        }

        $messages = [];
        foreach ($claimsByOutput as $filePath => $outputClaims) {
            if (count($outputClaims) < 2) {
                continue;
            }

            $sources = [];
            foreach ($outputClaims as $claim) {
                $sources[] = sprintf(
                    '%s (%s)',
                    $this->contentRelativePath($claim['sourcePath'], $contentDir),
                    $claim['permalink'],
                );
            }

            $messages[] = sprintf(
                'Duplicate output path "%s" is claimed by %s.',
                $filePath,
                implode(' and ', $sources),
            );
        }

        return $messages;
    }

    private function contentRelativePath(string $sourcePath, string $contentDir): string
    {
        $prefix = $contentDir . '/';
        if (str_starts_with($sourcePath, $prefix)) {
            return substr($sourcePath, strlen($prefix));
        }

        return $sourcePath;
    }

    /**
     * @return list<string>
     */
    private function collectTemplateFiles(): array
    {
        $files = [];

        foreach ($this->templateResolver->templateDirs() as $templateDir) {
            if (!is_dir($templateDir)) {
                continue;
            }

            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($templateDir, RecursiveDirectoryIterator::SKIP_DOTS),
            );

            foreach ($iterator as $item) {
                /** @var SplFileInfo $item */
                if (!$item->isFile() || strtolower((string) pathinfo($item->getFilename(), PATHINFO_EXTENSION)) !== 'php') {
                    continue;
                }
                $files[] = $item->getPathname();
            }
        }

        sort($files);

        return $files;
    }

    /**
     * @return list<string>
     */
    private function collectProjectProcessorFiles(string $contentDir, ProcessorConfig $processorConfig): array
    {
        $files = [];

        if ($processorConfig->discover) {
            $discoveredFiles = glob($contentDir . '/processors/*.php', GLOB_NOSORT);
            if ($discoveredFiles !== false) {
                $files = [...$files, ...$discoveredFiles];
            }
        }

        foreach ($this->configuredProjectProcessorPaths($processorConfig) as $path) {
            $realPath = realpath(str_starts_with($path, '/') ? $path : $contentDir . '/' . $path);
            if ($realPath !== false && is_file($realPath)) {
                $files[] = $realPath;
            }
        }

        $files = array_values(array_unique($files));
        sort($files);

        return $files;
    }

    /**
     * @return list<string>
     */
    private function configuredProjectProcessorPaths(ProcessorConfig $processorConfig): array
    {
        return [
            ...$processorConfig->contentBeforeMarkdown,
            ...$processorConfig->contentAfterMarkdown,
            ...$processorConfig->feedBeforeMarkdown,
            ...$processorConfig->feedAfterMarkdown,
        ];
    }

    /**
     * @return array<string, int>
     */
    private function collectTrackedDirectories(string $rootDir): array
    {
        if (!is_dir($rootDir)) {
            return [];
        }

        $directories = [$rootDir => (int) filemtime($rootDir)];
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($rootDir, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST,
        );

        foreach ($iterator as $item) {
            /** @var SplFileInfo $item */
            if (!$item->isDir()) {
                continue;
            }
            $directories[$item->getPathname()] = (int) $item->getMTime();
        }

        return $directories;
    }
}

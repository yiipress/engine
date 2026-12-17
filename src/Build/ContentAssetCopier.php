<?php

declare(strict_types=1);

namespace YiiPress\Build;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;

use function dirname;
use function in_array;
use function strlen;

final class ContentAssetCopier
{
    private const array EXCLUDED_EXTENSIONS = ['md', 'yaml', 'yml'];
    /** Installed extension packages, such as processors: code, never published. */
    private const string EXTENSIONS_DIR = 'extensions/';

    /**
     * @return int number of assets copied
     */
    public function copy(string $contentDir, string $outputDir, ?AssetFingerprintManifest $assetManifest = null, bool $noWrite = false, bool $minify = true): int
    {
        $copied = 0;
        $writer = new AssetFileWriter();

        foreach ($this->mappings($contentDir) as $sourcePath => $targetRelativePath) {
            $resolvedTarget = $assetManifest?->resolve($targetRelativePath) ?? $targetRelativePath;
            if ($noWrite) {
                $copied++;
                continue;
            }

            $targetPath = $outputDir . '/' . $resolvedTarget;
            $targetDir = dirname($targetPath);

            if (!is_dir($targetDir) && !mkdir($targetDir, 0o755, true) && !is_dir($targetDir)) {
                throw new RuntimeException(sprintf('Directory "%s" was not created', $targetDir));
            }

            if ($writer->writeIfChanged($sourcePath, $targetPath, $minify)) {
                $copied++;
            }
        }

        return $copied;
    }

    /**
     * @return list<string> relative paths of assets that would be copied
     */
    public function collect(string $contentDir): array
    {
        $assets = array_values($this->mappings($contentDir));
        sort($assets);

        return $assets;
    }

    /**
     * @return array<string, string>
     */
    public function mappings(string $contentDir): array
    {
        $assets = [];

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($contentDir, FilesystemIterator::SKIP_DOTS),
        );

        foreach ($iterator as $item) {
            /** @var SplFileInfo $item */
            $extension = strtolower($item->getExtension());
            if (in_array($extension, self::EXCLUDED_EXTENSIONS, true) || !$item->isFile()) {
                continue;
            }

            $relativePath = str_replace(DIRECTORY_SEPARATOR, '/', substr($item->getPathname(), strlen($contentDir) + 1));

            if (str_starts_with($relativePath, 'authors/') || str_starts_with($relativePath, self::EXTENSIONS_DIR)) {
                continue;
            }

            // Project processors are PHP source, never published.
            if (str_starts_with($relativePath, 'processors/')) {
                continue;
            }

            $assets[$item->getPathname()] = $relativePath;
        }

        return $assets;
    }
}

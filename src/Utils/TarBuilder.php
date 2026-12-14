<?php

declare(strict_types=1);

namespace Testcontainers\Utils;

use InvalidArgumentException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;

class TarBuilder
{
    /**
     * @var array<array{source: string, target: string, mode: int|null}>
     */
    private array $files = [];

    /**
     * @var array<array{source: string, target: string, mode: int|null}>
     */
    private array $directories = [];

    /**
     * @var array<array{content: string, target: string, mode: int|null}>
     */
    private array $contents = [];

    /**
     * Add a single file from the local filesystem.
     */
    public function addFile(string $source, string $target, ?int $mode = null): self
    {
        if (!is_file($source)) {
            throw new InvalidArgumentException("Invalid file path: {$source}");
        }
        if ($mode !== null && ($mode < 0 || $mode > 0o777)) {
            throw new InvalidArgumentException("Invalid mode for file: {$mode}");
        }
        $this->files[] = [
            'source' => $source,
            'target' => $this->archivePath($target),
            'mode'   => $mode,
        ];
        return $this;
    }

    /**
     * Add a directory (recursively) from the local filesystem.
     */
    public function addDirectory(string $source, string $target, ?int $mode = null): self
    {
        $this->directories[] = [
            'source' => $source,
            'target' => $this->archivePath($target, true),
            'mode'   => $mode,
        ];
        return $this;
    }

    /**
     * Add inline string content that should become a file in the tar.
     */
    public function addContent(string $content, string $target, ?int $mode = null): self
    {
        $this->contents[] = [
            'content' => $content,
            'target'  => $this->archivePath($target),
            'mode'    => $mode,
        ];
        return $this;
    }

    /**
     * Builds the .tar archive from everything that was added (files, directories, contents).
     *
     * Returns the full path to the created .tar file.
     */
    public function buildTarArchive(): string
    {
        // Keep the staging boundary private even when the archive root has a custom mode.
        $parent = sys_get_temp_dir();
        if (PHP_OS_FAMILY === 'Linux') {
            $this->checkTempParent($parent);
        }
        $workspace = $this->createTempDir($parent);
        try {
            $tempDir = $workspace . '/root';
            if (!mkdir($tempDir)) {
                throw new RuntimeException('Failed to create archive root');
            }
            $this->copyFilesToLocalDir($tempDir, $this->files);
            $this->copyDirectoriesToLocalDir($tempDir, $this->directories);
            $this->createFilesFromContent($tempDir, $this->contents);

            if (PHP_OS_FAMILY === 'Linux') {
                // Publish only the finished, caller-owned file into the checked parent.
                $archive = $workspace . '/archive.tar';
                $this->runTarCommand($archive, $tempDir);
                $tarFilePath = $parent . '/tc_tar_' . bin2hex(random_bytes(16)) . '.tar';
                if (!chmod($archive, 0o600) || !rename($archive, $tarFilePath)) {
                    throw new RuntimeException('Failed to publish tar archive');
                }
                return $tarFilePath;
            }

            // Other Docker hosts retain their platform's temporary file handling.
            $tarFilePath = $this->createTempTarPath();
            $this->runTarCommand($tarFilePath, $tempDir);
            return $tarFilePath;
        } finally {
            $this->removeDirectoryRecursively($workspace);
        }
    }

    public function clear(): void
    {
        $this->files = [];
        $this->directories = [];
        $this->contents = [];
    }

    private function checkTempParent(string $parent): void
    {
        $error = 'Expected a trusted absolute temporary directory for tar staging';
        // Reject paths if shell escaping would drop bytes under the current locale.
        if (!str_starts_with($parent, '/') || str_contains($parent, "\0")
            || escapeshellarg($parent) !== "'" . str_replace("'", "'\\''", $parent) . "'") {
            throw new RuntimeException($error);
        }

        if (function_exists('posix_geteuid')) {
            $uid = posix_geteuid();
        } else {
            $status = @file_get_contents('/proc/self/status');
            if (!$status || !preg_match('/^Uid:\s+\d+\s+(\d+)/m', $status, $matches)) {
                throw new RuntimeException('Cannot determine effective user for tar staging');
            }
            $uid = (int) $matches[1];
        }

        clearstatcache(true);
        $path = '';
        foreach (explode('/', rtrim($parent, '/')) as $component) {
            if ($component === '.' || $component === '..') {
                throw new RuntimeException($error);
            }
            $path = rtrim($path, '/') . '/' . $component;
            $stat = @lstat($path);
            // Sticky directories protect the next entry only if its owner is trusted too.
            // Check every component, starting at /; we create the final entries ourselves.
            if (!$stat || ($stat['mode'] & 0o170000) !== 0o040000
                || !in_array($stat['uid'], [0, $uid], true)
                || (($stat['mode'] & 0o022) && !($stat['mode'] & 0o1000))) {
                throw new RuntimeException($error);
            }
        }
    }

    private function createTempDir(string $parent): string
    {
        $tmpDirName = $parent . '/tc_files_' . bin2hex(random_bytes(16));
        if (!mkdir($tmpDirName, 0o700)) {
            throw new RuntimeException("Failed to create temp directory: {$tmpDirName}");
        }

        return $tmpDirName;
    }

    private function createTempTarPath(): string
    {
        $tmpFile = tempnam(sys_get_temp_dir(), 'tc_tar_');

        if ($tmpFile === false) {
            throw new RuntimeException("Failed to create temp file for tar archive");
        }

        $tarFilePath = $tmpFile . '.tar';

        if (!rename($tmpFile, $tarFilePath)) {
            throw new RuntimeException("Failed renaming temp file to .tar");
        }
        return $tarFilePath;
    }

    private function runTarCommand(string $tarFilePath, string $sourceDir): void
    {
        if (PHP_OS_FAMILY === 'Darwin') {
            $additionalFlags = ' --disable-copyfile --no-xattrs';
        } else {
            $additionalFlags = '';
        }

        // without --disable-copyfile and --no-xattrs combination, tar will fail on macOS
        $cmd = sprintf(
            'tar %s -cf %s -C %s . 2>&1',
            $additionalFlags,
            escapeshellarg($tarFilePath),
            escapeshellarg($sourceDir)
        );

        exec($cmd, $output, $exitCode);

        if ($exitCode !== 0) {
            $errorText = implode("\n", $output);
            throw new RuntimeException("Failed to create tar archive:\n{$errorText}");
        }
    }

    private function removeDirectoryRecursively(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($iterator as $item) {
            if (!$item instanceof SplFileInfo) {
                continue;
            }
            $path = $item->getPathname();
            if (!$item->isLink() && $item->isDir()) {
                rmdir($path);
            } else {
                unlink($path);
            }
        }
        rmdir($dir);
    }

    /**
     * @param array<array{source: string, target: string, mode: int|null}> $files
     */
    private function copyFilesToLocalDir(string $tempDir, array $files): void
    {
        foreach ($files as $file) {
            $source = $file['source'];
            $target = $file['target'];
            $mode   = $file['mode'] ?? null;

            if (!is_file($source)) {
                throw new InvalidArgumentException("File not found: $source");
            }
            $destPath = $this->makeDestPath($tempDir, $target);
            $this->ensureParentDir($destPath);

            if (!copy($source, $destPath)) {
                throw new RuntimeException("Failed to copy file $source to $destPath");
            }
            if ($mode !== null) {
                chmod($destPath, $mode);
            }
        }
    }

    /**
     * @param array<array{source: string, target: string, mode: int|null}> $directories
     */
    private function copyDirectoriesToLocalDir(string $tempDir, array $directories): void
    {
        foreach ($directories as $dir) {
            $source = $dir['source'];
            $target = $dir['target'];
            $mode   = $dir['mode'] ?? null;

            if (!is_dir($source)) {
                throw new InvalidArgumentException("Directory not found: $source");
            }
            $destPath = $this->makeDestPath($tempDir, $target);
            $this->copyDirectoryRecursively($source, $destPath);

            if ($mode !== null) {
                chmod($destPath, $mode);
            }
        }
    }

    /**
     * @param array<array{content: string, target: string, mode: int|null}> $contents
     */
    private function createFilesFromContent(string $tempDir, array $contents): void
    {
        foreach ($contents as $content) {
            $data   = $content['content'];
            $target = $content['target'];
            $mode   = $content['mode'] ?? null;

            $destPath = $this->makeDestPath($tempDir, $target);
            $this->ensureParentDir($destPath);

            file_put_contents($destPath, $data);
            if ($mode !== null) {
                chmod($destPath, $mode);
            }
        }
    }

    private function copyDirectoryRecursively(string $sourceDir, string $destDir): void
    {
        if (!is_dir($destDir) && !mkdir($destDir, 0o777, true)) {
            throw new RuntimeException("Failed to create directory: $destDir");
        }

        $innerIterator = new RecursiveDirectoryIterator($sourceDir, \FilesystemIterator::SKIP_DOTS);

        /** @var RecursiveIteratorIterator<RecursiveDirectoryIterator> $iterator */
        $iterator = new RecursiveIteratorIterator(
            $innerIterator,
            RecursiveIteratorIterator::SELF_FIRST
        );

        foreach ($iterator as $item) {
            if (!$item instanceof SplFileInfo) {
                continue;
            }

            // SELF_FIRST visits and validates each parent before its children.
            $this->validateComponent($item->getFilename());
            /** @var RecursiveDirectoryIterator $innerIterator */
            $innerIterator = $iterator->getInnerIterator();
            $subPathName = $innerIterator->getSubPathName();
            $targetPath = $destDir . '/' . $subPathName;

            // Ensure the parent directory for the target path exists
            $this->ensureParentDir($targetPath);

            if ($item->isDir()) {
                if (!mkdir($targetPath, 0o777, true) && !is_dir($targetPath)) {
                    throw new RuntimeException(sprintf('Directory "%s" was not created', $targetPath));
                }
            } else {
                copy($item->getPathname(), $targetPath);
            }
        }
    }

    private function archivePath(string $target, bool $directory = false): string
    {
        if ($directory && ($target === '' || $target === '/')) {
            return '';
        }
        if (str_starts_with($target, '/')) {
            $target = substr($target, 1);
        }
        if ($directory && str_ends_with($target, '/')) {
            $target = substr($target, 0, -1);
        }
        if (preg_match('/^[a-zA-Z]:/', $target)) {
            throw new InvalidArgumentException('Invalid archive drive prefix');
        }
        foreach (explode('/', $target) as $component) {
            $this->validateComponent($component);
        }
        return $target;
    }

    private function validateComponent(string $component): void
    {
        if ($component === '' || $component === '.' || $component === '..'
            || str_contains($component, "\0") || str_contains($component, '\\')) {
            throw new InvalidArgumentException('Invalid archive path component');
        }

        // Only Windows staging interprets these names as aliases, streams or devices.
        if (PHP_OS_FAMILY !== 'Windows') {
            return;
        }
        if (rtrim($component, '. ') !== $component
            || preg_match('/[\x00-\x1f\\\\:<>"|?*]/', $component)
            || preg_match('/^(?:con|prn|aux|nul|conin\$|conout\$|(?:com|lpt)[1-9¹²³]) *(?:\.|$)/iu', $component) !== 0) {
            throw new InvalidArgumentException('Invalid archive path component');
        }
    }

    private function makeDestPath(string $tempDir, string $target): string
    {
        return $tempDir . '/' . $target;
    }

    private function ensureParentDir(string $path): void
    {
        $parent = dirname($path);
        if (!is_dir($parent) && !mkdir($parent, 0o777, true) && !is_dir($parent)) {
            throw new RuntimeException("Failed to create parent directory: $parent");
        }
    }
}

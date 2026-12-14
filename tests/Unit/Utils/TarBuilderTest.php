<?php

declare(strict_types=1);

namespace Testcontainers\Tests\Unit\Utils;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use Testcontainers\Utils\TarBuilder;

/**
 * @covers \Testcontainers\Utils\TarBuilder
 */
class TarBuilderTest extends TestCase
{
    private const TEST_CONTENT = 'hello world';
    // Literal names on POSIX, but aliases or invalid filenames on Windows staging hosts.
    private const POSIX_TARGETS = [
        'stream' => 'data/file:stream',
        'nested colon' => 'data/a:b',
        'trailing dot' => 'data./file',
        'trailing space' => 'data /file',
        'final dot' => 'data/report.',
        'final space' => 'data/report ',
        'device' => 'data/COM1.txt',
        'device alias' => 'LPT²',
        'control' => "data\nfile",
        'wildcard' => 'data/*',
    ];
    private string $tempDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tempDir = sys_get_temp_dir() . '/tarbuilder_test_' . uniqid('', true);
        mkdir($this->tempDir);
    }

    protected function tearDown(): void
    {
        $this->removeDirectoryRecursively($this->tempDir);
        parent::tearDown();
    }

    public function testLinuxArchiveRemainsPrivateInCheckedParent(): void
    {
        if (PHP_OS_FAMILY !== 'Linux') {
            self::markTestSkipped('Linux temporary directory policy only.');
        }

        $archive = (new TarBuilder())->addContent(self::TEST_CONTENT, 'item')->buildTarArchive();
        try {
            self::assertSame(realpath(sys_get_temp_dir()), dirname($archive));
            self::assertStringEndsWith('.tar', $archive);
            self::assertSame(0o600, fileperms($archive) & 0o777);
            self::assertSame(fileowner($this->tempDir), fileowner($archive));
        } finally {
            unlink($archive);
        }
    }

    /** @return iterable<string, array{int, string, bool}> */
    public static function tempParents(): iterable
    {
        yield 'private' => [0o700, '', true];
        yield 'protected ancestor' => [0o755, '/child', true];
        yield 'sticky shared parent' => [0o1777, '', true];
        yield 'private child under sticky ancestor' => [0o1777, '/child', true];
        yield 'shared parent' => [0o777, '', false];
        yield 'group writable ancestor' => [0o770, '/child', false];
        yield 'world writable ancestor' => [0o707, '/child', false];
        yield 'not a directory' => [0o700, '/file', false];
        yield 'missing' => [0o700, '/missing', false];
        yield 'parent component' => [0o700, '/child/..', false];
        yield 'current component' => [0o700, '/./child', false];
    }

    /** @dataProvider tempParents */
    public function testLinuxTempParentPolicy(int $mode, string $suffix, bool $allowed): void
    {
        if (PHP_OS_FAMILY !== 'Linux') {
            self::markTestSkipped('Linux temporary directory policy only.');
        }

        chmod($this->tempDir, 0o700);
        $parent = $this->tempDir . '/parent';
        mkdir($parent . '/child', 0o700, true);
        touch($parent . '/file');
        chmod($parent, $mode);
        // Exercise explicit paths without changing PHP's process-wide temp directory.
        $check = new \ReflectionMethod(TarBuilder::class, 'checkTempParent');
        if (!$allowed) {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('trusted absolute temporary directory');
        }
        self::assertNull($check->invoke(new TarBuilder(), $parent . $suffix));
    }

    public function testShouldAddSingleFile(): void
    {
        $sourceFile = $this->tempDir . '/file.txt';
        file_put_contents($sourceFile, self::TEST_CONTENT);

        $tarBuilder = new TarBuilder();
        $tarBuilder->addFile($sourceFile, 'mydir/file_in_tar.txt', 0o644);

        $tarPath = $tarBuilder->buildTarArchive();

        $this->assertFileExists($tarPath, 'Tar file was not created');

        $extractDir = $this->tempDir . '/extract';
        mkdir($extractDir);
        $this->extractTar($tarPath, $extractDir);

        $extractedFile = $extractDir . '/mydir/file_in_tar.txt';
        $this->assertFileExists($extractedFile);
        $this->assertSame(self::TEST_CONTENT, file_get_contents($extractedFile));

        $perms = substr(sprintf('%o', fileperms($extractedFile)), -3);
        $this->assertSame('644', $perms, 'Expected file mode 0644');
    }

    public function testShouldAddDirectoryRecursively(): void
    {
        $localDir = $this->tempDir . '/localdir';
        mkdir($localDir);
        file_put_contents($localDir . '/one.txt', 'file1');
        file_put_contents($localDir . '/two.txt', 'file2');

        $tarBuilder = new TarBuilder();
        $tarBuilder->addDirectory($localDir, 'mydir', 0o755);
        $tarPath = $tarBuilder->buildTarArchive();

        $this->assertFileExists($tarPath);

        $extractDir = $this->tempDir . '/extractdir';
        mkdir($extractDir);
        $this->extractTar($tarPath, $extractDir);

        $oneExtracted = $extractDir . '/mydir/one.txt';
        $twoExtracted = $extractDir . '/mydir/two.txt';
        $this->assertFileExists($oneExtracted);
        $this->assertFileExists($twoExtracted);

        $this->assertSame('file1', file_get_contents($oneExtracted));
        $this->assertSame('file2', file_get_contents($twoExtracted));

        $dirPerms = substr(sprintf('%o', fileperms($extractDir . '/mydir')), -3);
        $this->assertSame('755', $dirPerms, 'Expected directory mode 0755');
    }

    public function testShouldAddInlineContent(): void
    {
        $content = "Inline content test\nLine2";

        $tarBuilder = new TarBuilder();
        $tarBuilder->addContent($content, 'some/path/inline.txt', 0o777);
        $tarPath = $tarBuilder->buildTarArchive();

        $this->assertFileExists($tarPath);

        $extractDir = $this->tempDir . '/extractContent';
        mkdir($extractDir);
        $this->extractTar($tarPath, $extractDir);

        $inlineExtracted = $extractDir . '/some/path/inline.txt';
        $this->assertFileExists($inlineExtracted);
        $this->assertSame($content, file_get_contents($inlineExtracted));

        $perms = substr(sprintf('%o', fileperms($inlineExtracted)), -3);
        $this->assertSame('777', $perms, 'Expected file mode 0777');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalidTargets(): iterable
    {
        foreach (['addFile', 'addDirectory', 'addContent'] as $method) {
            foreach ([
                'current' => '.',
                'parent' => '..',
                'absolute parent component' => '/data/../file',
                'relative dot component' => 'data/./file',
                'empty component' => 'data//file',
                'double root' => '//data',
                'backslash' => 'data\\file',
                'drive' => 'C:/data',
                'drive relative' => 'C:data',
                'drive after root' => '/C:/data',
                'nul' => "data\0file",
            ] + (PHP_OS_FAMILY === 'Windows' ? self::POSIX_TARGETS : []) as $case => $target) {
                yield "$method $case" => [$method, $target];
            }
            if ($method !== 'addDirectory') {
                yield "$method empty" => [$method, ''];
                yield "$method root" => [$method, '/'];
                yield "$method trailing separator" => [$method, 'data/'];
            }
        }
    }

    /**
     * @dataProvider invalidTargets
     */
    public function testRejectsInvalidTargetBeforeStaging(string $method, string $target): void
    {
        $builder = new TarBuilder();
        $this->expectException(InvalidArgumentException::class);
        $builder->$method($method === 'addDirectory' ? __DIR__ : __FILE__, $target);
    }

    public function testAbsoluteAndRelativeTargetsShareArchiveNamespace(): void
    {
        $source = $this->tempDir . '/source';
        mkdir($source . '/nested', 0o755, true);
        file_put_contents($source . '/nested/item', self::TEST_CONTENT);
        $archive = (new TarBuilder())
            ->addDirectory($source, '/opt/config/', 0o750)
            ->addFile($source . '/nested/item', '/opt/.config file', 0o640)
            ->addContent('inline', '/opt/inline', 0o600)
            ->addContent('relative', 'opt/0')
            ->buildTarArchive();

        $this->extractTar($archive, $this->tempDir);
        $opt = $this->tempDir . '/opt';
        $this->assertSame(self::TEST_CONTENT, file_get_contents($opt . '/config/nested/item'));
        $this->assertSame(self::TEST_CONTENT, file_get_contents($opt . '/.config file'));
        $this->assertSame('inline', file_get_contents($opt . '/inline'));
        $this->assertSame('relative', file_get_contents($opt . '/0'));
        $this->assertSame(0o750, fileperms($opt . '/config') & 0o777);
        $this->assertSame(0o640, fileperms($opt . '/.config file') & 0o777);
        $this->assertSame(0o600, fileperms($opt . '/inline') & 0o777);
    }

    public function testPosixStagingPreservesLiteralNames(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('Windows rejects these targets before staging.');
        }

        $source = $this->tempDir . '/source';
        mkdir($source);
        file_put_contents($source . '/NUL', self::TEST_CONTENT);
        $builder = (new TarBuilder())
            ->addDirectory($source, '/etc/config:local')
            ->addFile($source . '/NUL', '/etc/aux.txt');
        foreach (self::POSIX_TARGETS as $content => $target) {
            $builder->addContent($content, $target);
        }

        $this->extractTar($builder->buildTarArchive(), $this->tempDir);
        $this->assertSame(self::TEST_CONTENT, file_get_contents($this->tempDir . '/etc/config:local/NUL'));
        $this->assertSame(self::TEST_CONTENT, file_get_contents($this->tempDir . '/etc/aux.txt'));
        foreach (self::POSIX_TARGETS as $content => $target) {
            $this->assertSame($content, file_get_contents($this->tempDir . '/' . $target));
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function directoryRoots(): iterable
    {
        yield 'absolute root' => ['/'];
        yield 'legacy empty alias' => [''];
    }

    /**
     * @dataProvider directoryRoots
     */
    public function testDirectoryCanTargetArchiveRoot(string $target): void
    {
        $source = $this->tempDir . '/source';
        mkdir($source);
        file_put_contents($source . '/item', self::TEST_CONTENT);
        $archive = (new TarBuilder())->addDirectory($source, $target, 0o750)->buildTarArchive();

        $this->extractTar($archive, $this->tempDir);
        $this->assertSame(self::TEST_CONTENT, file_get_contents($this->tempDir . '/item'));
        $this->assertSame(0o750, fileperms($this->tempDir) & 0o777);
    }

    public function testShouldFailOnInvalidFilePath(): void
    {
        $tarBuilder = new TarBuilder();
        $this->expectException(InvalidArgumentException::class);
        $tarBuilder->addFile('/some/nonexistent/file', 'target.txt');
    }

    public function testShouldFailOnEmptyTarget(): void
    {
        $localFile = $this->tempDir . '/somefile.txt';
        file_put_contents($localFile, 'abc');

        $tarBuilder = new TarBuilder();
        $this->expectException(InvalidArgumentException::class);
        $tarBuilder->addFile($localFile, '');
    }

    public function testShouldFailOnInvalidMode(): void
    {
        $localFile = $this->tempDir . '/somefile.txt';
        file_put_contents($localFile, 'abc');

        $tarBuilder = new TarBuilder();
        $this->expectException(InvalidArgumentException::class);
        $tarBuilder->addFile($localFile, 'target.txt', 9999);
    }

    public function testShouldCreateEmptyTarIfNoItemsAdded(): void
    {
        $tarBuilder = new TarBuilder();

        $tarPath = $tarBuilder->buildTarArchive();
        $this->assertFileExists($tarPath);

        $extractDir = $this->tempDir . '/extractEmpty';
        mkdir($extractDir);
        $this->extractTar($tarPath, $extractDir);

        $scanned = array_diff(scandir($extractDir) ?: [], ['.', '..']);
        $this->assertCount(0, $scanned, 'Expected empty directory');
    }

    public function testShouldClearItems(): void
    {
        $tarBuilder = new TarBuilder();
        $localFile = $this->tempDir . '/somefile.txt';
        file_put_contents($localFile, 'abc');
        $tarBuilder->addFile($localFile, 'test.txt');

        $tarBuilder->clear();

        $tarPath = $tarBuilder->buildTarArchive();
        $this->assertFileExists($tarPath);

        $extractDir = $this->tempDir . '/extractCleared';
        mkdir($extractDir);
        $this->extractTar($tarPath, $extractDir);

        $scanned = array_diff(scandir($extractDir) ?: [], ['.', '..']);
        $this->assertCount(0, $scanned, 'Expected no files after clear()');
    }

    /**
     * Helper function to extract a .tar for verification.
     */
    private function extractTar(string $tarPath, string $destination): void
    {
        $cmd = sprintf(
            'tar -xpf %s -C %s 2>&1',
            escapeshellarg($tarPath),
            escapeshellarg($destination)
        );

        exec($cmd, $output, $exitCode);
        unlink($tarPath);
        if ($exitCode !== 0) {
            $errorText = implode("\n", $output);
            throw new RuntimeException("Failed to extract tar:\n{$errorText}");
        }
    }

    /**
     * Recursively remove directory.
     */
    private function removeDirectoryRecursively(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }

        /** @var RecursiveIteratorIterator<RecursiveDirectoryIterator> $items */
        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($items as $item) {
            if (!$item instanceof SplFileInfo) {
                continue;
            }
            if ($item->isDir()) {
                rmdir($item->getRealPath());
            } else {
                unlink($item->getRealPath());
            }
        }
        rmdir($path);
    }
}

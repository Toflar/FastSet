<?php

declare(strict_types=1);

namespace Toflar\FastSet\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Toflar\FastSet\CacheDirectory;
use Toflar\FastSet\FastSet;
use Toflar\FastSet\SetBuilder;

final class FastSetTest extends TestCase
{
    private string $testDirectory;

    protected function setUp(): void
    {
        $testDir = __DIR__.'/../var';
        $this->removeDirectory($testDir);
        mkdir($testDir, 0777, true);
        $this->testDirectory = $testDir;
    }

    public function testFastSetFailsWithWrongFileFormat(): void
    {
        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('Invalid file format. Ensure you have built it using the SetBuilder class!');

        $fastSet = new FastSet($this->testDirectory);
        $fastSet->build(__DIR__.'/Fixtures/terms_de.txt');
    }

    #[TestWith(['xxh3'])]
    #[TestWith(['xxh128'])]
    public function testWorkingWithSetBuilderWithoutGzipCompression(string $hashAlgorithm): void
    {
        // Build a set without gzip but with our prefix algorithm
        SetBuilder::buildSet(__DIR__.'/Fixtures/terms_de.txt', $this->testDirectory.'/terms_encoded.txt');

        // File size of the encoded file must be definitely smaller
        $this->assertLessThan(filesize(__DIR__.'/Fixtures/terms_de.txt'), filesize($this->testDirectory.'/terms_encoded.txt'));

        $fastSet = new FastSet($this->testDirectory, $hashAlgorithm);
        $fastSet->build($this->testDirectory.'/terms_encoded.txt');

        $this->assertFastSetContents($fastSet);
    }

    #[TestWith(['xxh3'])]
    #[TestWith(['xxh128'])]
    public function testWorkingWithSetBuilderWithGzipCompression(string $hashAlgorithm): void
    {
        // Build a set without gzip but with our prefix algorithm
        SetBuilder::buildSet(__DIR__.'/Fixtures/terms_de.txt', $this->testDirectory.'/terms_encoded.txt');
        // Also build the gzipped one
        SetBuilder::buildSet(__DIR__.'/Fixtures/terms_de.txt', $this->testDirectory.'/terms_gzipped.gz');

        // File size of the encoded file must be definitely smaller
        $this->assertLessThan(filesize(__DIR__.'/Fixtures/terms_de.txt'), filesize($this->testDirectory.'/terms_encoded.txt'));
        // File size of the gzipped file must be even smaller
        $this->assertLessThan(filesize($this->testDirectory.'/terms_encoded.txt'), filesize($this->testDirectory.'/terms_gzipped.gz'));

        $fastSet = new FastSet($this->testDirectory, $hashAlgorithm);
        $fastSet->build($this->testDirectory.'/terms_gzipped.gz');

        $this->assertFastSetContents($fastSet);
    }

    #[DataProvider('invalidCacheProvider')]
    public function testRejectsInvalidCache(string $algorithm, string|null $hashes, string|null $index): void
    {
        if (null !== $hashes) {
            file_put_contents($this->testDirectory.'/hashes_'.$algorithm.'.bin', $hashes);
        }

        if (null !== $index) {
            file_put_contents($this->testDirectory.'/index_'.$algorithm.'.bin', $index);
        }

        $fastSet = new FastSet($this->testDirectory, $algorithm);

        try {
            $fastSet->initialize();
            $this->fail('Malformed cache must fail during initialization.');
        } catch (\RuntimeException $exception) {
            $this->assertMatchesRegularExpression('/^(Invalid FastSet|Hashes)/', $exception->getMessage());
        }

        // A failed initialization must allow recovery on the same instance
        SetBuilder::buildFromArray(['test'], $this->testDirectory.'/source');
        $fastSet->build($this->testDirectory.'/source');
        $fastSet->initialize();
        $this->assertTrue($fastSet->has('test'));
        $this->assertFalse($fastSet->has('missing'));
    }

    /**
     * @return \Generator<string, array{string, ?string, ?string}>
     */
    public static function invalidCacheProvider(): iterable
    {
        foreach (['xxh3' => 6, 'xxh128' => 14] as $algorithm => $tailLength) {
            $emptyIndex = str_repeat(pack('V', 0), 65537);
            $hashes = str_repeat('a', $tailLength * 2);
            $cases = [
                'missing files' => [null, null],
                'missing hashes' => [null, $emptyIndex],
                'missing index' => ['', null],
                'empty files' => ['', ''],
                'short index' => ['', substr($emptyIndex, 0, -1)],
                'missing final offset' => ['', substr($emptyIndex, 0, -4)],
                'oversized index' => ['', $emptyIndex.pack('V', 0)],
                'incomplete hash' => ['a', $emptyIndex],
                'truncated hashes' => [substr($hashes, 0, $tailLength), str_repeat(pack('V', 0), 65536).pack('V', 2)],
                'out of bounds' => ['', pack('V', 0).str_repeat(pack('V', 1), 65536)],
                'decreasing offsets' => [$hashes, pack('V', 0).pack('V', 2).pack('V', 1).str_repeat(pack('V', 2), 65534)],
                'nonzero first offset' => [$hashes, str_repeat(pack('V', 1), 65536).pack('V', 2)],
                'incorrect final offset' => [$hashes, $emptyIndex],
            ];

            foreach ($cases as $name => [$hashesBlob, $indexBlob]) {
                yield $algorithm.' '.$name => [$algorithm, $hashesBlob, $indexBlob];
            }
        }
    }

    #[TestWith(['xxh3'])]
    #[TestWith(['xxh128'])]
    public function testEmptySetIsValid(string $algorithm): void
    {
        SetBuilder::buildFromArray([], $this->testDirectory.'/source');
        $fastSet = new FastSet($this->testDirectory, $algorithm);
        $fastSet->build($this->testDirectory.'/source');
        $fastSet->initialize();

        $this->assertFalse($fastSet->has('test'));
        $this->assertFalse($fastSet->has(''));
    }

    #[TestWith([0022, 0644])]
    #[TestWith([0002, 0664])]
    public function testBuildUsesUmaskPermissions(int $mask, int $expectedPermissions): void
    {
        if ('Windows' === PHP_OS_FAMILY) {
            $this->markTestSkipped('POSIX permission bits are required.');
        }

        SetBuilder::buildFromArray(['test'], $this->testDirectory.'/source');
        $previousMask = umask($mask);

        try {
            (new FastSet($this->testDirectory))->build($this->testDirectory.'/source');
        } finally {
            umask($previousMask);
        }

        $this->assertSame($expectedPermissions, fileperms($this->testDirectory.'/hashes_xxh3.bin') & 0777);
        $this->assertSame($expectedPermissions, fileperms($this->testDirectory.'/index_xxh3.bin') & 0777);
    }

    public function testRebuildPreservesExistingPermissions(): void
    {
        if ('Windows' === PHP_OS_FAMILY) {
            $this->markTestSkipped('POSIX permission bits are required.');
        }

        SetBuilder::buildFromArray(['test'], $this->testDirectory.'/source');
        $set = new FastSet($this->testDirectory);
        $set->build($this->testDirectory.'/source');
        chmod($this->testDirectory.'/hashes_xxh3.bin', 0600);
        chmod($this->testDirectory.'/index_xxh3.bin', 0640);
        $hashesInode = fileinode($this->testDirectory.'/hashes_xxh3.bin');
        $set->build($this->testDirectory.'/source');
        clearstatcache();

        $this->assertSame($hashesInode, fileinode($this->testDirectory.'/hashes_xxh3.bin'));
        $this->assertSame(0600, fileperms($this->testDirectory.'/hashes_xxh3.bin') & 0777);
        $this->assertSame(0640, fileperms($this->testDirectory.'/index_xxh3.bin') & 0777);
        $this->assertTrue($set->has('test'));
    }

    #[TestWith(['xxh3'])]
    #[TestWith(['xxh128'])]
    public function testReadsExistingCacheWithoutWriteAccess(string $algorithm): void
    {
        if ('Windows' === PHP_OS_FAMILY) {
            $this->markTestSkipped('POSIX permission bits are required.');
        }

        SetBuilder::buildFromArray(['test'], $this->testDirectory.'/source');
        (new FastSet($this->testDirectory, $algorithm))->build($this->testDirectory.'/source');
        chmod($this->testDirectory.'/hashes_'.$algorithm.'.bin', 0444);
        chmod($this->testDirectory.'/index_'.$algorithm.'.bin', 0444);
        chmod($this->testDirectory, 0555);

        try {
            $set = new FastSet($this->testDirectory, $algorithm);
            $set->initialize();
            $this->assertTrue($set->has('test'));
            $this->assertFalse($set->has('missing'));
            $this->assertFileDoesNotExist($this->testDirectory.'/lock_'.$algorithm);
        } finally {
            chmod($this->testDirectory, 0755);
            chmod($this->testDirectory.'/hashes_'.$algorithm.'.bin', 0644);
            chmod($this->testDirectory.'/index_'.$algorithm.'.bin', 0644);
        }
    }

    public function testFailedBuildPreservesPreviousCache(): void
    {
        SetBuilder::buildFromArray(['test'], $this->testDirectory.'/source');
        $fastSet = new FastSet($this->testDirectory);
        $fastSet->build($this->testDirectory.'/source');
        $hashes = file_get_contents($this->testDirectory.'/hashes_xxh3.bin');
        $index = file_get_contents($this->testDirectory.'/index_xxh3.bin');

        try {
            $fastSet->build(__DIR__.'/Fixtures/terms_de.txt');
            $this->fail('Invalid source must fail.');
        } catch (\UnexpectedValueException) {
            $this->assertSame($hashes, file_get_contents($this->testDirectory.'/hashes_xxh3.bin'));
            $this->assertSame($index, file_get_contents($this->testDirectory.'/index_xxh3.bin'));
            $this->assertSame([], $this->temporaryFiles());
        }

        $this->assertTrue($fastSet->has('test'));
    }

    #[TestWith(['xxh3'])]
    #[TestWith(['xxh128'])]
    public function testFailedPublicationCanBeRecovered(string $algorithm): void
    {
        SetBuilder::buildFromArray(['test'], $this->testDirectory.'/source');
        $indexPath = $this->testDirectory.'/index_'.$algorithm.'.bin';
        mkdir($indexPath);
        $set = new FastSet($this->testDirectory, $algorithm);

        try {
            $set->build($this->testDirectory.'/source');
            $this->fail('Publishing over a directory must fail.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Cannot publish FastSet index.', $exception->getMessage());
        }

        $this->assertSame([], $this->temporaryFiles());

        try {
            $set->initialize();
            $this->fail('An incomplete publication must not be accepted.');
        } catch (\RuntimeException) {
            // Remove the obstruction and verify the same instance can recover
        }

        rmdir($indexPath);
        $set->build($this->testDirectory.'/source');
        $this->assertTrue($set->has('test'));
        $this->assertFalse($set->has('missing'));
    }

    #[TestWith(['build'])]
    #[TestWith(['read'])]
    public function testCacheOperationsWaitForLock(string $operation): void
    {
        $this->skipOnWindows('stream_select() does not work on process pipes on Windows.');

        SetBuilder::buildFromArray(['common', 'first'], $this->testDirectory.'/first');
        (new FastSet($this->testDirectory))->build($this->testDirectory.'/first');
        $lock = fopen($this->testDirectory.'/hashes_xxh3.bin', 'r+');
        $this->assertTrue(flock($lock, LOCK_EX));
        [$process, $pipes] = $this->startCacheWorker($operation, 'xxh3');

        try {
            $this->assertSame("ready\n", fgets($pipes[1]));
            fwrite($pipes[0], "go\n");
            $read = [$pipes[1]];
            $write = $except = [];
            $this->assertSame(0, stream_select($read, $write, $except, 0, 100000));
            flock($lock, LOCK_UN);
            $this->assertWorkerSucceeded($process, $pipes);
        } finally {
            fclose($lock);
        }
    }

    #[TestWith(['xxh3'])]
    #[TestWith(['xxh128'])]
    public function testConcurrentCacheConstruction(string $algorithm): void
    {
        $this->skipOnWindows('Not verified on Windows: file locks behave differently.');

        SetBuilder::buildFromArray(['common', 'first'], $this->testDirectory.'/first');
        SetBuilder::buildFromArray(['common', 'second'], $this->testDirectory.'/second');
        (new FastSet($this->testDirectory, $algorithm))->build($this->testDirectory.'/first');
        $workers = [];

        foreach (['build', 'build', 'read'] as $operation) {
            $workers[] = $this->startCacheWorker($operation, $algorithm);
        }

        foreach ($workers as [$process, $pipes]) {
            $this->assertSame("ready\n", fgets($pipes[1]));
            fwrite($pipes[0], "go\n");
        }

        foreach ($workers as [$process, $pipes]) {
            $this->assertWorkerSucceeded($process, $pipes);
        }

        $this->assertSame([], $this->temporaryFiles());
    }

    public function testCallerCacheTracksSourceChanges(): void
    {
        $source = $this->testDirectory.'/source';
        $cache = $this->testDirectory.'/cache';
        SetBuilder::buildFromArray(['first'], $source);
        $this->assertTrue(FastSet::fromSource($source, [new CacheDirectory($cache)])->has('first'));

        SetBuilder::buildFromArray(['changed'], $source);
        $set = FastSet::fromSource($source, [new CacheDirectory($cache)]);
        $this->assertTrue($set->has('changed'));
        $this->assertFalse($set->has('first'));
        $this->assertCount(2, glob($cache.'/*/index_xxh3.bin') ?: []);
    }

    public function testColdFromSourceCanReopenThePublishedDictionary(): void
    {
        $source = $this->testDirectory.'/source';
        SetBuilder::buildFromArray(['first'], $source);
        $reference = new FastSet($this->testDirectory);
        $reference->build($source);
        $cache = new CacheDirectory($this->testDirectory.'/cache', $reference->compiledHash());

        $set = FastSet::fromSource($source, [$cache]);
        // Checksum verification rereads the compiled pair from the returned instance's directory
        $set->initialize($cache);

        $this->assertTrue($set->has('first'));
    }

    public function testFromSourceUsesTheSuppliedSharedDirectory(): void
    {
        $this->packageSource('first');
        $shared = $this->testDirectory.'/shared';
        $fallback = $this->testDirectory.'/fallback';
        mkdir($shared);

        $set = FastSet::fromSource($this->testDirectory.'/source', [new CacheDirectory($shared), new CacheDirectory($fallback)]);

        $this->assertTrue($set->has('first'));
        $this->assertCount(1, glob($shared.'/*/index_xxh3.bin') ?: []);
        $this->assertDirectoryDoesNotExist($fallback);
    }

    public function testChecksumIsSpecificToEachCacheDirectory(): void
    {
        $source = $this->testDirectory.'/source';
        SetBuilder::buildFromArray(['first'], $source);
        $verified = $this->testDirectory.'/verified';
        $local = $this->testDirectory.'/local';
        $directories = [new CacheDirectory($verified, str_repeat('0', 128), 'sha512'), new CacheDirectory($local)];

        $this->assertTrue(FastSet::fromSource($source, $directories)->has('first'));
        $this->assertSame([], glob($verified.'/*/index_xxh3.bin'));
        $this->assertCount(1, glob($local.'/*/index_xxh3.bin') ?: []);
    }

    public function testWarmFallbackDoesNotCreatePublicEntry(): void
    {
        $source = $this->testDirectory.'/source';
        $this->packageSource('first');
        FastSet::fromSource($source, [new CacheDirectory($this->testDirectory.'/fallback')]);

        $this->runSharedWorker('shared-default', 'xxh3');
        $this->assertSame([], glob($this->testDirectory.'/fast-set-*'));
    }

    public function testUncheckedConfigurationUsesFirstSuppliedDirectory(): void
    {
        SetBuilder::buildFromArray(['first'], $this->testDirectory.'/source');
        $this->runSharedWorker('shared-unpackaged', 'xxh3');
        $this->assertCount(1, $this->sharedEntries());
        $this->assertSame([], glob($this->testDirectory.'/fallback-*'));
    }

    public function testSharedCacheReusesSourceContentsAcrossCallers(): void
    {
        $this->packageSource('first');
        copy($this->testDirectory.'/source', $this->testDirectory.'/copy');
        $this->runSharedWorker('shared-first', 'xxh3');
        $entries = $this->sharedEntries();
        $this->assertCount(1, $entries);

        $this->runSharedWorker('shared-copy', 'xxh3');
        $this->assertSame($entries, $this->sharedEntries());
        $this->assertSame([], glob($this->testDirectory.'/fallback-*'));

        $this->runSharedWorker('shared-first', 'xxh128');
        $this->assertCount(2, $this->sharedEntries());

        $this->packageSource('second');
        $this->runSharedWorker('shared-second', 'xxh3');
        $this->assertCount(3, $this->sharedEntries());
    }

    public function testSharedCacheIgnoresAnOlderFormat(): void
    {
        $this->packageSource('first');
        $this->runSharedWorker('shared-first', 'xxh3');
        [$entry] = $this->sharedEntries();
        $digest = hash_file('sha256', $this->testDirectory.'/source');
        $this->assertSame('fast-set-'.hash('sha256', "prefix16-offset32le-v1\0xxh3\0".$digest), basename($entry));
        $oldEntry = \dirname($entry).'/fast-set-'.hash('sha256', "old-format\0xxh3\0".$digest);
        rename($entry, $oldEntry);

        $this->runSharedWorker('shared-first', 'xxh3');
        $this->assertEqualsCanonicalizing([$entry, $oldEntry], $this->sharedEntries());
    }

    public function testConcurrentFirstUseRebuildsAnAbandonedOrDeletedSharedCache(): void
    {
        $this->skipOnWindows('Not verified on Windows: deletes read-only files.');

        $this->packageSource('first');
        $this->runSharedWorker('shared-first', 'xxh3');
        [$entry] = $this->sharedEntries();
        $abandoned = $entry.'.stage-interrupted';
        rename($entry, $abandoned);
        unlink($abandoned.'/index_xxh3.bin');

        $workers = [];

        for ($i = 0; $i < 4; ++$i) {
            $workers[] = $this->startCacheWorker('shared-first', 'xxh3');
        }

        foreach ($workers as [$process, $pipes]) {
            $this->assertSame("ready\n", fgets($pipes[1]));
            fwrite($pipes[0], "go\n");
        }

        foreach ($workers as [$process, $pipes]) {
            $this->assertWorkerSucceeded($process, $pipes);
        }

        $this->assertDirectoryExists($abandoned);
        $this->assertSame([$entry], $this->sharedEntries());
        $this->assertSame([], glob($this->testDirectory.'/fallback-*'));

        $this->removeDirectory($entry);
        $this->runSharedWorker('shared-first', 'xxh3');
        $this->assertSame([$entry], $this->sharedEntries());
    }

    #[TestWith(['both'])]
    #[TestWith(['hashes_xxh3.bin'])]
    #[TestWith(['index_xxh3.bin'])]
    public function testSubstitutedCompiledSetFallsBackToTrustedSource(string $replace): void
    {
        $this->skipOnWindows('Asserts POSIX permission bits.');

        $this->packageSource('first');
        $this->runSharedWorker('shared-first', 'xxh3');
        [$entry] = $this->sharedEntries();
        $this->assertSame(0755, fileperms($entry) & 0777);
        $this->assertSame(0444, fileperms($entry.'/hashes_xxh3.bin') & 0777);
        $this->assertSame(0444, fileperms($entry.'/index_xxh3.bin') & 0777);

        // Replace the published pair with a complete dictionary of the same size
        SetBuilder::buildFromArray(['second'], $this->testDirectory.'/wrong');
        (new FastSet($this->testDirectory))->build($this->testDirectory.'/wrong');

        foreach (['hashes_xxh3.bin', 'index_xxh3.bin'] as $file) {
            if ('both' === $replace || $file === $replace) {
                unlink($entry.'/'.$file);
                copy($this->testDirectory.'/'.$file, $entry.'/'.$file);
            }
        }

        $this->runSharedWorker('shared-default', 'xxh3');
        $this->assertFileExists($this->testDirectory.'/fallback/'.basename($entry).'/index_xxh3.bin');
        touch($this->testDirectory.'/blocked');
        $this->runSharedWorker('shared-blocked', 'xxh3');
    }

    private function skipOnWindows(string $reason): void
    {
        if ('Windows' === PHP_OS_FAMILY) {
            $this->markTestSkipped($reason);
        }
    }

    /**
     * @return list<string>
     */
    private function temporaryFiles(): array
    {
        // Windows keeps only the first three characters of a tempnam() prefix
        // https://www.php.net/manual/en/function.tempnam.php
        $prefix = 'Windows' === PHP_OS_FAMILY ? '.fa' : '.fast-set-';

        return glob($this->testDirectory.'/'.$prefix.'*') ?: [];
    }

    private function packageSource(string $term): void
    {
        $source = $this->testDirectory.'/source';
        SetBuilder::buildFromArray([$term], $source);

        foreach (['xxh3', 'xxh128'] as $algorithm) {
            $set = new FastSet($this->testDirectory, $algorithm);
            $set->build($source);
            file_put_contents($this->testDirectory.'/expected-'.$algorithm, $set->compiledHash('sha512'));
        }
    }

    private function runSharedWorker(string $operation, string $algorithm): void
    {
        [$process, $pipes] = $this->startCacheWorker($operation, $algorithm);
        $this->assertSame("ready\n", fgets($pipes[1]));
        fwrite($pipes[0], "go\n");
        $this->assertWorkerSucceeded($process, $pipes);
    }

    /**
     * @return list<string>
     */
    private function sharedEntries(): array
    {
        return glob($this->testDirectory.'/fast-set-'.str_repeat('[a-f0-9]', 64), GLOB_ONLYDIR) ?: [];
    }

    /**
     * @return array{resource, array<int, resource>}
     */
    private function startCacheWorker(string $operation, string $algorithm): array
    {
        if (!\function_exists('proc_open')) {
            $this->markTestSkipped('Process control is required for concurrency tests.');
        }

        $process = proc_open(
            [PHP_BINARY, '-d', 'disable_functions=tmpfile', '-d', 'sys_temp_dir='.$this->testDirectory, __DIR__.'/Fixtures/cache-worker.php', $this->testDirectory, $operation, $algorithm],
            [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
            $pipes,
        );
        $this->assertIsResource($process);
        stream_set_timeout($pipes[1], 20);

        return [$process, $pipes];
    }

    /**
     * @param resource             $process
     * @param array<int, resource> $pipes
     */
    private function assertWorkerSucceeded($process, array $pipes): void
    {
        fclose($pipes[0]);
        $this->assertSame("done\n", fgets($pipes[1]));
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $this->assertSame(0, proc_close($process), $errors);
    }

    private function assertFastSetContents(FastSet $fastSet): void
    {
        $this->assertTrue($fastSet->has('mailadresse'));
        $this->assertTrue($fastSet->has('stolperfalle'));
        $this->assertTrue($fastSet->has('zytozym'));
        $this->assertTrue($fastSet->has('aab'));
        $this->assertFalse($fastSet->has('foobar'));
    }

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($iterator as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }

        rmdir($directory);
    }
}

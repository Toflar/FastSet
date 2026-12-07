<?php

declare(strict_types=1);

namespace Toflar\FastSet;

final class FastSet
{
    // Bump when the fingerprint or index layout changes
    public const FORMAT = 'prefix16-offset32le-v1';

    /**
     * Very small buckets are faster to scan linearly than to binary-search.
     *
     * With a 16-bit prefix, a lot of datasets end up with tiny buckets most of the time,
     * so avoiding the extra branching of binary search wins in practice.
     */
    private const LINEAR_SCAN_THRESHOLD = 8;

    private readonly string $hashesPath;

    private readonly string $indexPath;

    private readonly int $fingerprintByteLength;

    private readonly int $storedTailByteLength;

    private bool $isInitialized = false;

    private string $hashesBlob = '';

    /**
     * Prefix → start-offset lookup table for the sorted fingerprint blob.
     *
     * Fingerprints are stored sorted (binary order) in `hashes.bin`.
     * We bucket them by their first 2 bytes (a 16-bit prefix key in the range 0..65535).
     *
     * For each prefix key `p`, this blob stores the starting index (not the byte offset)
     * of that bucket within the sorted fingerprint list. This defines the low of our
     * bucket. For the high, we need to take `p + 1`.
     *
     * This is why the table has 65537 entries: one extra "placeholder" entry at the end
     * containing the offset after the last fingerprint, so `p + 1` is always defined.
     */
    private string $indexBlob = '';

    public function __construct(
        private readonly string $directory,
        private readonly string $hashAlgorithm = 'xxh3',
    ) {
        if (!is_dir($this->directory)) {
            throw new \InvalidArgumentException('Directory does not exist.');
        }

        self::validateHashAlgorithm($this->hashAlgorithm);

        $this->fingerprintByteLength = 'xxh128' === $this->hashAlgorithm ? 16 : 8;
        $this->storedTailByteLength = $this->fingerprintByteLength - 2;

        $this->indexPath = $this->directory.'/index_'.$this->hashAlgorithm.'.bin';
        $this->hashesPath = $this->directory.'/hashes_'.$this->hashAlgorithm.'.bin';
    }

    /**
     * @param list<CacheDirectory> $cacheDirectories
     */
    public static function fromSource(string $sourcePath, array $cacheDirectories, string $hashAlgorithm = 'xxh3'): self
    {
        return CacheDirectory::loadSource($sourcePath, $cacheDirectories, $hashAlgorithm);
    }

    public function has(string $entry): bool
    {
        if ('' === $entry) {
            return false;
        }

        $this->initialize();

        $fingerprint = $this->getFingerPrintForEntry($entry);

        $prefixKey = $this->getPrefixKey($fingerprint);

        // Restrict search to the bucket range [startIndex, endIndex]
        $byteOffset = $prefixKey * 4;
        $values = unpack('V2', substr($this->indexBlob, $byteOffset, 8));
        $startIndex = $values[1];
        $endIndex = $values[2];

        // Empty bucket -> definitely not present
        if ($startIndex >= $endIndex) {
            return false;
        }

        $queryFingerprintTailBytes = substr($fingerprint, 2, $this->storedTailByteLength);
        $bucketSize = $endIndex - $startIndex;

        if ($bucketSize <= self::LINEAR_SCAN_THRESHOLD) {
            // Avoid creating intermediate substrings for the common case where the bucket
            // only contains a handful of entries.
            for ($index = $startIndex; $index < $endIndex; ++$index) {
                if (0 === substr_compare($this->hashesBlob, $queryFingerprintTailBytes, $index * $this->storedTailByteLength, $this->storedTailByteLength)) {
                    return true;
                }
            }

            return false;
        }

        return $this->binarySearchBucket($queryFingerprintTailBytes, $startIndex, $endIndex - 1);
    }

    /**
     * The source path must be a file built using the SetBuilder.
     */
    public function build(string $sourcePath): void
    {
        $lock = $this->acquireLock(LOCK_EX);
        $temporaryPaths = [];

        try {
            $temporaryPaths[] = $this->createTemporaryPath();
            $temporaryPaths[] = $this->createTemporaryPath();
            $this->buildFiles($sourcePath, $temporaryPaths);

            $this->publishFiles($lock, $temporaryPaths);
        } finally {
            fclose($lock);

            foreach ($temporaryPaths as $path) {
                if (is_file($path)) {
                    unlink($path);
                }
            }
        }
    }

    public function initialize(CacheDirectory|null $cacheDirectory = null): void
    {
        if (null !== $cacheDirectory?->expectedHash) {
            [$hashes, $index] = $cacheDirectory->readVerified($this->hashesPath, $this->indexPath);
        } elseif ($this->isInitialized) {
            return;
        } else {
            [$hashes, $index] = $this->readLockedFiles();
        }

        $this->validateBlobs($hashes, $index);
        $this->hashesBlob = $hashes;
        $this->indexBlob = $index;
        $this->isInitialized = true;
    }

    public function compiledHash(string $algorithm = 'sha256'): string
    {
        $this->initialize();

        return self::hashCompiledFiles($this->indexBlob, $this->hashesBlob, $algorithm);
    }

    /**
     * @internal
     */
    public static function hashCompiledFiles(string $index, string $hashes, string $algorithm): string
    {
        $context = hash_init($algorithm);
        hash_update($context, $index);
        hash_update($context, $hashes);

        return hash_final($context);
    }

    /**
     * Use the first 2 bytes of the fingerprint as prefix bucket key.
     */
    public function getPrefixKey(string $fingerprint): int
    {
        return (\ord($fingerprint[0]) << 8) | \ord($fingerprint[1]);
    }

    /**
     * @internal
     */
    public function compileSource(string $source, string $digest, CacheDirectory|null $cacheDirectory): void
    {
        $snapshot = $this->directory.(str_ends_with($source, '.gz') ? '/source.gz' : '/source');

        if (!@copy($source, $snapshot) || @hash_file('sha256', $snapshot) !== $digest) {
            throw new \RuntimeException('Cannot snapshot FastSet source: '.$source);
        }

        $this->build($snapshot);
        $this->initialize($cacheDirectory);

        if (!@unlink($snapshot)) {
            throw new \RuntimeException('Cannot remove FastSet source snapshot: '.$snapshot);
        }
    }

    /**
     * @internal
     */
    public static function validateHashAlgorithm(string $hashAlgorithm): void
    {
        if (!\in_array($hashAlgorithm, ['xxh3', 'xxh128'], true)) {
            throw new \LogicException(\sprintf('Unsupported hash algorithm "%s". Use "xxh3" or "xxh128".', $hashAlgorithm));
        }

        if (!\in_array($hashAlgorithm, hash_algos(), true)) {
            throw new \LogicException('Desired hash algorithm is not available.');
        }
    }

    /**
     * @return array{string, string}
     */
    private function readLockedFiles(): array
    {
        $lock = $this->acquireLock(LOCK_SH);

        try {
            $hashes = stream_get_contents($lock);
            $index = @file_get_contents($this->indexPath);

            if (false === $hashes || false === $index) {
                throw new \RuntimeException('Hashes or index files do not exist.');
            }

            return [$hashes, $index];
        } finally {
            fclose($lock);
        }
    }

    private function getFingerPrintForEntry(string $entry): string
    {
        return hash($this->hashAlgorithm, $entry, true);
    }

    private function binarySearchBucket(string $queryFingerprintTailBytes, int $low, int $high): bool
    {
        // Binary search within that bucket
        while ($low <= $high) {
            $mid = $low + $high >> 1;
            $middleTailByteOffset = $mid * $this->storedTailByteLength;
            $cmp = substr_compare($this->hashesBlob, $queryFingerprintTailBytes, $middleTailByteOffset, $this->storedTailByteLength);

            if (0 === $cmp) {
                return true;
            }

            if ($cmp < 0) {
                $low = $mid + 1;
            } else {
                $high = $mid - 1;
            }
        }

        return false;
    }

    private function validateBlobs(string $hashesBlob, string $indexBlob): void
    {
        if (262148 !== \strlen($indexBlob)) {
            throw new \RuntimeException('Invalid FastSet index: expected exactly 65537 unsigned 32-bit offsets (262148 bytes).');
        }

        if (0 !== \strlen($hashesBlob) % $this->storedTailByteLength) {
            throw new \RuntimeException('Invalid FastSet hashes: incomplete fingerprint tail.');
        }

        $hashCount = intdiv(\strlen($hashesBlob), $this->storedTailByteLength);
        $offsets = unpack('V*', $indexBlob);
        $previousOffset = 0;

        foreach ($offsets as $offset) {
            if ($offset < $previousOffset || $offset > $hashCount) {
                throw new \RuntimeException('Invalid FastSet index: offsets must be monotonic and within the hash count.');
            }

            $previousOffset = $offset;
        }

        if (0 !== $offsets[1] || $previousOffset !== $hashCount) {
            throw new \RuntimeException('Invalid FastSet index: first and final offsets must span all hashes.');
        }
    }

    /**
     * @return resource
     */
    private function acquireLock(int $operation)
    {
        $path = $this->hashesPath;
        $handle = @fopen($path, LOCK_EX === $operation ? 'c+' : 'r');

        if (false === $handle) {
            throw new \RuntimeException(\sprintf('Hashes file "%s" does not exist or cannot be opened for locking.', $path));
        }

        if (!flock($handle, $operation)) {
            fclose($handle);

            throw new \RuntimeException(\sprintf('Cannot acquire FastSet lock "%s".', $path));
        }

        return $handle;
    }

    /**
     * @param resource              $hashFile
     * @param array{string, string} $paths
     */
    private function publishFiles($hashFile, array $paths): void
    {
        $permissions = is_file($this->indexPath) ? @fileperms($this->indexPath) : 0666 & ~umask();

        if (false === $permissions || !@chmod($paths[1], $permissions & 0777)) {
            throw new \RuntimeException('Cannot set FastSet index permissions.');
        }

        $temporaryHashes = @fopen($paths[0], 'r');

        if (false === $temporaryHashes) {
            throw new \RuntimeException('Cannot read temporary FastSet hashes.');
        }

        try {
            // Invalidate the old index first so an interrupted publication cannot leave mixed generations
            if (is_file($this->indexPath) && !@unlink($this->indexPath)) {
                throw new \RuntimeException('Cannot invalidate the previous FastSet index.');
            }

            // Keep the hashes inode in place because readers and builders lock this file
            if (!ftruncate($hashFile, 0) || !rewind($hashFile)) {
                throw new \RuntimeException('Cannot truncate FastSet hashes.');
            }

            $written = stream_copy_to_stream($temporaryHashes, $hashFile);

            if (false === $written || $written !== filesize($paths[0]) || !fflush($hashFile)) {
                throw new \RuntimeException('Cannot publish FastSet hashes.');
            }

            if (!@rename($paths[1], $this->indexPath)) {
                throw new \RuntimeException('Cannot publish FastSet index.');
            }
        } finally {
            fclose($temporaryHashes);
        }
    }

    private function createTemporaryPath(): string
    {
        $path = @tempnam($this->directory, '.fast-set-');

        if (false === $path) {
            throw new \RuntimeException('Cannot create temporary FastSet file.');
        }

        if (\dirname($path) !== realpath($this->directory)) {
            unlink($path);

            throw new \RuntimeException('Temporary FastSet files must be created in the dictionary directory.');
        }

        return $path;
    }

    /**
     * @param array{string, string} $paths
     */
    private function buildFiles(string $sourcePath, array $paths): void
    {
        $fingerPrints = [];

        SetBuilder::readSet(
            $sourcePath,
            function (string $entry) use (&$fingerPrints): void {
                $fingerPrints[] = $this->getFingerPrintForEntry($entry);
            },
        );

        if (\count($fingerPrints) > 0xFFFFFFFF) {
            throw new \RuntimeException('Too many fingerprints for unsigned 32-bit index offsets.');
        }

        // Sort all fingerprints so we can binary-search them later
        sort($fingerPrints, SORT_STRING);

        // For each possible 2-byte prefix (0..65535), count how many fingerprints start with that prefix
        // This lets us build a prefix -> [start, end] lookup table
        $prefixCounts = array_fill(0, 65536, 0);
        $hashFile = $this->openFileHandleForWriting($paths[0]);

        try {
            foreach ($fingerPrints as $fingerprint) {
                $prefixKey = $this->getPrefixKey($fingerprint);
                ++$prefixCounts[$prefixKey];

                // Skip the first 2 bytes in our hashes.bin - they are already part of the index.bin
                // so we can save 2 bytes per fingerprint to reduce our memory footprint even more
                $this->writeBytes($hashFile, substr($fingerprint, 2, $this->storedTailByteLength));
            }
        } finally {
            fclose($hashFile);
        }

        $this->writeIndex($paths[1], $prefixCounts);
    }

    /**
     * @param list<int> $prefixCounts
     */
    private function writeIndex(string $path, array $prefixCounts): void
    {
        // Build the prefix index
        $indexFile = $this->openFileHandleForWriting($path);
        $currentOffset = 0;

        try {
            for ($prefix = 0; $prefix < 65536; ++$prefix) {
                // Write starting index for this prefix
                $this->writeBytes($indexFile, pack('V', $currentOffset));
                // Advance by the number of fingerprints in this bucket
                $currentOffset += $prefixCounts[$prefix];
            }

            // Final placeholder entry: start offset after the last prefix
            $this->writeBytes($indexFile, pack('V', $currentOffset));
        } finally {
            fclose($indexFile);
        }
    }

    /**
     * @param resource $handle
     */
    private function writeBytes($handle, string $bytes): void
    {
        while ('' !== $bytes) {
            $written = @fwrite($handle, $bytes);

            if (false === $written || 0 === $written) {
                throw new \RuntimeException('Cannot write FastSet data.');
            }

            $bytes = substr($bytes, $written);
        }
    }

    /**
     * @return resource
     */
    private function openFileHandleForWriting(string $filePath)
    {
        $handle = @fopen($filePath, 'w');

        if (false === $handle) {
            throw new \RuntimeException(\sprintf('Cannot open "%s" for writing.', $filePath));
        }

        return $handle;
    }
}

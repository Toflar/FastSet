<?php

declare(strict_types=1);

namespace Toflar\FastSet;

final class CacheDirectory
{
    public function __construct(
        public readonly string $path,
        public readonly string|null $expectedHash = null,
        public readonly string $hashAlgorithm = 'sha256',
    ) {
        if (
            null !== $expectedHash && (!\in_array($hashAlgorithm, hash_algos(), true)
            || 1 !== preg_match('/\A[0-9a-f]+\z/i', $expectedHash) || \strlen($expectedHash) !== \strlen(hash($hashAlgorithm, '')))
        ) {
            throw new \InvalidArgumentException('Invalid compiled dictionary checksum or algorithm.');
        }
    }

    /**
     * @internal
     *
     * @param list<CacheDirectory> $cacheDirectories
     */
    public static function loadSource(string $source, array $cacheDirectories, string $algorithm): FastSet
    {
        FastSet::validateHashAlgorithm($algorithm);

        $digest = @hash_file('sha256', $source);

        if (false === $digest) {
            throw new \RuntimeException(\sprintf('Cannot hash FastSet source "%s".', $source));
        }

        $name = '/fast-set-'.hash('sha256', FastSet::FORMAT."\0".$algorithm."\0".$digest);

        foreach ($cacheDirectories as $directory) {
            if ('' === $directory->path) {
                continue;
            }

            $warm = $directory->open($directory->path.$name, $algorithm);

            if (null !== $warm) {
                return $warm;
            }
        }

        $lastError = null;

        foreach ($cacheDirectories as $directory) {
            if ('' === $directory->path) {
                continue;
            }

            try {
                return $directory->loadOrBuild($directory->path.$name, $source, $algorithm, $digest);
            } catch (\RuntimeException|\ErrorException $error) {
                $lastError = $error;
            }
        }

        throw $lastError ?? new \InvalidArgumentException('Provide a cache directory.');
    }

    /**
     * @internal
     *
     * @return array{string, string}
     */
    public function readVerified(string $hashesPath, string $indexPath): array
    {
        $indexFile = self::openRegularFile($indexPath);

        try {
            $index = stream_get_contents($indexFile, 65537 * 4 + 1);
        } finally {
            fclose($indexFile);
        }

        if (false === $index || 65537 * 4 !== \strlen($index)) {
            throw new \RuntimeException('Unexpected compiled FastSet index size.');
        }

        $file = self::openRegularFile($hashesPath);

        try {
            // Authenticate the size before allocating memory for an untrusted hashes file
            $context = hash_init($this->hashAlgorithm);
            hash_update($context, $index);
            $size = hash_update_stream($context, $file);
            $this->verify(hash_final($context));

            if (!rewind($file) || false === ($hashes = stream_get_contents($file, $size))) {
                throw new \RuntimeException('Cannot read compiled FastSet hashes.');
            }

            // Verify the exact bytes retained even if the file changed between reads
            $this->verify(FastSet::hashCompiledFiles($index, $hashes, $this->hashAlgorithm));

            return [$hashes, $index];
        } finally {
            fclose($file);
        }
    }

    private function prepareRoot(): void
    {
        $root = $this->path;

        if (!is_dir($root) && !@mkdir($root, 0700, true) && !is_dir($root)) {
            throw new \RuntimeException(\sprintf('Cannot create FastSet cache directory "%s".', $root));
        }

        // Windows has no POSIX permission bits: directories always report 0777 without a sticky bit
        if ('Windows' === PHP_OS_FAMILY) {
            return;
        }

        // A writable shared root needs the sticky bit to protect our staging directory
        $mode = fileperms($root);

        if (false === $mode || (0 !== ($mode & 0022) && 0 === ($mode & 01000))) {
            throw new \RuntimeException('Unsafe FastSet cache directory: '.$root);
        }
    }

    private function preparePublication(string $stage, string $algorithm): void
    {
        // Windows turns mode 0444 into the read-only attribute, which blocks deleting the files
        if ('Windows' === PHP_OS_FAMILY) {
            return;
        }

        if (!chmod($stage.'/index_'.$algorithm.'.bin', 0444) || !chmod($stage.'/hashes_'.$algorithm.'.bin', 0444) || !chmod($stage, 0755)) {
            throw new \RuntimeException('Cannot set shared FastSet permissions: '.$stage);
        }
    }

    /**
     * @param resource $lock
     */
    private function acquireLock($lock): bool
    {
        // Bound the wait on a lock that another system user can hold
        $deadline = hrtime(true) + 5_000_000_000;

        do {
            if (flock($lock, LOCK_EX | LOCK_NB)) {
                return true;
            }
            usleep(10000);
        } while (hrtime(true) < $deadline);

        return false;
    }

    private function removeBuild(string $directory, string $algorithm): void
    {
        if (!is_dir($directory) || is_link($directory)) {
            return;
        }

        foreach (['source', 'source.gz', 'hashes_'.$algorithm.'.bin', 'index_'.$algorithm.'.bin'] as $file) {
            @unlink($directory.'/'.$file);
        }

        // Windows keeps only the first three characters of a tempnam() prefix
        // https://www.php.net/manual/en/function.tempnam.php
        $prefix = 'Windows' === PHP_OS_FAMILY ? '.fa' : '.fast-set-';

        foreach (new \FilesystemIterator($directory) as $file) {
            if (str_starts_with($file->getFilename(), $prefix)) {
                @unlink($file->getPathname());
            }
        }

        @rmdir($directory);
    }

    private function open(string $entry, string $algorithm): FastSet|null
    {
        clearstatcache(true, $entry);

        if (!is_dir($entry) || is_link($entry)) {
            return null;
        }

        try {
            $set = new FastSet($entry, $algorithm);
            $set->initialize($this);

            return $set;
        } catch (\InvalidArgumentException|\RuntimeException) {
            return null;
        }
    }

    private function loadOrBuild(string $entry, string $source, string $algorithm, string $digest): FastSet
    {
        $this->prepareRoot();
        $lock = $this->lock($entry.'.lock');

        try {
            $warm = $this->open($entry, $algorithm);

            if (null !== $warm) {
                return $warm;
            }

            if (file_exists($entry) || is_link($entry)) {
                throw new \RuntimeException('Invalid FastSet cache entry: '.$entry);
            }

            $stage = $entry.'.stage-'.bin2hex(random_bytes(16));

            if (!@mkdir($stage, 0700)) {
                throw new \RuntimeException('Cannot create FastSet staging directory: '.$stage);
            }

            try {
                (new FastSet($stage, $algorithm))->compileSource($source, $digest, $this);

                $this->preparePublication($stage, $algorithm);

                if (!@rename($stage, $entry)) {
                    throw new \RuntimeException('Cannot publish FastSet cache entry: '.$entry);
                }
            } catch (\Throwable $exception) {
                $this->removeBuild($stage, $algorithm);

                throw $exception;
            }

            return $this->open($entry, $algorithm) ?? throw new \RuntimeException('Cannot open published FastSet cache entry: '.$entry);
        } finally {
            fclose($lock);
        }
    }

    /**
     * @return resource
     */
    private function lock(string $path)
    {
        $lock = @fopen($path, 'x+');

        if (false !== $lock) {
            chmod($path, 0644);
        } elseif (!is_link($path) && is_file($path)) {
            // Open nonblocking so a substituted FIFO cannot stall the worker
            $lock = @fopen($path, 'rbn');
        }

        if (false === $lock) {
            throw new \RuntimeException('Cannot open FastSet cache lock: '.$path);
        }

        $stat = fstat($lock);

        clearstatcache(true, $path);
        $named = @lstat($path);

        if (
            false !== $stat && false !== $named && 0100000 === ($named['mode'] & 0170000)
            && 1 === $stat['nlink'] && $stat['dev'] === $named['dev'] && $stat['ino'] === $named['ino']
            && $this->acquireLock($lock)
        ) {
            return $lock;
        }

        fclose($lock);

        throw new \RuntimeException('Cannot acquire FastSet cache lock: '.$path);
    }

    private function verify(string $actual): void
    {
        if (null === $this->expectedHash || !hash_equals(strtolower($this->expectedHash), $actual)) {
            throw new \RuntimeException('Compiled FastSet checksum mismatch.');
        }
    }

    /**
     * @return resource
     */
    private static function openRegularFile(string $path)
    {
        clearstatcache(true, $path);

        if (!is_file($path) || is_link($path)) {
            throw new \RuntimeException('Expected a regular compiled FastSet file.');
        }

        // Open nonblocking so a substituted FIFO cannot stall a reader
        $file = @fopen($path, 'rbn');

        if (false === $file) {
            throw new \RuntimeException('Cannot open compiled FastSet file.');
        }

        $stat = fstat($file);

        if (false === $stat || 0100000 !== ($stat['mode'] & 0170000)) {
            fclose($file);

            throw new \RuntimeException('Expected a regular compiled FastSet file.');
        }

        return $file;
    }
}

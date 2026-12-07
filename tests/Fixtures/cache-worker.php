<?php

declare(strict_types=1);

use Toflar\FastSet\CacheDirectory;
use Toflar\FastSet\FastSet;

require __DIR__.'/../../vendor/autoload.php';

set_error_handler(
    static function (int $severity, string $message, string $file, int $line): bool {
        if (0 === (error_reporting() & $severity)) {
            return false;
        }

        throw new ErrorException($message, 0, $severity, $file, $line);
    },
);

if (!isset($argv) || 4 !== count($argv)) {
    throw new InvalidArgumentException('Expected directory, operation and hash algorithm arguments.');
}

[, $directory, $operation, $algorithm] = $argv;
fwrite(STDOUT, "ready\n");
fgets(STDIN);

if (str_starts_with($operation, 'shared-')) {
    $source = $directory.('shared-copy' === $operation ? '/copy' : '/source');
    $fallback = match ($operation) {
        'shared-default' => $directory.'/fallback',
        'shared-blocked' => $directory.'/blocked',
        default => $directory.'/fallback-'.getmypid(),
    };

    try {
        $hash = 'shared-unpackaged' === $operation ? null : file_get_contents($directory.'/expected-'.$algorithm);

        if (false === $hash) {
            throw new RuntimeException('Missing test checksum.');
        }

        $set = FastSet::fromSource($source, [new CacheDirectory(sys_get_temp_dir(), $hash, 'sha512'), new CacheDirectory($fallback)], $algorithm);
    } catch (RuntimeException $exception) {
        if ('shared-blocked' !== $operation || !str_starts_with($exception->getMessage(), 'Cannot create FastSet cache directory')) {
            throw $exception;
        }

        fwrite(STDOUT, "done\n");

        return;
    }

    $expected = 'shared-second' === $operation ? 'second' : 'first';
    $unexpected = 'first' === $expected ? 'second' : 'first';

    if ('shared-blocked' === $operation || !$set->has($expected) || $set->has($unexpected)) {
        throw new RuntimeException('Shared cache returned unexpected contents.');
    }

    fwrite(STDOUT, "done\n");

    return;
}

for ($iteration = 0; $iteration < 20; ++$iteration) {
    $set = new FastSet($directory, $algorithm);

    if ('build' === $operation) {
        $source = 0 === $iteration % 2 || !is_file($directory.'/second') ? 'first' : 'second';
        $set->build($directory.'/'.$source);
    } else {
        $set->initialize();

        if (!$set->has('common') || $set->has('first') === $set->has('second')) {
            throw new RuntimeException('Reader observed an inconsistent cache generation.');
        }
    }
}

fwrite(STDOUT, "done\n");

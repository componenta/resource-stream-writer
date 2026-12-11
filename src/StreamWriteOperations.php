<?php

declare(strict_types=1);

namespace Componenta\Stdlib;

use Closure;
use InvalidArgumentException;
use Throwable;

/**
 * Shared transport-independent complete-write algorithms.
 *
 * Adapters own native diagnostics, writable capability checks and exceptions.
 * The loop never opens, closes, seeks or flushes a destination.
 */
final class StreamWriteOperations
{
    private const int CHUNK_SIZE = 65536;

    private function __construct() {}

    /** @phpstan-assert non-negative-int|null $maxBytes */
    public static function requireLimit(?int $maxBytes): void
    {
        if ($maxBytes !== null && $maxBytes < 0) {
            throw new InvalidArgumentException('Maximum bytes must be nonnegative.');
        }
    }

    /**
     * Validate each chunk before its first write. Do not advance the producer
     * while a transport-specific native diagnostic handler is installed.
     *
     * @param iterable<mixed> $chunks
     * @param non-negative-int|null $maxBytes Validated by requireLimit().
     * @param Closure(string): void $write Complete a chunk.
     * @param Closure(int): Throwable $limitFailure
     */
    public static function writeChunks(iterable $chunks, ?int $maxBytes, Closure $write, Closure $limitFailure): void
    {
        $remaining = $maxBytes;
        foreach ($chunks as $chunk) {
            if (!is_string($chunk)) {
                throw new InvalidArgumentException('Every chunk must be a string.');
            }
            $size = strlen($chunk);
            if ($maxBytes !== null && $remaining !== null && $size > $remaining) {
                throw $limitFailure($maxBytes);
            }
            if ($size !== 0) {
                $write($chunk);
            }
            if ($remaining !== null) {
                $remaining -= $size;
            }
        }
    }

    /**
     * Complete a write using bounded requests. Direct mode first offers the
     * existing full string to transports that support efficient native writes.
     * After partial progress both paths use the same adaptive request loop.
     *
     * @param Closure(string): (int|false) $write
     * @param Closure(): Throwable $invalidProgress
     */
    public static function write(string $content, Closure $write, Closure $invalidProgress, bool $direct = false): void
    {
        $length = strlen($content);
        if ($length === 0) {
            return;
        }

        $offset = $direct ? self::accepted($write($content), $length, $invalidProgress) : 0;
        $request = $direct ? min(self::CHUNK_SIZE, $offset) : self::CHUNK_SIZE;
        while ($offset < $length) {
            $chunk = substr($content, $offset, $request);
            $size = strlen($chunk);
            $written = self::accepted($write($chunk), $size, $invalidProgress);
            $offset += $written;
            if ($written < $size) {
                $request = $written;
            } elseif ($request < self::CHUNK_SIZE) {
                $request = min(self::CHUNK_SIZE, $request * 2);
            }
        }
    }

    /** @param Closure(): Throwable $invalidProgress
     *  @return positive-int
     */
    private static function accepted(int|false $written, int $size, Closure $invalidProgress): int
    {
        if ($written === false || $written <= 0 || $written > $size) {
            throw $invalidProgress();
        }
        return $written;
    }
}

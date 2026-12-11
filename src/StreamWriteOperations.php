<?php

declare(strict_types=1);

namespace Componenta\Stdlib;

use InvalidArgumentException;
use Throwable;

/**
 * Shared complete-write algorithms, composed into transport façades.
 * Only the adapter owns transport access, diagnostics and failure types.
 *
 * @internal Shared implementation for the coordinated writer packages.
 * @template TStream
 */
trait StreamWriteOperations
{
    private const int CHUNK_SIZE = 65536;

    /** @param TStream $stream */
    abstract private static function writePart(mixed $stream, string $content): int|false;

    /** @param TStream $stream */
    abstract private static function writeChunk(mixed $stream, string $content, bool $direct): void;

    abstract private static function invalidProgress(): Throwable;

    abstract private static function limitFailure(int $limit): Throwable;

    /** @phpstan-assert non-negative-int|null $maxBytes */
    private static function requireLimit(?int $maxBytes): void
    {
        if ($maxBytes !== null && $maxBytes < 0) {
            throw new InvalidArgumentException('Maximum bytes must be nonnegative.');
        }
    }

    /**
     * Reject a whole chunk before its first byte is written. Advancing the
     * producer remains outside any adapter-specific native warning scope.
     *
     * @param TStream $stream
     * @param iterable<mixed> $chunks
     * @param non-negative-int|null $maxBytes
     */
    private static function writeChunkSequence(mixed $stream, iterable $chunks, ?int $maxBytes, bool $direct): void
    {
        $remaining = $maxBytes;
        foreach ($chunks as $chunk) {
            if (!is_string($chunk)) {
                throw new InvalidArgumentException('Every chunk must be a string.');
            }
            $size = strlen($chunk);
            if ($maxBytes !== null && $remaining !== null && $size > $remaining) {
                throw self::limitFailure($maxBytes);
            }
            if ($size !== 0) {
                self::writeChunk($stream, $chunk, $direct);
            }
            if ($remaining !== null) {
                $remaining -= $size;
            }
        }
    }

    /**
     * Complete a write using a single adaptive request loop. The direct
     * native path offers the original string, then uses bounded requests
     * if only a prefix was accepted.
     *
     * @param TStream $stream
     */
    private static function writeBytes(mixed $stream, string $content, bool $direct): void
    {
        $length = strlen($content);
        $request = $direct ? $length : self::CHUNK_SIZE;
        for ($offset = 0; $offset < $length;) {
            $chunk = substr($content, $offset, $request);
            $size = strlen($chunk);
            $written = self::writePart($stream, $chunk);
            if ($written === false || $written <= 0 || $written > $size) {
                throw self::invalidProgress();
            }
            $offset += $written;
            if ($written < $size) {
                $request = min(self::CHUNK_SIZE, $written);
            } elseif ($request < self::CHUNK_SIZE) {
                $request = min(self::CHUNK_SIZE, $request * 2);
            }
        }
    }
}

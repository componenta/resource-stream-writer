<?php

declare(strict_types=1);

namespace Componenta\Stdlib;

use Closure;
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

    /**
     * Bind a raw transport write only after a short write makes it useful.
     * The bound operation must preserve transport-specific checks.
     *
     * @param TStream $stream
     * @return Closure(string): (int|false)
     */
    abstract private static function partialWriter(mixed $stream): Closure;

    abstract private static function writeFailure(Throwable $error): Throwable;

    /** @param TStream $stream
     *  @param positive-int $length Exact byte length of content.
     */
    abstract private static function writeChunk(mixed $stream, string $content, int $length, bool $direct): void;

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
        // The integer remainder is used only when a byte budget is active.
        $remaining = $maxBytes ?? 0;
        foreach ($chunks as $chunk) {
            if (!is_string($chunk)) {
                throw new InvalidArgumentException('Every chunk must be a string.');
            }
            $size = strlen($chunk);
            if ($maxBytes !== null) {
                if ($size > $remaining) {
                    throw self::limitFailure($maxBytes);
                }
                $remaining -= $size;
            }
            if ($size !== 0) {
                self::writeChunk($stream, $chunk, $size, $direct);
            }
        }
    }

    /**
     * Complete a write using a single adaptive request loop. The direct
     * native path offers the original string, then uses bounded requests
     * if only a prefix was accepted.
     *
     * @param TStream $stream
     * @param non-negative-int $length Exact byte length of content.
     */
    private static function writeBytes(mixed $stream, string $content, int $length, bool $direct): void
    {
        if ($length === 0) {
            return;
        }
        // Reuse the measured length and the complete first request.
        if ($direct || $length <= self::CHUNK_SIZE) {
            $chunk = $content;
            $size = $length;
            $request = $length;
        } else {
            $request = self::CHUNK_SIZE;
            $size = $request;
            $chunk = substr($content, 0, $request);
        }

        $offset = 0;
        $write = null;
        while (true) {
            try {
                $written = $write === null
                    ? self::writePart($stream, $chunk)
                    : $write($chunk);
            } catch (Throwable $error) {
                throw self::writeFailure($error);
            }
            // A complete request is the common path. Its size is positive
            // and bounded by the remaining content, so no additional count
            // validation is required.
            if ($written === $size) {
                $offset += $written;
                if ($offset === $length) {
                    return;
                }
                if ($request < self::CHUNK_SIZE) {
                    $request = $request >= (self::CHUNK_SIZE >> 1) ? self::CHUNK_SIZE : $request * 2;
                }
            } else {
                if ($written === false || $written <= 0 || $written > $size) {
                    throw self::invalidProgress();
                }
                $offset += $written;
                // Do not allocate a callable for normal complete writes.
                $write ??= self::partialWriter($stream);
                $request = $written > self::CHUNK_SIZE ? self::CHUNK_SIZE : $written;
            }
            $chunk = substr($content, $offset, $request);
            $size = strlen($chunk);
        }
    }
}

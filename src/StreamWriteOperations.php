<?php

declare(strict_types=1);

namespace Componenta\Stdlib;

use Componenta\Stdlib\Exception\ResourceStreamWriteException;
use InvalidArgumentException;
use Psr\Http\Message\StreamInterface;
use Throwable;

/**
 * Shared complete-write algorithms for native and PSR-7 transports.
 * Façades validate ownership and capabilities and own diagnostic scopes.
 * The PSR interface is needed only for development-time analysis here.
 *
 * @internal Shared implementation for the coordinated writer packages.
 * @template TStream of resource|StreamInterface
 */
trait StreamWriteOperations
{
    private const int CHUNK_SIZE = 65536;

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
     * @param resource|StreamInterface $stream A stream validated by its façade.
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
        while (true) {
            try {
                // Both supported transports have already been validated.
                // A native wrapper can close the resource between requests;
                // a closed resource is still not an object.
                if (is_object($stream)) {
                    $written = $stream->write($chunk);
                } else {
                    if (!is_resource($stream)) {
                        throw new ResourceStreamWriteException('Stream is no longer open.');
                    }
                    // Native false and zero both mean that no bytes were accepted.
                    $written = (int) fwrite($stream, $chunk);
                }
            } catch (Throwable $error) {
                throw self::writeFailure($error);
            }
            // A short positive write reduces the next request. The transport
            // count is an integer; reject nonprogress before advancing.
            if ($written < $size) {
                if ($written <= 0) {
                    throw self::invalidProgress();
                }
                $offset += $written;
                $request = $written > self::CHUNK_SIZE ? self::CHUNK_SIZE : $written;
            } else {
                // Equality is required: reporting more bytes than offered
                // is invalid even if the count equals the remaining input.
                if ($written !== $size) {
                    throw self::invalidProgress();
                }
                $offset += $written;
                if ($offset === $length) {
                    return;
                }
                if ($request < self::CHUNK_SIZE) {
                    $request = $request >= (self::CHUNK_SIZE >> 1) ? self::CHUNK_SIZE : $request * 2;
                }
            }
            $chunk = substr($content, $offset, $request);
            $size = strlen($chunk);
        }
    }
}

<?php

declare(strict_types=1);

namespace Componenta\Stdlib;

use Componenta\Stdlib\Exception\ResourceStreamWriteException;
use Componenta\Stdlib\Exception\ResourceStreamWriteExceptionInterface;
use Componenta\Stdlib\Exception\ResourceStreamWriteLimitException;
use ErrorException;
use InvalidArgumentException;

/** Complete writes to caller-owned PHP stream resources. */
final class ResourceStreamWriter
{
    private const int CHUNK_SIZE = 65536;

    private function __construct() {}

    /**
     * Write all bytes at the current position (or in native append mode).
     *
     * @param resource $stream
     * @throws ResourceStreamWriteException
     */
    public static function write(mixed $stream, string $content): void
    {
        $stream = self::requireStream($stream);
        // No user iterable is advanced here. Both native metadata inspection
        // and writing can share the same scoped diagnostic handler.
        self::installWarningHandler();
        try {
            $direct = self::validate($stream);
            self::writeBytes($stream, $content, $direct);
        } finally {
            restore_error_handler();
        }
    }

    /**
     * Consume chunks once, without collecting the entire input.
     *
     * @param resource $stream
     * @param iterable<string> $chunks
     * @throws InvalidArgumentException
     * @throws ResourceStreamWriteExceptionInterface
     */
    public static function writeChunks(mixed $stream, iterable $chunks, ?int $maxBytes = null): void
    {
        if ($maxBytes !== null && $maxBytes < 0) {
            throw new InvalidArgumentException('Maximum bytes must be nonnegative.');
        }
        $stream = self::requireStream($stream);
        self::installWarningHandler();
        try {
            $direct = self::validate($stream);
        } finally {
            restore_error_handler();
        }
        $remaining = $maxBytes;
        foreach ($chunks as $chunk) {
            // PHPDoc generics are not enforced on incoming iterables.
            // @phpstan-ignore function.alreadyNarrowedType
            if (!is_string($chunk)) {
                throw new InvalidArgumentException('Every chunk must be a string.');
            }
            $size = strlen($chunk);
            if ($maxBytes !== null && $remaining !== null && $size > $remaining) {
                throw new ResourceStreamWriteLimitException($maxBytes);
            }
            if ($size !== 0) {
                self::installWarningHandler();
                try {
                    self::writeBytes($stream, $chunk, $direct);
                } finally {
                    restore_error_handler();
                }
            }
            if ($remaining !== null) {
                $remaining -= $size;
            }
        }
    }

    /** @return resource */
    private static function requireStream(mixed $stream): mixed
    {
        if (!is_resource($stream) || !in_array(get_resource_type($stream), ['stream', 'persistent stream'], true)) {
            throw new ResourceStreamWriteException('Expected an open PHP stream resource.');
        }
        if (!function_exists('stream_get_meta_data') || !function_exists('fwrite')
            || !function_exists('set_error_handler') || !function_exists('restore_error_handler')) {
            throw new ResourceStreamWriteException('Native stream writing is unavailable.');
        }
        return $stream;
    }

    /**
     * Inspect a native stream with the scoped warning handler installed.
     *
     * @param resource $stream
     */
    private static function validate(mixed $stream): bool
    {
        try {
            $metadata = stream_get_meta_data($stream);
        } catch (ErrorException $error) {
            throw new ResourceStreamWriteException('Unable to inspect stream metadata.', previous: $error);
        }

        if (!is_resource($stream) || strpbrk($metadata['mode'], 'waxc+') === false) {
            throw new ResourceStreamWriteException('Stream is not writable.');
        }

        // Native file and memory streams can accept an existing string without
        // making a succession of intermediate PHP string copies. Other
        // wrappers keep the bounded request size.
        return in_array($metadata['stream_type'], ['STDIO', 'MEMORY', 'TEMP'], true);
    }

    /** @param resource $stream */
    private static function writeBytes(mixed $stream, string $content, bool $direct): void
    {
        $length = strlen($content);
        if ($length === 0) {
            return;
        }

        try {
            // Try the existing string directly on native streams. Adapt
            // subsequent requests to observed progress, growing back to the
            // bounded request size after a stream starts accepting more data.
            $offset = $direct ? self::writePart($stream, $content) : 0;
            $request = $direct ? min(self::CHUNK_SIZE, $offset) : self::CHUNK_SIZE;
            while ($offset < $length) {
                $chunk = substr($content, $offset, $request);
                $size = strlen($chunk);
                $written = self::writePart($stream, $chunk);
                $offset += $written;
                if ($written < $size) {
                    $request = $written;
                } elseif ($request < self::CHUNK_SIZE) {
                    $request = min(self::CHUNK_SIZE, $request * 2);
                }
            }
        } catch (ErrorException $error) {
            throw new ResourceStreamWriteException('Unable to write to stream.', previous: $error);
        }
    }

    /** @param resource $stream */
    private static function writePart(mixed $stream, string $content): int
    {
        // The validated resource cannot change its type, but a custom wrapper
        // can close it during a previous native write.
        if (!is_resource($stream)) {
            throw new ResourceStreamWriteException('Stream is no longer open.');
        }
        $written = fwrite($stream, $content);
        if ($written === false || $written <= 0 || $written > strlen($content)) {
            throw new ResourceStreamWriteException('Stream did not accept a valid positive byte count.');
        }
        return $written;
    }

    private static function installWarningHandler(): void
    {
        set_error_handler(
            static function (int $severity, string $message, string $file, int $line): never {
                throw new ErrorException($message, 0, $severity, $file, $line);
            },
            E_WARNING | E_NOTICE,
        );
    }
}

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
        StreamWriteOperations::requireLimit($maxBytes);
        $stream = self::requireStream($stream);
        self::installWarningHandler();
        try {
            $direct = self::validate($stream);
        } finally {
            restore_error_handler();
        }
        StreamWriteOperations::writeChunks(
            $chunks,
            $maxBytes,
            static function (string $chunk) use ($stream, $direct): void {
                self::installWarningHandler();
                try {
                    self::writeBytes($stream, $chunk, $direct);
                } finally {
                    restore_error_handler();
                }
            },
            static fn (int $limit): ResourceStreamWriteLimitException => new ResourceStreamWriteLimitException($limit),
        );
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
        try {
            StreamWriteOperations::write(
                $content,
                static function (string $bytes) use ($stream): int|false {
                    // A custom wrapper may close a validated resource.
                    if (!is_resource($stream)) {
                        throw new ResourceStreamWriteException('Stream is no longer open.');
                    }
                    return fwrite($stream, $bytes);
                },
                static fn (): ResourceStreamWriteException => new ResourceStreamWriteException(
                    'Stream did not accept a valid positive byte count.',
                ),
                $direct,
            );
        } catch (ErrorException $error) {
            throw new ResourceStreamWriteException('Unable to write to stream.', previous: $error);
        }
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

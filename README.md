# Componenta Resource Stream Writer

[Русский](README.ru.md)

Complete binary-safe writes to caller-owned PHP stream resources, including temporary and persistent streams. PHP 8.4+ within PHP 8.x; no runtime package dependencies.

## Installation

```sh
composer require componenta/resource-stream-writer:^1.0
```

## Quick start

```php
use Componenta\Stdlib\ResourceStreamWriter;

$stream = fopen('php://temp', 'w+b');
if ($stream === false) {
    throw new RuntimeException('Cannot open temporary stream.');
}
try {
    ResourceStreamWriter::write($stream, "hello\n");
    rewind($stream);
    echo stream_get_contents($stream);
} finally {
    fclose($stream);
}
```

## API

### write()

`write(mixed $stream, string $content): void`

Writes all content at the current position or according to native append mode. The stream must be an open, writable PHP stream resource; content is binary-safe and may be empty. Returns nothing on complete success. Throws `ResourceStreamWriteException` on invalid resource, metadata inspection or native write failure, or invalid/no progress. The stream remains open.

### writeChunks()

`writeChunks(mixed $stream, iterable $chunks, ?int $maxBytes = null): void`

Writes chunks sequentially, consuming the iterable once. The stream must be writable; each chunk must be a string. A nonnegative byte limit is optional (null means unlimited). Empty chunks are allowed. Returns nothing. Throws `InvalidArgumentException` for negative limits or non-string chunks, `ResourceStreamWriteLimitException` before writing a chunk that would exceed the limit, and `ResourceStreamWriteException` for I/O failures. Iterator exceptions propagate unchanged.

## Ownership and failures

Both operations leave the stream open at the resulting position, do not flush, seek, truncate, change blocking mode or wait for readiness. Do not close or concurrently modify the stream while the writer consumes an iterable. Partial writes are retried while progress is made; zero progress fails instead of spinning. Blocking streams may block indefinitely. Failure can leave previously written bytes in place; no rollback or durability is promised. A byte limit is not a time or memory limit. Use event-loop-specific APIs for nonblocking network I/O.

Exceptions are in `Componenta\Stdlib\Exception`. The limit exception exposes the rejected limit through its read-only `maxBytes` property. For I/O diagnostics, an underlying native warning is retained as the previous exception when available.

Both expected write and limit exceptions implement `ResourceStreamWriteExceptionInterface` for consumers that handle them together. Invalid arguments and iterator errors remain separate.

Native stream writing requires the PHP functions `stream_get_meta_data()`, `fwrite()`, `set_error_handler()` and `restore_error_handler()`; if any is disabled, operations throw `ResourceStreamWriteException`. The guarantee concerns bytes accepted by the stream; installed filters or other stream transformations may change the resulting representation.

The API is synchronous. PHP error handlers are process-wide across suspended fibers: a custom stream wrapper or filter must not suspend execution or alter the error-handler stack during native metadata inspection or writing. A synchronous nested writer call is supported. The producer of `writeChunks()` runs outside the library's temporary error handler.

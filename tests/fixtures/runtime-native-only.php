<?php

declare(strict_types=1);

use Componenta\Stdlib\ResourceStreamWriter;
use Componenta\Stdlib\Exception\ResourceStreamWriteException;
use Componenta\Stdlib\Exception\ResourceStreamWriteLimitException;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

function checkRuntime(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

checkRuntime(!interface_exists('Psr\Http\Message\StreamInterface'), 'PSR-7 must not be required by the native runtime.');

$stream = fopen('php://temp', 'w+b');
checkRuntime(is_resource($stream), 'Cannot open native fixture.');
$handler = static fn (): bool => true;
set_error_handler($handler);
try {
    $payload = str_repeat("a\0\xffb", 20000);
    ResourceStreamWriter::write($stream, $payload);
    checkRuntime(ftell($stream) === strlen($payload), 'Incorrect complete-write position.');
    rewind($stream);
    checkRuntime(stream_get_contents($stream) === $payload, 'Incorrect complete-write contents.');

    fseek($stream, 0, SEEK_END);
    $producer = static function (): Generator {
        yield '';
        yield 'ab';
        yield "\0c";
        yield 'rejected';
        throw new LogicException('A rejected chunk must not advance the producer.');
    };
    try {
        ResourceStreamWriter::writeChunks($stream, $producer(), 4);
        throw new LogicException('Expected byte limit failure.');
    } catch (ResourceStreamWriteLimitException) {
        checkRuntime(ftell($stream) === strlen($payload) + 4, 'Incorrect bounded-write position.');
    }
    rewind($stream);
    checkRuntime(stream_get_contents($stream) === $payload . "ab\0c", 'Incorrect bounded-write contents.');
    checkRuntime(is_resource($stream), 'Writer closed the caller-owned resource.');
    fclose($stream);

    try {
        ResourceStreamWriter::write($stream, 'wrong');
        throw new LogicException('Expected closed-resource failure.');
    } catch (ResourceStreamWriteException) {
        // The native runtime also retains its own exception contract.
    }
    $previous = set_error_handler(static fn (): bool => false);
    restore_error_handler();
    checkRuntime($previous === $handler, 'Application diagnostic handler was not restored.');
    checkRuntime(!interface_exists('Psr\Http\Message\StreamInterface'), 'Native operations loaded a PSR-7 interface.');
} finally {
    restore_error_handler();
    if (is_resource($stream)) {
        fclose($stream);
    }
}

echo "Native-only runtime verified.\n";

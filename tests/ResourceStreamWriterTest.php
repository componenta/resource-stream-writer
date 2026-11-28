<?php
declare(strict_types=1);

use Componenta\Stdlib\ResourceStreamWriter;
use Componenta\Stdlib\Exception\ResourceStreamWriteException;
use Componenta\Stdlib\Exception\ResourceStreamWriteLimitException;

it('writes binary bytes at the current position and leaves ownership with the caller', function (): void {
    $stream = fopen('php://temp', 'w+b');
    try {
        fwrite($stream, 'abcdef');
        fseek($stream, 2);
        ResourceStreamWriter::write($stream, "\0\xff");
        expect(ftell($stream))->toBe(4);
        rewind($stream);
        expect(stream_get_contents($stream))->toBe("ab\0\xffef");
    } finally {
        fclose($stream);
    }
});

it('consumes a generator including empty chunks', function (): void {
    $stream = fopen('php://temp', 'w+b');
    try {
        ResourceStreamWriter::writeChunks($stream, (static function (): Generator {
            yield 'abc'; yield ''; yield str_repeat('x', 100000);
        })(), 100003);
        rewind($stream);
        expect(stream_get_contents($stream))->toBe('abc' . str_repeat('x', 100000));
    } finally {
        fclose($stream);
    }
});

it('rejects the entire overflowing chunk and retains earlier writes', function (): void {
    $stream = fopen('php://temp', 'w+b');
    try {
        expect(fn () => ResourceStreamWriter::writeChunks($stream, ['abc', 'de'], 4))
            ->toThrow(ResourceStreamWriteLimitException::class);
        rewind($stream);
        expect(stream_get_contents($stream))->toBe('abc');
    } finally {
        fclose($stream);
    }
});

it('validates even empty writes and rejects closed resources', function (): void {
    $stream = fopen('php://temp', 'w+b');
    fclose($stream);
    expect(fn () => ResourceStreamWriter::write($stream, ''))->toThrow(ResourceStreamWriteException::class);
    $stream = fopen(__FILE__, 'rb');
    try {
        expect(fn () => ResourceStreamWriter::write($stream, ''))->toThrow(ResourceStreamWriteException::class);
    } finally {
        fclose($stream);
    }
});

it('rejects negative limits before consuming input', function (): void {
    $stream = fopen('php://temp', 'w+b');
    try {
        expect(fn () => ResourceStreamWriter::writeChunks($stream, (static function (): Generator {
            throw new LogicException('Must not iterate');
            yield '';
        })(), -1))->toThrow(InvalidArgumentException::class);
        expect(ftell($stream))->toBe(0);
    } finally {
        fclose($stream);
    }
});

it('reports no progress on a full nonblocking socket without spinning', function (): void {
    if (!function_exists('stream_socket_pair')) {
        $this->markTestSkipped('Socket pairs are unavailable.');
    }
    $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
    if ($pair === false) {
        $this->markTestSkipped('Socket pairs are unavailable.');
    }
    [$writer, $reader] = $pair;
    try {
        stream_set_blocking($writer, false);
        $full = false;
        for ($i = 0; $i < 4096; ++$i) {
            if (@fwrite($writer, str_repeat('x', 65536)) === 0) {
                $full = true;
                break;
            }
        }
        expect($full)->toBeTrue();
        expect(fn () => ResourceStreamWriter::write($writer, 'x'))->toThrow(ResourceStreamWriteException::class);
        expect(is_resource($writer))->toBeTrue();
    } finally {
        fclose($writer);
        fclose($reader);
    }
});

it('rejects non-string chunks and exposes expected failures through the package contract', function (): void {
    $stream = fopen('php://temp', 'w+b');
    try {
        expect(fn () => ResourceStreamWriter::writeChunks($stream, [123]))->toThrow(InvalidArgumentException::class);
        try {
            ResourceStreamWriter::writeChunks($stream, ['a'], 0);
            $this->fail('Expected the zero-byte limit to reject a nonempty chunk.');
        } catch (\Componenta\Stdlib\Exception\ResourceStreamWriteExceptionInterface $error) {
            expect($error)->toBeInstanceOf(ResourceStreamWriteLimitException::class);
        }
        expect(ftell($stream))->toBe(0);
        ResourceStreamWriter::writeChunks($stream, ['', ''], 0);
    } finally {
        fclose($stream);
    }
});

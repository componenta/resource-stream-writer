<?php

declare(strict_types=1);

use Componenta\Stdlib\Exception\ResourceStreamWriteException;
use Componenta\Stdlib\ResourceStreamWriter;

it('rejects a stream context before attempting to inspect it as a stream', function (): void {
    $context = stream_context_create();
    expect(fn () => ResourceStreamWriter::write($context, 'x'))
        ->toThrow(ResourceStreamWriteException::class, 'Expected an open PHP stream resource.');
});

it('bounds requests to a wrapper and recovers after a short write', function (int $prefix): void {
    $scheme = 'componentaboundedrequests';
    expect(stream_wrapper_register($scheme, BoundedWriteStream::class))->toBeTrue();
    $stream = fopen($scheme . '://sink', 'wb');
    try {
        // PHP normally subdivides writes into 8 KiB blocks. Make its own
        // buffer larger than the payload to observe the writer's requests.
        stream_set_chunk_size($stream, 1048576);
        BoundedWriteStream::$prefix = $prefix;
        BoundedWriteStream::$received = '';
        BoundedWriteStream::$requests = [];
        $payload = str_repeat("abc\0\xff", 42000);
        ResourceStreamWriter::write($stream, $payload);
        $requests = BoundedWriteStream::$requests;
        expect(BoundedWriteStream::$received)->toBe($payload)
            ->and(max($requests))->toBe(65536)
            ->and($requests[0])->toBe(65536);
        if ($prefix !== 0) {
            // PHP retries the rejected suffix inside the initial fwrite.
            // The next native request must fit the last accepted prefix.
            expect($requests[2])->toBe($prefix)
                ->and($requests[3])->toBe(2 * $prefix)
                ->and(array_slice($requests, 2))->toContain(65536);
        }
    } finally {
        fclose($stream);
        stream_wrapper_unregister($scheme);
    }
})->with(['full writes' => 0, 'single byte' => 1, 'short writes then recovery' => 20000]);

final class BoundedWriteStream
{
    public mixed $context;
    public static int $prefix;
    public static string $received;
    public static array $requests;

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        return true;
    }

    public function stream_eof(): bool
    {
        return false;
    }

    public function stream_write(string $data): int
    {
        self::$requests[] = strlen($data);
        $call = count(self::$requests);
        if ($call > 32) {
            throw new LogicException('Writes failed to recover after a single short request.');
        }
        if (self::$prefix !== 0 && $call === 2) {
            return 0;
        }
        $bytes = self::$prefix !== 0 && $call === 1 ? substr($data, 0, self::$prefix) : $data;
        self::$received .= $bytes;
        return strlen($bytes);
    }
}

it('offers a large native buffer to the caller’s write filter in one request', function (): void {
    $filter = 'componenta.direct.write';
    expect(stream_filter_register($filter, DirectWriteFilter::class))->toBeTrue();
    $payload = str_repeat("a\0\xff", 70000);
    foreach (['php://memory', 'php://temp', null] as $target) {
        $stream = $target === null ? tmpfile() : fopen($target, 'w+b');
        try {
            DirectWriteFilter::$requests = [];
            stream_set_chunk_size($stream, 1048576);
            $handle = stream_filter_append($stream, $filter, STREAM_FILTER_WRITE);
            expect(is_resource($handle))->toBeTrue();
            ResourceStreamWriter::write($stream, $payload);
            expect(DirectWriteFilter::$requests)->toBe([strlen($payload)]);
            rewind($stream);
            expect(stream_get_contents($stream))->toBe($payload);
        } finally {
            fclose($stream);
        }
    }
});

final class DirectWriteFilter extends php_user_filter
{
    public static array $requests = [];

    public function filter($in, $out, &$consumed, bool $closing): int
    {
        while ($bucket = stream_bucket_make_writeable($in)) {
            self::$requests[] = $bucket->datalen;
            $consumed += $bucket->datalen;
            stream_bucket_append($out, $bucket);
        }
        return PSFS_PASS_ON;
    }
}

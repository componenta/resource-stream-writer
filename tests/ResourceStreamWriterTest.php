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
            ->toThrow(function (ResourceStreamWriteLimitException $error): void {
                expect($error->maxBytes)->toBe(4)
                    ->and($error->getMessage())->toBe('Write exceeds the limit of 4 bytes.');
            });
        rewind($stream);
        expect(stream_get_contents($stream))->toBe('abc');
    } finally {
        fclose($stream);
    }
});

it('leaves both the contents and the cursor intact on an empty write', function (): void {
    $stream = fopen('php://memory', 'w+b');
    try {
        fwrite($stream, 'abc');
        fseek($stream, 1);
        ResourceStreamWriter::write($stream, '');
        expect(ftell($stream))->toBe(1);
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
    $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $message);
    if ($server === false) {
        $this->markTestSkipped('Loopback sockets are unavailable.');
    }
    $writer = null;
    $reader = null;
    try {
        $address = stream_socket_get_name($server, false);
        expect($address)->toBeString();
        $writer = stream_socket_client('tcp://' . $address, $errno, $message, 2);
        expect(is_resource($writer))->toBeTrue();
        $reader = stream_socket_accept($server, 2);
        expect(is_resource($reader))->toBeTrue();
        expect(stream_set_blocking($writer, false))->toBeTrue();
        $full = false;
        $payload = str_repeat('x', 65536);
        // Some platforms report EAGAIN as a warning and false rather than zero.
        set_error_handler(static fn (): bool => true, E_WARNING | E_NOTICE);
        try {
            for ($i = 0; $i < 4096; ++$i) {
                $written = fwrite($writer, $payload);
                if ($written === false || $written === 0) {
                    $full = true;
                    break;
                }
            }
        } finally {
            restore_error_handler();
        }
        expect($full)->toBeTrue();
        // The peer kernel may accept more queued bytes between attempts. A write
        // larger than its available capacity must eventually report lack of progress.
        expect(fn () => ResourceStreamWriter::write($writer, str_repeat('x', 16777216)))
            ->toThrow(ResourceStreamWriteException::class);
        expect(is_resource($writer))->toBeTrue();
    } finally {
        if (is_resource($writer)) {
            fclose($writer);
        }
        if (is_resource($reader)) {
            fclose($reader);
        }
        fclose($server);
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


it('retries a positive partial native write after the wrapper stops accepting the first request', function (): void {
    $scheme = 'componentatestshortwrite';
    if (!stream_wrapper_register($scheme, ComponentaShortWriteFixture::class)) {
        $this->fail('Unable to register isolated stream fixture.');
    }
    ComponentaShortWriteFixture::$data = '';
    ComponentaShortWriteFixture::$calls = 0;
    $stream = fopen($scheme . '://fixture', 'wb');
    try {
        ResourceStreamWriter::write($stream, "abc\0def");
        expect(ComponentaShortWriteFixture::$data)->toBe("abc\0def");
        expect(is_resource($stream))->toBeTrue();
    } finally {
        fclose($stream);
        stream_wrapper_unregister($scheme);
    }
});

it('preserves accepted bytes and restores the caller handler when a partial native write stalls', function (): void {
    $scheme = 'componentatestpartialstall';
    expect(stream_wrapper_register($scheme, ComponentaShortWriteFixture::class))->toBeTrue();
    ComponentaShortWriteFixture::$data = '';
    ComponentaShortWriteFixture::$calls = 0;
    ComponentaShortWriteFixture::$stallAfterPrefix = true;
    $stream = fopen($scheme . '://fixture', 'wb');
    $handler = static fn (): bool => true;
    set_error_handler($handler);
    try {
        expect(fn () => ResourceStreamWriter::write($stream, 'abcdef'))
            ->toThrow(ResourceStreamWriteException::class);
        expect(ComponentaShortWriteFixture::$data)->toBe('abc');
        expect(is_resource($stream))->toBeTrue();
        $previous = set_error_handler(static fn (): bool => true);
        restore_error_handler();
        expect($previous)->toBe($handler);
    } finally {
        restore_error_handler();
        fclose($stream);
        ComponentaShortWriteFixture::$stallAfterPrefix = false;
        stream_wrapper_unregister($scheme);
    }
});

it('reports a native write failure and restores the caller error handler', function (): void {
    if (!file_exists('/dev/full')) {
        $this->markTestSkipped('The operating system does not provide /dev/full.');
    }
    $stream = fopen('/dev/full', 'wb');
    $handler = static fn (): bool => true;
    set_error_handler($handler);
    try {
        expect(fn () => ResourceStreamWriter::write($stream, 'data'))
            ->toThrow(ResourceStreamWriteException::class);
        $previous = set_error_handler(static fn (): bool => true);
        restore_error_handler();
        expect($previous)->toBe($handler);
    } finally {
        restore_error_handler();
        fclose($stream);
    }
});

final class ComponentaShortWriteFixture
{
    /** @var resource */
    public mixed $context;
    public static string $data = '';
    public static int $calls = 0;
    public static bool $stallAfterPrefix = false;

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        return true;
    }

    public function stream_write(string $bytes): int
    {
        ++self::$calls;
        if (self::$calls === 2 || (self::$stallAfterPrefix && self::$calls > 2)) {
            // PHP's first fwrite() returns the three bytes accepted earlier.
            return 0;
        }
        $count = min(3, strlen($bytes));
        self::$data .= substr($bytes, 0, $count);
        return $count;
    }

    public function stream_eof(): bool
    {
        return false;
    }
}


it('accepts persistent native stream resources as well as ordinary streams', function (): void {
    $server = @stream_socket_server('tcp://127.0.0.1:0', $errno, $message);
    if ($server === false) {
        $this->markTestSkipped('Loopback sockets are unavailable.');
    }
    $client = null;
    $peer = null;
    try {
        $address = stream_socket_get_name($server, false);
        expect($address)->toBeString();
        $client = stream_socket_client('tcp://' . $address, $errno, $message, 2, STREAM_CLIENT_CONNECT | STREAM_CLIENT_PERSISTENT);
        expect(is_resource($client))->toBeTrue();
        // Verify the runtime actually returned the resource kind under test.
        expect(get_resource_type($client))->toBe('persistent stream');
        $peer = stream_socket_accept($server, 2);
        expect(is_resource($peer))->toBeTrue();
        stream_set_timeout($peer, 2);
        ResourceStreamWriter::write($client, "one\0");
        ResourceStreamWriter::writeChunks($client, ['two', 'three'], 8);
        $received = '';
        while (strlen($received) < 12) {
            $part = fread($peer, 12 - strlen($received));
            if ($part === false || $part === '') {
                break;
            }
            $received .= $part;
        }
        expect($received)->toBe("one\0twothree");
        expect(is_resource($client))->toBeTrue();
    } finally {
        if (is_resource($peer)) { fclose($peer); }
        if (is_resource($client)) { fclose($client); }
        fclose($server);
    }
});


it('rejects unavailable native write capabilities before accepting any bytes', function (string $function): void {
    if (!function_exists('proc_open')) {
        $this->markTestSkipped('Child processes are unavailable.');
    }
    // Check the positive control with the same writer and input before
    // starting PHP with just one native function disabled.
    $control = fopen('php://memory', 'w+b');
    try {
        ResourceStreamWriter::write($control, 'wrong');
        rewind($control);
        expect(stream_get_contents($control))->toBe('wrong');
    } finally {
        fclose($control);
    }

    $process = proc_open(
        [PHP_BINARY, '-d', 'disable_functions=' . $function, __DIR__ . '/fixtures/unavailable.php', $function],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
    );
    expect(is_resource($process))->toBeTrue();
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    expect(proc_close($process))->toBe(0, $stderr);
    expect($stdout)->toBe("unavailable\n");
})->with(['fwrite', 'stream_get_meta_data', 'set_error_handler', 'restore_error_handler']);


it('rejects a native stream that reports zero progress without retrying indefinitely', function (): void {
    $scheme = 'componentateststalledwrite';
    expect(stream_wrapper_register($scheme, ComponentaStalledWriteFixture::class))->toBeTrue();
    $stream = fopen($scheme . '://fixture', 'wb');
    try {
        ComponentaStalledWriteFixture::$calls = 0;
        expect(fn () => ResourceStreamWriter::write($stream, 'abc'))->toThrow(ResourceStreamWriteException::class);
        expect(ComponentaStalledWriteFixture::$calls)->toBe(1);
        expect(is_resource($stream))->toBeTrue();
    } finally {
        fclose($stream);
        stream_wrapper_unregister($scheme);
    }
});

final class ComponentaStalledWriteFixture
{
    public mixed $context;
    public static int $calls = 0;

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        return true;
    }

    public function stream_write(string $bytes): int
    {
        ++self::$calls;
        return 0;
    }

    public function stream_eof(): bool
    {
        return false;
    }
}


it('translates metadata warnings without writing and restores the caller handler', function (): void {
    $scheme = 'componentatestmetadatadiagnostic';
    expect(stream_wrapper_register($scheme, ComponentaMetadataDiagnosticFixture::class))->toBeTrue();
    ComponentaMetadataDiagnosticFixture::$writes = 0;
    $stream = fopen($scheme . '://fixture', 'wb');
    $handler = static fn (): bool => true;
    set_error_handler($handler);
    try {
        try {
            ResourceStreamWriter::write($stream, 'data');
            $this->fail('Expected a metadata diagnostic.');
        } catch (ResourceStreamWriteException $error) {
            expect($error->getPrevious())->toBeInstanceOf(ErrorException::class)
                ->and($error->getPrevious()->getCode())->toBe(0);
        }
        expect(ComponentaMetadataDiagnosticFixture::$writes)->toBe(0);
        $previous = set_error_handler(static fn (): bool => true);
        restore_error_handler();
        expect($previous)->toBe($handler);
        expect(is_resource($stream))->toBeTrue();
    } finally {
        restore_error_handler();
        fclose($stream);
        stream_wrapper_unregister($scheme);
    }
});

final class ComponentaMetadataDiagnosticFixture
{
    public mixed $context;
    public static int $writes = 0;

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        return true;
    }

    public function stream_write(string $bytes): int
    {
        ++self::$writes;
        return strlen($bytes);
    }

    // Missing stream_eof deliberately exercises the diagnostic emitted by
    // PHP's stream_get_meta_data(), rather than a mocked PHP function.
}

it('preserves native large binary strings and all data beyond the written range', function (): void {
    $content = str_repeat("\0\xffabc", 240000);
    $stream = fopen('php://memory', 'w+b');
    try {
        fwrite($stream, 'prefix' . str_repeat('z', strlen($content)) . 'suffix');
        fseek($stream, 6);
        ResourceStreamWriter::write($stream, $content);
        expect(ftell($stream))->toBe(6 + strlen($content));
        rewind($stream);
        expect(stream_get_contents($stream))->toBe('prefix' . $content . 'suffix');
    } finally {
        fclose($stream);
    }
});

it('never leaves its native diagnostic handler installed while advancing a producer', function (): void {
    $stream = fopen('php://memory', 'w+b');
    $handler = static fn (): bool => true;
    set_error_handler($handler);
    try {
        ResourceStreamWriter::writeChunks($stream, (static function () use ($handler): Generator {
            yield 'first';
            $previous = set_error_handler(static fn (): bool => true);
            restore_error_handler();
            expect($previous)->toBe($handler);
            yield 'second';
        })());
        rewind($stream);
        expect(stream_get_contents($stream))->toBe('firstsecond');
    } finally {
        restore_error_handler();
        fclose($stream);
    }
});


it('restores the current application handler across repeated successful and failed writes', function (): void {
    $scheme = 'componentatestrepeateddiagnostic';
    expect(stream_wrapper_register($scheme, ComponentaMetadataDiagnosticFixture::class))->toBeTrue();
    $stream = fopen('php://memory', 'w+b');
    $probe = static fn (): bool => true;
    try {
        expect(is_resource($stream))->toBeTrue();
        $handlers = [static fn (): bool => true, static fn (): bool => false];
        ComponentaMetadataDiagnosticFixture::$writes = 0;
        foreach ($handlers as $handler) {
            set_error_handler($handler);
            try {
                ResourceStreamWriter::writeChunks($stream, (static function () use ($handler, $probe): Generator {
                    foreach (['a', '', 'b'] as $chunk) {
                        $previous = set_error_handler($probe);
                        restore_error_handler();
                        expect($previous)->toBe($handler);
                        yield $chunk;
                    }
                })());
                $previous = set_error_handler($probe);
                restore_error_handler();
                expect($previous)->toBe($handler);

                // PHP reports the missing stream_eof method once per handle.
                $fault = fopen($scheme . '://fixture', 'wb');
                expect(is_resource($fault))->toBeTrue();
                try {
                    expect(fn () => ResourceStreamWriter::write($fault, 'data'))
                        ->toThrow(ResourceStreamWriteException::class);
                    $previous = set_error_handler($probe);
                    restore_error_handler();
                    expect($previous)->toBe($handler);
                } finally {
                    fclose($fault);
                }
            } finally {
                restore_error_handler();
            }
        }
        expect(ComponentaMetadataDiagnosticFixture::$writes)->toBe(0);
        rewind($stream);
        expect(stream_get_contents($stream))->toBe('abab');
    } finally {
        if (is_resource($stream)) {
            fclose($stream);
        }
        stream_wrapper_unregister($scheme);
    }
});

it('reports a resource closed by a producer without leaking diagnostics', function (): void {
    $stream = fopen('php://memory', 'w+b');
    expect(is_resource($stream))->toBeTrue();
    $handler = static fn (): bool => true;
    set_error_handler($handler);
    try {
        $producer = static function () use ($stream): Generator {
            yield 'first';
            expect(ftell($stream))->toBe(5);
            fclose($stream);
            yield 'second';
            throw new LogicException('A failed write must not advance the producer.');
        };
        expect(fn () => ResourceStreamWriter::writeChunks($stream, $producer()))
            ->toThrow(ResourceStreamWriteException::class, 'Stream is no longer open.');
        $previous = set_error_handler(static fn (): bool => false);
        restore_error_handler();
        expect($previous)->toBe($handler);
        expect(is_resource($stream))->toBeFalse();
    } finally {
        restore_error_handler();
        if (is_resource($stream)) {
            fclose($stream);
        }
    }
});

it('preserves the diagnostic handler through nested synchronous stream writes', function (): void {
    $scheme = 'componentatestnestedwrite';
    expect(stream_wrapper_register($scheme, ComponentaNestedWriteFixture::class))->toBeTrue();
    $stream = fopen($scheme . '://fixture', 'wb');
    $handler = static fn (): bool => true;
    set_error_handler($handler);
    try {
        ComponentaNestedWriteFixture::$data = '';
        ResourceStreamWriter::write($stream, 'outer');
        expect(ComponentaNestedWriteFixture::$data)->toBe('outer');
        $previous = set_error_handler(static fn (): bool => true);
        restore_error_handler();
        expect($previous)->toBe($handler);
        expect(is_resource($stream))->toBeTrue();
    } finally {
        restore_error_handler();
        fclose($stream);
        stream_wrapper_unregister($scheme);
    }
});

final class ComponentaNestedWriteFixture
{
    public mixed $context;
    public static string $data = '';

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        return true;
    }

    public function stream_eof(): bool
    {
        return false;
    }

    public function stream_write(string $bytes): int
    {
        $inner = fopen('php://memory', 'w+b');
        $probe = static fn (): bool => true;
        $before = set_error_handler($probe);
        restore_error_handler();
        try {
            ResourceStreamWriter::write($inner, $bytes);
            $after = set_error_handler($probe);
            restore_error_handler();
            if ($before !== $after) {
                throw new LogicException('Nested write did not restore the outer diagnostic handler.');
            }
            rewind($inner);
            $result = stream_get_contents($inner);
            if ($result !== $bytes) {
                throw new LogicException('Nested write lost data.');
            }
            self::$data .= $result;
            return strlen($bytes);
        } finally {
            fclose($inner);
        }
    }
}


it('preserves binary bytes across many variable short native writes', function (int $repetitions): void {
    $scheme = 'componentatestadaptiveshortwrite';
    expect(stream_wrapper_register($scheme, ComponentaAdaptiveShortWriteFixture::class))->toBeTrue();
    $stream = fopen($scheme . '://fixture', 'wb');
    try {
        ComponentaAdaptiveShortWriteFixture::$data = '';
        ComponentaAdaptiveShortWriteFixture::$calls = 0;
        $payload = str_repeat("\0\xffabc", $repetitions);
        ResourceStreamWriter::write($stream, $payload);
        expect(ComponentaAdaptiveShortWriteFixture::$data)->toBe($payload);
        expect(is_resource($stream))->toBeTrue();
    } finally {
        fclose($stream);
        stream_wrapper_unregister($scheme);
    }
})->with(['small writes' => 15000, 'recovered stream' => 60000]);

final class ComponentaAdaptiveShortWriteFixture
{
    public mixed $context;
    public static string $data = '';
    public static int $calls = 0;

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        return true;
    }

    public function stream_eof(): bool
    {
        return false;
    }

    public function stream_write(string $bytes): int
    {
        // PHP internally retries a partial wrapper write. Stop only that
        // native request after a positive prefix so the outer writer must
        // continue with the remaining bytes.
        ++self::$calls;
        if (self::$calls % 2 === 0) {
            return 0;
        }
        $limit = match (true) {
            self::$calls < 1000 => 17,
            self::$calls < 1080 => 4096,
            default => strlen($bytes),
        };
        $accepted = min(strlen($bytes), $limit);
        self::$data .= substr($bytes, 0, $accepted);
        // A complete wrapper write ends the current native request without
        // a retry. Keep the fixture ready for the following request.
        if ($accepted === strlen($bytes)) {
            ++self::$calls;
        }
        return $accepted;
    }
}

<?php
declare(strict_types=1);

use Componenta\Stdlib\ResourceStreamWriter;
use PhpBench\Attributes as Bench;

#[Bench\Revs(100)]
#[Bench\Iterations(5)]
#[Bench\BeforeMethods('verifyWrites')]
final class ResourceStreamWriterBench
{
    public function verifyWrites(array $params): void
    {
        $content = str_repeat('x', $params['size']);
        foreach ([
            'write' => static fn ($stream) => ResourceStreamWriter::write($stream, $content),
            'chunks' => static fn ($stream) => ResourceStreamWriter::writeChunks($stream, self::chunks(strlen($content)), strlen($content)),
            'native' => static fn ($stream) => fwrite($stream, $content),
        ] as $subject => $write) {
            $stream = fopen('php://memory', 'w+b');
            try {
                $write($stream);
                if (ftell($stream) !== strlen($content) || !rewind($stream) || stream_get_contents($stream) !== $content) {
                    throw new RuntimeException("Unexpected bytes or cursor after $subject.");
                }
            } finally {
                fclose($stream);
            }
        }
    }

    #[Bench\ParamProviders('sizes')]
    public function benchWrite(array $params): void
    {
        $stream = fopen('php://memory', 'w+b');
        try {
            ResourceStreamWriter::write($stream, str_repeat('x', $params['size']));
        } finally {
            fclose($stream);
        }
    }

    #[Bench\ParamProviders('sizes')]
    public function benchChunks(array $params): void
    {
        $stream = fopen('php://memory', 'w+b');
        try {
            ResourceStreamWriter::writeChunks($stream, self::chunks($params['size']), $params['size']);
        } finally {
            fclose($stream);
        }
    }

    #[Bench\ParamProviders('sizes')]
    public function benchNativeWrite(array $params): void
    {
        $stream = fopen('php://memory', 'w+b');
        try {
            $content = str_repeat('x', $params['size']);
            if (fwrite($stream, $content) !== strlen($content)) {
                throw new RuntimeException('Benchmark native write was incomplete.');
            }
        } finally {
            fclose($stream);
        }
    }

    public function sizes(): iterable
    {
        yield 'small' => ['size' => 128];
        yield 'large' => ['size' => 1048576];
    }

    private static function chunks(int $remaining): Generator
    {
        while ($remaining > 0) {
            $size = min($remaining, 16384);
            yield str_repeat('x', $size);
            $remaining -= $size;
        }
    }
}

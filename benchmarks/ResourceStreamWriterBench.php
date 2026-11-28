<?php
declare(strict_types=1);

use Componenta\Stdlib\ResourceStreamWriter;
use PhpBench\Attributes as Bench;

#[Bench\Revs(100)]
#[Bench\Iterations(5)]
final class ResourceStreamWriterBench
{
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
            ResourceStreamWriter::writeChunks($stream, (static function () use ($params): Generator {
                for ($remaining = $params['size']; $remaining > 0;) {
                    $size = min($remaining, 16384);
                    yield str_repeat('x', $size);
                    $remaining -= $size;
                }
            })(), $params['size']);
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
}

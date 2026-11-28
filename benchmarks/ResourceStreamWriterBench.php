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

    public function sizes(): iterable
    {
        yield 'small' => ['size' => 128];
        yield 'large' => ['size' => 1048576];
    }
}

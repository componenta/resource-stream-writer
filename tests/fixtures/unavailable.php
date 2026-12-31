<?php

declare(strict_types=1);

use Componenta\Stdlib\Exception\ResourceStreamWriteException;
use Componenta\Stdlib\ResourceStreamWriter;

$root = dirname(__DIR__, 2);
$loader = require $root . '/vendor/autoload.php';

// A fresh PHP process does not inherit Pest's stream wrapper. Load the
// same writer under test while disabling one native capability at startup.
if (getenv('PEST_MUTATION_TESTING') === realpath($root . '/src/ResourceStreamWriter.php')) {
    $mutant = getenv('PEST_MUTATION_FILE');
    $directory = realpath($root . '/vendor/pestphp/pest-plugin-mutate/.temp/mutations');
    if ($mutant === false || $directory === false || realpath(dirname($mutant)) !== $directory || !is_file($mutant)) {
        throw new RuntimeException('Cannot locate the active writer mutation.');
    }
    $loader->addClassMap([ResourceStreamWriter::class => $mutant]);
}

if (function_exists($argv[1])) {
    exit(3);
}

$stream = fopen('php://memory', 'w+b');
try {
    ResourceStreamWriter::write($stream, 'wrong');
} catch (ResourceStreamWriteException $error) {
    rewind($stream);
    if ($error->getMessage() !== 'Native stream writing is unavailable.' || stream_get_contents($stream) !== '') {
        exit(4);
    }
    echo "unavailable\n";
    exit(0);
}
exit(5);

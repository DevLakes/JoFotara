<?php

test('every error code is documented', function () {
    $documented = file_get_contents(__DIR__.'/../../docs/compliance/errors.md');
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__.'/../../src/Compliance', FilesystemIterator::SKIP_DOTS));
    $codes = [];
    foreach ($files as $file) {
        preg_match_all('/(?:ComplianceException|new Issue|\$block)\(\'([a-z_]+)\'/', file_get_contents((string) $file), $matches);
        $codes = [...$codes, ...$matches[1]];
    }

    expect($codes)->not->toBe([])
        ->and(array_values(array_filter(array_unique($codes), fn (string $code) => ! str_contains($documented, "`$code`"))))->toBe([]);
});

test('the example runs and its sample payloads are current', function () {
    $directory = sys_get_temp_dir().'/jofotara-samples-'.bin2hex(random_bytes(4));
    mkdir($directory);
    exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg(__DIR__.'/../../examples/compliance/invoices.php').' '.escapeshellarg($directory), $output, $exit);

    expect($exit)->toBe(0)->and(implode("\n", $output))->toContain('JOD    82.244');
    foreach (glob("$directory/*.xml") as $file) {
        $sample = file_get_contents(__DIR__.'/../../docs/compliance/samples/'.basename($file));
        expect(str_replace("\r\n", "\n", $sample))->toBe(file_get_contents($file));
        unlink($file);
    }
    rmdir($directory);
});

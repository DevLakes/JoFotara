<?php

use JBadarneh\JoFotara\Tests\Compliance\Lab;

test('processes competing for the same invoice cannot duplicate anything', function () {
    $lab = new Lab;
    $base = $lab->accept(Lab::invoice(['number' => 'BASE'], ['quantity' => '5']))['id'];
    $payment = $lab->pay('100', [], 'BASE-PAY');

    $startAt = microtime(true) + 1.5;
    $processes = [];
    for ($i = 1; $i <= 8; $i++) {
        $process = proc_open([PHP_BINARY, __DIR__.'/race-worker.php', (string) $i, (string) $base, (string) $payment, (string) $startAt], [1 => ['pipe', 'w']], $pipes);
        $processes[] = [$process, $pipes[1]];
    }
    $results = array_map(function (array $process) {
        $output = stream_get_contents($process[1]);
        proc_close($process[0]);

        return json_decode($output, true) ?? throw new RuntimeException("Worker failed: $output");
    }, $processes);

    $count = fn (string $key, mixed $value) => count(array_keys(array_column($results, $key), $value, true));
    expect(array_unique(array_column($results, 'document')))->toHaveCount(1)
        ->and(array_unique(array_column($results, 'icv')))->toHaveCount(1)
        ->and(array_sum(array_column($results, 'sent')))->toBe(1)
        // 5 sold, returned 2 at a time; 100 received, allocated 40 at a time
        ->and($count('credit', 'issued'))->toBe(2)
        ->and($count('credit', 'credit_quantity_invalid'))->toBe(6)
        ->and($count('allocation', 'allocated'))->toBe(2)
        ->and($count('allocation', 'allocation_too_large'))->toBe(6)
        ->and($count('outbox', true))->toBe(8)
        ->and($lab->discrepancies())->toBe([])
        ->and($lab->engine->audit->verify()['valid'])->toBeTrue()
        ->and($lab->pdo->query('SELECT GROUP_CONCAT(icv ORDER BY icv) FROM jofotara_documents')->fetchColumn())->toBe('1,2,3,4');
})->skip(! str_starts_with((string) getenv('JOFOTARA_TEST_DSN'), 'mysql'), 'Needs MySQL (JOFOTARA_TEST_DSN)');

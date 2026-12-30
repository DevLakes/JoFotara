<?php

// One of the competing processes of ConcurrencyTest

use JBadarneh\JoFotara\Compliance\Support\Actor;
use JBadarneh\JoFotara\Compliance\Support\ComplianceException;
use JBadarneh\JoFotara\Tests\Compliance\Lab;

require __DIR__.'/../../vendor/autoload.php';

[, $worker, $base, $payment, $startAt] = $argv;
$lab = Lab::attach();
$issuer = Lab::actor(Actor::ROLE_ISSUER);
usleep(max(0, (int) (($startAt - microtime(true)) * 1e6)));

// Deadlocks, lock timeouts and lost unique-key races are retried, as an application would
$try = function (callable $action) {
    for ($attempt = 0; $attempt < 10; $attempt++) {
        try {
            return $action();
        } catch (ComplianceException $e) {
            return $e->errorCode;
        } catch (PDOException $e) {
            if (! in_array($e->errorInfo[1] ?? 0, [1062, 1205, 1213], true)) {
                throw $e;
            }
            usleep(random_int(1000, 20000));
        }
    }

    return 'gave up';
};

$document = $try(fn () => $lab->engine->invoices->draft($issuer, 'shared', Lab::invoice(['number' => 'SHARED'])));
echo json_encode([
    'document' => $document['id'],
    'icv' => $try(fn () => $lab->engine->invoices->issue($issuer, $document['id'])['icv']),
    'submit' => $try(fn () => $lab->engine->invoices->requestSubmission($issuer, $document['id'])['uuid']),
    'credit' => $try(fn () => $lab->engine->creditNotes->issue($issuer, (int) $base, "cn-$worker", "CN-$worker", ['1' => '2'], 'Returned')['status']),
    'allocation' => $try(fn () => $lab->engine->payments->allocate(Lab::actor(Actor::ROLE_ACCOUNTANT), (int) $payment, (int) $base, '40')) ?? 'allocated',
    'outbox' => is_array($try(fn () => $lab->work())),
    'sent' => count(array_filter($lab->received, fn (string $xml) => str_contains($xml, '<cbc:ID>SHARED</cbc:ID>'))),
]);

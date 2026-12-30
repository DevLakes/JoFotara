<?php

use JBadarneh\JoFotara\Compliance\Payment\PaymentManager;
use JBadarneh\JoFotara\Compliance\Support\Actor;
use JBadarneh\JoFotara\Tests\Compliance\Lab;

$accountant = fn () => Lab::actor(Actor::ROLE_ACCOUNTANT);

test('status follows from the payments', function () use ($accountant) {
    $lab = new Lab;
    $id = $lab->issue(Lab::invoice(['payment_kind' => 'receivable']))['id'];
    $position = fn () => $lab->engine->payments->position($id);
    expect($position())->toMatchArray(['status' => 'unpaid', 'outstanding' => '116.000']);

    $lab->pay('50', [$id => '50'], 'P1');
    expect($position())->toMatchArray(['status' => 'partially_paid', 'outstanding' => '66.000']);

    $second = $lab->pay('66', [$id => '66'], 'P2');
    expect($position())->toMatchArray(['status' => 'paid', 'outstanding' => '0.000']);

    $lab->engine->payments->reverse($accountant(), $second, 'P2-R', '2026-06-15', 'Bounced');
    expect($position())->toMatchArray(['status' => 'partially_paid', 'outstanding' => '66.000', 'returned' => '66.000']);

    $lab->pay('70', [$id => '70'], 'P3');
    expect($position())->toMatchArray(['status' => 'overpaid', 'outstanding' => '-4.000'])
        ->and($lab->discrepancies())->toBe([]);
});

test('refunds', function () use ($accountant) {
    $lab = new Lab;
    $id = $lab->issue(Lab::invoice())['id'];
    $payment = $lab->pay('116', [$id => '116'], 'P1');
    $refund = fn (string $amount, string $reference) => $lab->engine->payments->refund($accountant(), $payment, $amount, $reference, '2026-06-15', 'Goodwill', $id);

    $refund('16', 'R1');
    expect($lab->engine->payments->position($id))->toMatchArray(['status' => 'partially_refunded', 'net_paid' => '100.000'])
        ->and(refusal(fn () => $refund('100.001', 'R2')))->toBe('refund_too_large')
        ->and(refusal(fn () => $lab->engine->payments->reverse($accountant(), $payment, 'X', '2026-06-15', 'x')))->toBe('payment_not_reversible');
    $refund('100', 'R2');
    expect($lab->engine->payments->position($id))->toMatchArray(['status' => 'refunded', 'net_paid' => '0.000']);
});

test('a payment in another currency settles the invoice and shows the exchange difference', function () {
    $lab = new Lab;
    $lab->rate('USD', '0.709');
    $id = $lab->issue(Lab::invoice(['currency' => 'USD', 'payment_kind' => 'receivable']))['id'];
    $lab->now = '2026-07-10 10:00:00';
    $lab->rate('USD', '0.712', '2026-07-10');

    $lab->pay('16', [$id => '16'], 'USD-1', 'USD', '2026-07-10');   // 16 x (0.712 - 0.709) = 0.048
    $lab->pay('71', [$id => ['payment_amount' => '71', 'invoice_amount' => '100']], 'JOD-1', 'JOD', '2026-07-10'); // 71 - 70.9 = 0.1

    expect($lab->engine->payments->position($id))->toMatchArray(['status' => 'paid', 'currency' => 'USD', 'net_paid' => '116.00', 'fx_gain_loss_jod' => '0.148'])
        ->and($lab->engine->snapshots->read($id)['snapshot']['document']['exchange_rate']['jod_per_unit'])->toBe('0.709')
        ->and(refusal(fn () => $lab->pay('1', [], 'Q', 'QAR', '2026-07-10')))->toBe('exchange_rate_missing');
});

test('one payment covers several invoices, and cannot be allocated twice', function () use ($accountant) {
    $lab = new Lab;
    $a = $lab->issue(Lab::invoice())['id'];
    $b = $lab->issue(Lab::invoice(['number' => 'INV-2']))['id'];
    $payment = $lab->pay('200', [$a => '116'], 'P1');
    $lab->engine->payments->allocate($accountant(), $payment, $b, '84');

    expect($lab->engine->payments->position($a)['status'])->toBe('paid')
        ->and($lab->engine->payments->position($b)['outstanding'])->toBe('32.000')
        ->and(refusal(fn () => $lab->engine->payments->allocate($accountant(), $payment, $b, '0.001')))->toBe('allocation_too_large')
        ->and(refusal(fn () => $lab->pay('10', [$a => '11'], 'P2')))->toBe('allocation_too_large')
        ->and($lab->pdo->query("SELECT COUNT(*) FROM jofotara_payment_transactions WHERE reference = 'P2'")->fetchColumn())->toEqual(0);
});

test('the reference makes recording idempotent', function () {
    $lab = new Lab;
    $id = $lab->issue(Lab::invoice())['id'];
    expect($lab->pay('50', [$id => '50'], 'P1'))->toBe($lab->pay('50', [$id => '50'], 'P1'))
        ->and($lab->engine->payments->position($id)['received'])->toBe('50.000')
        ->and(refusal(fn () => $lab->pay('51', [], 'P1')))->toBe('payment_reference_taken');
});

test('invalid payments are refused', function (array $payment, string $code) {
    $lab = new Lab;
    expect(refusal(fn () => $lab->engine->payments->record(Lab::actor(Actor::ROLE_ACCOUNTANT), $payment + ['currency' => 'JOD', 'amount' => '1', 'method' => 'cash', 'reference' => 'r', 'paid_on' => '2026-06-15'])))->toBe($code);
})->with([
    [['amount' => '0'], 'amount_invalid'], [['amount' => '-1'], 'amount_invalid'], [['amount' => '1.0001'], 'amount_invalid'], [['amount' => 1.5], 'amount_invalid'],
    [['currency' => 'ZZZ'], 'currency_unsupported'], [['paid_on' => '2026-06-16'], 'payment_invalid'], [['reference' => ''], 'payment_invalid'],
]);

// The invariant

test('no payment event ever changes, resends or creates a document', function () use ($accountant) {
    $lab = new Lab;
    $lab->rate('USD', '0.709');
    $id = $lab->accept(Lab::invoice(['currency' => 'USD', 'payment_kind' => 'receivable']))['id'];
    $state = fn () => [
        $lab->pdo->query('SELECT * FROM jofotara_documents')->fetchAll(PDO::FETCH_ASSOC),
        $lab->pdo->query('SELECT * FROM jofotara_invoice_snapshots')->fetchAll(PDO::FETCH_ASSOC),
        $lab->pdo->query('SELECT * FROM jofotara_submission_attempts')->fetchAll(PDO::FETCH_ASSOC),
        $lab->received,
    ];
    $before = $state();

    $lab->now = '2026-07-10 10:00:00';
    $lab->rate('USD', '0.720', '2026-07-10');
    $lab->approve(Lab::rule(['rate' => '10', 'effective_from' => '2026-07-01']));
    $first = $lab->pay('100', [$id => '60'], 'A', 'USD', '2026-07-10');
    $lab->engine->payments->allocate($accountant(), $first, $id, '40');
    $second = $lab->pay('16', [$id => '16'], 'B', 'USD', '2026-07-10');
    $lab->engine->payments->reverse($accountant(), $second, 'B-R', '2026-07-10', 'x');
    $lab->engine->payments->refund($accountant(), $first, '10', 'A-R', '2026-07-10', 'x', $id);
    $lab->work();
    $lab->now = '2026-08-10 10:00:00';
    $lab->work();

    expect($state())->toBe($before)
        ->and(array_values(array_unique(array_column($lab->engine->outbox->events('done'), 'type'))))->toContain('PaymentReceived', 'PaymentAllocated', 'PaymentReversed', 'PaymentRefunded')
        ->and($lab->discrepancies())->toBe([]);
});

test('the payment module has no way to issue or submit', function () {
    $dependencies = array_map(fn (ReflectionParameter $parameter) => (string) $parameter->getType(), (new ReflectionClass(PaymentManager::class))->getConstructor()->getParameters());
    $source = file_get_contents((new ReflectionClass(PaymentManager::class))->getFileName());

    expect(implode(' ', $dependencies))->not->toContain('InvoiceManager')->not->toContain('CreditNoteManager')->not->toContain('JoFotaraClient')->not->toContain('SubmissionProcessor')
        ->and($source)->not->toContain('->transition(')->not->toContain('InvoiceSubmissionRequested')->not->toContain('jofotara_documents');
});

test('payment history cannot be rewritten', function (string $sql) {
    $lab = new Lab;
    $id = $lab->issue(Lab::invoice())['id'];
    $lab->pay('50', [$id => '50'], 'P1');
    expect(fn () => $lab->pdo->exec($sql))->toThrow(PDOException::class);
})->with(["UPDATE jofotara_payment_transactions SET amount = '1'", 'DELETE FROM jofotara_payment_transactions', "UPDATE jofotara_payment_allocations SET invoice_amount = '1'", 'DELETE FROM jofotara_payment_allocations']);

// Reconciliation

test('reconciliation finds a wrong amount and corrects nothing', function () {
    $lab = new Lab;
    $id = $lab->issue(Lab::invoice())['id'];
    // A snapshot that was signed with wrong figures, as a faulty engine would
    $row = $lab->pdo->query('SELECT * FROM jofotara_invoice_snapshots')->fetch(PDO::FETCH_ASSOC);
    $json = str_replace(['"tax":"16.000000000"', '"tax":"16.000"'], ['"tax":"15.990000000"', '"tax":"15.990"'], $row['snapshot']);
    expect($json)->not->toBe($row['snapshot']);
    $lab->pdo->exec('DROP TRIGGER jofotara_invoice_snapshots_no_update');
    $hash = hash('sha256', $json);
    $lab->pdo->prepare('UPDATE jofotara_invoice_snapshots SET snapshot = ?, snapshot_hash = ?, snapshot_signature = ?')
        ->execute([$json, $hash, $lab->engine->audit->sign("snapshot|$id|$hash|{$row['payload_hash']}")]);

    expect(array_column($lab->discrepancies(), 'check'))->toContain('lines.0.tax', 'totals.tax', 'commercial.tax', 'jod.tax', 'commercial.sum', 'payload.tax.0')
        ->and($lab->discrepancies())->toBe($lab->discrepancies())
        ->and($lab->pdo->query('SELECT snapshot FROM jofotara_invoice_snapshots')->fetchColumn())->toBe($json);
});

test('reconciliation finds an over-allocated payment', function () {
    $lab = new Lab;
    $id = $lab->issue(Lab::invoice())['id'];
    $payment = $lab->pay('50', [$id => '50'], 'P1');
    $lab->pdo->exec("INSERT INTO jofotara_payment_allocations (payment_id, document_id, payment_amount, invoice_amount, fx_gain_loss_jod, created_at) VALUES ($payment, $id, '10', '10', '0', 'x')");

    expect($lab->discrepancies())->toBe([['document_id' => null, 'check' => "payments.$payment.allocations", 'expected' => 'between 0 and 50', 'actual' => '60']]);
});

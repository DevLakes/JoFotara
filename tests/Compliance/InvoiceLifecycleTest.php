<?php

use JBadarneh\JoFotara\Compliance\Support\Actor;
use JBadarneh\JoFotara\Compliance\Support\Decimal;
use JBadarneh\JoFotara\Response\JoFotaraResponse;
use JBadarneh\JoFotara\Tests\Compliance\Lab;
use JBadarneh\JoFotara\Tests\Helpers\XmlSchemaValidator;

uses(XmlSchemaValidator::class);

$issuer = fn () => Lab::actor(Actor::ROLE_ISSUER);

/** Change protected data the way someone with full database rights could */
function tamper(Lab $lab, string $table, string $sql): void
{
    foreach (['update', 'delete'] as $operation) {
        $lab->pdo->exec("DROP TRIGGER IF EXISTS jofotara_{$table}_no_$operation");
    }
    expect($lab->pdo->exec($sql))->toBeGreaterThan(0);
}

// Issuing

test('issuing freezes the document with everything needed to reproduce it', function () {
    $lab = new Lab;
    $lab->rate('USD', '0.709');
    $document = $lab->issue(Lab::invoice(['currency' => 'USD']));
    $stored = $lab->engine->snapshots->read($document['id']);

    expect($document['status'])->toBe('issued')
        ->and($stored['snapshot'])->toHaveKeys(['engine_version', 'sdk_version', 'issued_at', 'issued_by', 'document'])
        ->and($stored['snapshot']['document'])->toHaveKeys(['supplier', 'customer', 'lines', 'currency', 'exchange_rate', 'tax_date', 'totals', 'commercial', 'jod', 'uuid', 'icv'])
        ->and($stored['snapshot']['document']['lines'][0]['tax_rule'])->toMatchArray(['rule_id' => 'T-STANDARD', 'version' => 1, 'approved_by' => 'tax_approver'])
        ->and($stored['snapshot_hash'])->toMatch('/^[0-9a-f]{64}$/')
        ->and($stored['payload_hash'])->toBe(hash('sha256', $stored['payload']));
});

test('an issued invoice cannot be edited, by the engine or by SQL', function () use ($issuer) {
    $lab = new Lab;
    $document = $lab->issue(Lab::invoice());

    expect(refusal(fn () => $lab->engine->invoices->updateDraft($issuer(), $document['id'], Lab::invoice(['number' => 'X']))))->toBe('status_invalid');

    foreach ([
        "UPDATE jofotara_documents SET number = 'X'",
        "UPDATE jofotara_documents SET issue_date = '2020-01-01'",
        "UPDATE jofotara_documents SET draft = '{}'",
        "UPDATE jofotara_documents SET status = 'draft'",
        "UPDATE jofotara_documents SET uuid = 'x'",
        'UPDATE jofotara_documents SET issued_at = NULL',
        'DELETE FROM jofotara_documents',
        "UPDATE jofotara_invoice_snapshots SET snapshot = '{}'",
        "UPDATE jofotara_invoice_snapshots SET payload = 'x'",
        'DELETE FROM jofotara_invoice_snapshots',
        "UPDATE jofotara_invoice_audit_events SET actor = 'x'",
        'DELETE FROM jofotara_invoice_audit_events',
    ] as $sql) {
        expect(fn () => $lab->pdo->exec($sql))->toThrow(PDOException::class);
    }
    expect($lab->engine->documents->get($document['id']))->toBe($document);
});

test('an accepted invoice keeps its status, number and QR code whatever is tried', function () {
    $lab = new Lab;
    $lab->accept(Lab::invoice());
    foreach (["status = 'issued'", "status = 'rejected'", "qr_code = 'x'", 'jofotara_number = NULL'] as $change) {
        expect(fn () => $lab->pdo->exec("UPDATE jofotara_documents SET $change"))->toThrow(PDOException::class);
    }
    expect(fn () => $lab->pdo->exec('DELETE FROM jofotara_submission_attempts'))->toThrow(PDOException::class);
});

test('drafts can change, and use the values of the moment they are issued', function () use ($issuer) {
    $lab = new Lab;
    $draft = $lab->engine->invoices->draft($issuer(), 'o', Lab::invoice());
    $lab->engine->invoices->updateDraft($issuer(), $draft['id'], Lab::invoice([], ['unit_price' => '50']));
    $lab->now = '2026-06-20 08:00:00';
    $document = $lab->engine->invoices->issue($issuer(), $draft['id']);

    expect($document['issue_date'])->toBe('2026-06-20')->and($lab->content($document)['commercial']['payable'])->toBe('58.000');
});

test('issuing twice returns the same document, and counters have no gaps', function () use ($issuer) {
    $lab = new Lab;
    $first = $lab->issue(Lab::invoice());
    expect($lab->engine->invoices->issue($issuer(), $first['id']))->toBe($first)
        ->and(issueCodes(fn () => $lab->issue(Lab::invoice(['number' => 'BAD'], ['service_category' => '?']))))->not->toBe([])
        ->and($lab->issue(Lab::invoice(['number' => 'INV-2']))['icv'])->toBe($first['icv'] + 1);
});

test('tampering with the database is detected', function (string $table, string $sql) {
    $lab = new Lab;
    $document = $lab->issue(Lab::invoice());
    tamper($lab, $table, $sql);

    expect(refusal(fn () => $lab->engine->snapshots->read($document['id'])))->toBe('snapshot_tampered')
        ->and($lab->discrepancies())->toBe([['document_id' => $document['id'], 'check' => 'snapshot.integrity', 'expected' => 'valid', 'actual' => 'snapshot_tampered']])
        ->and(refusal(fn () => $lab->submit($document)))->toBe('snapshot_tampered')
        ->and($lab->received)->toBe([]);
})->with([
    'payload' => ['invoice_snapshots', "UPDATE jofotara_invoice_snapshots SET payload = 'x'"],
    'hash and content together' => ['invoice_snapshots', "UPDATE jofotara_invoice_snapshots SET snapshot = '{}', snapshot_hash = '".hash('sha256', '{}')."'"],
]);

test('a document changed while waiting to be sent is not sent, and not retried', function () {
    $lab = new Lab;
    $document = $lab->issue(Lab::invoice());
    $lab->engine->invoices->requestSubmission(Lab::actor(Actor::ROLE_ISSUER), $document['id']);
    tamper($lab, 'invoice_snapshots', "UPDATE jofotara_invoice_snapshots SET payload = 'x'");
    $lab->work();

    expect($lab->received)->toBe([])
        ->and($lab->engine->outbox->events('failed'))->toHaveCount(1)
        ->and($lab->engine->documents->get($document['id'])['status'])->toBe('pending_submission');
});

test('a changed or removed audit entry is detected', function (string $sql) {
    $lab = new Lab;
    $lab->issue(Lab::invoice());
    expect($lab->engine->audit->verify()['valid'])->toBeTrue();
    tamper($lab, 'invoice_audit_events', $sql);
    expect($lab->engine->audit->verify()['valid'])->toBeFalse();
})->with([
    "UPDATE jofotara_invoice_audit_events SET actor = 'innocent' WHERE sequence = 3",
    'DELETE FROM jofotara_invoice_audit_events WHERE sequence = 3',
    'DELETE FROM jofotara_invoice_audit_events WHERE sequence > 5',
]);

// Submission

test('an accepted invoice stores the QR code, number and full answer', function () {
    $lab = new Lab;
    $document = $lab->accept(Lab::invoice());
    $attempt = $lab->pdo->query('SELECT * FROM jofotara_submission_attempts')->fetchAll(PDO::FETCH_ASSOC);

    expect($document)->toMatchArray(['status' => 'accepted', 'qr_code' => 'QR-DATA', 'jofotara_number' => 'EIN000123456'])
        ->and($attempt)->toHaveCount(1)
        ->and($attempt[0]['outcome'])->toBe('accepted')
        ->and($attempt[0]['response'])->toContain('EINV_SINGED_INVOICE')
        ->and($attempt[0]['payload_hash'])->toBe(hash('sha256', $lab->received[0]))
        ->and(array_column($lab->engine->outbox->events(), 'type'))->toContain('InvoiceDraftCreated', 'InvoiceIssued', 'InvoiceSubmissionRequested', 'InvoiceSubmitted', 'InvoiceAccepted');
});

test('drafts are never sent, and an accepted invoice is never sent again', function () use ($issuer) {
    $lab = new Lab;
    $draft = $lab->engine->invoices->draft($issuer(), 'o', Lab::invoice(['number' => 'D']));
    expect(refusal(fn () => $lab->engine->invoices->requestSubmission($issuer(), $draft['id'])))->toBe('status_invalid');

    $document = $lab->accept(Lab::invoice());
    for ($i = 0; $i < 3; $i++) {
        $lab->submit($document);
    }
    // Even if the event is delivered again
    $lab->pdo->exec("UPDATE jofotara_outbox_events SET status = 'pending' WHERE type = 'InvoiceSubmissionRequested'");
    $lab->pdo->exec('DELETE FROM jofotara_processed_events');
    $lab->work();

    expect($lab->received)->toHaveCount(1);
});

test('a lost answer is repeated with identical bytes and settled by ALREADY_SUBMITTED', function () {
    $lab = new Lab;
    $lab->answers = [new RuntimeException('Failed to send invoice: timed out'), Lab::accepted('ALREADY_SUBMITTED')];
    $document = $lab->submit($lab->issue(Lab::invoice()));
    expect($document['status'])->toBe('pending_submission');

    $lab->work();
    expect($lab->received)->toHaveCount(1); // Not before the retry is due

    $lab->now = '2026-06-15 10:01:00';
    $lab->work();
    expect($lab->engine->documents->get($document['id'])['status'])->toBe('accepted')
        ->and($lab->received)->toHaveCount(2)
        ->and($lab->received[0])->toBe($lab->received[1]);
});

test('retries run out, stay visible and can be restarted', function () {
    $lab = new Lab;
    $lab->answers = array_fill(0, 7, JoFotaraResponse::fromHttpResponse('', 504));
    $document = $lab->submit($lab->issue(Lab::invoice()));
    for ($day = 16; $day <= 25; $day++) {
        $lab->now = "2026-06-$day 10:00:00";
        $lab->work();
    }

    $failed = $lab->engine->outbox->events('failed');
    expect($lab->received)->toHaveCount(7)
        ->and($failed)->toHaveCount(1)
        ->and($failed[0]['last_error'])->toContain('GATEWAY_TIMEOUT')
        ->and($lab->engine->documents->get($document['id'])['status'])->toBe('pending_submission');

    $lab->engine->outbox->retry(Lab::actor(Actor::ROLE_WORKER), $failed[0]['event_id']);
    $lab->work();
    expect($lab->engine->documents->get($document['id'])['status'])->toBe('accepted');
});

test('wrong credentials stop at once and wait for a person', function () {
    $lab = new Lab;
    $lab->answers = [JoFotaraResponse::fromHttpResponse('', 403)];
    $document = $lab->submit($lab->issue(Lab::invoice()));
    $lab->now = '2026-06-16 10:00:00';
    $lab->work();

    expect($lab->received)->toHaveCount(1)
        ->and($document['status'])->toBe('pending_submission')
        ->and($lab->engine->outbox->events('failed'))->toHaveCount(1);
});

test('a submitted answer without a QR code is not taken as accepted', function () {
    $lab = new Lab;
    $lab->answers = [new JoFotaraResponse(['EINV_RESULTS' => ['status' => 'PASS', 'ERRORS' => []], 'EINV_STATUS' => 'SUBMITTED', 'EINV_QR' => null], 200), Lab::accepted('ALREADY_SUBMITTED')];
    $document = $lab->submit($lab->issue(Lab::invoice()));
    expect($document['status'])->toBe('pending_submission');
    $lab->now = '2026-06-15 10:05:00';
    $lab->work();
    expect($lab->engine->documents->get($document['id'])['qr_code'])->toBe('QR-DATA');
});

test('a worker that died while sending is recovered after a restart', function () {
    $lab = new Lab;
    $document = $lab->issue(Lab::invoice());
    $lab->engine->invoices->requestSubmission(Lab::actor(Actor::ROLE_ISSUER), $document['id']);
    // The state a crash leaves: event claimed, document in flight, nothing recorded
    $lab->pdo->exec("UPDATE jofotara_outbox_events SET status = 'processing', attempts = 1, locked_at = '2026-06-15T07:00:00.000000Z' WHERE type = 'InvoiceSubmissionRequested'");
    $lab->pdo->exec("UPDATE jofotara_documents SET status = 'submitted'");

    $restarted = $lab->boot();
    $worker = Lab::actor(Actor::ROLE_WORKER);
    $restarted->outbox->run($worker);
    expect($lab->received)->toBe([]); // Could still be running

    $lab->now = '2026-06-15 10:11:00';
    $restarted->outbox->run($worker);
    expect($restarted->documents->get($document['id'])['status'])->toBe('accepted')->and($lab->received)->toHaveCount(1);
});

test('each handler runs once per event, and a failing one does not repeat the others', function () {
    $lab = new Lab;
    $calls = [];
    $lab->engine->outbox->subscribe('InvoiceAccepted', 'mail', function (array $event) use (&$calls) {
        $calls[] = 'mail';
    });
    $lab->engine->outbox->subscribe('InvoiceAccepted', 'crm', function (array $event) use (&$calls) {
        $calls[] = 'crm';
        if ($event['attempt'] < 3) {
            throw new RuntimeException('CRM is down');
        }
    });
    $document = $lab->accept(Lab::invoice());
    $lab->now = '2026-06-15 10:01:00';
    $lab->work();
    $lab->now = '2026-06-15 10:10:00';
    $lab->work();
    $lab->work();

    expect($calls)->toBe(['mail', 'crm', 'crm', 'crm'])
        ->and(array_unique(array_column(array_filter($lab->engine->outbox->events(), fn ($event) => $event['document_id'] !== null), 'correlation_id')))->toBe(["document-{$document['id']}"])
        ->and($lab->engine->outbox->events('failed'))->toBe([]);
});

// Corrections

test('a rejected invoice is kept and replaced by a new one', function () use ($issuer) {
    $lab = new Lab;
    $lab->answers = [Lab::rejected()];
    $rejected = $lab->accept(Lab::invoice());
    expect($rejected['status'])->toBe('rejected')
        ->and($lab->pdo->query('SELECT error FROM jofotara_submission_attempts')->fetchColumn())->toContain('Total General Amount is Not Correct')
        ->and(refusal(fn () => $lab->submit($rejected)))->toBe('status_invalid');

    $replacement = $lab->engine->invoices->replaceRejected($issuer(), $rejected['id'], 'test:fix', Lab::invoice(['number' => 'INV-1B']), 'Wrong total');
    $lab->submit($lab->engine->invoices->issue($issuer(), $replacement['id']));

    expect($lab->engine->documents->get($rejected['id'])['status'])->toBe('correction_required')
        ->and($lab->engine->documents->get($replacement['id'])['status'])->toBe('accepted')
        ->and($lab->engine->documents->corrections($rejected['id'])[0])->toMatchArray(['kind' => 'replacement', 'number' => 'INV-1B', 'reason' => 'Wrong total']);
});

test('credit notes return quantities at the original rate and rule, and leave the invoice alone', function () use ($issuer) {
    $lab = new Lab;
    $lab->rate('USD', '0.709');
    $original = $lab->accept(Lab::invoice(['currency' => 'USD'], ['quantity' => '3', 'unit_price' => '33.33', 'discount' => '1']));
    $before = $lab->engine->snapshots->read($original['id']);

    // The world changes after the sale
    $lab->now = '2026-08-01 10:00:00';
    $lab->rate('USD', '0.800', '2026-08-01');
    $lab->approve(Lab::rule(['rate' => '10', 'effective_from' => '2026-07-01']));

    $credit = fn (string $number, string $quantity) => $lab->submit($lab->engine->creditNotes->issue($issuer(), $original['id'], "test:$number", $number, ['1' => $quantity], 'Returned'));
    $notes = [$credit('CN-1', '1'), $credit('CN-2', '1'), $credit('CN-3', '1')];
    $contents = array_map($lab->content(...), $notes);

    $sum = fn (string $group, string $key) => array_reduce($contents, fn ($total, $content) => $total->plus($content[$group][$key]), Decimal::zero());
    expect($contents[0]['exchange_rate']['jod_per_unit'])->toBe('0.709')
        ->and($contents[0]['lines'][0]['tax_rule']['version'])->toBe(1)
        // 98.99 x 1.16 = 114.8284 -> 114.83, in three parts that add up to it
        ->and((string) $sum('commercial', 'payable'))->toBe('114.83')
        ->and($lab->received[1])->toContain('name="012">381<')->toContain('<cbc:ID>INV-1</cbc:ID>')->toContain('<cbc:DocumentDescription>114.8284</cbc:DocumentDescription>')->toContain('Returned')
        ->and($this->validateAgainstUblSchema($lab->received[1])['isValid'])->toBeTrue()
        ->and($lab->engine->snapshots->read($original['id']))->toBe($before)
        ->and($lab->engine->payments->position($original['id']))->toMatchArray(['credited' => '114.83', 'due' => '0.00'])
        ->and($lab->discrepancies())->toBe([])
        ->and(refusal(fn () => $credit('CN-4', '0.001')))->toBe('credit_quantity_invalid');
});

test('credit note rules', function () use ($issuer) {
    $lab = new Lab;
    $issue = fn (int $id, array $quantities, string $key = 'k', string $reason = 'r') => $lab->engine->creditNotes->issue($issuer(), $id, $key, "N-$key", $quantities, $reason);
    $pending = $lab->issue(Lab::invoice());
    expect(refusal(fn () => $issue($pending['id'], ['1' => '1'])))->toBe('original_not_accepted');

    $accepted = $lab->accept(Lab::invoice(['number' => 'INV-2'], ['quantity' => '2']));
    expect(refusal(fn () => $issue($accepted['id'], ['1' => '2.5'])))->toBe('credit_quantity_invalid')
        ->and(refusal(fn () => $issue($accepted['id'], ['9' => '1'])))->toBe('credit_lines_invalid')
        ->and(refusal(fn () => $issue($accepted['id'], [])))->toBe('credit_lines_invalid')
        ->and(refusal(fn () => $issue($accepted['id'], ['1' => '1'], reason: ' ')))->toBe('correction_reason_missing');

    // Idempotent by origin; a rejected credit note frees its quantity
    $lab->answers = [Lab::rejected()];
    $first = $issue($accepted['id'], ['1' => '2'], 'a');
    expect($issue($accepted['id'], ['1' => '2'], 'a')['id'])->toBe($first['id'])
        ->and(refusal(fn () => $issue($accepted['id'], ['1' => '1'], 'b')))->toBe('credit_quantity_invalid');
    $lab->submit($first);
    expect($issue($accepted['id'], ['1' => '1'], 'c')['status'])->toBe('issued')
        ->and(refusal(fn () => $issue($first['id'], ['1' => '1'], 'd')))->toBe('original_not_accepted');
});

test('cancellation is off by default and never reaches a sent invoice', function () use ($issuer) {
    $lab = new Lab;
    $document = $lab->issue(Lab::invoice());
    expect(refusal(fn () => $lab->engine->invoices->cancel($issuer(), $document['id'], 'x')))->toBe('cancellation_disabled');

    $lab = new Lab(allowCancellation: true);
    $sent = $lab->accept(Lab::invoice());
    $unsent = $lab->issue(Lab::invoice(['number' => 'INV-2']));
    expect(refusal(fn () => $lab->engine->invoices->cancel($issuer(), $sent['id'], 'x')))->toBe('status_invalid')
        ->and($lab->engine->invoices->cancel($issuer(), $unsent['id'], 'x')['status'])->toBe('cancelled')
        ->and(refusal(fn () => $lab->submit($unsent)))->toBe('status_invalid');
});

test('historical invoices are imported with what is known, and nothing is made up', function () use ($issuer) {
    $lab = new Lab;
    $facts = ['number' => 'OLD-1', 'uuid' => '123e4567-e89b-12d3-a456-426614174000', 'issue_date' => '2025-03-01', 'qr_code' => 'OLDQR'];
    $document = $lab->engine->invoices->importHistorical($issuer(), 'whmcs:1', $facts);

    expect($document)->toMatchArray(['status' => 'accepted', 'information_level' => 'summary_only', 'icv' => null, 'issued_at' => null])
        ->and($lab->engine->snapshots->read($document['id'])['snapshot'])->not->toHaveKey('document')
        ->and($lab->engine->invoices->importHistorical($issuer(), 'whmcs:1', $facts)['id'])->toBe($document['id'])
        ->and(refusal(fn () => $lab->engine->creditNotes->issue($issuer(), $document['id'], 'c', 'C', ['1' => '1'], 'r')))->toBe('original_incomplete')
        ->and($lab->engine->reconciliation->report(Lab::actor(Actor::ROLE_AUDITOR)))->toBe(['checked' => 0, 'not_checkable' => [$document['id']], 'discrepancies' => []])
        ->and($lab->received)->toBe([]);
});

// One source of truth

test('two systems reporting the same sale get one document', function () use ($issuer) {
    $lab = new Lab;
    $whmcs = $lab->engine->invoices->draft($issuer(), 'whmcs:1042', Lab::invoice(), ['whmcs' => '1042']);
    $lab->submit($lab->engine->invoices->issue($issuer(), $whmcs['id']));
    $odoo = $lab->engine->invoices->draft($issuer(), 'whmcs:1042', Lab::invoice(), ['odoo' => 'account.move/77']);

    expect($odoo['id'])->toBe($whmcs['id'])
        ->and($odoo['status'])->toBe('accepted')
        ->and($lab->engine->documents->refs($whmcs['id']))->toBe(['odoo' => 'account.move/77', 'whmcs' => '1042'])
        ->and($lab->engine->documents->findByRef('odoo', 'account.move/77')['id'])->toBe($whmcs['id'])
        ->and(refusal(fn () => $lab->engine->invoices->draft($issuer(), 'whmcs:1042', Lab::invoice([], ['unit_price' => '99']))))->toBe('origin_conflict')
        ->and(refusal(fn () => $lab->engine->invoices->draft($issuer(), 'odoo:77', Lab::invoice())))->toBe('number_taken')
        ->and($lab->received)->toHaveCount(1);
});

// Schema

test('migrating again changes nothing, and issued data cannot be rolled back', function () {
    $lab = new Lab;
    $lab->engine->migrator->migrate();
    $document = $lab->issue(Lab::invoice());
    $lab->engine->migrator->migrate();

    expect($lab->engine->documents->get($document['id'])['status'])->toBe('issued')
        ->and(refusal(fn () => $lab->engine->migrator->rollback()))->toBe('rollback_refused');

    $empty = new Lab(withRules: false);
    $empty->engine->migrator->rollback();
    expect(fn () => $empty->engine->documents->get(1))->toThrow(PDOException::class);
    $empty->engine->migrator->migrate();
    expect(refusal(fn () => $empty->engine->documents->get(1)))->toBe('document_not_found');
});

test('a failure leaves no partial document behind', function () use ($issuer) {
    $lab = new Lab;
    $draft = $lab->engine->invoices->draft($issuer(), 'o', Lab::invoice());
    $events = count($lab->engine->outbox->events());
    $lab->pdo->exec('DROP TABLE jofotara_invoice_snapshots');

    expect(fn () => $lab->engine->invoices->issue($issuer(), $draft['id']))->toThrow(PDOException::class)
        ->and($lab->engine->documents->get($draft['id'])['status'])->toBe('draft')
        ->and($lab->engine->outbox->events())->toHaveCount($events)
        ->and($lab->engine->audit->verify()['valid'])->toBeTrue();
});

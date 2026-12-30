<?php

use JBadarneh\JoFotara\Compliance\ComplianceEngine;
use JBadarneh\JoFotara\Compliance\Http\Gateway;
use JBadarneh\JoFotara\Compliance\Invoice\Supplier;
use JBadarneh\JoFotara\Compliance\Submission\HttpJoFotaraClient;
use JBadarneh\JoFotara\Compliance\Support\Actor;
use JBadarneh\JoFotara\Tests\Compliance\Lab;

function gateway(Lab $lab): Closure
{
    $clients = [
        'whmcs' => [Actor::ROLE_ISSUER, Actor::ROLE_ACCOUNTANT], 'odoo' => [Actor::ROLE_ISSUER, Actor::ROLE_ACCOUNTANT],
        'auditor' => [Actor::ROLE_AUDITOR], 'author' => [Actor::ROLE_TAX_AUTHOR], 'approver' => [Actor::ROLE_TAX_APPROVER],
    ];
    $gateway = new Gateway($lab->engine, array_map(fn (array $roles) => ['token_sha256' => hash('sha256', 'secret'), 'roles' => $roles], $clients));

    return fn (string $client, string $method, string $path, array $data = [], array $query = []) => $gateway->handle($method, $path, "Bearer $client:secret", $data ? json_encode($data) : '', $query);
}

test('WHMCS invoices, Odoo finds the same document, and both see payment and QR code', function () {
    $lab = new Lab;
    $call = gateway($lab);

    [$status, $body] = $call('whmcs', 'POST', '/v1/invoices', ['origin_key' => 'whmcs:7', 'invoice' => Lab::invoice(), 'refs' => ['whmcs' => '7']]);
    $id = $body['data']['id'];
    expect($status)->toBe(200)->and($body['data']['status'])->toBe('draft');

    $call('whmcs', 'POST', "/v1/invoices/$id/issue");
    $call('whmcs', 'POST', "/v1/invoices/$id/submit");
    $lab->work();
    expect($call('whmcs', 'POST', '/v1/payments', ['payment' => ['currency' => 'JOD', 'amount' => '116', 'method' => 'card', 'reference' => 'pi_1', 'paid_on' => '2026-06-15'], 'allocations' => [$id => '116']])[0])->toBe(200);

    [, $body] = $call('odoo', 'POST', '/v1/invoices', ['origin_key' => 'whmcs:7', 'invoice' => Lab::invoice(), 'refs' => ['odoo' => '77']]);
    expect($body['data'])->toMatchArray(['id' => $id, 'status' => 'accepted', 'qr_code' => 'QR-DATA', 'refs' => ['odoo' => '77', 'whmcs' => '7']])
        ->and($body['data']['payment']['status'])->toBe('paid')
        ->and($body['data']['amounts']['payable'])->toBe('116.000')
        ->and($call('odoo', 'GET', '/v1/invoices', query: ['system' => 'whmcs', 'ref' => '7'])[1]['data']['id'])->toBe($id)
        ->and($call('odoo', 'POST', "/v1/invoices/$id/credit-notes", ['origin_key' => 'odoo:cn1', 'number' => 'CN-1', 'quantities' => ['1' => '1'], 'reason' => 'Returned'])[1]['data']['kind'])->toBe('credit_note')
        ->and($lab->received)->toHaveCount(1);
});

test('requests without a valid token are refused', function (?string $header) {
    $gateway = new Gateway((new Lab)->engine, ['whmcs' => ['token_sha256' => hash('sha256', 'secret'), 'roles' => [Actor::ROLE_ISSUER]]]);
    expect($gateway->handle('GET', '/v1/invoices/1', $header)[0])->toBe(401);
})->with([null, '', 'Bearer whmcs', 'Bearer whmcs:wrong', 'Bearer nobody:secret', 'Basic whmcs:secret', "Bearer whmcs:secret\n"]);

test('roles are enforced, and tax rules need two people', function () {
    $lab = new Lab;
    $call = gateway($lab);
    $id = $lab->issue(Lab::invoice())['id'];

    expect($call('whmcs', 'GET', "/v1/invoices/$id/snapshot")[0])->toBe(403)
        ->and($call('auditor', 'GET', "/v1/invoices/$id/snapshot")[1]['data']['payload'])->toContain('<Invoice')
        ->and($call('auditor', 'POST', "/v1/invoices/$id/submit")[0])->toBe(403)
        ->and($call('whmcs', 'GET', '/v1/reconciliation')[0])->toBe(200)
        ->and($call('whmcs', 'POST', '/v1/tax-rules', Lab::rule())[0])->toBe(403);

    $rule = $call('author', 'POST', '/v1/tax-rules', Lab::rule(['rate' => '10']))[1]['data'];
    expect($rule)->toMatchArray(['version' => 2, 'status' => 'draft'])
        ->and($call('author', 'POST', '/v1/tax-rules/T-STANDARD/2/submit-review')[0])->toBe(200)
        ->and($call('author', 'POST', '/v1/tax-rules/T-STANDARD/2/approve', ['note' => 'me'])[0])->toBe(403)
        ->and($call('approver', 'POST', '/v1/tax-rules/T-STANDARD/2/approve', ['note' => 'Checked'])[1]['data']['status'])->toBe('active')
        ->and(array_column($lab->engine->audit->entries(Lab::actor(Actor::ROLE_AUDITOR)), 'action'))->toContain('snapshot.exported', 'tax_rule.approved');
});

test('errors are structured and leak nothing', function () {
    $lab = new Lab;
    $call = gateway($lab);
    $id = $call('whmcs', 'POST', '/v1/invoices', ['origin_key' => 'o', 'invoice' => Lab::invoice(['currency' => 'USD'])])[1]['data']['id'];

    [$status, $body] = $call('whmcs', 'POST', "/v1/invoices/$id/issue");
    expect($status)->toBe(422)
        ->and($body['error']['issues'][0])->toMatchArray(['code' => 'exchange_rate_missing', 'severity' => 'blocks_issuance'])
        ->and($call('whmcs', 'GET', '/v1/invoices/999')[0])->toBe(404)
        ->and($call('whmcs', 'GET', '/v1/nothing')[0])->toBe(404)
        ->and($call('whmcs', 'GET', '/')[0])->toBe(404)
        ->and($call('whmcs', 'POST', '/v1/invoices')[1]['error']['code'])->toBe('field_missing');

    $lab->pdo->exec('DROP TABLE jofotara_document_refs');
    expect($call('whmcs', 'GET', "/v1/invoices/$id"))->toBe([500, ['error' => ['code' => 'internal_error', 'message' => 'The request could not be processed']]]);

    $seen = null;
    $gateway = new Gateway($lab->engine, ['w' => ['token_sha256' => hash('sha256', 's'), 'roles' => [Actor::ROLE_ISSUER]]], function (Throwable $e) use (&$seen) {
        $seen = $e;
    });
    $gateway->handle('GET', "/v1/invoices/$id", 'Bearer w:s');
    expect($seen)->toBeInstanceOf(PDOException::class);
});

test('JSON numbers with decimals are refused instead of being rounded', function () {
    $lab = new Lab;
    $gateway = new Gateway($lab->engine, ['w' => ['token_sha256' => hash('sha256', 's'), 'roles' => [Actor::ROLE_ISSUER]]]);
    $body = str_replace('"unit_price":"100"', '"unit_price":100.10', json_encode(['invoice' => Lab::invoice()]));

    expect(array_column($gateway->handle('POST', '/v1/preview', 'Bearer w:s', $body)[1]['data']['issues'], 'code'))->toContain('amount_invalid')
        ->and($gateway->handle('POST', '/v1/preview', 'Bearer w:s', '{bad')[0])->toBe(400);
});

test('credentials and keys stay out of dumps, the database and the audit trail', function () {
    ob_start();
    var_dump(new HttpJoFotaraClient('my-client-id', 'my-secret-key'));
    expect(ob_get_clean())->not->toContain('my-secret-key');

    $lab = new Lab;
    $lab->accept(Lab::invoice());
    foreach (['documents', 'invoice_snapshots', 'invoice_audit_events', 'outbox_events', 'submission_attempts'] as $table) {
        expect(json_encode($lab->pdo->query("SELECT * FROM jofotara_$table")->fetchAll()))->not->toContain(Lab::KEY);
    }
    // The audit trail carries no customer data
    expect(json_encode($lab->pdo->query('SELECT * FROM jofotara_invoice_audit_events')->fetchAll()))->not->toContain('Customer');
});

test('a weak integrity key is refused at start', function () {
    expect(refusal(fn () => ComplianceEngine::create(new PDO('sqlite::memory:'), new Supplier('S', '12345678', '1', true), new Lab, 'short')))->toBe('integrity_key_weak');
});

<?php

// Issues one invoice in JOD, USD and QAR and a credit note on an in-memory
// database, without contacting JoFotara, and prints the amounts. Pass a directory
// to also write the JoFotara payloads there.
//
// The tax rule and exchange rates below are placeholders for the demonstration.
// They are not a statement about the tax or the rate that applies to anything.

use JBadarneh\JoFotara\Compliance\ComplianceEngine;
use JBadarneh\JoFotara\Compliance\Invoice\Supplier;
use JBadarneh\JoFotara\Compliance\Money\ExchangeRate;
use JBadarneh\JoFotara\Compliance\Submission\JoFotaraClient;
use JBadarneh\JoFotara\Compliance\Support\Actor;
use JBadarneh\JoFotara\Response\JoFotaraResponse;

// In a clone of this repository, or installed in another project's vendor directory
$autoload = __DIR__.'/../../vendor/autoload.php';
require is_file($autoload) ? $autoload : __DIR__.'/../../../../autoload.php';

$pretend = new class implements JoFotaraClient
{
    public function send(string $xml): JoFotaraResponse
    {
        return new JoFotaraResponse(['EINV_RESULTS' => ['status' => 'PASS', 'ERRORS' => []], 'EINV_STATUS' => 'SUBMITTED', 'EINV_QR' => 'demo-qr', 'EINV_NUM' => 'demo'], 200);
    }
};

$engine = ComplianceEngine::create(
    new PDO('sqlite::memory:'),
    new Supplier('Example Company', '12345678', '9932895', taxRegistered: true),
    $pretend,
    integrityKey: 'demo-key-only-use-random-bytes-in-production',
    clock: fn () => new DateTimeImmutable('2026-06-15 10:00:00', new DateTimeZone('Asia/Amman')),
);
$engine->migrator->migrate();

$issuer = new Actor('sales', [Actor::ROLE_ISSUER]);
$accountant = new Actor('accounts', [Actor::ROLE_ACCOUNTANT]);
$author = new Actor('tax-author', [Actor::ROLE_TAX_AUTHOR]);
$approver = new Actor('tax-adviser', [Actor::ROLE_TAX_APPROVER]);

$rule = $engine->taxRules->create($author, [
    'rule_id' => 'DEMO', 'title' => 'Placeholder', 'category' => 'standard', 'rate' => '16', 'effective_from' => '2026-01-01',
    'service_categories' => ['demo'], 'customer_locations' => ['domestic'], 'legal_reference' => 'none, demonstration', 'source_url' => 'none',
]);
$engine->taxRules->submitForReview($author, $rule->id(), $rule->version);
$engine->taxRules->approve($approver, $rule->id(), $rule->version, 'Demonstration only');

$engine->exchangeRates->record($accountant, new ExchangeRate('USD', '0.709', '2026-06-15', 'placeholder'));
$engine->exchangeRates->record($accountant, new ExchangeRate('QAR', '0.194780', '2026-06-15', 'placeholder'));

$show = function (array $document) use ($engine, $argv) {
    $stored = $engine->snapshots->read($document['id']);
    $content = $stored['snapshot']['document'];
    printf("%-9s %-11s %s %10s (tax %9s) = JOD %9s (taxable %9s, tax %8s)\n", $document['number'], $document['status'], $content['currency'],
        $content['commercial']['payable'], $content['commercial']['tax'], $content['jod']['total'], $content['jod']['taxable'], $content['jod']['tax']);
    if (isset($argv[1])) {
        // UUIDs are random; blank them so that the samples stay the same
        file_put_contents("$argv[1]/{$document['number']}.xml", preg_replace('/[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}/', '00000000-0000-4000-8000-000000000000', $stored['payload'])."\n");
    }
};

foreach (['JOD', 'USD', 'QAR'] as $currency) {
    $draft = $engine->invoices->draft($issuer, "demo:$currency", [
        'number' => "INV-$currency", 'currency' => $currency, 'payment_kind' => 'receivable', 'price_mode' => 'exclusive',
        'customer' => ['name' => 'Example Customer', 'country' => 'JO', 'type' => 'business', 'jordan_tax_registered' => false],
        'lines' => [['id' => '1', 'description' => 'Example service', 'service_category' => 'demo', 'delivery_country' => 'JO', 'quantity' => '2', 'unit_price' => '50.00']],
    ]);
    $engine->invoices->issue($issuer, $draft['id']);
    $engine->invoices->requestSubmission($issuer, $draft['id']);
    $engine->outbox->run(new Actor('cron', [Actor::ROLE_WORKER]));
    $show($engine->documents->get($draft['id']));
}

$usd = $engine->documents->findByOrigin('demo:USD');
$show($engine->creditNotes->issue($issuer, $usd['id'], 'demo:credit', 'CN-USD', ['1' => '1'], 'One unit returned'));

$engine->payments->record($accountant, ['currency' => 'USD', 'amount' => '58.00', 'method' => 'transfer', 'reference' => 'demo-1', 'paid_on' => '2026-06-15'], [$usd['id'] => '58.00']);
$position = $engine->payments->position($usd['id']);
echo "\nINV-USD: {$position['status']}, outstanding {$position['outstanding']} USD, invoice still '{$engine->documents->get($usd['id'])['status']}'\n";

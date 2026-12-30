<?php

namespace JBadarneh\JoFotara\Tests\Compliance;

use DateTimeImmutable;
use DateTimeZone;
use JBadarneh\JoFotara\Compliance\ComplianceEngine;
use JBadarneh\JoFotara\Compliance\Invoice\Supplier;
use JBadarneh\JoFotara\Compliance\Money\ExchangeRate;
use JBadarneh\JoFotara\Compliance\Submission\JoFotaraClient;
use JBadarneh\JoFotara\Compliance\Support\Actor;
use JBadarneh\JoFotara\Response\JoFotaraResponse;
use PDO;
use ReflectionClass;
use RuntimeException;

/**
 * An engine on a real database, a JoFotara that answers what the test says, and
 * a clock the test controls
 */
final class Lab implements JoFotaraClient
{
    public const KEY = 'test-integrity-key-0123456789-abcdef';

    public PDO $pdo;

    public ComplianceEngine $engine;

    public string $now = '2026-06-15 10:00:00';

    /** @var list<string> Payloads JoFotara received */
    public array $received = [];

    /** @var list<JoFotaraResponse|RuntimeException> Answers to give before the default one */
    public array $answers = [];

    public function __construct(bool $taxRegistered = true, array $currencies = ['JOD', 'USD', 'QAR', 'EUR', 'SAR', 'INR', 'JPY'], bool $withRules = true, bool $allowCancellation = false)
    {
        $dsn = getenv('JOFOTARA_TEST_DSN') ?: 'sqlite::memory:';
        $this->pdo = new PDO($dsn, getenv('JOFOTARA_TEST_USER') ?: null, getenv('JOFOTARA_TEST_PASSWORD') ?: null);
        if (! str_starts_with($dsn, 'sqlite')) {
            $this->pdo->exec('DROP DATABASE IF EXISTS jofotara_test');
            $this->pdo->exec('CREATE DATABASE jofotara_test');
            $this->pdo->exec('USE jofotara_test');
        }

        $this->engine = $this->boot($taxRegistered, $currencies, $allowCancellation);
        $this->engine->migrator->migrate();
        if ($withRules) {
            $this->approveRules($taxRegistered);
        }
    }

    /** Join the database another process set up */
    public static function attach(): self
    {
        $lab = (new ReflectionClass(self::class))->newInstanceWithoutConstructor();
        $lab->pdo = new PDO(getenv('JOFOTARA_TEST_DSN').';dbname=jofotara_test', getenv('JOFOTARA_TEST_USER'), getenv('JOFOTARA_TEST_PASSWORD'));
        $lab->engine = $lab->boot();

        return $lab;
    }

    /** A second engine on the same database, as after an application restart */
    public function boot(bool $taxRegistered = true, array $currencies = ['JOD', 'USD', 'QAR'], bool $allowCancellation = false): ComplianceEngine
    {
        return ComplianceEngine::create(
            $this->pdo,
            new Supplier('DevLakes Test', '12345678', '9932895', $taxRegistered, $currencies),
            $this,
            self::KEY,
            allowCancellation: $allowCancellation,
            clock: fn () => new DateTimeImmutable($this->now, new DateTimeZone('Asia/Amman')),
        );
    }

    public function send(string $xml): JoFotaraResponse
    {
        $this->received[] = $xml;
        $answer = array_shift($this->answers) ?? self::accepted();

        return $answer instanceof RuntimeException ? throw $answer : $answer;
    }

    public static function accepted(string $status = 'SUBMITTED'): JoFotaraResponse
    {
        return new JoFotaraResponse([
            'EINV_RESULTS' => ['status' => 'PASS', 'INFO' => [], 'WARNINGS' => [], 'ERRORS' => []],
            'EINV_STATUS' => $status, 'EINV_SINGED_INVOICE' => 'c2lnbmVk', 'EINV_QR' => 'QR-DATA', 'EINV_NUM' => 'EIN000123456', 'EINV_INV_UUID' => 'uuid',
        ], 200);
    }

    public static function rejected(): JoFotaraResponse
    {
        return new JoFotaraResponse([
            'EINV_RESULTS' => ['status' => 'ERROR', 'INFO' => [], 'WARNINGS' => [], 'ERRORS' => [['EINV_CODE' => 'totalGeneralTaxesAmount', 'EINV_CATEGORY' => 'invoice', 'EINV_MESSAGE' => 'Total General Amount is Not Correct']]],
            'EINV_STATUS' => 'NOT_SUBMITTED', 'EINV_QR' => null,
        ], 400);
    }

    public static function actor(string ...$roles): Actor
    {
        return new Actor(implode('+', $roles), $roles);
    }

    /** Test rules. The categories are made up: they say nothing about real services. */
    public static function rule(array $changes = []): array
    {
        return $changes + [
            'rule_id' => 'T-STANDARD', 'title' => 'Test standard', 'category' => 'standard', 'rate' => '16', 'effective_from' => '2020-01-01',
            'service_categories' => ['taxed'], 'customer_locations' => ['domestic'], 'legal_reference' => 'test', 'source_url' => 'https://example.test',
        ];
    }

    public function approve(array $definition): void
    {
        $author = self::actor(Actor::ROLE_TAX_AUTHOR);
        $rule = $this->engine->taxRules->create($author, $definition);
        $this->engine->taxRules->submitForReview($author, $rule->id(), $rule->version);
        $this->engine->taxRules->approve(self::actor(Actor::ROLE_TAX_APPROVER), $rule->id(), $rule->version, 'Verified for the test');
    }

    private function approveRules(bool $registered): void
    {
        if (! $registered) {
            $this->approve(self::rule(['rule_id' => 'T-INCOME', 'category' => 'supplier_not_registered', 'rate' => '0', 'supplier_registered' => false, 'customer_locations' => ['domestic', 'foreign']]));

            return;
        }
        $this->approve(self::rule());
        $this->approve(self::rule(['rule_id' => 'T-REDUCED', 'rate' => '4', 'service_categories' => ['reduced']]));
        $this->approve(self::rule(['rule_id' => 'T-EXEMPT', 'category' => 'exempt', 'rate' => '0', 'service_categories' => ['exempt']]));
        $this->approve(self::rule(['rule_id' => 'T-SCOPE', 'category' => 'out_of_scope', 'rate' => '0', 'service_categories' => ['outside']]));
        $this->approve(self::rule(['rule_id' => 'T-EXPORT', 'category' => 'zero_rated', 'rate' => '0', 'manual_only' => true, 'customer_locations' => ['foreign'], 'delivery_locations' => ['foreign'], 'jofotara_transaction_type' => 'export']));
        $this->approve(self::rule(['rule_id' => 'T-FOREIGN-LOCAL', 'manual_only' => true, 'customer_locations' => ['foreign'], 'delivery_locations' => ['domestic']]));
    }

    public function rate(string $currency, string $rate, string $date = '2026-06-15', ?string $reason = null): void
    {
        $this->engine->exchangeRates->record(self::actor(Actor::ROLE_ACCOUNTANT), new ExchangeRate($currency, $rate, $date, 'test rate'), $reason);
    }

    public static function invoice(array $changes = [], array ...$lines): array
    {
        return $changes + [
            'number' => 'INV-1', 'currency' => 'JOD', 'payment_kind' => 'cash', 'price_mode' => 'exclusive',
            'customer' => ['name' => 'Customer', 'country' => 'JO', 'type' => 'business', 'jordan_tax_registered' => false],
            'lines' => array_map(fn (array $line, int $i) => $line + ['id' => (string) ($i + 1), 'description' => 'Service', 'service_category' => 'taxed', 'delivery_country' => 'JO', 'quantity' => '1', 'unit_price' => '100'], $lines ?: [[]], array_keys($lines ?: [[]])),
        ];
    }

    public static function foreignCustomer(): array
    {
        return ['name' => 'Foreign Ltd', 'country' => 'QA', 'type' => 'business', 'jordan_tax_registered' => false, 'tax_id' => 'QA-998', 'phone' => '+974 1234 5678'];
    }

    public function issue(array $invoice, bool $withoutSubmission = false): array
    {
        $issuer = self::actor(Actor::ROLE_ISSUER);
        $draft = $this->engine->invoices->draft($issuer, 'test:'.$invoice['number'], $invoice);

        return $this->engine->invoices->issue($issuer, $draft['id'], $withoutSubmission);
    }

    public function submit(array $document): array
    {
        $this->engine->invoices->requestSubmission(self::actor(Actor::ROLE_ISSUER), $document['id']);
        $this->work();

        return $this->engine->documents->get($document['id']);
    }

    /** Issue, submit and have it accepted */
    public function accept(array $invoice): array
    {
        return $this->submit($this->issue($invoice));
    }

    public function work(): array
    {
        return $this->engine->outbox->run(self::actor(Actor::ROLE_WORKER), 500);
    }

    /** Document content as stored in the snapshot */
    public function content(array $document): array
    {
        return $this->engine->snapshots->read($document['id'])['snapshot']['document'];
    }

    public function pay(string $amount, array $allocations, string $reference, string $currency = 'JOD', string $date = '2026-06-15'): int
    {
        return $this->engine->payments->record(self::actor(Actor::ROLE_ACCOUNTANT), ['currency' => $currency, 'amount' => $amount, 'method' => 'transfer', 'reference' => $reference, 'paid_on' => $date], $allocations);
    }

    public function discrepancies(): array
    {
        return $this->engine->reconciliation->report(self::actor(Actor::ROLE_AUDITOR))['discrepancies'];
    }
}

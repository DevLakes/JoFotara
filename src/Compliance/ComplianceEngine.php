<?php

namespace JBadarneh\JoFotara\Compliance;

use Closure;
use JBadarneh\JoFotara\Compliance\Invoice\CreditNoteManager;
use JBadarneh\JoFotara\Compliance\Invoice\CustomerManager;
use JBadarneh\JoFotara\Compliance\Invoice\InvoiceCalculator;
use JBadarneh\JoFotara\Compliance\Invoice\InvoiceManager;
use JBadarneh\JoFotara\Compliance\Invoice\InvoiceRepository;
use JBadarneh\JoFotara\Compliance\Invoice\InvoiceSnapshotManager;
use JBadarneh\JoFotara\Compliance\Invoice\InvoiceValidator;
use JBadarneh\JoFotara\Compliance\Invoice\Supplier;
use JBadarneh\JoFotara\Compliance\Money\CurrencyManager;
use JBadarneh\JoFotara\Compliance\Money\ExchangeRateProvider;
use JBadarneh\JoFotara\Compliance\Money\ExchangeRateRepository;
use JBadarneh\JoFotara\Compliance\Payment\PaymentManager;
use JBadarneh\JoFotara\Compliance\Payment\ReconciliationService;
use JBadarneh\JoFotara\Compliance\Storage\AuditLogger;
use JBadarneh\JoFotara\Compliance\Storage\Database;
use JBadarneh\JoFotara\Compliance\Storage\Migrator;
use JBadarneh\JoFotara\Compliance\Storage\Outbox;
use JBadarneh\JoFotara\Compliance\Submission\JoFotaraClient;
use JBadarneh\JoFotara\Compliance\Submission\JoFotaraPayloadMapper;
use JBadarneh\JoFotara\Compliance\Submission\SubmissionProcessor;
use JBadarneh\JoFotara\Compliance\Tax\JordanTaxEngine;
use JBadarneh\JoFotara\Compliance\Tax\TaxRuleVersionManager;
use PDO;
use SensitiveParameter;

/**
 * Wires the compliance modules together. The only place where a company
 * calculates Jordanian tax and submits documents to JoFotara.
 *
 * One tax jurisdiction (Jordan) and one e-invoicing system (JoFotara). Customers
 * can be anywhere and invoices in any configured currency, but no foreign tax is
 * calculated.
 */
final class ComplianceEngine
{
    private function __construct(
        public readonly Migrator $migrator,
        public readonly CurrencyManager $currencies,
        public readonly ExchangeRateRepository $exchangeRates,
        public readonly TaxRuleVersionManager $taxRules,
        public readonly InvoiceManager $invoices,
        public readonly CreditNoteManager $creditNotes,
        public readonly InvoiceRepository $documents,
        public readonly InvoiceSnapshotManager $snapshots,
        public readonly PaymentManager $payments,
        public readonly ReconciliationService $reconciliation,
        public readonly AuditLogger $audit,
        public readonly Outbox $outbox,
    ) {}

    /**
     * @param  string  $integrityKey  At least 32 random characters, kept outside the database. Losing it makes existing snapshots unverifiable.
     * @param  ExchangeRateProvider|null  $rates  Defaults to the rates recorded in exchangeRates
     * @param  bool  $allowCancellation  Allow withdrawing an issued document that was never sent. Confirm with ISTD first.
     * @param  Closure|null  $clock  Returns the current DateTimeImmutable; for tests
     */
    public static function create(
        PDO $pdo,
        Supplier $supplier,
        JoFotaraClient $client,
        #[SensitiveParameter] string $integrityKey,
        ?ExchangeRateProvider $rates = null,
        ?CurrencyManager $currencies = null,
        bool $allowCancellation = false,
        ?Closure $clock = null,
    ): self {
        $db = new Database($pdo, $clock);
        $audit = new AuditLogger($db, $integrityKey);
        $audit->sign(''); // Fail now rather than at the first invoice if the key is weak
        $outbox = new Outbox($db);

        $currencies ??= new CurrencyManager;
        $exchangeRates = new ExchangeRateRepository($db, $currencies, $audit);
        $rates ??= $exchangeRates;
        $taxRules = new TaxRuleVersionManager($db, $audit, $outbox);

        $calculator = new InvoiceCalculator($currencies);
        $mapper = new JoFotaraPayloadMapper;
        $documents = new InvoiceRepository($db);
        $snapshots = new InvoiceSnapshotManager($db, $audit);
        $validator = new InvoiceValidator($supplier, new CustomerManager, $currencies, $rates, new JordanTaxEngine($taxRules), $calculator, $mapper);
        $invoices = new InvoiceManager($db, $documents, $validator, $calculator, $snapshots, $mapper, $audit, $outbox, $allowCancellation);
        $payments = new PaymentManager($db, $documents, $snapshots, $currencies, $rates, $audit, $outbox);

        $processor = new SubmissionProcessor($db, $documents, $snapshots, $client, $audit, $outbox);
        $outbox->subscribe('InvoiceSubmissionRequested', 'jofotara-submission', $processor->handle(...));

        return new self(
            new Migrator($db),
            $currencies,
            $exchangeRates,
            $taxRules,
            $invoices,
            new CreditNoteManager($db, $documents, $snapshots, $calculator, $currencies, $invoices),
            $documents,
            $snapshots,
            $payments,
            new ReconciliationService($db, $documents, $snapshots, $invoices, $mapper, $payments),
            $audit,
            $outbox,
        );
    }
}

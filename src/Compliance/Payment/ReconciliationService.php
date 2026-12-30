<?php

namespace JBadarneh\JoFotara\Compliance\Payment;

use JBadarneh\JoFotara\Compliance\Invoice\InvoiceManager;
use JBadarneh\JoFotara\Compliance\Invoice\InvoiceRepository;
use JBadarneh\JoFotara\Compliance\Invoice\InvoiceSnapshotManager;
use JBadarneh\JoFotara\Compliance\Storage\Database;
use JBadarneh\JoFotara\Compliance\Submission\JoFotaraPayloadMapper;
use JBadarneh\JoFotara\Compliance\Support\Actor;
use JBadarneh\JoFotara\Compliance\Support\ComplianceException;
use JBadarneh\JoFotara\Compliance\Support\Decimal;

/**
 * Recomputes issued documents and payments and reports what does not match.
 * It never corrects anything.
 */
final class ReconciliationService
{
    public function __construct(
        private readonly Database $db,
        private readonly InvoiceRepository $documents,
        private readonly InvoiceSnapshotManager $snapshots,
        private readonly InvoiceManager $invoices,
        private readonly JoFotaraPayloadMapper $mapper,
        private readonly PaymentManager $payments,
    ) {}

    /**
     * @return array{checked: int, not_checkable: list<int>, discrepancies: list<array{document_id: int|null, check: string, expected: string, actual: string|null}>}
     */
    public function report(Actor $actor): array
    {
        $actor->authorize('reconciliation.read');
        $report = ['checked' => 0, 'not_checkable' => [], 'discrepancies' => $this->paymentDiscrepancies()];

        foreach ($this->db->all("SELECT id, information_level FROM jofotara_documents WHERE status <> 'draft' ORDER BY id") as $row) {
            if ($row['information_level'] !== 'full') {
                $report['not_checkable'][] = (int) $row['id'];

                continue;
            }
            $report['checked']++;
            foreach ($this->check((int) $row['id']) as $discrepancy) {
                $report['discrepancies'][] = ['document_id' => (int) $row['id']] + $discrepancy;
            }
        }

        return $report;
    }

    /**
     * @return list<array{check: string, expected: string, actual: string|null}>
     */
    public function check(int $documentId): array
    {
        try {
            $stored = $this->snapshots->read($documentId);
        } catch (ComplianceException $e) {
            return [['check' => 'snapshot.integrity', 'expected' => 'valid', 'actual' => $e->errorCode]];
        }

        $content = $stored['snapshot']['document'];
        $found = [];
        $compare = function (string $check, string $expected, ?string $actual) use (&$found) {
            if ($actual === null || ! Decimal::of($expected)->equals($actual)) {
                $found[] = ['check' => $check, 'expected' => $expected, 'actual' => $actual];
            }
        };

        // Lines, totals, tax and JOD equivalents, from the stored inputs, rule and rate
        $recalculated = $this->invoices->recalculate($content);
        foreach ($recalculated['lines'] as $index => $line) {
            $compare("lines.$index.tax_rate", $line['tax_rule']['definition']['rate'], $content['lines'][$index]['tax_rate']);
            foreach (['gross', 'taxable', 'tax', 'total'] as $field) {
                $compare("lines.$index.$field", $line[$field], $content['lines'][$index][$field] ?? null);
            }
        }
        foreach (['totals', 'commercial', 'jod'] as $group) {
            foreach ($recalculated[$group] as $field => $value) {
                $compare("$group.$field", $value, $content[$group][$field] ?? null);
            }
        }
        $compare('commercial.sum', $content['commercial']['payable'], (string) Decimal::of($content['commercial']['subtotal'])->plus($content['commercial']['tax']));

        if ($stored['payload'] !== null) {
            $found = [...$found, ...$this->mapper->compare($stored['payload'], $content)];
        }

        if ($content['kind'] === 'invoice') {
            $position = $this->payments->position($documentId);
            if (Decimal::of($position['credited'])->isGreaterThan($position['payable'])) {
                $found[] = ['check' => 'credit_notes.total', 'expected' => 'at most '.$position['payable'], 'actual' => $position['credited']];
            }
            if (Decimal::of($position['net_paid'])->isNegative()) {
                $found[] = ['check' => 'refunds.total', 'expected' => 'at most the amount received', 'actual' => $position['net_paid']];
            }
        }

        return $found;
    }

    private function paymentDiscrepancies(): array
    {
        $found = [];
        foreach ($this->db->all("SELECT * FROM jofotara_payment_transactions WHERE kind = 'payment' ORDER BY id") as $payment) {
            $returned = Decimal::sum(array_map(
                fn (array $row) => Decimal::of($row['amount']),
                $this->db->all('SELECT amount FROM jofotara_payment_transactions WHERE parent_id = ?', [$payment['id']])
            ));
            $allocated = Decimal::sum(array_map(
                fn (array $row) => Decimal::of($row['payment_amount']),
                $this->db->all('SELECT a.payment_amount FROM jofotara_payment_allocations a JOIN jofotara_payment_transactions t ON t.id = a.payment_id WHERE t.id = ? OR t.parent_id = ?', [$payment['id'], $payment['id']])
            ));
            $limit = Decimal::of($payment['amount'])->minus($returned);
            if ($allocated->isNegative() || $allocated->isGreaterThan($limit)) {
                $found[] = ['document_id' => null, 'check' => "payments.{$payment['id']}.allocations", 'expected' => "between 0 and $limit", 'actual' => (string) $allocated];
            }
        }

        return $found;
    }
}

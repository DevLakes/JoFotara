<?php

namespace JBadarneh\JoFotara\Compliance\Invoice;

use JBadarneh\JoFotara\Compliance\Money\CurrencyManager;
use JBadarneh\JoFotara\Compliance\Storage\Database;
use JBadarneh\JoFotara\Compliance\Support\Actor;
use JBadarneh\JoFotara\Compliance\Support\ComplianceException;
use JBadarneh\JoFotara\Compliance\Support\Decimal;

/**
 * Credit notes (JoFotara return invoices)
 *
 * Per the guide v1.5: a return works on quantities only, cannot exceed what was
 * sold, may be repeated until everything is returned, and repeats the invoice
 * type, currency, buyer, line IDs and prices of the original. The discount of a
 * partial return is proportional to the quantity.
 *
 * The original tax rule and exchange rate are kept, so a full return cancels
 * exactly what was charged. The guide defines no debit note.
 */
final class CreditNoteManager
{
    public function __construct(
        private readonly Database $db,
        private readonly InvoiceRepository $documents,
        private readonly InvoiceSnapshotManager $snapshots,
        private readonly InvoiceCalculator $calculator,
        private readonly CurrencyManager $currencies,
        private readonly InvoiceManager $invoices,
    ) {}

    /**
     * Issue a credit note for an accepted invoice
     *
     * @param  array<string, string|int>  $quantities  Quantity to return by line ID
     * @return array<string, mixed>
     */
    public function issue(Actor $actor, int $originalId, string $originKey, string $number, array $quantities, string $reason): array
    {
        $actor->authorize('document.correct');

        return $this->db->transaction(function () use ($actor, $originalId, $originKey, $number, $quantities, $reason) {
            // Locks out a concurrent credit note for the same invoice
            $original = $this->documents->get($originalId, lock: true);
            $draft = [
                'number' => $number,
                'original_id' => $originalId,
                'quantities' => array_map(fn ($quantity) => is_string($quantity) || is_int($quantity)
                    ? (string) $quantity
                    : throw new ComplianceException('amount_invalid', 'Quantities must be decimal strings'), $quantities),
                'reason' => $reason,
            ];
            [$document, $created] = $this->documents->create('credit_note', $originKey, $draft, $actor->id);
            if (! $created) {
                return $document;
            }

            if ($original['kind'] !== 'invoice' || $original['status'] !== 'accepted') {
                throw new ComplianceException('original_not_accepted', 'Only an invoice accepted by JoFotara can be credited');
            }
            if ($original['information_level'] !== 'full') {
                throw new ComplianceException('original_incomplete', 'This invoice was imported without its details; credit it manually');
            }

            $content = $this->content($originalId, $number, $quantities, $reason);
            $this->invoices->addCorrection($actor, $document['id'], $originalId, 'credit_note', $reason);

            return $this->invoices->freeze($actor, $document, $content, true, []);
        });
    }

    private function content(int $originalId, string $number, array $quantities, string $reason): array
    {
        $original = $this->snapshots->read($originalId)['snapshot']['document'];
        $previous = array_map(fn (int $id) => $this->snapshots->read($id)['snapshot']['document'], $this->documents->effectiveCreditNotes($originalId));

        if ($quantities === [] || array_diff(array_map('strval', array_keys($quantities)), array_column($original['lines'], 'id'))) {
            throw new ComplianceException('credit_lines_invalid', 'A credit note needs lines of the original invoice');
        }

        $lines = [];
        $complete = true;
        foreach ($original['lines'] as $line) {
            $returned = Decimal::sum(array_map(
                fn (array $credited) => $credited['id'] === $line['id'] ? Decimal::of($credited['quantity']) : Decimal::zero(),
                array_merge(...array_column($previous, 'lines'))
            ));
            $remaining = Decimal::of($line['quantity'])->minus($returned);

            if (! isset($quantities[$line['id']])) {
                $complete = $complete && $remaining->isZero();

                continue;
            }

            $quantity = Decimal::of($quantities[$line['id']]);
            if (! $quantity->isPositive() || $quantity->isGreaterThan($remaining)) {
                throw new ComplianceException('credit_quantity_invalid', "Line {$line['id']}: the quantity to return must be positive and at most $remaining");
            }
            $complete = $complete && $quantity->equals($remaining);

            $lines[] = [
                'quantity' => (string) $quantity,
                'unit_price' => $line['net_unit_price'],
                'discount' => Decimal::of($line['net_discount'])->times($quantity)->dividedBy($line['quantity'], CurrencyManager::CALCULATION_SCALE)->toFixed(CurrencyManager::CALCULATION_SCALE),
            ] + $line;
        }

        $jodPerUnit = Decimal::of($original['exchange_rate']['jod_per_unit']);
        $amounts = $this->calculator->calculate($lines, $original['currency'], $jodPerUnit, false);
        $tax = Decimal::of($amounts['totals']['tax']);

        // Partial returns round separately; the last one takes what is left, so
        // that together they equal the original
        $credited = Decimal::sum(array_map(fn (array $note) => Decimal::of($note['commercial']['payable']), $previous));
        $left = Decimal::of($original['commercial']['payable'])->minus($credited);
        $payable = $this->currencies->round(Decimal::of($amounts['totals']['total']), $original['currency']);
        if ($complete || $payable->isGreaterThan($left)) {
            $payable = $left;
        }
        $amounts['commercial'] = $this->calculator->commercial($tax, Decimal::of($amounts['totals']['total']), $payable, $original['currency']);
        $amounts['jod'] = $this->calculator->jod(Decimal::of($amounts['totals']['taxable']), $tax, $payable, $jodPerUnit);

        return [
            'number' => $number,
            'kind' => 'credit_note',
            'reason' => $reason,
            'issue_date' => $this->db->today(),
            'original' => [
                'document_id' => $originalId,
                'number' => $original['number'],
                'uuid' => $original['uuid'],
                'total' => $original['totals']['total'],
            ],
        ] + $amounts + array_diff_key($original, array_flip(['uuid', 'icv']));
    }
}

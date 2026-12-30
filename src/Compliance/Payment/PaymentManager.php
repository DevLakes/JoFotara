<?php

namespace JBadarneh\JoFotara\Compliance\Payment;

use JBadarneh\JoFotara\Compliance\Invoice\InvoiceRepository;
use JBadarneh\JoFotara\Compliance\Invoice\InvoiceSnapshotManager;
use JBadarneh\JoFotara\Compliance\Money\CurrencyManager;
use JBadarneh\JoFotara\Compliance\Money\ExchangeRateProvider;
use JBadarneh\JoFotara\Compliance\Storage\AuditLogger;
use JBadarneh\JoFotara\Compliance\Storage\Database;
use JBadarneh\JoFotara\Compliance\Storage\Outbox;
use JBadarneh\JoFotara\Compliance\Support\Actor;
use JBadarneh\JoFotara\Compliance\Support\ComplianceException;
use JBadarneh\JoFotara\Compliance\Support\Dates;
use JBadarneh\JoFotara\Compliance\Support\Decimal;

/**
 * Payments, reversals, refunds and their allocation to invoices
 *
 * Reads documents but never writes them, and has no access to issuing or
 * submission: a payment cannot change or resend an invoice. The payment status is
 * always derived from the transactions, never stored.
 */
final class PaymentManager
{
    public function __construct(
        private readonly Database $db,
        private readonly InvoiceRepository $documents,
        private readonly InvoiceSnapshotManager $snapshots,
        private readonly CurrencyManager $currencies,
        private readonly ExchangeRateProvider $rates,
        private readonly AuditLogger $audit,
        private readonly Outbox $outbox,
    ) {}

    /**
     * Record money received. The reference makes it idempotent.
     *
     * @param  array{currency: string, amount: string, method: string, reference: string, paid_on: string, note?: string}  $payment
     * @param  array<int, string|array{payment_amount: string, invoice_amount: string}>  $allocations  Amount in the payment currency by document ID;
     *                                                                                                 give both amounts to state the conversion yourself
     */
    public function record(Actor $actor, array $payment, array $allocations = []): int
    {
        $actor->authorize('payment.record');

        return $this->db->transaction(function () use ($actor, $payment, $allocations) {
            [$id, $created] = $this->store($actor, 'payment', null, $payment);
            if ($created) {
                $this->announce('PaymentReceived', $actor, $id);
                foreach ($allocations as $documentId => $amount) {
                    $this->allocate($actor, $id, $documentId, $amount);
                }
            }

            return $id;
        });
    }

    /**
     * Assign part of a payment to an invoice
     *
     * @param  string|array{payment_amount: string, invoice_amount: string}  $amount
     */
    public function allocate(Actor $actor, int $paymentId, int $documentId, string|array $amount): void
    {
        $actor->authorize('payment.record');

        $this->db->transaction(function () use ($actor, $paymentId, $documentId, $amount) {
            $payment = $this->transaction($paymentId, 'payment', lock: true);
            $document = $this->documents->get($documentId);
            if ($document['kind'] !== 'invoice' || in_array($document['status'], ['draft', 'cancelled'], true)) {
                throw new ComplianceException('payment_document_invalid', 'Payments can only be allocated to issued invoices');
            }

            $invoice = $this->invoice($documentId);
            $paid = $this->amount(is_array($amount) ? $amount['payment_amount'] : $amount, $payment['currency']);
            $settled = match (true) {
                is_array($amount) => $this->amount($amount['invoice_amount'], $invoice['currency']),
                $payment['currency'] === $invoice['currency'] => $paid,
                default => $paid->times($payment['jod_rate'])->dividedBy($invoice['exchange_rate']['jod_per_unit'], $this->currencies->decimals($invoice['currency'])),
            };
            if ($payment['currency'] === $invoice['currency'] && ! $paid->equals($settled)) {
                throw new ComplianceException('allocation_invalid', 'In the same currency both allocation amounts must be equal');
            }
            if ($paid->isGreaterThan($this->unallocated($payment))) {
                throw new ComplianceException('allocation_too_large', 'The allocation is larger than the unallocated part of the payment');
            }

            $this->storeAllocation($paymentId, $documentId, $paid, $settled, Decimal::of($payment['jod_rate']));
            $this->announce('PaymentAllocated', $actor, $paymentId, $documentId);
        });
    }

    /**
     * Undo a payment entirely, e.g. a bounced cheque or a chargeback
     */
    public function reverse(Actor $actor, int $paymentId, string $reference, string $date, string $reason): int
    {
        $actor->authorize('payment.record');

        return $this->db->transaction(function () use ($actor, $paymentId, $reference, $date, $reason) {
            $payment = $this->transaction($paymentId, 'payment', lock: true);
            [$id, $created] = $this->store($actor, 'reversal', $payment, ['currency' => $payment['currency'], 'amount' => $payment['amount'], 'method' => $payment['method'], 'reference' => $reference, 'paid_on' => $date, 'note' => $reason]);
            if (! $created) {
                return $id;
            }
            if (count($this->children($paymentId)) > 1) {
                throw new ComplianceException('payment_not_reversible', 'The payment was already reversed or refunded');
            }

            foreach ($this->db->all('SELECT * FROM jofotara_payment_allocations WHERE payment_id = ?', [$paymentId]) as $allocation) {
                // At the original rate: a reversed payment leaves no exchange difference
                $this->storeAllocation($id, (int) $allocation['document_id'], Decimal::of($allocation['payment_amount'])->negated(), Decimal::of($allocation['invoice_amount'])->negated(), Decimal::of($payment['jod_rate']));
            }
            $this->announce('PaymentReversed', $actor, $id);

            return $id;
        });
    }

    /**
     * Return money from a payment. With a document the refund reduces what was
     * paid on that invoice, otherwise it comes from the unallocated part.
     *
     * A refund is not a credit note: it does not reduce the invoice.
     */
    public function refund(Actor $actor, int $paymentId, string $amount, string $reference, string $date, string $reason, ?int $documentId = null): int
    {
        $actor->authorize('payment.record');

        return $this->db->transaction(function () use ($actor, $paymentId, $amount, $reference, $date, $reason, $documentId) {
            $payment = $this->transaction($paymentId, 'payment', lock: true);
            $refund = $this->amount($amount, $payment['currency']);
            $available = $documentId === null ? $this->unallocated($payment) : $this->allocated($paymentId, $documentId)['payment'];
            $settled = $documentId === null ? null : $this->allocated($paymentId, $documentId)['invoice'];

            [$id, $created] = $this->store($actor, 'refund', $payment, ['currency' => $payment['currency'], 'amount' => $amount, 'method' => $payment['method'], 'reference' => $reference, 'paid_on' => $date, 'note' => $reason]);
            if (! $created) {
                return $id;
            }
            if ($refund->isGreaterThan($available)) {
                throw new ComplianceException('refund_too_large', "At most $available {$payment['currency']} can be refunded here");
            }

            if ($documentId !== null) {
                $invoice = $this->invoice($documentId);
                $returned = $refund->equals($available)
                    ? $settled
                    : $refund->times($settled)->dividedBy($available, $this->currencies->decimals($invoice['currency']));
                $this->storeAllocation($id, $documentId, $refund->negated(), $returned->negated(), Decimal::of($this->transaction($id, 'refund')['jod_rate']));
            }
            $this->announce('PaymentRefunded', $actor, $id, $documentId);

            return $id;
        });
    }

    /**
     * Payment position of an invoice, in the invoice currency
     *
     * @return array{status: string, currency: string, payable: string, credited: string, due: string, received: string, returned: string, net_paid: string, outstanding: string, fx_gain_loss_jod: string}
     */
    public function position(int $documentId): array
    {
        $invoice = $this->invoice($documentId);
        $decimals = $this->currencies->decimals($invoice['currency']);
        $credited = Decimal::sum(array_map(
            fn (int $id) => Decimal::of($this->snapshots->read($id)['snapshot']['document']['commercial']['payable']),
            $this->documents->effectiveCreditNotes($documentId)
        ));

        $received = $reversed = $refunded = $exchange = Decimal::zero();
        foreach ($this->db->all('SELECT a.*, t.kind FROM jofotara_payment_allocations a JOIN jofotara_payment_transactions t ON t.id = a.payment_id WHERE a.document_id = ?', [$documentId]) as $row) {
            $amount = Decimal::of($row['invoice_amount']);
            match ($row['kind']) {
                'payment' => $received = $received->plus($amount),
                'reversal' => $reversed = $reversed->minus($amount),
                'refund' => $refunded = $refunded->minus($amount),
            };
            $exchange = $exchange->plus($row['fx_gain_loss_jod']);
        }

        $due = Decimal::of($invoice['commercial']['payable'])->minus($credited);
        $net = $received->minus($reversed)->minus($refunded);

        return [
            'status' => match (true) {
                $net->isGreaterThan($due) => 'overpaid',
                $refunded->isPositive() => $net->isPositive() ? 'partially_refunded' : 'refunded',
                $net->equals($due) => 'paid',
                $net->isPositive() => 'partially_paid',
                default => 'unpaid',
            },
            'currency' => $invoice['currency'],
            'payable' => $invoice['commercial']['payable'],
            'credited' => $credited->toFixed($decimals),
            'due' => $due->toFixed($decimals),
            'received' => $received->toFixed($decimals),
            'returned' => $reversed->plus($refunded)->toFixed($decimals),
            'net_paid' => $net->toFixed($decimals),
            // Negative when the customer has a credit
            'outstanding' => $due->minus($net)->toFixed($decimals),
            'fx_gain_loss_jod' => $exchange->toFixed(3),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function transaction(int $id, ?string $kind = null, bool $lock = false): array
    {
        $row = $this->db->one('SELECT * FROM jofotara_payment_transactions WHERE id = ?'.($lock ? $this->db->forUpdate() : ''), [$id]);
        if (! $row || ($kind !== null && $row['kind'] !== $kind)) {
            throw new ComplianceException('payment_not_found', 'There is no '.($kind ?? 'transaction')." with ID $id");
        }

        return $row;
    }

    /**
     * @return array{int, bool}
     */
    private function store(Actor $actor, string $kind, ?array $parent, array $data): array
    {
        $currency = (string) ($data['currency'] ?? '');
        $amount = $this->amount($data['amount'] ?? '', $currency);
        foreach (['method', 'reference'] as $field) {
            if (trim((string) ($data[$field] ?? '')) === '') {
                throw new ComplianceException('payment_invalid', "A payment needs a $field");
            }
        }
        $date = $data['paid_on'] ?? null;
        if (! Dates::isValid($date) || $date > $this->db->today()) {
            throw new ComplianceException('payment_invalid', 'The payment date must be a valid date, not in the future');
        }

        if ($existing = $this->db->one('SELECT * FROM jofotara_payment_transactions WHERE reference = ?', [$data['reference']])) {
            if ($existing['kind'] !== $kind || $existing['currency'] !== $currency || ! $amount->equals($existing['amount']) || $existing['paid_on'] !== $date
                || ($parent && (int) $existing['parent_id'] !== (int) $parent['id'])) {
                throw new ComplianceException('payment_reference_taken', "Reference '{$data['reference']}' belongs to a different transaction");
            }

            return [(int) $existing['id'], false];
        }

        $rate = match (true) {
            $currency === CurrencyManager::REPORTING => '1',
            $kind === 'reversal' => $parent['jod_rate'],
            default => (string) ($this->rates->rateOn($currency, $date)
                ?? throw new ComplianceException('exchange_rate_missing', "There is no $currency exchange rate for $date"))->jodPerUnit,
        };

        return [$this->db->insert('jofotara_payment_transactions', [
            'kind' => $kind,
            'parent_id' => $parent['id'] ?? null,
            'currency' => $currency,
            'amount' => (string) $amount,
            'jod_rate' => $rate,
            'method' => $data['method'],
            'reference' => $data['reference'],
            'paid_on' => $date,
            'note' => $data['note'] ?? null,
            'created_by' => $actor->id,
            'created_at' => $this->db->timestamp(),
        ]), true];
    }

    /**
     * Realized exchange difference: JOD received minus the JOD value the invoice
     * was booked at. Positive is a gain.
     */
    private function storeAllocation(int $transactionId, int $documentId, Decimal $paid, Decimal $settled, Decimal $paymentRate): void
    {
        $invoice = $this->invoice($documentId);
        $exchange = $paid->times($paymentRate)->minus($settled->times($invoice['exchange_rate']['jod_per_unit']));

        $this->db->insert('jofotara_payment_allocations', [
            'payment_id' => $transactionId,
            'document_id' => $documentId,
            'payment_amount' => (string) $paid,
            'invoice_amount' => (string) $settled,
            'fx_gain_loss_jod' => $exchange->toFixed(3),
            'created_at' => $this->db->timestamp(),
        ]);
    }

    /**
     * What is still allocated from a payment to a document, after refunds
     *
     * @return array{payment: Decimal, invoice: Decimal}
     */
    private function allocated(int $paymentId, ?int $documentId = null): array
    {
        $rows = $this->db->all('SELECT a.* FROM jofotara_payment_allocations a JOIN jofotara_payment_transactions t ON t.id = a.payment_id
            WHERE (t.id = ? OR t.parent_id = ?)'.($documentId === null ? '' : ' AND a.document_id = ?'), array_filter([$paymentId, $paymentId, $documentId], fn ($value) => $value !== null));

        return [
            'payment' => Decimal::sum(array_map(fn (array $row) => Decimal::of($row['payment_amount']), $rows)),
            'invoice' => Decimal::sum(array_map(fn (array $row) => Decimal::of($row['invoice_amount']), $rows)),
        ];
    }

    private function unallocated(array $payment): Decimal
    {
        $returned = Decimal::sum(array_map(fn (array $child) => Decimal::of($child['amount']), $this->children((int) $payment['id'])));

        return Decimal::of($payment['amount'])->minus($returned)->minus($this->allocated((int) $payment['id'])['payment']);
    }

    private function children(int $paymentId): array
    {
        return $this->db->all('SELECT * FROM jofotara_payment_transactions WHERE parent_id = ?', [$paymentId]);
    }

    private function amount(mixed $value, string $currency): Decimal
    {
        $decimals = $this->currencies->decimals($currency);
        if (! is_string($value) || ! preg_match('/^\d+(\.\d+)?$/D', $value) || ! Decimal::of($value)->isPositive() || Decimal::of($value)->significantScale() > $decimals) {
            throw new ComplianceException('amount_invalid', "Amounts in $currency must be positive decimal strings with at most $decimals decimals");
        }

        return Decimal::of($value);
    }

    private function invoice(int $documentId): array
    {
        return $this->snapshots->read($documentId)['snapshot']['document']
            ?? throw new ComplianceException('original_incomplete', 'This invoice was imported without its details');
    }

    private function announce(string $event, Actor $actor, int $transactionId, ?int $documentId = null): void
    {
        $action = strtolower(preg_replace('/(?<!^)([A-Z])/', '.$1', $event));
        $this->audit->record($action, $actor, ['transaction_id' => $transactionId], $documentId);
        $this->outbox->add($event, ['transaction_id' => $transactionId], $documentId, "payment-$transactionId");
    }
}

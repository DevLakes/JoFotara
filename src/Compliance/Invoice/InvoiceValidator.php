<?php

namespace JBadarneh\JoFotara\Compliance\Invoice;

use InvalidArgumentException;
use JBadarneh\JoFotara\Compliance\Money\CurrencyManager;
use JBadarneh\JoFotara\Compliance\Money\ExchangeRate;
use JBadarneh\JoFotara\Compliance\Money\ExchangeRateProvider;
use JBadarneh\JoFotara\Compliance\Submission\JoFotaraPayloadMapper;
use JBadarneh\JoFotara\Compliance\Support\ComplianceException;
use JBadarneh\JoFotara\Compliance\Support\Dates;
use JBadarneh\JoFotara\Compliance\Support\Decimal;
use JBadarneh\JoFotara\Compliance\Support\Issue;
use JBadarneh\JoFotara\Compliance\Tax\JordanTaxEngine;
use JBadarneh\JoFotara\Compliance\Tax\TaxRule;

/**
 * Evaluates a draft: validates it, classifies and calculates it, and checks that
 * JoFotara would take it. Used unchanged for previews and for issuing.
 */
final class InvoiceValidator
{
    public function __construct(
        private readonly Supplier $supplier,
        private readonly CustomerManager $customers,
        private readonly CurrencyManager $currencies,
        private readonly ExchangeRateProvider $rates,
        private readonly JordanTaxEngine $tax,
        private readonly InvoiceCalculator $calculator,
        private readonly JoFotaraPayloadMapper $mapper,
    ) {}

    /**
     * @param  array<string, mixed>  $draft
     * @return array{issues: list<Issue>, content: array<string, mixed>|null} content is null when the document cannot be issued
     */
    public function evaluate(array $draft, string $today): array
    {
        $issues = [];
        $block = function (string $code, string $message, ?string $path = null) use (&$issues) {
            $issues[] = new Issue($code, Issue::BLOCKS_ISSUANCE, $message, $path);
        };

        if (! is_string($draft['number'] ?? null) || trim($draft['number']) === '') {
            $block('number_missing', 'The invoice number is required', 'number');
        }
        if (! in_array($draft['payment_kind'] ?? null, ['cash', 'receivable'], true)) {
            $block('payment_kind_invalid', "payment_kind must be 'cash' or 'receivable'", 'payment_kind');
        }
        if (! in_array($draft['price_mode'] ?? null, ['exclusive', 'inclusive'], true)) {
            $block('price_mode_invalid', "price_mode must be 'exclusive' or 'inclusive' of tax", 'price_mode');
        }

        $currency = $draft['currency'] ?? null;
        if (! is_string($currency) || ! $this->currencies->isKnown($currency) || ! in_array($currency, $this->supplier->invoiceCurrencies, true)) {
            $block('currency_unsupported', 'The currency is not among the currencies this company invoices in: '.implode(', ', $this->supplier->invoiceCurrencies), 'currency');
            $currency = null;
        } elseif (! $this->currencies->isAcceptedByJoFotara($currency)) {
            $issues[] = new Issue('jofotara_currency_unsupported', Issue::BLOCKS_SUBMISSION, "JoFotara does not accept invoices in $currency", 'currency');
        }

        [$issueDate, $taxDate] = $this->dates($draft, $today, $issues);
        $customer = $this->customers->normalize($draft['customer'] ?? null, $issues);
        $lines = $this->lines($draft['lines'] ?? null, $currency, $customer, $taxDate, $issues);
        $rate = $currency && $taxDate ? $this->exchangeRate($currency, $taxDate, $issues) : null;

        if ($this->blocksIssuance($issues)) {
            return ['issues' => $issues, 'content' => null];
        }

        $amounts = $this->calculator->calculate($lines, $currency, $rate->jodPerUnit, $draft['price_mode'] === 'inclusive');
        if (! Decimal::of($amounts['commercial']['payable'])->isPositive()) {
            $block('total_not_positive', 'The invoice total must be greater than zero');

            return ['issues' => $issues, 'content' => null];
        }

        $content = [
            'number' => trim($draft['number']),
            'kind' => 'invoice',
            'payment_kind' => $draft['payment_kind'],
            'price_mode' => $draft['price_mode'],
            'issue_date' => $issueDate,
            'supply_date' => $draft['supply_date'] ?? null,
            'payment_received_on' => $draft['payment_received_on'] ?? null,
            'tax_date' => $taxDate,
            'note' => $draft['note'] ?? null,
            'currency' => $currency,
            'exchange_rate' => $rate->toArray(),
            'supplier' => $this->supplier->toArray(),
            'customer' => $customer,
            'invoice_type' => $this->supplier->taxRegistered ? 'general_sales' : 'income',
            'transaction_type' => $lines[0]['tax_rule']['definition']['jofotara_transaction_type'],
        ] + $amounts;

        $this->checkSubmission($content, $issues);

        return ['issues' => $issues, 'content' => $content];
    }

    /**
     * @param  list<Issue>  $issues
     */
    public function blocksIssuance(array $issues): bool
    {
        return array_filter($issues, fn (Issue $issue) => $issue->severity === Issue::BLOCKS_ISSUANCE) !== [];
    }

    /**
     * Sales tax law 6/1994, art. 9(b): tax on a service is due at the earlier of
     * issuing the tax invoice and receiving any part of the price. Art. 15(d):
     * a foreign currency price is converted at the rate of the date of the sale.
     *
     * @param  list<Issue>  $issues
     * @return array{string|null, string|null}
     */
    private function dates(array $draft, string $today, array &$issues): array
    {
        $issueDate = $draft['issue_date'] ?? $today;
        $valid = true;
        foreach (['issue_date' => $issueDate, 'supply_date' => $draft['supply_date'] ?? null, 'payment_received_on' => $draft['payment_received_on'] ?? null] as $field => $date) {
            if ($date !== null && ! Dates::isValid($date)) {
                $issues[] = new Issue('date_invalid', Issue::BLOCKS_ISSUANCE, "$field must be a date in the form YYYY-MM-DD", $field);
                $valid = false;
            }
        }
        if (! $valid) {
            return [null, null];
        }

        foreach (['issue_date' => $issueDate, 'payment_received_on' => $draft['payment_received_on'] ?? null] as $field => $date) {
            if ($date > $today) {
                $issues[] = new Issue('date_in_future', Issue::BLOCKS_ISSUANCE, "$field cannot be in the future", $field);
            }
        }
        if ($issueDate < $today) {
            $issues[] = new Issue('issue_date_past', Issue::WARNING, 'The invoice is dated before today', 'issue_date');
        }

        $taxDate = min(array_filter([$issueDate, $draft['payment_received_on'] ?? null]));
        if (($draft['supply_date'] ?? null) !== null && $draft['supply_date'] < $taxDate) {
            $issues[] = new Issue('supply_before_tax_date', Issue::WARNING, "The service was supplied before the tax date $taxDate; confirm which date applies", 'supply_date');
        }

        return [$issueDate, $taxDate];
    }

    /**
     * @param  list<Issue>  $issues
     * @return list<array<string, mixed>>
     */
    private function lines(mixed $lines, ?string $currency, array $customer, ?string $taxDate, array &$issues): array
    {
        if (! is_array($lines) || $lines === [] || ! array_is_list($lines)) {
            $issues[] = new Issue('lines_missing', Issue::BLOCKS_ISSUANCE, 'The invoice needs at least one line', 'lines');

            return [];
        }

        $result = [];
        $ids = [];
        foreach ($lines as $index => $line) {
            $path = "lines.$index";
            $line = is_array($line) ? $line : [];
            $before = count($issues);
            $block = function (string $code, string $message, string $field) use (&$issues, $path) {
                $issues[] = new Issue($code, Issue::BLOCKS_ISSUANCE, $message, "$path.$field");
            };

            $id = (string) ($line['id'] ?? $index + 1);
            if (isset($ids[$id]) || ! preg_match('/^\d+$/D', $id)) {
                $block('line_id_invalid', 'Line IDs must be numbers and unique within the invoice', 'id');
            }
            $ids[$id] = true;

            foreach (['description', 'service_category'] as $field) {
                if (! is_string($line[$field] ?? null) || trim($line[$field]) === '') {
                    $block("line_{$field}_missing", "Each line needs a $field", $field);
                }
            }
            $delivery = strtoupper((string) ($line['delivery_country'] ?? ''));
            if (! $this->customers->isCountry($delivery)) {
                $block('delivery_country_invalid', 'State the country where the service is delivered or used, as an ISO two-letter code', 'delivery_country');
            }

            $amounts = [];
            foreach (['quantity' => null, 'unit_price' => null, 'discount' => '0'] as $field => $default) {
                $value = $line[$field] ?? $default;
                try {
                    // JSON numbers with decimals arrive as floats and are refused here
                    $amount = is_string($value) || is_int($value) ? Decimal::of($value) : throw new InvalidArgumentException;
                    if ($amount->isNegative() || $amount->significantScale() > CurrencyManager::CALCULATION_SCALE || ($field === 'quantity' && $amount->isZero())) {
                        throw new InvalidArgumentException;
                    }
                    $amounts[$field] = (string) $amount;
                    if ($field !== 'quantity' && $currency && $amount->significantScale() > $this->currencies->decimals($currency)) {
                        $issues[] = new Issue('currency_precision', Issue::WARNING, "$field has more decimals than $currency", "$path.$field");
                    }
                } catch (InvalidArgumentException) {
                    $block('amount_invalid', "$field must be a non-negative decimal string with at most 9 decimals", $field);
                }
            }
            if (count($amounts) === 3 && Decimal::of($amounts['discount'])->isGreaterThan(Decimal::of($amounts['quantity'])->times($amounts['unit_price']))) {
                $block('discount_too_large', 'The discount is larger than the line', 'discount');
            }

            if (! $taxDate || $this->blocksIssuance(array_slice($issues, $before)) || ! is_bool($customer['jordan_tax_registered']) || $customer['type'] === null) {
                continue;
            }

            $manual = $line['tax_classification'] ?? null;
            $rule = $this->tax->classify([
                'service_category' => $line['service_category'],
                'customer_type' => $customer['type'],
                'customer_location' => CustomerManager::location($customer['country']),
                'delivery_location' => CustomerManager::location($delivery),
                'customer_jordan_tax_registered' => $customer['jordan_tax_registered'],
                'supplier_registered' => $this->supplier->taxRegistered,
            ], $taxDate, is_array($manual) ? $manual : null, $path, $issues);

            if ($rule) {
                $this->checkRule($rule, $path, $issues);
                $result[] = [
                    'id' => $id,
                    'description' => trim($line['description']),
                    'service_category' => $line['service_category'],
                    'delivery_country' => $delivery,
                    'tax_rate' => (string) $rule->rate(),
                    'tax_category' => $rule->category(),
                    'tax_rule' => $rule->toSnapshot(),
                    'tax_classification' => is_array($manual) ? ['reason' => (string) $manual['reason'], 'method' => 'manual'] : ['reason' => null, 'method' => 'automatic'],
                ] + $amounts;
            }
        }

        $types = array_unique(array_map(fn (array $line) => $line['tax_rule']['definition']['jofotara_transaction_type'], $result));
        if (count($types) > 1) {
            $issues[] = new Issue('transaction_types_mixed', Issue::BLOCKS_ISSUANCE, 'A JoFotara invoice has one transaction type; split these lines into separate invoices: '.implode(', ', $types), 'lines');
        }

        return $result;
    }

    /**
     * @param  list<Issue>  $issues
     */
    private function checkRule(TaxRule $rule, string $path, array &$issues): void
    {
        if (($rule->category() === 'supplier_not_registered') === $this->supplier->taxRegistered) {
            $issues[] = new Issue('tax_treatment_unsupported', Issue::BLOCKS_ISSUANCE, "Tax rule '{$rule->id()}' contradicts the company's sales tax registration", $path);
        } elseif ($rule->category() === 'out_of_scope') {
            $issues[] = new Issue('jofotara_category_missing', Issue::BLOCKS_SUBMISSION, 'The JoFotara guide has no tax category for out-of-scope supplies', $path);
        }
    }

    /**
     * @param  list<Issue>  $issues
     */
    private function exchangeRate(string $currency, string $date, array &$issues): ?ExchangeRate
    {
        if ($currency === CurrencyManager::REPORTING) {
            return new ExchangeRate($currency, '1', $date, 'identity');
        }

        $rate = $this->rates->rateOn($currency, $date);
        if (! $rate) {
            $issues[] = new Issue('exchange_rate_missing', Issue::BLOCKS_ISSUANCE, "There is no $currency exchange rate for the tax date $date", 'currency');
        } elseif ($rate->date !== $date || $rate->currency !== $currency) {
            $issues[] = new Issue('exchange_rate_date_invalid', Issue::BLOCKS_ISSUANCE, "The exchange rate provider returned a {$rate->currency} rate of {$rate->date} instead of $currency on $date", 'currency');
        }

        return $rate;
    }

    /**
     * Build the JoFotara document once, so that its own rules are applied before issuing
     *
     * @param  list<Issue>  $issues
     */
    private function checkSubmission(array $content, array &$issues): void
    {
        if (array_filter($issues, fn (Issue $issue) => $issue->severity === Issue::BLOCKS_SUBMISSION)) {
            return;
        }

        try {
            $this->mapper->toXml($content + ['uuid' => '00000000-0000-4000-8000-000000000000', 'icv' => 1]);
        } catch (InvalidArgumentException|ComplianceException $e) {
            $issues[] = new Issue('jofotara_mapping_failed', Issue::BLOCKS_SUBMISSION, $e->getMessage());
        }
    }
}

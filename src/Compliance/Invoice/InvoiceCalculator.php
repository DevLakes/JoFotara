<?php

namespace JBadarneh\JoFotara\Compliance\Invoice;

use JBadarneh\JoFotara\Compliance\Money\CurrencyManager;
use JBadarneh\JoFotara\Compliance\Support\Decimal;

/**
 * Turns classified lines into amounts, with decimal arithmetic only
 *
 * Rounding rules (engine version 1):
 *  - every line amount is rounded half away from zero to nine decimals, the
 *    precision of the JoFotara document;
 *  - the invoice totals are the sums of the lines, never rounded separately;
 *  - the customer pays the total rounded to the currency; the difference is
 *    recorded as rounding_adjustment;
 *  - JOD equivalents are converted from the invoice totals and rounded to fils;
 *    the JOD total is the JOD taxable amount plus the JOD tax.
 *
 * Changing any of this requires a new VERSION: documents record the one they used.
 */
final class InvoiceCalculator
{
    public const VERSION = '1';

    private const SCALE = CurrencyManager::CALCULATION_SCALE;

    public function __construct(private readonly CurrencyManager $currencies) {}

    /**
     * @param  list<array{quantity: string, unit_price: string, discount: string, tax_rate: string}>  $lines  Other keys are kept
     * @param  bool  $taxInclusive  Whether unit prices and discounts include the tax
     * @return array{lines: list<array<string, mixed>>, totals: array<string, string>, commercial: array<string, string>, jod: array<string, string>}
     */
    public function calculate(array $lines, string $currency, string|Decimal $jodPerUnit, bool $taxInclusive): array
    {
        $jodPerUnit = Decimal::of($jodPerUnit);
        $result = [];

        foreach ($lines as $line) {
            $quantity = Decimal::of($line['quantity']);
            $price = Decimal::of($line['unit_price']);
            $discount = Decimal::of($line['discount']);
            $rate = Decimal::of($line['tax_rate']);

            if ($taxInclusive) {
                $divisor = Decimal::of(100)->plus($rate);
                $price = $price->times(100)->dividedBy($divisor, self::SCALE);
                $discount = $discount->times(100)->dividedBy($divisor, self::SCALE);
            }

            $gross = $quantity->times($price)->rounded(self::SCALE);
            // Splitting the tax out of a fully discounted line can leave one unit of the last decimal
            $discount = $discount->isGreaterThan($gross) ? $gross : $discount->rounded(self::SCALE);
            $taxable = $gross->minus($discount);
            $tax = $taxable->times($rate)->dividedBy(100, self::SCALE);

            $result[] = [
                'net_unit_price' => $price->toFixed(self::SCALE),
                'net_discount' => $discount->toFixed(self::SCALE),
                'gross' => $gross->toFixed(self::SCALE),
                'taxable' => $taxable->toFixed(self::SCALE),
                'tax' => $tax->toFixed(self::SCALE),
                'total' => $taxable->plus($tax)->toFixed(self::SCALE),
            ] + $line;
        }

        $sum = fn (string $key) => Decimal::sum(array_map(fn (array $line) => Decimal::of($line[$key]), $result));
        $total = $sum('total');
        $payable = $this->currencies->round($total, $currency);

        return [
            'lines' => $result,
            'totals' => [
                'before_discount' => $sum('gross')->toFixed(self::SCALE),
                'discount' => $sum('net_discount')->toFixed(self::SCALE),
                'taxable' => $sum('taxable')->toFixed(self::SCALE),
                'tax' => $sum('tax')->toFixed(self::SCALE),
                'total' => $total->toFixed(self::SCALE),
            ],
            'commercial' => $this->commercial($sum('tax'), $total, $payable, $currency),
            'jod' => $this->jod($sum('taxable'), $sum('tax'), $payable, $jodPerUnit),
        ];
    }

    /**
     * Amounts as shown to and paid by the customer. They always add up.
     *
     * @return array<string, string>
     */
    public function commercial(Decimal $tax, Decimal $total, Decimal $payable, string $currency): array
    {
        $decimals = $this->currencies->decimals($currency);
        $tax = $tax->rounded($decimals);

        return [
            'subtotal' => $payable->minus($tax)->toFixed($decimals),
            'tax' => $tax->toFixed($decimals),
            'payable' => $payable->toFixed($decimals),
            'rounding_adjustment' => $payable->minus($total)->toFixed(self::SCALE),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function jod(Decimal $taxable, Decimal $tax, Decimal $payable, Decimal $jodPerUnit): array
    {
        $taxable = $this->currencies->toReporting($taxable, $jodPerUnit);
        $tax = $this->currencies->toReporting($tax, $jodPerUnit);

        return [
            'taxable' => (string) $taxable,
            'tax' => (string) $tax,
            'total' => (string) $taxable->plus($tax),
            'payable' => (string) $this->currencies->toReporting($payable, $jodPerUnit),
        ];
    }
}

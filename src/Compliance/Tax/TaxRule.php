<?php

namespace JBadarneh\JoFotara\Compliance\Tax;

use JBadarneh\JoFotara\Compliance\Support\ComplianceException;
use JBadarneh\JoFotara\Compliance\Support\Dates;
use JBadarneh\JoFotara\Compliance\Support\Decimal;
use JBadarneh\JoFotara\Sections\BasicInvoiceInformation;
use JBadarneh\JoFotara\Sections\InvoiceLineItem;

/**
 * One version of a Jordanian tax rule
 */
final class TaxRule
{
    public const JURISDICTION = 'JO';

    /** Tax category => tax category letter in the JoFotara document */
    public const CATEGORIES = [
        'standard' => 'S',
        'zero_rated' => 'O',
        'exempt' => 'Z',
        'out_of_scope' => null,
        // The seller is not registered for sales tax: a JoFotara income invoice
        'supplier_not_registered' => null,
    ];

    private const DEFAULTS = [
        'jurisdiction' => self::JURISDICTION,
        'effective_to' => null,
        'customer_types' => ['individual', 'business'],
        'customer_locations' => ['domestic', 'foreign'],
        'delivery_locations' => ['domestic', 'foreign'],
        'customer_jordan_tax_registered' => null,
        'supplier_registered' => true,
        'manual_only' => false,
        'needs_legal_verification' => true,
        'jofotara_transaction_type' => 'local',
        'calculation_method' => 'percentage_of_net_line',
        'conditions' => '',
        'open_questions' => [],
    ];

    private const REQUIRED = ['rule_id', 'title', 'category', 'rate', 'effective_from', 'service_categories', 'legal_reference', 'source_url'];

    /**
     * @param  array<string, mixed>  $definition
     */
    private function __construct(
        public readonly array $definition,
        public readonly int $version,
        public readonly string $status,
        public readonly ?string $createdBy = null,
        public readonly ?string $approvedBy = null,
        public readonly ?string $approvedAt = null,
    ) {}

    /**
     * @param  array<string, mixed>  $definition
     */
    public static function define(array $definition, int $version = 1, string $status = 'draft', ?string $createdBy = null, ?string $approvedBy = null, ?string $approvedAt = null): self
    {
        $definition = array_intersect_key($definition, self::DEFAULTS + array_flip(self::REQUIRED)) + self::DEFAULTS;
        $fail = fn (string $message) => throw new ComplianceException('tax_rule_invalid', "Tax rule '".($definition['rule_id'] ?? '?')."': $message");

        foreach (self::REQUIRED as $field) {
            if (! isset($definition[$field]) || $definition[$field] === '' || $definition[$field] === []) {
                $fail("'$field' is required");
            }
        }
        if ($definition['jurisdiction'] !== self::JURISDICTION) {
            $fail('only Jordanian rules are supported');
        }
        if (! array_key_exists($definition['category'], self::CATEGORIES)) {
            $fail("unknown category '{$definition['category']}'");
        }
        if (! is_string($definition['rate'])) {
            $fail('the rate must be a decimal string');
        }

        $rate = Decimal::of($definition['rate']);
        if ($definition['category'] === 'standard') {
            // Rates JoFotara accepts for category S
            if (! array_filter(InvoiceLineItem::STANDARD_TAX_RATES, fn (float $allowed) => $rate->equals((string) (int) $allowed))) {
                $fail("rate {$definition['rate']} is not one of the rates JoFotara accepts");
            }
        } elseif (! $rate->isZero()) {
            $fail("category '{$definition['category']}' must have rate 0");
        }

        if (! Dates::isValid($definition['effective_from']) || ($definition['effective_to'] !== null && ! Dates::isValid($definition['effective_to']))) {
            $fail('effective dates must be YYYY-MM-DD');
        }
        if ($definition['effective_to'] !== null && $definition['effective_to'] < $definition['effective_from']) {
            $fail('effective_to is before effective_from');
        }
        if (! isset(BasicInvoiceInformation::TRANSACTION_TYPES[$definition['jofotara_transaction_type']])) {
            $fail("unknown JoFotara transaction type '{$definition['jofotara_transaction_type']}'");
        }
        if ($definition['calculation_method'] !== 'percentage_of_net_line') {
            $fail("unsupported calculation method '{$definition['calculation_method']}'");
        }

        return new self($definition, $version, $status, $createdBy, $approvedBy, $approvedAt);
    }

    public function id(): string
    {
        return $this->definition['rule_id'];
    }

    public function rate(): Decimal
    {
        return Decimal::of($this->definition['rate']);
    }

    public function category(): string
    {
        return $this->definition['category'];
    }

    public function isEffectiveOn(string $date): bool
    {
        return $this->definition['effective_from'] <= $date
            && ($this->definition['effective_to'] === null || $date <= $this->definition['effective_to']);
    }

    /**
     * Status on a date. 'active' and 'expired' follow from the effective dates of
     * an approved rule, so they can never be out of step with them.
     */
    public function statusOn(string $date): string
    {
        if ($this->status !== 'approved') {
            return $this->status;
        }
        if ($this->definition['effective_to'] !== null && $date > $this->definition['effective_to']) {
            return 'expired';
        }

        return $this->isEffectiveOn($date) ? 'active' : 'approved';
    }

    /**
     * @param  array{service_category: string, customer_type: string, customer_location: string, delivery_location: string, customer_jordan_tax_registered: bool, supplier_registered: bool}  $facts
     */
    public function matches(array $facts): bool
    {
        $rule = $this->definition;

        return in_array($facts['service_category'], $rule['service_categories'], true)
            && in_array($facts['customer_type'], $rule['customer_types'], true)
            && in_array($facts['customer_location'], $rule['customer_locations'], true)
            && in_array($facts['delivery_location'], $rule['delivery_locations'], true)
            && ($rule['customer_jordan_tax_registered'] === null || $rule['customer_jordan_tax_registered'] === $facts['customer_jordan_tax_registered'])
            && ($rule['supplier_registered'] === null || $rule['supplier_registered'] === $facts['supplier_registered']);
    }

    /**
     * What a document keeps about the rule it used
     */
    public function toSnapshot(): array
    {
        return [
            'rule_id' => $this->id(),
            'version' => $this->version,
            'definition' => $this->definition,
            'approved_by' => $this->approvedBy,
            'approved_at' => $this->approvedAt,
        ];
    }
}

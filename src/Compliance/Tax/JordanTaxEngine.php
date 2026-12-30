<?php

namespace JBadarneh\JoFotara\Compliance\Tax;

use JBadarneh\JoFotara\Compliance\Support\Issue;

/**
 * Decides the Jordanian tax treatment of a line. It never guesses: without
 * exactly one approved rule that fits, the line is sent for manual review.
 */
final class JordanTaxEngine
{
    public function __construct(private readonly TaxRuleVersionManager $rules) {}

    /**
     * @param  array{service_category: string, customer_type: string, customer_location: string, delivery_location: string, customer_jordan_tax_registered: bool, supplier_registered: bool}  $facts
     * @param  string  $taxDate  Date on which the tax becomes due
     * @param  array{rule_id: string, reason: string}|null  $manual  Classification decided by a person
     * @param  list<Issue>  $issues
     */
    public function classify(array $facts, string $taxDate, ?array $manual, string $path, array &$issues): ?TaxRule
    {
        $effective = $this->rules->effectiveOn($taxDate);

        if ($manual !== null) {
            $rule = $effective[$manual['rule_id'] ?? ''] ?? null;
            if (! $rule) {
                $issues[] = new Issue('tax_rule_not_usable', Issue::BLOCKS_ISSUANCE, "Tax rule '".($manual['rule_id'] ?? '')."' has no approved version in force on $taxDate", $path);

                return null;
            }
            if (trim((string) ($manual['reason'] ?? '')) === '') {
                $issues[] = new Issue('tax_classification_reason_missing', Issue::BLOCKS_ISSUANCE, 'A manual tax classification needs a reason', $path);

                return null;
            }
            if (! $rule->matches($facts)) {
                $issues[] = new Issue('tax_rule_not_applicable', Issue::BLOCKS_ISSUANCE, "The conditions of tax rule '{$rule->id()}' do not fit this line", $path);

                return null;
            }

            return $rule;
        }

        $matching = array_filter($effective, fn (TaxRule $rule) => $rule->matches($facts));
        $automatic = array_values(array_filter($matching, fn (TaxRule $rule) => ! $rule->definition['manual_only']));

        // A rule reserved for manual use that also fits means a person must choose
        if (count($automatic) === 1 && count($matching) === 1) {
            return $automatic[0];
        }

        $issues[] = $matching === []
            ? new Issue('tax_classification_missing', Issue::BLOCKS_ISSUANCE, "No approved tax rule covers service category '{$facts['service_category']}' for a {$facts['customer_location']} customer with {$facts['delivery_location']} delivery on $taxDate", $path)
            : new Issue('tax_classification_review', Issue::BLOCKS_ISSUANCE, 'A person must classify this line. Rules that may apply: '.implode(', ', array_keys($matching)), $path);

        return null;
    }
}

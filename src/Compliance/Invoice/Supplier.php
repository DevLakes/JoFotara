<?php

namespace JBadarneh\JoFotara\Compliance\Invoice;

use JBadarneh\JoFotara\Compliance\Support\ComplianceException;

/**
 * The Jordanian company that issues the documents
 */
final class Supplier
{
    /**
     * @param  string  $incomeSourceSequence  From the JoFotara device linking screen
     * @param  bool  $taxRegistered  Registered for Jordanian sales tax
     * @param  list<string>  $invoiceCurrencies
     */
    public function __construct(
        public readonly string $name,
        public readonly string $taxNumber,
        public readonly string $incomeSourceSequence,
        public readonly bool $taxRegistered,
        public readonly array $invoiceCurrencies = ['JOD', 'USD', 'QAR'],
    ) {
        if (trim($name) === '' || ! preg_match('/^\d{6,}$/D', $taxNumber) || ! preg_match('/^\d+$/D', $incomeSourceSequence)) {
            throw new ComplianceException('supplier_invalid', 'The supplier needs a name, a numeric tax number and a numeric income source sequence');
        }
    }

    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'tax_number' => $this->taxNumber,
            'income_source_sequence' => $this->incomeSourceSequence,
            'tax_registered' => $this->taxRegistered,
            'country' => CustomerManager::HOME_COUNTRY,
        ];
    }
}

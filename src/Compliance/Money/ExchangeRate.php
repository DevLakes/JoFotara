<?php

namespace JBadarneh\JoFotara\Compliance\Money;

use JBadarneh\JoFotara\Compliance\Support\ComplianceException;
use JBadarneh\JoFotara\Compliance\Support\Decimal;

/**
 * JOD value of one unit of a currency on a date, and where it came from
 */
final class ExchangeRate
{
    public readonly Decimal $jodPerUnit;

    public function __construct(
        public readonly string $currency,
        string|int|Decimal $jodPerUnit,
        public readonly string $date,
        public readonly string $source,
        public readonly ?string $recordedAt = null,
    ) {
        $this->jodPerUnit = Decimal::of($jodPerUnit);
        if (! $this->jodPerUnit->isPositive()) {
            throw new ComplianceException('exchange_rate_invalid', 'An exchange rate must be greater than zero');
        }
        if (trim($source) === '') {
            throw new ComplianceException('exchange_rate_invalid', 'An exchange rate needs a source');
        }
    }

    public function toArray(): array
    {
        return [
            'currency' => $this->currency,
            'jod_per_unit' => (string) $this->jodPerUnit,
            'date' => $this->date,
            'source' => $this->source,
            'recorded_at' => $this->recordedAt,
        ];
    }
}

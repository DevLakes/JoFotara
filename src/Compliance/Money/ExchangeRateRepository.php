<?php

namespace JBadarneh\JoFotara\Compliance\Money;

use JBadarneh\JoFotara\Compliance\Storage\AuditLogger;
use JBadarneh\JoFotara\Compliance\Storage\Database;
use JBadarneh\JoFotara\Compliance\Support\Actor;
use JBadarneh\JoFotara\Compliance\Support\ComplianceException;
use JBadarneh\JoFotara\Compliance\Support\Dates;

/**
 * Append-only store of exchange rates. Correcting a rate adds a row that takes
 * precedence, with a reason; the earlier one stays, and so do the invoices that
 * used it.
 */
final class ExchangeRateRepository implements ExchangeRateProvider
{
    public function __construct(
        private readonly Database $db,
        private readonly CurrencyManager $currencies,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  string|null  $reason  Required when a rate already exists for that date
     */
    public function record(Actor $actor, ExchangeRate $rate, ?string $reason = null): void
    {
        $actor->authorize('exchange_rate.manage');
        $this->currencies->decimals($rate->currency);

        if ($rate->currency === CurrencyManager::REPORTING) {
            throw new ComplianceException('exchange_rate_invalid', 'JOD needs no exchange rate');
        }
        if (! Dates::isValid($rate->date)) {
            throw new ComplianceException('exchange_rate_date_invalid', 'The exchange rate date must be YYYY-MM-DD');
        }

        $this->db->transaction(function () use ($actor, $rate, $reason) {
            $previous = $this->rateOn($rate->currency, $rate->date);
            if ($previous && trim((string) $reason) === '') {
                throw new ComplianceException('exchange_rate_reason_missing', "A {$rate->currency} rate exists for {$rate->date}; a reason is required to override it");
            }

            $this->db->insert('jofotara_exchange_rates', [
                'currency' => $rate->currency,
                'rate' => (string) $rate->jodPerUnit,
                'rate_date' => $rate->date,
                'source' => $rate->source,
                'reason' => $reason,
                'created_by' => $actor->id,
                'created_at' => $this->db->timestamp(),
            ]);
            $this->audit->record($previous ? 'exchange_rate.overridden' : 'exchange_rate.recorded', $actor, $rate->toArray() + [
                'reason' => $reason,
                'previous' => $previous?->toArray(),
            ]);
        });
    }

    public function rateOn(string $currency, string $date): ?ExchangeRate
    {
        $row = $this->db->one('SELECT * FROM jofotara_exchange_rates WHERE currency = ? AND rate_date = ? ORDER BY id DESC LIMIT 1', [$currency, $date]);

        return $row ? new ExchangeRate($currency, $row['rate'], $row['rate_date'], $row['source'], $row['created_at']) : null;
    }

    /**
     * Every rate ever recorded for a currency, newest first
     *
     * @return list<array<string, mixed>>
     */
    public function history(string $currency): array
    {
        return $this->db->all('SELECT * FROM jofotara_exchange_rates WHERE currency = ? ORDER BY rate_date DESC, id DESC', [$currency]);
    }
}

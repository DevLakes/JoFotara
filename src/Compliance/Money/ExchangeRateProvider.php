<?php

namespace JBadarneh\JoFotara\Compliance\Money;

interface ExchangeRateProvider
{
    /**
     * The rate that applies on exactly this date, or null when it is not known.
     * An implementation must not substitute a rate of another date.
     */
    public function rateOn(string $currency, string $date): ?ExchangeRate;
}

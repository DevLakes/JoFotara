<?php

namespace JBadarneh\JoFotara\Compliance\Money;

use JBadarneh\JoFotara\Compliance\Support\ComplianceException;
use JBadarneh\JoFotara\Compliance\Support\Decimal;
use JBadarneh\JoFotara\Sections\BasicInvoiceInformation;

/**
 * ISO 4217 currencies and their precision
 *
 * Any ISO currency can be invoiced; only those listed in the JoFotara guide can
 * be submitted. The accounting and tax reporting currency is always JOD.
 */
final class CurrencyManager
{
    public const REPORTING = 'JOD';

    /** Decimals used for tax calculation and in the JoFotara document */
    public const CALCULATION_SCALE = 9;

    private const MINOR_UNITS = [
        0 => 'BIF CLP DJF GNF ISK JPY KMF KRW PYG RWF UGX VND VUV XAF XOF XPF',
        2 => 'AED AFN ALL AMD AOA ARS AUD AWG AZN BAM BBD BDT BMD BND BOB BRL BSD BTN BWP BYN BZD CAD CDF CHF CNY COP CRC CUP CVE CZK
              DKK DOP DZD EGP ERN ETB EUR FJD FKP GBP GEL GHS GIP GMD GTQ GYD HKD HNL HTG HUF IDR ILS INR IRR JMD KES KGS KHR KPW KYD KZT
              LAK LBP LKR LRD LSL MAD MDL MGA MKD MMK MNT MOP MRU MUR MVR MWK MXN MYR MZN NAD NGN NIO NOK NPR NZD PAB PEN PGK PHP PKR PLN
              QAR RON RSD RUB SAR SBD SCR SDG SEK SGD SHP SLE SOS SRD SSP STN SVC SYP SZL THB TJS TMT TOP TRY TTD TWD TZS UAH USD UYU UZS
              VED VES WST XCD YER ZAR ZMW ZWG',
        3 => 'BHD IQD JOD KWD LYD OMR TND',
    ];

    /** @var array<string, int> */
    private array $precision = [];

    public function __construct()
    {
        foreach (self::MINOR_UNITS as $decimals => $codes) {
            foreach (preg_split('/\s+/', $codes) as $code) {
                $this->precision[$code] = $decimals;
            }
        }
    }

    /**
     * Add a currency or change the precision of one, without touching the engine
     */
    public function register(string $code, int $decimals): void
    {
        if (! preg_match('/^[A-Z]{3}$/D', $code) || $decimals < 0 || $decimals > self::CALCULATION_SCALE) {
            throw new ComplianceException('currency_invalid', "Invalid currency definition '$code' with $decimals decimals");
        }

        $this->precision[$code] = $decimals;
    }

    public function isKnown(string $code): bool
    {
        return isset($this->precision[$code]);
    }

    public function isAcceptedByJoFotara(string $code): bool
    {
        return in_array($code, BasicInvoiceInformation::SUPPORTED_CURRENCIES, true);
    }

    public function decimals(string $code): int
    {
        return $this->precision[$code]
            ?? throw new ComplianceException('currency_unsupported', "Unknown currency '$code'");
    }

    /**
     * Round an amount to what can actually be charged in the currency
     */
    public function round(Decimal $amount, string $code): Decimal
    {
        return $amount->rounded($this->decimals($code));
    }

    public function toReporting(Decimal $amount, Decimal $jodPerUnit): Decimal
    {
        return $amount->times($jodPerUnit)->rounded($this->decimals(self::REPORTING));
    }
}

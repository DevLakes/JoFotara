# Currencies

| Role | Currency | Where |
|---|---|---|
| Commercial invoice | Chosen per invoice | `commercial`, `totals` |
| JoFotara document | Same as the invoice | The payload |
| Tax reporting | JOD | `jod.taxable`, `jod.tax`, `jod.total` |
| Accounting | JOD | `jod.payable`, payment exchange differences |

An invoice has one currency for all its lines. A customer's preferred currency belongs in WHMCS or Odoo; pass the currency of each invoice.

## JoFotara representation

From the integration guide v1.5:

- `DocumentCurrencyCode` and `TaxCurrencyCode` both carry the invoice currency (pp. 13-14, 34), for the whole invoice.
- `currencyID` is always `JO`, whatever the currency.
- There is **no** field for an exchange rate or a JOD equivalent. The engine keeps both in the snapshot and does not send them.
- Accepted: JOD, USD, EUR, SAR, AED, OMR, GBP, QAR, KWD, BHD, AUD, CAD, JPY, CHF, TRY, SYP, EGP, SEK. An invoice in another currency is refused, unless you issue it explicitly without submission.

How the tax authority converts foreign currency invoices is not documented; see the [questions for ISTD](tax-rules.md#questions-for-istd-or-your-tax-adviser).

## Exchange rates

- A rate is the JOD value of **one unit** of the currency, with a date and a source.
- The rate of the tax date is used. If there is none for exactly that day, the invoice is refused. Record one for weekends and holidays too, once you know which applies.
- Rates are never changed. Recording another one for the same day needs a reason; the earlier one stays, and so do the invoices that used it.
- To fetch rates automatically, implement `ExchangeRateProvider` and pass it to `ComplianceEngine::create()`.

## Calculation and rounding

Rounding is always half away from zero.

1. With tax-inclusive prices, the net price is price x 100 / (100 + rate), to 9 decimals.
2. Per line, to 9 decimals: taxable = quantity x price - discount; tax = taxable x rate / 100.
3. Invoice totals are the sums of the lines. This is what JoFotara receives.
4. The customer pays the total rounded to the currency. The difference is stored as `rounding_adjustment`.
5. JOD taxable amount and tax are converted from the invoice totals, each to 3 decimals. The JOD total is their sum.

Example at an illustrative 0.709: 100.00 + 16.00 = 116.00 USD is 70.900 + 11.344 = 82.244 JOD.

A discount on the whole invoice must be spread over the lines first; JoFotara has no invoice-level discount.

Partial credit notes round separately, and the last one takes the remainder, so together they equal the invoice.

## Adding a currency

All ISO 4217 currencies are built in. Enable one by listing it in `Supplier::$invoiceCurrencies`. For a new one, call `CurrencyManager::register('XYZ', 2)` and pass the manager to `ComplianceEngine::create()`.

# Jordanian tax rules

This is research by a software developer, not tax advice. **No rule is active until it is approved in your installation.** Where the law was unclear the engine stops and asks; it never falls back to 16% or 0%.

## Sources and their limits

Checked in December 2026.

| Source | Status |
|---|---|
| [JoFotara integration guide v1.5](../integration-guide-v1.5-ar.pdf), May 2026 | Official, read in full |
| ISTD website, istd.gov.jo | **Could not be reached** |
| [Sales Tax Law 6/1994, consolidated copy](https://online.sarhint.com/tax-library/sales-tax-law-6-1994) | Unofficial library; lists amendments up to 2012. Later amendments may be missing |
| [Ministry of Digital Economy, IT sector page](https://www.modee.gov.jo/AR/Pages/%D8%AA%D9%83%D9%86%D9%88%D9%84%D9%88%D8%AC%D9%8A%D8%A7_%D8%A7%D9%84%D9%85%D8%B9%D9%84%D9%88%D9%85%D8%A7%D8%AA_%D9%81%D9%8A_%D8%A7%D9%84%D8%A3%D8%B1%D8%AF%D9%86) | Seen only through a search result; the page could not be opened |
| [BDO / Bloomberg Tax VAT Navigator Jordan, 2024](https://www.bdo.com.jo/getattachment/827089db-2161-4aec-a718-03e0ce5307bb/VAT_Jordan_2024_Final3.pdf?lang=en-GB) | Secondary; the only source found for art. 4 bis |

## What the law says

| Point | Text | Implementation | Open |
|---|---|---|---|
| Standard rate | Art. 6(a): 16% on the sale of any good or service, unless exempt or not subject (art. 4(b)) | Rule `JO-GST-STANDARD-16` | |
| Zero rate for exports | Art. 7(a)(2): goods and services "exported outside the Kingdom" | Rule `JO-EXPORT-SERVICES-ZERO`, manual only | The law text does not define the export of a service |
| Place of supply | Art. 4 bis (via BDO): a service is supplied in Jordan if performed, or if any benefit is obtained, in Jordan, among others when the supplier has a business there | Never decided automatically | Read literally this covers work done in Jordan for a foreign customer |
| Schedules 2 and 3 | Art. 3(b)-(c): the Council of Ministers sets zero-rated and exempt lists | Added as rules when known | Current schedules not obtained |
| Tax date of a service | Art. 9(b): the earlier of issuing a tax invoice and receiving any part of the price | `tax_date` | BDO also lists the date of supply; the engine warns when that is earlier |
| Foreign currency | Art. 15(d): converted to JOD at the exchange rate "on the date the sale takes place" | Rate of `tax_date`, exactly that day | No source of the rate is named |
| Returns | Art. 19(a): tax previously calculated on returned sales is deducted | Credit notes keep the original rule and rate | |

## The seven cases

None can be decided from the sources available. The engine requires a person to classify each until the questions below are answered.

| | Case | Candidates | Why it is open |
|---|---|---|---|
| A | Jordanian customer, hosting | 0% (IT incentive) or 16% | Whether hosting is a covered IT service |
| B | Jordanian customer, SaaS | 0% or 16% | Whether a subscription is a covered IT service |
| C | Jordanian customer, development and consulting | 0% or 16% | Reported as covered, but the decision and its conditions were not seen |
| D | International customer, hosting | 0% export, or the domestic treatment | Definition of export of a service; servers and use may be in or outside Jordan |
| E | International customer, SaaS | as D | as D |
| F | International customer, development and consulting | as D | Work performed in Jordan, benefit abroad |
| G | International customer, VPS and reseller services | as D | as D; the reseller may use it for customers in Jordan |

The IT incentive matters most: several reports say IT services sold **inside** Jordan carry 0% sales tax since a 2016 Council of Ministers decision ([Al Rai](https://alrai.com/article/775173), [US State Department 2026](https://www.state.gov/reports/2026-investment-climate-statements/jordan)). If it covers your services, charging 16% would be wrong.

## Questions for ISTD or your tax adviser

Ready to send in Arabic: [questions-ar.md](questions-ar.md).

**Tax treatment**

1. Which IT services fall under the 0% sales tax decision? Please name the decision, its list of services, conditions and end date. Are hosting, domains, VPS resale and SaaS subscriptions included?
2. Must the company be registered or certified to apply it?
3. When is a service performed in Jordan for a customer abroad an export under art. 7(a)(2)? Does it matter where the servers are or where the service is used? What evidence must be kept?
4. Which date fixes the exchange rate when payment, supply and invoice fall on different days? Which published rate must be used, and what applies on days without one?
5. Has the law changed since the 2012 consolidation in any of the articles above?

**JoFotara**

6. For an invoice in a foreign currency, are all amounts, including tax, stated in that currency? The guide sets both `DocumentCurrencyCode` and `TaxCurrencyCode` to it and has no exchange rate field. How is the JOD tax determined?
7. The guide describes the discount on a return invoice as "in Jordanian dinar" (p. 30). Does that also apply to foreign currency returns?
8. How is a foreign buyer identified? The guide fixes the buyer country to `JO` and lists only Jordanian cities and ID types.
9. Must a service to a foreign customer be sent as "export" even if it is taxed, and which type applies on an income invoice?
10. Is there a procedure to cancel an invoice, reduce a price without a return, or issue a debit note?
11. After a rejection, may the corrected invoice use the same number, or must it have a new one?
12. Is there a test environment?

## Managing rules

`resources/jordan-tax-rules.json` holds the rules above as drafts, with their open questions and no effective date. Import them, or write your own:

```php
$engine->taxRules->import($author, file_get_contents('resources/jordan-tax-rules.json'), [
    'JO-GST-STANDARD-16' => '2026-01-01', // the date you decide on, for each rule
    // ...
]);
$engine->taxRules->submitForReview($author, 'JO-GST-STANDARD-16', 1);
$engine->taxRules->approve($approver, 'JO-GST-STANDARD-16', 1, 'Confirmed by <adviser> against <official source>, <date>');
```

- The author cannot approve their own rule, and an actor who issues invoices cannot approve rules at all.
- A version never changes. A new rate, date or condition is a new version, which may be approved ahead of time. The newest approved version covering the tax date applies.
- `active` and `expired` follow from the dates; they are not set by hand.
- A line is classified automatically only if exactly one rule fits and it is not `manual_only`. Otherwise pass `tax_classification` with a rule and a reason.
- When a question is settled, publish a new version with `manual_only` set to false and only the service categories it covers.
- `service_categories` are your own names, such as `hosting`. Use the same ones in WHMCS and Odoo.

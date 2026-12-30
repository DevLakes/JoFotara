# API reference

Amounts are always decimal **strings**. Floats, and JSON numbers with decimals, are refused.

## Invoice format

```json
{
  "number": "INV-1042",
  "currency": "USD",
  "payment_kind": "receivable",
  "price_mode": "exclusive",
  "issue_date": "2026-06-15",
  "payment_received_on": null,
  "supply_date": null,
  "note": null,
  "customer": {
    "name": "Example Ltd", "country": "QA", "type": "business",
    "jordan_tax_registered": false, "tax_id": null, "id_type": null, "id": null,
    "address": null, "city_code": null, "postal_code": null, "phone": null, "email": null
  },
  "lines": [
    {
      "id": "1", "description": "Managed hosting, June", "service_category": "hosting",
      "delivery_country": "QA", "quantity": "1", "unit_price": "100.00", "discount": "0",
      "tax_classification": { "rule_id": "JO-EXPORT-SERVICES-ZERO", "reason": "Contract 7, used in Qatar" }
    }
  ]
}
```

- `payment_kind`: `cash` or `receivable`. It is the JoFotara invoice type, not the payment status, and does not change when the customer pays.
- `price_mode`: whether unit prices and discounts are `exclusive` or `inclusive` of tax.
- `issue_date`: today by default. `payment_received_on`: when money arrived before the invoice; it may move the tax date and with it the rule and exchange rate.
- `id_type` and `id`: `NIN`, `PN` or `TIN`, digits only. Without them a Jordanian customer's `tax_id` is sent. Foreign tax numbers are stored but not sent.
- `delivery_country`: where the service is delivered or used.
- `tax_classification`: only when a person decides.

## PHP

`ComplianceEngine::create()` returns an object with these parts. The first argument is always the `Actor`.

| Call | Does |
|---|---|
| `invoices->preview($actor, $data)` | Validates and calculates, stores nothing |
| `invoices->draft($actor, $originKey, $data, $refs)` | Creates the draft, or returns the existing document |
| `invoices->updateDraft($actor, $id, $data)` | Replaces a draft |
| `invoices->issue($actor, $id, $withoutSubmission)` | Freezes it |
| `invoices->requestSubmission($actor, $id)` | Queues it for JoFotara |
| `invoices->replaceRejected($actor, $id, $originKey, $data, $reason)` | New draft for a rejected invoice |
| `invoices->cancel($actor, $id, $reason)` | If enabled, for a document never sent |
| `invoices->importHistorical($actor, $originKey, $facts, $payload)` | Registers an older invoice |
| `creditNotes->issue($actor, $invoiceId, $originKey, $number, $quantities, $reason)` | `$quantities` by line ID |
| `documents->get($id)`, `findByOrigin()`, `findByRef()`, `corrections()` | Reads |
| `snapshots->export($actor, $id)` | Verified snapshot and payload |
| `payments->record($actor, $payment, $allocations)` | Money received |
| `payments->allocate()`, `reverse()`, `refund()` | |
| `payments->position($id)` | Status and balance |
| `exchangeRates->record($actor, $rate, $reason)`, `history()` | |
| `taxRules->create()`, `submitForReview()`, `approve()`, `archive()`, `all()`, `export()`, `import()` | |
| `reconciliation->report($actor)` | |
| `audit->entries($actor, $id)`, `verify()`, `head()` | |
| `outbox->run($actor)`, `subscribe()`, `events()`, `retry()` | |

A payment in another currency than the invoice is converted through JOD at the rate of the payment date. To state the conversion yourself, give both amounts: `[$invoiceId => ['payment_amount' => '71', 'invoice_amount' => '100']]`.

## HTTP

Header: `Authorization: Bearer <client id>:<token>`. Answers are `{"data": ...}` or `{"error": {"code", "message", "issues"}}`.

| Method and path | Body |
|---|---|
| `POST /v1/preview` | `invoice` |
| `POST /v1/invoices` | `origin_key`, `invoice`, `refs` |
| `PUT /v1/invoices/{id}` | `invoice` |
| `GET /v1/invoices/{id}` | |
| `GET /v1/invoices?origin_key=` or `?system=&ref=` | |
| `POST /v1/invoices/{id}/issue` | `without_submission` (optional) |
| `POST /v1/invoices/{id}/submit` | |
| `POST /v1/invoices/{id}/replace` | `origin_key`, `invoice`, `reason` |
| `POST /v1/invoices/{id}/credit-notes` | `origin_key`, `number`, `quantities`, `reason` |
| `GET /v1/invoices/{id}/snapshot`, `/audit` | |
| `POST /v1/payments` | `payment`, `allocations` |
| `POST /v1/payments/{id}/allocations` | `document_id`, `amount` |
| `POST /v1/payments/{id}/reverse` | `reference`, `date`, `reason` |
| `POST /v1/payments/{id}/refund` | `amount`, `reference`, `date`, `reason`, `document_id` (optional) |
| `POST /v1/exchange-rates` | `currency`, `jod_per_unit`, `date`, `source`, `reason` |
| `GET /v1/reconciliation` | |
| `GET`, `POST /v1/tax-rules` | A rule definition |
| `POST /v1/tax-rules/{rule}/{version}/submit-review`, `approve`, `archive` | `note` for `approve` |

| Status | Meaning |
|---|---|
| 200 | Done |
| 400 | The body is not JSON |
| 401 | Unknown client or token |
| 403 | The role does not allow it |
| 404 | Not found |
| 409 | Refused in the current state; see the code |
| 422 | The invoice is not valid; see `issues` |
| 500 | Internal error; details are not returned |

# Architecture

## What existed before

The SDK built and sent one invoice at a time. It had no database, so there was no existing schema or invoice data to migrate.

| Requirement | Before | Now |
|---|---|---|
| Decimal arithmetic | Floats | `Decimal`, no floats in calculations |
| Exchange rate | A number used for one validation | Dated, sourced, append-only, frozen per invoice |
| Tax treatment | Chosen by the caller per line | Versioned, approved rules |
| Stored invoices, immutability | None | Snapshots, hashes, signatures, database triggers |
| Duplicate protection | Left to the caller | Origin key, stored UUID, state machine |
| Lifecycles, payments, reconciliation, audit, outbox | None | Added |

`JoFotaraService` was kept and is still what builds the XML. It gained one method, `sendXml()`, to send a stored document unchanged.

## Overview

```mermaid
flowchart LR
  WHMCS -->|HTTPS| GW[Gateway]
  Odoo -->|HTTPS| GW
  PHP[PHP application] --> CE
  GW --> CE[ComplianceEngine]

  subgraph Issuing
    IM[InvoiceManager] --> V[InvoiceValidator]
    CN[CreditNoteManager] --> IM
    V --> CM[CustomerManager]
    V --> TE[JordanTaxEngine] --> TR[TaxRuleVersionManager]
    V --> FX[ExchangeRateProvider]
    V --> C[InvoiceCalculator] --> CUR[CurrencyManager]
    IM --> S[InvoiceSnapshotManager]
    IM --> M[JoFotaraPayloadMapper] --> JS[JoFotaraService]
  end

  subgraph Submission
    OB[Outbox] --> SP[SubmissionProcessor] --> JC[JoFotaraClient] --> JF((JoFotara))
  end

  subgraph Payments
    PM[PaymentManager]
  end

  CE --> IM & CN & PM & R[ReconciliationService]
  IM -->|events| OB
  PM -->|events| OB
  PM -.->|reads only| S
  R -.->|reads only| S & PM
  IM & PM & TR & SP --> A[AuditLogger]
```

There is no arrow from Payments to Issuing or Submission. `PaymentManager` has no reference to either, and a test compares the document, snapshot and submission tables byte for byte before and after every kind of payment event.

Names from the specification that map to something else: invoice storage is `InvoiceRepository`; the lifecycle is in `InvoiceManager`; response parsing is the existing `JoFotaraResponse`; classification is `JordanTaxEngine`. Customers are validated by `CustomerManager` but not stored: their records belong to WHMCS or Odoo, and the details used on an invoice are in its snapshot.

## One document per sale

A sale is identified by its `origin_key`, for example `whmcs:1042`. Whoever reports it first creates the document. When another system sends the same key it gets the same document back, whatever its state, and its own ID is linked as a reference. The same key with different content is refused (`origin_conflict`), and so is the same invoice number under another key (`number_taken`).

This works only if the systems agree on the key: **Odoo must use the WHMCS key for invoices that came from WHMCS.** If Odoo sends such a sale under its own key and its own number, the engine cannot know it is the same sale.

## Invoice lifecycle

```mermaid
stateDiagram-v2
  [*] --> draft
  draft --> issued: issue
  issued --> pending_submission: requestSubmission
  issued --> cancelled: only if enabled, never sent
  pending_submission --> submitted: worker sends
  submitted --> pending_submission: no usable answer
  submitted --> accepted: QR code received
  submitted --> rejected: NOT_SUBMITTED
  rejected --> correction_required: replaced
```

- **Issuing** validates, classifies, calculates and freezes. Drafts are recalculated with the rules and rates of the day they are issued; nothing is ever recalculated afterwards.
- **Submission** sends the stored bytes, always with the same number and UUID. If an answer is lost, JoFotara replies `ALREADY_SUBMITTED` to the next attempt with the original QR code (guide v1.5, pp. 99 and 104), so repeating is safe.
- **Retries** follow after 30 s, 2 min, 10 min, 1 h, 4 h and 12 h. Then, or at once for wrong credentials and answers it does not understand, the event is marked failed and waits for `Outbox::retry()`.

## Corrections

| Case | What to do | Basis |
|---|---|---|
| Accepted invoice, goods or service returned | Credit note, by quantity | Guide v1.5, pp. 23 and 46 |
| Rejected invoice | `replaceRejected()`: a new invoice with a new number; the rejected one stays | Our design; the guide only says the invoice was not approved |
| Issued, never sent | `cancel()`, disabled by default | Not described in the guide; ask ISTD |
| Price reduction without a return | Not supported: the guide allows returns on quantities only | Ask ISTD |
| Extra charge (debit note) | Issue a normal new invoice | The guide defines no debit note |

## Payment status

Derived from the transactions on every read, never stored: `unpaid`, `partially_paid`, `paid`, `overpaid`, `partially_refunded`, `refunded`. The amount due is the invoice minus its credit notes. A refund returns money and does not reduce the invoice; a credit note reduces the invoice and does not return money. Usually both are needed.

## Events

Stored in the same transaction as the change they announce, handled by the worker, at least once: `InvoiceDraftCreated`, `InvoiceIssued`, `InvoiceSubmissionRequested`, `InvoiceSubmitted`, `InvoiceAccepted`, `InvoiceRejected`, `CreditNoteIssued`, `PaymentReceived`, `PaymentAllocated`, `PaymentReversed`, `PaymentRefunded`, `TaxRuleVersionCreated`, `TaxRuleApproved`.

Subscribe with `$engine->outbox->subscribe('InvoiceAccepted', 'send-to-customer', $handler)`. A handler that finished is not run again for the same event; one that was interrupted is, so it must tolerate repetition. Throwing a `ComplianceException` fails the event at once; any other exception is retried.

## Database

MySQL/MariaDB or SQLite; tested on MySQL 8.4 and SQLite. All tables start with `jofotara_`. Amounts are text, because SQLite would store decimals as floats. Times are UTC.

| Table | Content | Protection by triggers |
|---|---|---|
| `documents` | Status, number, UUID, counter, QR code | Frozen once issued; accepted is final; no deletion |
| `document_refs` | IDs in WHMCS, Odoo, ... | |
| `invoice_snapshots` | Snapshot, payload, hashes, signature | Append-only |
| `submission_attempts` | Every answer of JoFotara | Append-only |
| `invoice_corrections` | Links from corrections to originals | Append-only |
| `payment_transactions` | Payments, reversals and refunds | Append-only |
| `payment_allocations` | Part of a transaction that belongs to an invoice | Append-only |
| `tax_rule_versions` | Rules and their approval | Only the status moves forward |
| `exchange_rates` | Rates with source and reason | Append-only |
| `invoice_audit_events` | Signed chain of actions | Append-only |
| `outbox_events`, `processed_events` | Events and handled ones | |
| `sequences`, `migrations` | Counters and schema version | |

Refunds are rows of `payment_transactions` rather than a table of their own, because they take part in the same balance.

## Backward compatibility

- Nothing in the existing public API changed. The engine is new code under `src/Compliance`, and all earlier tests pass unmodified.
- No runtime dependency was added. The engine needs `ext-pdo`; the rest of the SDK does not.
- Requires PHP 8.3, like the SDK. An application on an older PHP version can use the HTTP gateway.

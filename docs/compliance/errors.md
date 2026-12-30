# Error reference

Refused operations throw `ComplianceException` with a stable `errorCode`. An invalid invoice throws `ValidationFailed`, which lists all findings in `issues`, each with a code, severity, message and path.

## Invoice findings

**Block issuing**

| Code | Meaning |
|---|---|
| `number_missing`, `lines_missing`, `line_description_missing`, `line_service_category_missing` | A required field is missing |
| `payment_kind_invalid`, `price_mode_invalid`, `date_invalid`, `date_in_future`, `line_id_invalid`, `delivery_country_invalid` | A field is not valid |
| `amount_invalid` | Not a non-negative decimal string with at most 9 decimals |
| `discount_too_large`, `total_not_positive` | The amounts make no sense |
| `currency_unsupported` | The company does not invoice in this currency |
| `exchange_rate_missing` | No rate for the tax date |
| `exchange_rate_date_invalid` | The provider returned a rate of another day or currency |
| `customer_country_invalid`, `customer_type_invalid`, `customer_registration_unknown`, `tax_registration_invalid` | Customer details needed for the classification |
| `tax_classification_missing` | No approved rule fits |
| `tax_classification_review` | A person must choose between rules |
| `tax_classification_reason_missing`, `tax_rule_not_usable`, `tax_rule_not_applicable` | The manual classification is not acceptable |
| `tax_treatment_unsupported` | The rule contradicts the company's registration |
| `transaction_types_mixed` | Split the lines into separate invoices |

**Block submission**: `jofotara_currency_unsupported`, `jofotara_category_missing`, `jofotara_mapping_failed` (JoFotara's own rules, such as a missing buyer name).

**Warnings**: `issue_date_past`, `supply_before_tax_date`, `currency_precision`.

## Refused operations

| Code | Meaning |
|---|---|
| `forbidden`, `actor_missing`, `role_unknown`, `roles_conflict` | Permissions |
| `origin_missing`, `origin_conflict`, `number_taken`, `reference_taken` | Another document has this key, number or reference |
| `document_not_found`, `status_invalid`, `not_submittable` | The document does not allow this now |
| `cancellation_disabled`, `correction_unsupported`, `correction_reason_missing` | Corrections |
| `original_not_accepted`, `original_incomplete`, `credit_lines_invalid`, `credit_quantity_invalid` | Credit notes |
| `payment_invalid`, `payment_not_found`, `payment_reference_taken`, `payment_document_invalid`, `payment_not_reversible`, `allocation_invalid`, `allocation_too_large`, `refund_too_large` | Payments |
| `exchange_rate_invalid`, `exchange_rate_reason_missing`, `currency_invalid` | Currencies |
| `tax_rule_invalid`, `tax_rule_not_found`, `tax_rule_status_invalid`, `tax_rule_self_approval`, `tax_rule_note_missing`, `tax_rule_format_unknown` | Tax rules |
| `snapshot_missing`, `snapshot_tampered`, `tax_rule_tampered` | **Stored data was changed or lost. Stop and investigate** |
| `jofotara_mapping_mismatch` | The document does not carry the calculated amounts |
| `submission_blocked` | JoFotara refused for a reason that retrying cannot fix, such as wrong credentials |
| `event_not_failed` | Only failed events can be retried |
| `supplier_invalid`, `integrity_key_weak`, `database_unsupported`, `rollback_refused` | Setup |
| `route_not_found`, `field_missing`, `unauthenticated`, `json_invalid`, `validation_failed`, `internal_error` | Gateway |

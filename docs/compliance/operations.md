# Operations

## Installing

Requires PHP 8.3 with `pdo_mysql` (or `pdo_sqlite`) and `curl`.

1. Create a database, and two users as described under [Database rights](#database-rights).
2. Set the environment variables used by `examples/compliance/bootstrap.php`:

| Variable | Content |
|---|---|
| `JOFOTARA_DB_DSN`, `JOFOTARA_DB_USER`, `JOFOTARA_DB_PASSWORD` | Database |
| `JOFOTARA_SUPPLIER_NAME`, `JOFOTARA_SUPPLIER_TAX_NUMBER`, `JOFOTARA_INCOME_SOURCE` | As registered with ISTD and JoFotara |
| `JOFOTARA_TAX_REGISTERED` | `yes` if registered for sales tax; decides between sales and income invoices |
| `JOFOTARA_CLIENT_ID`, `JOFOTARA_SECRET_KEY` | From the JoFotara portal |
| `JOFOTARA_INTEGRITY_KEY` | `php -r 'echo bin2hex(random_bytes(32));'`. Back it up separately: without it, stored invoices can no longer be verified |
| `JOFOTARA_CLIENTS` | Gateway clients, with the SHA-256 of each token |

3. Run `$engine->migrator->migrate()` as the owner of the schema. It can be repeated safely.
4. Import, review and approve tax rules, and record exchange rates.
5. Run `examples/compliance/worker.php` every minute.
6. Serve `examples/compliance/gateway.php` over HTTPS if other systems need it. Apache may need `CGIPassAuth On` for the token to arrive.

`Migrator::rollback()` removes the schema, but refuses once a document has been issued.

On MySQL with binary logging, creating triggers needs the `SUPER` privilege or `log_bin_trust_function_creators = 1`. If your application opens its own transaction around engine calls, use `READ COMMITTED`.

## Existing invoices

`InvoiceManager::importHistorical()` registers invoices sent before the engine existed, with what you know about them. They are marked `payload_only` or `summary_only`, never recalculated, and cannot be credited automatically. Missing tax rules and exchange rates stay missing.

## Connecting WHMCS and Odoo

1. Turn off any other JoFotara module in both.
2. Create a gateway client for each, with the roles `issuer` and `accountant`.
3. When an invoice is final: `POST /v1/invoices`, then `/issue`, then `/submit`. Show the amounts the engine returns, not your own calculation.
4. Use the key of the system where the sale started, in both systems.
5. Poll `GET /v1/invoices/{id}` until the status is `accepted`, then print the QR code on the invoice.
6. Report payments to `/v1/payments` with the payment provider's reference. A repeated report is recognized by it.

JoFotara offers no webhooks, so there is none to verify.

## Security

| Role | May |
|---|---|
| `issuer` | Draft, issue, submit, correct |
| `accountant` | Record payments and exchange rates, reconcile |
| `tax_author` | Write tax rules |
| `tax_approver` | Approve them; cannot be combined with `issuer` |
| `auditor` | Read snapshots, audit trail and reconciliation |
| `worker` | Process events |

The engine trusts the application to say who the actor is. Through the gateway the actor is the connected system, not the person using it.

### Database rights

Triggers stop changes to issued data, but whoever owns the tables can drop the triggers. Run migrations as an owner, and the application as a user with only:

```sql
GRANT SELECT, INSERT, UPDATE ON jofotara.* TO 'jofotara_app'@'...';
```

### Threat model

| Threat | Protection | Limit |
|---|---|---|
| Bug or user editing an issued invoice | No such operation; triggers | |
| Someone with SQL access | Triggers; signature check on every read | An owner can drop triggers. The change is detected, not prevented |
| Someone replacing data and hash together | Signature with a key outside the database | Not if they also have the integrity key |
| Deleted audit entries | Signed chain and counter | Entries cut off the end, together with the counter, are noticed only by comparing `AuditLogger::head()` with a copy stored elsewhere. Export it daily |
| Whole database restored to an earlier state | Same comparison | |
| Leaked gateway token | HTTPS, one token per system, roles | Rotate it by replacing the hash |
| Secrets in logs | Credentials are never stored, audited or dumped; the audit trail has no customer data | Your web server must not log the `Authorization` header |

A hash alone proves nothing against someone who can rewrite it. That is why the signature and restricted rights matter.

Snapshots and JoFotara answers contain customer data and are stored unencrypted. Use encrypted storage and backups. Note that they cannot be deleted for one customer.

## Monitoring

- `outbox->events('failed')`: submissions that need a person.
- `reconciliation->report()`: must have no discrepancies. It reports and never corrects.
- `audit->verify()`: must be valid.

## Testing

```bash
vendor/bin/pest --no-coverage            # everything, on SQLite
vendor/bin/pest --no-coverage tests/Compliance

# The same on MySQL, plus the test with eight competing processes.
# Drops and recreates a database called jofotara_test on that server.
JOFOTARA_TEST_DSN='mysql:host=127.0.0.1' JOFOTARA_TEST_USER=root JOFOTARA_TEST_PASSWORD=... vendor/bin/pest --no-coverage tests/Compliance
```

JoFotara is always simulated in the tests. Its real answers must be confirmed once you have credentials for a test.

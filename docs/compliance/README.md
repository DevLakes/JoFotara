# Compliance engine

One place that calculates Jordanian sales tax, stores what was invoiced and submits it to JoFotara. WHMCS, Odoo and other applications send it their invoice data and keep what it returns; they do not calculate tax or contact JoFotara themselves.

**Scope**

- One tax jurisdiction: Jordan. Rules for any other jurisdiction are refused.
- One e-invoicing system: JoFotara.
- Customers can be anywhere. Their country is an input to the *Jordanian* classification.
- Invoices can be in any ISO 4217 currency the company enables. JoFotara itself accepts 18.
- Accounting and tax reporting are in JOD.
- No foreign tax is calculated, and no foreign compliance is performed.

> **Status: not verified as legally compliant.** No tax rule is active until someone in your company approves it, and nothing has been tested against the live JoFotara API. Read [tax-rules.md](tax-rules.md) first.

| Document | Content |
|---|---|
| [architecture.md](architecture.md) | Audit, diagram, components, lifecycles, database, compatibility |
| [tax-rules.md](tax-rules.md) | Legal research, the seven service cases, questions for ISTD, managing rules |
| [currencies.md](currencies.md) | Currencies, exchange rates, rounding, JoFotara representation |
| [operations.md](operations.md) | Installing, configuration, deployment, security and threat model, testing |
| [api-reference.md](api-reference.md) | PHP and HTTP interface, invoice format |
| [errors.md](errors.md) | Every error code |

Try it without a database server or credentials: `php examples/compliance/invoices.php`. The payloads it produces are in [samples](samples).

The simple `JoFotaraService` described in the main README still works as before and needs none of this.

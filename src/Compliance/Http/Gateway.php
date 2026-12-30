<?php

namespace JBadarneh\JoFotara\Compliance\Http;

use Closure;
use JBadarneh\JoFotara\Compliance\ComplianceEngine;
use JBadarneh\JoFotara\Compliance\Money\ExchangeRate;
use JBadarneh\JoFotara\Compliance\Support\Actor;
use JBadarneh\JoFotara\Compliance\Support\ComplianceException;
use JBadarneh\JoFotara\Compliance\Support\Issue;
use JBadarneh\JoFotara\Compliance\Support\ValidationFailed;
use JsonException;
use Throwable;

/**
 * JSON API over the engine, for applications that are not PHP or run elsewhere,
 * such as Odoo and WHMCS. Framework independent: pass it a request, send what it
 * returns. Serve it over HTTPS only.
 *
 * Each connected system has its own token and roles. Everything it does is
 * audited under its client ID.
 */
final class Gateway
{
    private const NOT_FOUND = ['document_not_found', 'tax_rule_not_found', 'payment_not_found', 'route_not_found'];

    /**
     * @param  array<string, array{token_sha256: string, roles: list<string>}>  $clients  By client ID. Tokens must be random, at least 32 characters.
     * @param  Closure(Throwable): void|null  $onError  Receives unexpected errors, which the caller only sees as internal_error
     */
    public function __construct(private readonly ComplianceEngine $engine, private readonly array $clients, private readonly ?Closure $onError = null) {}

    /**
     * @param  string|null  $authorization  The Authorization header: "Bearer <client id>:<token>"
     * @param  array<string, mixed>  $query
     * @return array{int, array<string, mixed>} HTTP status and JSON body
     */
    public function handle(string $method, string $path, ?string $authorization, string $body = '', array $query = []): array
    {
        $actor = $this->authenticate($authorization);
        if (! $actor) {
            return [401, ['error' => ['code' => 'unauthenticated', 'message' => 'Unknown client or token']]];
        }

        try {
            $data = $body === '' ? [] : json_decode($body, true, 64, JSON_THROW_ON_ERROR);
            if (! is_array($data)) {
                throw new JsonException;
            }

            return [200, ['data' => $this->route($actor, $method, explode('/', trim($path, '/')), $data, $query)]];
        } catch (JsonException) {
            return [400, ['error' => ['code' => 'json_invalid', 'message' => 'The body must be a JSON object']]];
        } catch (ValidationFailed $e) {
            return [422, ['error' => ['code' => $e->errorCode, 'message' => 'The document is not valid', 'issues' => array_map(fn (Issue $issue) => $issue->toArray(), $e->issues)]]];
        } catch (ComplianceException $e) {
            $status = match (true) {
                $e->errorCode === 'forbidden' => 403,
                in_array($e->errorCode, self::NOT_FOUND, true) => 404,
                default => 409,
            };

            return [$status, ['error' => ['code' => $e->errorCode, 'message' => $e->getMessage()]]];
        } catch (Throwable $e) {
            $this->onError && ($this->onError)($e);

            // Details stay on the server: they may contain customer data or SQL
            return [500, ['error' => ['code' => 'internal_error', 'message' => 'The request could not be processed']]];
        }
    }

    private function authenticate(?string $authorization): ?Actor
    {
        if (! preg_match('/^Bearer ([\w.-]+):(\S+)$/D', (string) $authorization, $m)) {
            return null;
        }

        $client = $this->clients[$m[1]] ?? null;
        $valid = hash_equals($client['token_sha256'] ?? str_repeat('0', 64), hash('sha256', $m[2]));

        return $client && $valid ? new Actor($m[1], $client['roles']) : null;
    }

    private function route(Actor $actor, string $method, array $path, array $data, array $query): mixed
    {
        $engine = $this->engine;
        $id = (int) ($path[2] ?? 0);
        $text = fn (string $field): string => is_string($data[$field] ?? null) && $data[$field] !== ''
            ? $data[$field]
            : throw new ComplianceException('field_missing', "'$field' is required and must be a string");
        $list = fn (string $field): array => is_array($data[$field] ?? null) ? $data[$field] : [];

        return match ($method.' /'.implode('/', array_map(fn (string $part) => ctype_digit($part) ? '#' : $part, ($path[1] ?? '') === 'tax-rules' ? array_slice($path, 0, 2) : $path))) {
            'POST /v1/preview' => $this->preview($actor, $list('invoice')),
            'POST /v1/invoices' => $this->document($actor, $engine->invoices->draft($actor, $text('origin_key'), $list('invoice'), $list('refs'))['id']),
            'PUT /v1/invoices/#' => $this->document($actor, $engine->invoices->updateDraft($actor, $id, $list('invoice'))['id']),
            'POST /v1/invoices/#/issue' => $this->document($actor, $engine->invoices->issue($actor, $id, ($data['without_submission'] ?? false) === true)['id']),
            'POST /v1/invoices/#/submit' => $this->document($actor, $engine->invoices->requestSubmission($actor, $id)['id']),
            'POST /v1/invoices/#/replace' => $this->document($actor, $engine->invoices->replaceRejected($actor, $id, $text('origin_key'), $list('invoice'), $text('reason'))['id']),
            'POST /v1/invoices/#/credit-notes' => $this->document($actor, $engine->creditNotes->issue($actor, $id, $text('origin_key'), $text('number'), $list('quantities'), $text('reason'))['id']),
            'GET /v1/invoices/#' => $this->document($actor, $id),
            'GET /v1/invoices' => $this->document($actor, ($engine->documents->findByOrigin((string) ($query['origin_key'] ?? ''))
                ?? $engine->documents->findByRef((string) ($query['system'] ?? ''), (string) ($query['ref'] ?? ''))
                ?? throw new ComplianceException('document_not_found', 'No document has this origin or reference'))['id']),
            'GET /v1/invoices/#/snapshot' => $engine->snapshots->export($actor, $id),
            'GET /v1/invoices/#/audit' => $engine->audit->entries($actor, $id),
            'POST /v1/payments' => ['id' => $engine->payments->record($actor, $list('payment'), $list('allocations'))],
            'POST /v1/payments/#/allocations' => $this->allocate($actor, $id, $data),
            'POST /v1/payments/#/reverse' => ['id' => $engine->payments->reverse($actor, $id, $text('reference'), $text('date'), $text('reason'))],
            'POST /v1/payments/#/refund' => ['id' => $engine->payments->refund($actor, $id, $text('amount'), $text('reference'), $text('date'), $text('reason'), is_int($data['document_id'] ?? null) ? $data['document_id'] : null)],
            'POST /v1/exchange-rates' => $this->recordRate($actor, $text('currency'), $text('jod_per_unit'), $text('date'), $text('source'), $data['reason'] ?? null),
            'GET /v1/reconciliation' => $engine->reconciliation->report($actor),
            'GET /v1/tax-rules', 'POST /v1/tax-rules' => $this->taxRules($actor, $method, array_slice($path, 2), $data),
            default => throw new ComplianceException('route_not_found', 'There is no such endpoint'),
        };
    }

    private function preview(Actor $actor, array $invoice): array
    {
        $result = $this->engine->invoices->preview($actor, $invoice);

        return ['issues' => array_map(fn (Issue $issue) => $issue->toArray(), $result['issues']), 'content' => $result['content']];
    }

    /**
     * What a connected system stores about a document
     */
    private function document(Actor $actor, int $id): array
    {
        $actor->authorize('document.read');
        $document = $this->engine->documents->get($id);
        $full = $document['status'] !== 'draft' && $document['information_level'] === 'full';
        $content = $full ? $this->engine->snapshots->read($id)['snapshot']['document'] : null;

        return [
            'id' => $id,
            'kind' => $document['kind'],
            'origin_key' => $document['origin_key'],
            'refs' => $this->engine->documents->refs($id),
            'number' => $document['number'],
            'uuid' => $document['uuid'],
            'status' => $document['status'],
            'issue_date' => $document['issue_date'],
            'jofotara_number' => $document['jofotara_number'],
            'qr_code' => $document['qr_code'],
            'currency' => $content['currency'] ?? null,
            'exchange_rate' => $content['exchange_rate'] ?? null,
            'amounts' => $content['commercial'] ?? null,
            'jod' => $content['jod'] ?? null,
            'lines' => array_map(fn (array $line) => array_intersect_key($line, array_flip(['id', 'description', 'quantity', 'taxable', 'tax', 'total', 'tax_rate', 'tax_category'])), $content['lines'] ?? []),
            'corrections' => $this->engine->documents->corrections($id),
            'payment' => $full && $document['kind'] === 'invoice' ? $this->engine->payments->position($id) : null,
        ];
    }

    private function allocate(Actor $actor, int $paymentId, array $data): array
    {
        $documentId = is_int($data['document_id'] ?? null) ? $data['document_id'] : throw new ComplianceException('field_missing', "'document_id' is required and must be a number");
        $this->engine->payments->allocate($actor, $paymentId, $documentId, is_array($data['amount'] ?? null) ? $data['amount'] : (string) ($data['amount'] ?? ''));

        return $this->engine->payments->position($documentId);
    }

    private function recordRate(Actor $actor, string $currency, string $rate, string $date, string $source, mixed $reason): array
    {
        $this->engine->exchangeRates->record($actor, new ExchangeRate($currency, $rate, $date, $source), is_string($reason) ? $reason : null);

        return $this->engine->exchangeRates->rateOn($currency, $date)->toArray();
    }

    /**
     * GET  tax-rules                              all versions
     * POST tax-rules                              new version
     * POST tax-rules/{id}/{version}/{action}      submit-review | approve | archive
     */
    private function taxRules(Actor $actor, string $method, array $path, array $data): array
    {
        $rules = $this->engine->taxRules;
        $today = gmdate('Y-m-d');
        $show = fn ($rule) => ['version' => $rule->version, 'status' => $rule->statusOn($today), 'created_by' => $rule->createdBy, 'approved_by' => $rule->approvedBy] + $rule->definition;

        if ($method === 'GET' && $path === []) {
            $actor->authorize('tax_rule.read');

            return array_map($show, $rules->all());
        }
        if ($method === 'POST' && $path === []) {
            return $show($rules->create($actor, $data));
        }
        if ($method === 'POST' && count($path) === 3) {
            [$ruleId, $version, $action] = $path;

            return $show(match ($action) {
                'submit-review' => $rules->submitForReview($actor, $ruleId, (int) $version),
                'approve' => $rules->approve($actor, $ruleId, (int) $version, (string) ($data['note'] ?? '')),
                'archive' => $rules->archive($actor, $ruleId, (int) $version),
                default => throw new ComplianceException('route_not_found', 'There is no such endpoint'),
            });
        }

        throw new ComplianceException('route_not_found', 'There is no such endpoint');
    }
}

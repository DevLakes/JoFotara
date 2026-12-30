<?php

namespace JBadarneh\JoFotara\Compliance\Invoice;

use Composer\InstalledVersions;
use JBadarneh\JoFotara\Compliance\Storage\AuditLogger;
use JBadarneh\JoFotara\Compliance\Storage\Database;
use JBadarneh\JoFotara\Compliance\Storage\Outbox;
use JBadarneh\JoFotara\Compliance\Submission\JoFotaraPayloadMapper;
use JBadarneh\JoFotara\Compliance\Support\Actor;
use JBadarneh\JoFotara\Compliance\Support\ComplianceException;
use JBadarneh\JoFotara\Compliance\Support\Decimal;
use JBadarneh\JoFotara\Compliance\Support\Issue;
use JBadarneh\JoFotara\Compliance\Support\Json;
use JBadarneh\JoFotara\Compliance\Support\ValidationFailed;

/**
 * Invoice lifecycle:
 *
 *   draft -> issued -> pending_submission -> submitted -> accepted
 *                                                      -> rejected -> correction_required
 *
 * Knows nothing about payments, and nothing about payments calls it.
 */
final class InvoiceManager
{
    private const SNAPSHOT_SCHEMA = 1;

    public function __construct(
        private readonly Database $db,
        private readonly InvoiceRepository $documents,
        private readonly InvoiceValidator $validator,
        private readonly InvoiceCalculator $calculator,
        private readonly InvoiceSnapshotManager $snapshots,
        private readonly JoFotaraPayloadMapper $mapper,
        private readonly AuditLogger $audit,
        private readonly Outbox $outbox,
        private readonly bool $allowCancellation = false,
    ) {}

    /**
     * Validate and calculate without storing anything
     *
     * @param  array<string, mixed>  $data
     * @return array{issues: list<Issue>, content: array<string, mixed>|null}
     */
    public function preview(Actor $actor, array $data): array
    {
        $actor->authorize('document.draft');

        return $this->validator->evaluate($data, $this->db->today());
    }

    /**
     * Create a draft, or return the document this origin already has
     *
     * @param  array<string, mixed>  $data  See docs/compliance/api-reference.md
     * @param  array<string, string>  $refs  IDs of the invoice in connected systems, e.g. ['whmcs' => '1042']
     * @return array<string, mixed>
     */
    public function draft(Actor $actor, string $originKey, array $data, array $refs = []): array
    {
        $actor->authorize('document.draft');

        return $this->db->transaction(function () use ($actor, $originKey, $data, $refs) {
            [$document, $created] = $this->documents->create('invoice', $originKey, $data, $actor->id);
            if ($created) {
                $this->announce('InvoiceDraftCreated', 'document.draft_created', $actor, $document['id']);
            }
            foreach ($refs as $system => $ref) {
                $this->documents->link($document['id'], $system, (string) $ref);
            }

            return $document;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function updateDraft(Actor $actor, int $id, array $data): array
    {
        $actor->authorize('document.draft');

        return $this->db->transaction(function () use ($actor, $id, $data) {
            $json = Json::encode($data);
            $this->documents->transition($id, ['draft'], 'draft', [
                'number' => trim((string) ($data['number'] ?? '')) ?: throw new ComplianceException('origin_missing', 'A document needs a number'),
                'draft' => $json,
                'draft_hash' => hash('sha256', $json),
            ]);
            $this->audit->record('document.draft_updated', $actor, [], $id);

            return $this->documents->get($id);
        });
    }

    /**
     * Freeze the document: assign its counter, store the snapshot and the JoFotara
     * payload. Issuing twice returns the issued document.
     *
     * @param  bool  $withoutSubmission  Accept a document that JoFotara cannot take, e.g. in an unsupported currency
     * @return array<string, mixed>
     *
     * @throws ValidationFailed
     */
    public function issue(Actor $actor, int $id, bool $withoutSubmission = false): array
    {
        $actor->authorize('document.issue');

        return $this->db->transaction(function () use ($actor, $id, $withoutSubmission) {
            $document = $this->documents->get($id, lock: true);
            if ($document['status'] !== 'draft') {
                return $document;
            }

            ['issues' => $issues, 'content' => $content] = $this->validator->evaluate($document['draft'], $this->db->today());
            $submittable = ! array_filter($issues, fn (Issue $issue) => $issue->severity === Issue::BLOCKS_SUBMISSION);
            if ($content === null || (! $submittable && ! $withoutSubmission)) {
                throw new ValidationFailed($issues);
            }

            return $this->freeze($actor, $document, $content, $submittable, array_map(fn (Issue $issue) => $issue->toArray(), $issues));
        });
    }

    /**
     * Ask for the document to be sent. The outbox worker does the sending.
     *
     * @return array<string, mixed>
     */
    public function requestSubmission(Actor $actor, int $id): array
    {
        $actor->authorize('document.submit');

        return $this->db->transaction(function () use ($actor, $id) {
            $document = $this->documents->get($id, lock: true);
            if (in_array($document['status'], ['pending_submission', 'submitted', 'accepted'], true)) {
                return $document;
            }
            if ($document['status'] === 'issued' && $this->snapshots->read($id)['payload'] === null) {
                throw new ComplianceException('not_submittable', 'This document was issued without a JoFotara payload');
            }

            $this->documents->transition($id, ['issued'], 'pending_submission');
            $this->announce('InvoiceSubmissionRequested', 'document.submission_requested', $actor, $id);

            return $this->documents->get($id);
        });
    }

    /**
     * Withdraw an issued document that was never sent. Disabled by default: the
     * JoFotara guide describes no cancellation, only credit notes.
     *
     * @return array<string, mixed>
     */
    public function cancel(Actor $actor, int $id, string $reason): array
    {
        $actor->authorize('document.correct');
        if (! $this->allowCancellation) {
            throw new ComplianceException('cancellation_disabled', 'Cancellation is not enabled; use a credit note');
        }

        return $this->db->transaction(function () use ($actor, $id, $reason) {
            $this->documents->get($id, lock: true);
            $this->documents->transition($id, ['issued'], 'cancelled');
            $this->audit->record('document.cancelled', $actor, ['reason' => $reason], $id);

            return $this->documents->get($id);
        });
    }

    /**
     * Start a new invoice in place of one JoFotara rejected. The rejected one is
     * kept as it is, and the replacement needs its own number.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function replaceRejected(Actor $actor, int $rejectedId, string $originKey, array $data, string $reason): array
    {
        $actor->authorize('document.correct');

        return $this->db->transaction(function () use ($actor, $rejectedId, $originKey, $data, $reason) {
            $rejected = $this->documents->get($rejectedId, lock: true);
            if ($rejected['kind'] !== 'invoice') {
                throw new ComplianceException('correction_unsupported', 'Only an invoice can be replaced; issue a new credit note instead');
            }
            [$document, $created] = $this->documents->create('invoice', $originKey, $data, $actor->id);
            if ($created) {
                $this->documents->transition($rejectedId, ['rejected'], 'correction_required');
                $this->addCorrection($actor, $document['id'], $rejectedId, 'replacement', $reason);
                $this->announce('InvoiceDraftCreated', 'document.draft_created', $actor, $document['id']);
            }

            return $document;
        });
    }

    /**
     * Register a document issued before this engine existed. Only what is known is
     * stored; nothing is recalculated or filled in.
     *
     * @param  array{number: string, uuid: string, issue_date: string, jofotara_number?: string|null, qr_code?: string|null}  $facts
     * @param  string|null  $payload  The XML that was sent, if it was kept
     * @return array<string, mixed>
     */
    public function importHistorical(Actor $actor, string $originKey, array $facts, ?string $payload = null): array
    {
        $actor->authorize('document.issue');

        return $this->db->transaction(function () use ($actor, $originKey, $facts, $payload) {
            if ($existing = $this->documents->findByOrigin($originKey)) {
                return $existing;
            }
            $json = Json::encode($facts);
            $now = $this->db->timestamp();
            $level = $payload === null ? 'summary_only' : 'payload_only';
            $id = $this->db->insert('jofotara_documents', [
                'kind' => 'invoice',
                'origin_key' => $originKey,
                'number' => $facts['number'],
                'uuid' => $facts['uuid'],
                'status' => 'accepted',
                'draft' => $json,
                'draft_hash' => hash('sha256', $json),
                'issue_date' => $facts['issue_date'],
                'jofotara_number' => $facts['jofotara_number'] ?? null,
                'qr_code' => $facts['qr_code'] ?? null,
                'information_level' => $level,
                'created_by' => $actor->id,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $this->snapshots->store($id, ['schema' => self::SNAPSHOT_SCHEMA, 'information_level' => $level, 'facts' => $facts], $payload);
            $this->audit->record('document.imported', $actor, ['information_level' => $level], $id);

            return $this->documents->get($id);
        });
    }

    /**
     * @internal Shared with CreditNoteManager
     *
     * @param  array<string, mixed>  $content
     * @param  list<array<string, mixed>>  $findings
     * @return array<string, mixed>
     */
    public function freeze(Actor $actor, array $document, array $content, bool $submittable, array $findings): array
    {
        $icv = $this->db->nextInSequence('icv');
        $issuedAt = $this->db->timestamp();
        $content = ['uuid' => $document['uuid'], 'icv' => $icv] + $content;
        $payload = $submittable ? $this->mapper->toXml($content) : null;

        $this->snapshots->store($document['id'], [
            'schema' => self::SNAPSHOT_SCHEMA,
            'information_level' => 'full',
            'engine_version' => InvoiceCalculator::VERSION,
            'sdk_version' => self::sdkVersion(),
            'issued_at' => $issuedAt,
            'issued_by' => $actor->id,
            'findings' => $findings,
            'document' => $content,
        ], $payload);
        $this->documents->transition($document['id'], ['draft'], 'issued', [
            'icv' => $icv,
            'issue_date' => $content['issue_date'],
            'issued_at' => $issuedAt,
            'issued_by' => $actor->id,
        ]);

        $hash = $this->snapshots->read($document['id'])['snapshot_hash'];
        $this->announce($content['kind'] === 'credit_note' ? 'CreditNoteIssued' : 'InvoiceIssued', 'document.issued', $actor, $document['id'], ['snapshot_hash' => $hash]);

        return $this->documents->get($document['id']);
    }

    /**
     * @internal Shared with CreditNoteManager
     */
    public function addCorrection(Actor $actor, int $documentId, int $originalId, string $kind, string $reason): void
    {
        if (trim($reason) === '') {
            throw new ComplianceException('correction_reason_missing', 'A correction needs a reason');
        }

        $this->db->insert('jofotara_invoice_corrections', [
            'document_id' => $documentId,
            'original_id' => $originalId,
            'kind' => $kind,
            'reason' => $reason,
            'created_by' => $actor->id,
            'created_at' => $this->db->timestamp(),
        ]);
        $this->audit->record('document.correction_added', $actor, ['kind' => $kind, 'correction_id' => $documentId], $originalId);
    }

    /**
     * Reproduce the amounts of an issued document from its snapshot alone
     *
     * @return array<string, mixed>
     */
    public function recalculate(array $content): array
    {
        $credit = $content['kind'] === 'credit_note';
        $amounts = $this->calculator->calculate(
            // A credit note takes over the net prices of the original
            array_map(fn (array $line) => $credit ? ['unit_price' => $line['net_unit_price'], 'discount' => $line['net_discount']] + $line : $line, $content['lines']),
            $content['currency'],
            $content['exchange_rate']['jod_per_unit'],
            ! $credit && $content['price_mode'] === 'inclusive'
        );

        if ($credit) {
            // The last credit note takes the remaining rounding of the original
            $payable = Decimal::of($content['commercial']['payable']);
            $total = fn (string $key) => Decimal::of($amounts['totals'][$key]);
            $amounts['commercial'] = $this->calculator->commercial($total('tax'), $total('total'), $payable, $content['currency']);
            $amounts['jod'] = $this->calculator->jod($total('taxable'), $total('tax'), $payable, Decimal::of($content['exchange_rate']['jod_per_unit']));
        }

        return $amounts;
    }

    private function announce(string $event, string $action, Actor $actor, int $documentId, array $details = []): void
    {
        $this->audit->record($action, $actor, $details, $documentId);
        // Everything about one document shares a correlation ID
        $this->outbox->add($event, $details, $documentId, "document-$documentId");
    }

    private static function sdkVersion(): string
    {
        $package = 'jafar-albadarneh/jofotara';

        return class_exists(InstalledVersions::class) && InstalledVersions::isInstalled($package)
            ? InstalledVersions::getPrettyVersion($package).'@'.substr((string) InstalledVersions::getReference($package), 0, 12)
            : 'unknown';
    }
}

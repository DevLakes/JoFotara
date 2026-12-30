<?php

namespace JBadarneh\JoFotara\Compliance\Invoice;

use JBadarneh\JoFotara\Compliance\Storage\Database;
use JBadarneh\JoFotara\Compliance\Support\ComplianceException;
use JBadarneh\JoFotara\Compliance\Support\Json;
use JBadarneh\JoFotara\Compliance\Support\Uuid;

/**
 * Documents and their references in other systems
 *
 * A sale has one origin_key, whichever application reports it. WHMCS and Odoo
 * must use the same key for the same invoice; the second one gets the existing
 * document back instead of creating another.
 */
final class InvoiceRepository
{
    public const STATUSES = ['draft', 'issued', 'pending_submission', 'submitted', 'accepted', 'rejected', 'correction_required', 'cancelled'];

    public function __construct(private readonly Database $db) {}

    /**
     * @param  array<string, mixed>  $draft
     * @return array{array<string, mixed>, bool} The document, and whether it was created now
     */
    public function create(string $kind, string $originKey, array $draft, string $actorId): array
    {
        if (trim($originKey) === '' || trim((string) ($draft['number'] ?? '')) === '') {
            throw new ComplianceException('origin_missing', 'A document needs an origin_key and a number');
        }

        $json = Json::encode($draft);
        $hash = hash('sha256', $json);

        if ($existing = $this->findByOrigin($originKey)) {
            if ($existing['kind'] !== $kind || $existing['draft_hash'] !== $hash) {
                throw new ComplianceException('origin_conflict', "Origin '$originKey' already has document {$existing['number']} with different content");
            }

            return [$existing, false];
        }

        if ($this->db->one('SELECT id FROM jofotara_documents WHERE number = ?', [$draft['number']])) {
            throw new ComplianceException('number_taken', "Number '{$draft['number']}' is used by another document");
        }

        $id = $this->db->insert('jofotara_documents', [
            'kind' => $kind,
            'origin_key' => $originKey,
            'number' => $draft['number'],
            'uuid' => Uuid::v4(),
            'status' => 'draft',
            'draft' => $json,
            'draft_hash' => $hash,
            'information_level' => 'full',
            'created_by' => $actorId,
            'created_at' => $this->db->timestamp(),
            'updated_at' => $this->db->timestamp(),
        ]);

        return [$this->get($id), true];
    }

    /**
     * @return array<string, mixed>
     */
    public function get(int $id, bool $lock = false): array
    {
        return $this->hydrate($this->db->one('SELECT * FROM jofotara_documents WHERE id = ?'.($lock ? $this->db->forUpdate() : ''), [$id]))
            ?? throw new ComplianceException('document_not_found', "Document $id does not exist");
    }

    public function findByOrigin(string $originKey): ?array
    {
        return $this->hydrate($this->db->one('SELECT * FROM jofotara_documents WHERE origin_key = ?', [$originKey]));
    }

    public function findByRef(string $system, string $ref): ?array
    {
        return $this->hydrate($this->db->one('SELECT d.* FROM jofotara_documents d JOIN jofotara_document_refs r ON r.document_id = d.id WHERE r.system_name = ? AND r.ref = ?', [$system, $ref]));
    }

    /**
     * Record the ID another application uses for this document
     */
    public function link(int $id, string $system, string $ref): void
    {
        $existing = $this->db->one('SELECT document_id FROM jofotara_document_refs WHERE system_name = ? AND ref = ?', [$system, $ref]);
        if ($existing === null) {
            $this->db->insert('jofotara_document_refs', ['system_name' => $system, 'ref' => $ref, 'document_id' => $id]);
        } elseif ((int) $existing['document_id'] !== $id) {
            throw new ComplianceException('reference_taken', "$system reference '$ref' belongs to another document");
        }
    }

    /**
     * @return array<string, string>
     */
    public function refs(int $id): array
    {
        return array_column($this->db->all('SELECT system_name, ref FROM jofotara_document_refs WHERE document_id = ? ORDER BY system_name', [$id]), 'ref', 'system_name');
    }

    /**
     * Move a document from one of the given states to another, atomically
     *
     * @param  list<string>  $from
     * @param  array<string, mixed>  $changes
     */
    public function transition(int $id, array $from, string $to, array $changes = []): void
    {
        $changes += ['status' => $to, 'updated_at' => $this->db->timestamp()];
        $changed = $this->db->execute(
            'UPDATE jofotara_documents SET '.implode(', ', array_map(fn ($column) => "$column = ?", array_keys($changes)))
                .' WHERE id = ? AND status IN ('.implode(', ', array_fill(0, count($from), '?')).')',
            [...array_values($changes), $id, ...$from]
        );

        if ($changed !== 1) {
            throw new ComplianceException('status_invalid', "Document $id is '{$this->get($id)['status']}' and cannot become '$to'");
        }
    }

    /**
     * Corrections of a document, with their current status
     *
     * @return list<array<string, mixed>>
     */
    public function corrections(int $originalId): array
    {
        return array_map(fn (array $row) => ['id' => (int) $row['document_id']] + $row, $this->db->all(
            'SELECT c.document_id, c.kind, c.reason, d.number, d.status FROM jofotara_invoice_corrections c JOIN jofotara_documents d ON d.id = c.document_id WHERE c.original_id = ? ORDER BY c.id',
            [$originalId]
        ));
    }

    /**
     * IDs of the credit notes that count against a document
     *
     * @return list<int>
     */
    public function effectiveCreditNotes(int $originalId): array
    {
        return array_column(array_filter($this->corrections($originalId), fn (array $correction) => $correction['kind'] === 'credit_note'
            && ! in_array($correction['status'], ['draft', 'rejected', 'correction_required', 'cancelled'], true)), 'id');
    }

    private function hydrate(?array $row): ?array
    {
        if ($row === null) {
            return null;
        }

        return ['id' => (int) $row['id'], 'icv' => $row['icv'] === null ? null : (int) $row['icv'], 'draft' => Json::decode($row['draft'])] + $row;
    }
}

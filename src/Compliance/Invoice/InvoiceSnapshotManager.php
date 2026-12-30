<?php

namespace JBadarneh\JoFotara\Compliance\Invoice;

use JBadarneh\JoFotara\Compliance\Storage\AuditLogger;
use JBadarneh\JoFotara\Compliance\Storage\Database;
use JBadarneh\JoFotara\Compliance\Support\Actor;
use JBadarneh\JoFotara\Compliance\Support\ComplianceException;
use JBadarneh\JoFotara\Compliance\Support\Json;

/**
 * Stores what was issued, once, and proves on every read that it is unchanged:
 * a SHA-256 hash of the snapshot and of the payload, and a signature over both
 * made with a key that is not in the database.
 */
final class InvoiceSnapshotManager
{
    public function __construct(private readonly Database $db, private readonly AuditLogger $signer) {}

    public function store(int $documentId, array $snapshot, ?string $payload): void
    {
        $json = Json::encode($snapshot);
        $hash = hash('sha256', $json);
        $payloadHash = $payload === null ? null : hash('sha256', $payload);

        $this->db->insert('jofotara_invoice_snapshots', [
            'document_id' => $documentId,
            'snapshot' => $json,
            'snapshot_hash' => $hash,
            'snapshot_signature' => $this->sign($documentId, $hash, $payloadHash),
            'payload' => $payload,
            'payload_hash' => $payloadHash,
            'created_at' => $this->db->timestamp(),
        ]);
    }

    /**
     * Full snapshot for a person; the access is audited
     *
     * @return array{snapshot: array<string, mixed>, snapshot_hash: string, payload: string|null, payload_hash: string|null}
     */
    public function export(Actor $actor, int $documentId): array
    {
        $actor->authorize('snapshot.read');
        $stored = $this->read($documentId);
        $this->signer->record('snapshot.exported', $actor, ['snapshot_hash' => $stored['snapshot_hash']], $documentId);

        return $stored;
    }

    /**
     * @internal Verified read for the engine itself
     *
     * @return array{snapshot: array<string, mixed>, snapshot_hash: string, payload: string|null, payload_hash: string|null}
     */
    public function read(int $documentId): array
    {
        $row = $this->db->one('SELECT * FROM jofotara_invoice_snapshots WHERE document_id = ?', [$documentId])
            ?? throw new ComplianceException('snapshot_missing', "Document $documentId has no snapshot");

        $hash = hash('sha256', $row['snapshot']);
        $payloadHash = $row['payload'] === null ? null : hash('sha256', $row['payload']);

        if ($hash !== $row['snapshot_hash'] || $payloadHash !== $row['payload_hash']
            || ! hash_equals($this->sign($documentId, $hash, $payloadHash), $row['snapshot_signature'])) {
            throw new ComplianceException('snapshot_tampered', "The stored snapshot of document $documentId does not match its hash or signature");
        }

        return [
            'snapshot' => Json::decode($row['snapshot']),
            'snapshot_hash' => $hash,
            'payload' => $row['payload'],
            'payload_hash' => $payloadHash,
        ];
    }

    private function sign(int $documentId, string $hash, ?string $payloadHash): string
    {
        return $this->signer->sign("snapshot|$documentId|$hash|$payloadHash");
    }
}

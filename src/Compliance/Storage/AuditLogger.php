<?php

namespace JBadarneh\JoFotara\Compliance\Storage;

use JBadarneh\JoFotara\Compliance\Support\Actor;
use JBadarneh\JoFotara\Compliance\Support\ComplianceException;
use JBadarneh\JoFotara\Compliance\Support\Json;

/**
 * Append-only audit trail. Each entry is signed over the previous one, so a
 * changed, removed or reordered entry is detected by verify().
 *
 * The signature uses the integrity key, which lives outside the database: someone
 * with database access alone cannot rebuild a valid chain. Entries cut off the
 * end can only be noticed by comparing head() with a copy kept elsewhere.
 */
final class AuditLogger
{
    public function __construct(private readonly Database $db, private readonly string $integrityKey) {}

    /**
     * Details must not contain credentials or customer data.
     */
    public function record(string $action, Actor $actor, array $details = [], ?int $documentId = null): void
    {
        $this->db->transaction(function () use ($action, $actor, $details, $documentId) {
            $sequence = $this->db->nextInSequence('audit');
            $previous = $this->db->one('SELECT hash FROM jofotara_invoice_audit_events WHERE sequence = ?'.$this->db->forUpdate(), [$sequence - 1]);
            $entry = [
                'sequence' => $sequence,
                'action' => $action,
                'document_id' => $documentId,
                'actor' => $actor->id,
                'details' => Json::encode($details),
                'occurred_at' => $this->db->timestamp(),
                'previous_hash' => $previous['hash'] ?? str_repeat('0', 64),
            ];

            $this->db->insert('jofotara_invoice_audit_events', $entry + ['hash' => $this->sign($entry)]);
        });
    }

    /**
     * Check the whole chain
     *
     * @return array{valid: bool, entries: int, first_invalid: int|null}
     */
    public function verify(): array
    {
        $previous = str_repeat('0', 64);
        $expected = 1;
        foreach ($this->db->all('SELECT * FROM jofotara_invoice_audit_events ORDER BY sequence') as $row) {
            $hash = $row['hash'];
            unset($row['hash']);
            if ((int) $row['sequence'] !== $expected || $row['previous_hash'] !== $previous || ! hash_equals($this->sign($row), $hash)) {
                return ['valid' => false, 'entries' => $expected - 1, 'first_invalid' => $expected];
            }
            $previous = $hash;
            $expected++;
        }

        $issued = (int) $this->db->one("SELECT value FROM jofotara_sequences WHERE name = 'audit'")['value'];

        return ['valid' => $issued === $expected - 1, 'entries' => $expected - 1, 'first_invalid' => $issued === $expected - 1 ? null : $expected];
    }

    /**
     * The latest entry, to be copied somewhere outside this database
     *
     * @return array{sequence: int, hash: string}|null
     */
    public function head(): ?array
    {
        $row = $this->db->one('SELECT sequence, hash FROM jofotara_invoice_audit_events ORDER BY sequence DESC LIMIT 1');

        return $row ? ['sequence' => (int) $row['sequence'], 'hash' => $row['hash']] : null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function entries(Actor $actor, ?int $documentId = null): array
    {
        $actor->authorize('audit.read');

        return $documentId === null
            ? $this->db->all('SELECT * FROM jofotara_invoice_audit_events ORDER BY sequence')
            : $this->db->all('SELECT * FROM jofotara_invoice_audit_events WHERE document_id = ? ORDER BY sequence', [$documentId]);
    }

    public function sign(array|string $data): string
    {
        if (strlen($this->integrityKey) < 32) {
            throw new ComplianceException('integrity_key_weak', 'The integrity key must have at least 32 characters');
        }

        if (is_array($data)) {
            $data = Json::encode(array_map(fn ($value) => $value === null ? null : (string) $value, $data));
        }

        return hash_hmac('sha256', $data, $this->integrityKey);
    }
}

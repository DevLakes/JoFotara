<?php

namespace JBadarneh\JoFotara\Compliance\Storage;

use JBadarneh\JoFotara\Compliance\Support\ComplianceException;

/**
 * Creates the schema, including the triggers that keep issued documents and
 * append-only tables unchanged whatever the application does.
 *
 * Amounts are stored as text: SQLite would turn DECIMAL into floating point.
 */
final class Migrator
{
    public const VERSION = 1;

    /** Tables whose rows can never be changed or removed */
    private const APPEND_ONLY = [
        'exchange_rates', 'invoice_snapshots', 'submission_attempts', 'invoice_corrections',
        'payment_transactions', 'payment_allocations', 'invoice_audit_events',
    ];

    /** Children first */
    private const TABLES = [
        'processed_events', 'outbox_events', 'invoice_audit_events', 'payment_allocations', 'payment_transactions',
        'invoice_corrections', 'submission_attempts', 'invoice_snapshots', 'document_refs', 'documents',
        'exchange_rates', 'tax_rule_versions', 'sequences', 'migrations',
    ];

    public function __construct(private readonly Database $db) {}

    public function migrate(): void
    {
        foreach ($this->schema() as $statement) {
            $this->db->pdo->exec($statement);
        }

        if (! $this->db->one('SELECT version FROM jofotara_migrations WHERE version = ?', [self::VERSION])) {
            foreach (['icv', 'audit'] as $sequence) {
                $this->db->insert('jofotara_sequences', ['name' => $sequence, 'value' => 0]);
            }
            $this->db->insert('jofotara_migrations', ['version' => self::VERSION, 'applied_at' => $this->db->timestamp()]);
        }
    }

    /**
     * Remove the schema. Refused as soon as it holds a document that is not a draft.
     */
    public function rollback(): void
    {
        if ((int) $this->db->one("SELECT COUNT(*) AS n FROM jofotara_documents WHERE status <> 'draft'")['n'] > 0) {
            throw new ComplianceException('rollback_refused', 'The schema holds issued documents and cannot be dropped');
        }

        foreach (self::TABLES as $table) {
            $this->db->pdo->exec("DROP TABLE IF EXISTS jofotara_$table");
        }
    }

    /**
     * @return list<string>
     */
    private function schema(): array
    {
        $mysql = $this->db->driver === 'mysql';
        $id = $mysql ? 'id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY' : 'id INTEGER PRIMARY KEY AUTOINCREMENT';
        $ref = $mysql ? 'BIGINT' : 'INTEGER';
        $long = $mysql ? 'LONGTEXT' : 'TEXT';
        $end = $mysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin' : '';
        $time = 'VARCHAR(32)';
        $amount = 'VARCHAR(48)';

        $tables = [
            'migrations' => "version INTEGER NOT NULL PRIMARY KEY, applied_at $time NOT NULL",
            'sequences' => 'name VARCHAR(32) NOT NULL PRIMARY KEY, value BIGINT NOT NULL',
            'tax_rule_versions' => "$id, rule_id VARCHAR(64) NOT NULL, version INTEGER NOT NULL, definition $long NOT NULL, definition_hash CHAR(64) NOT NULL,
                effective_from CHAR(10) NOT NULL, effective_to CHAR(10) NULL, needs_legal_verification INTEGER NOT NULL, status VARCHAR(20) NOT NULL,
                created_by VARCHAR(120) NOT NULL, created_at $time NOT NULL, approved_by VARCHAR(120) NULL, approved_at $time NULL,
                approval_note TEXT NULL, updated_at $time NOT NULL, UNIQUE (rule_id, version)",
            'exchange_rates' => "$id, currency CHAR(3) NOT NULL, rate $amount NOT NULL, rate_date CHAR(10) NOT NULL, source VARCHAR(190) NOT NULL,
                reason TEXT NULL, created_by VARCHAR(120) NOT NULL, created_at $time NOT NULL",
            'documents' => "$id, kind VARCHAR(20) NOT NULL, origin_key VARCHAR(190) NOT NULL UNIQUE, number VARCHAR(120) NOT NULL UNIQUE,
                uuid CHAR(36) NOT NULL UNIQUE, status VARCHAR(24) NOT NULL, draft $long NOT NULL, draft_hash CHAR(64) NOT NULL,
                icv BIGINT NULL UNIQUE, issue_date CHAR(10) NULL, issued_at $time NULL, issued_by VARCHAR(120) NULL,
                jofotara_number VARCHAR(190) NULL, qr_code $long NULL, information_level VARCHAR(20) NOT NULL,
                created_by VARCHAR(120) NOT NULL, created_at $time NOT NULL, updated_at $time NOT NULL",
            'document_refs' => "system_name VARCHAR(40) NOT NULL, ref VARCHAR(120) NOT NULL, document_id $ref NOT NULL, PRIMARY KEY (system_name, ref),
                FOREIGN KEY (document_id) REFERENCES jofotara_documents (id)",
            'invoice_snapshots' => "$id, document_id $ref NOT NULL UNIQUE, snapshot $long NOT NULL, snapshot_hash CHAR(64) NOT NULL, snapshot_signature CHAR(64) NOT NULL,
                payload $long NULL, payload_hash CHAR(64) NULL, created_at $time NOT NULL, FOREIGN KEY (document_id) REFERENCES jofotara_documents (id)",
            'submission_attempts' => "$id, document_id $ref NOT NULL, payload_hash CHAR(64) NOT NULL, outcome VARCHAR(20) NOT NULL, http_status INTEGER NULL,
                response $long NULL, error TEXT NULL, correlation_id VARCHAR(64) NOT NULL, created_at $time NOT NULL,
                FOREIGN KEY (document_id) REFERENCES jofotara_documents (id)",
            'invoice_corrections' => "$id, document_id $ref NOT NULL UNIQUE, original_id $ref NOT NULL, kind VARCHAR(20) NOT NULL, reason TEXT NOT NULL,
                created_by VARCHAR(120) NOT NULL, created_at $time NOT NULL,
                FOREIGN KEY (document_id) REFERENCES jofotara_documents (id), FOREIGN KEY (original_id) REFERENCES jofotara_documents (id)",
            'payment_transactions' => "$id, kind VARCHAR(12) NOT NULL, parent_id $ref NULL, currency CHAR(3) NOT NULL, amount $amount NOT NULL,
                jod_rate $amount NOT NULL, method VARCHAR(60) NOT NULL, reference VARCHAR(190) NOT NULL UNIQUE, paid_on CHAR(10) NOT NULL,
                note TEXT NULL, created_by VARCHAR(120) NOT NULL, created_at $time NOT NULL,
                FOREIGN KEY (parent_id) REFERENCES jofotara_payment_transactions (id)",
            'payment_allocations' => "$id, payment_id $ref NOT NULL, document_id $ref NOT NULL, payment_amount $amount NOT NULL, invoice_amount $amount NOT NULL,
                fx_gain_loss_jod $amount NOT NULL, created_at $time NOT NULL,
                FOREIGN KEY (payment_id) REFERENCES jofotara_payment_transactions (id), FOREIGN KEY (document_id) REFERENCES jofotara_documents (id)",
            'invoice_audit_events' => "sequence BIGINT NOT NULL PRIMARY KEY, action VARCHAR(60) NOT NULL, document_id $ref NULL, actor VARCHAR(120) NOT NULL,
                details $long NOT NULL, occurred_at $time NOT NULL, previous_hash CHAR(64) NOT NULL, hash CHAR(64) NOT NULL",
            'outbox_events' => "$id, event_id CHAR(36) NOT NULL UNIQUE, type VARCHAR(60) NOT NULL, document_id $ref NULL, payload $long NOT NULL,
                correlation_id VARCHAR(64) NOT NULL, status VARCHAR(12) NOT NULL, attempts INTEGER NOT NULL, available_at $time NOT NULL,
                locked_at $time NULL, last_error TEXT NULL, created_at $time NOT NULL, updated_at $time NOT NULL",
            'processed_events' => "event_id CHAR(36) NOT NULL, handler VARCHAR(120) NOT NULL, processed_at $time NOT NULL, PRIMARY KEY (event_id, handler)",
        ];

        $indexes = [
            'exchange_rates' => ['currency, rate_date'],
            'documents' => ['status'],
            'submission_attempts' => ['document_id'],
            'invoice_corrections' => ['original_id'],
            'payment_transactions' => ['parent_id'],
            'payment_allocations' => ['document_id', 'payment_id'],
            'invoice_audit_events' => ['document_id'],
            'outbox_events' => ['status, available_at'],
        ];

        $statements = [];
        foreach ($tables as $name => $columns) {
            $extra = '';
            foreach ($mysql ? $indexes[$name] ?? [] : [] as $n => $index) {
                $extra .= ", INDEX jofotara_{$name}_$n ($index)";
            }
            $statements[] = "CREATE TABLE IF NOT EXISTS jofotara_$name ($columns$extra)$end";
            foreach ($mysql ? [] : $indexes[$name] ?? [] as $n => $index) {
                $statements[] = "CREATE INDEX IF NOT EXISTS jofotara_{$name}_$n ON jofotara_$name ($index)";
            }
        }

        return [...$statements, ...$this->triggers()];
    }

    /**
     * @return list<string>
     */
    private function triggers(): array
    {
        $statements = [];
        foreach (self::APPEND_ONLY as $table) {
            foreach (['UPDATE', 'DELETE'] as $operation) {
                $statements = [...$statements, ...$this->trigger($table, $operation, null, "$table is append-only")];
            }
        }

        $frozen = fn (array $columns) => implode(' OR ', array_map(fn ($column) => $this->db->driver === 'mysql'
            ? "NOT (OLD.$column <=> NEW.$column)"
            : "OLD.$column IS NOT NEW.$column", $columns));

        return [
            ...$statements,
            ...$this->trigger('tax_rule_versions', 'DELETE', null, 'tax rule versions are never deleted'),
            ...$this->trigger('tax_rule_versions', 'UPDATE', $frozen([
                'rule_id', 'version', 'definition', 'definition_hash', 'effective_from', 'effective_to', 'needs_legal_verification', 'created_by', 'created_at',
            ])." OR (OLD.approved_by IS NOT NULL AND ({$frozen(['approved_by', 'approved_at', 'approval_note'])}))
                OR (OLD.status = 'approved' AND NEW.status NOT IN ('approved', 'archived')) OR (OLD.status = 'archived' AND NEW.status <> 'archived')",
                'a tax rule version cannot be changed; create a new version'),
            ...$this->trigger('documents', 'DELETE', "OLD.status <> 'draft'", 'an issued document is never deleted'),
            ...$this->trigger('documents', 'UPDATE', $frozen(['kind', 'uuid', 'origin_key', 'created_by', 'created_at', 'information_level'])
                ." OR (OLD.status <> 'draft' AND (NEW.status = 'draft' OR {$frozen(['number', 'draft', 'draft_hash', 'icv', 'issue_date', 'issued_at', 'issued_by'])}))
                OR (OLD.status IN ('accepted', 'cancelled') AND ({$frozen(['status', 'jofotara_number', 'qr_code'])}))
                OR (OLD.status IN ('rejected', 'correction_required') AND NEW.status NOT IN ('rejected', 'correction_required'))",
                'an issued document cannot be changed'),
        ];
    }

    /**
     * @return list<string>
     */
    private function trigger(string $table, string $operation, ?string $when, string $message): array
    {
        $name = "jofotara_{$table}_no_".strtolower($operation);

        if ($this->db->driver === 'mysql') {
            $signal = "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '$message'";

            return [
                "DROP TRIGGER IF EXISTS $name",
                "CREATE TRIGGER $name BEFORE $operation ON jofotara_$table FOR EACH ROW ".($when ? "IF $when THEN $signal; END IF" : $signal),
            ];
        }

        return ["CREATE TRIGGER IF NOT EXISTS $name BEFORE $operation ON jofotara_$table ".($when ? "WHEN $when " : '')."BEGIN SELECT RAISE(ABORT, '$message'); END"];
    }
}

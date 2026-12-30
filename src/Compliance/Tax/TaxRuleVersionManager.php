<?php

namespace JBadarneh\JoFotara\Compliance\Tax;

use JBadarneh\JoFotara\Compliance\Storage\AuditLogger;
use JBadarneh\JoFotara\Compliance\Storage\Database;
use JBadarneh\JoFotara\Compliance\Storage\Outbox;
use JBadarneh\JoFotara\Compliance\Support\Actor;
use JBadarneh\JoFotara\Compliance\Support\ComplianceException;
use JBadarneh\JoFotara\Compliance\Support\Json;

/**
 * Versioned tax rules: draft -> pending_review -> approved -> archived
 *
 * A version never changes once written. A change of rate, dates or conditions is
 * a new version, which can be approved ahead of the date it takes effect.
 */
final class TaxRuleVersionManager
{
    public function __construct(
        private readonly Database $db,
        private readonly AuditLogger $audit,
        private readonly Outbox $outbox,
    ) {}

    /**
     * Store a rule as a new draft version
     *
     * @param  array<string, mixed>  $definition
     */
    public function create(Actor $actor, array $definition): TaxRule
    {
        $actor->authorize('tax_rule.write');
        $definition = TaxRule::define($definition)->definition;

        return $this->db->transaction(function () use ($actor, $definition) {
            $latest = $this->db->one('SELECT MAX(version) AS version FROM jofotara_tax_rule_versions WHERE rule_id = ?', [$definition['rule_id']]);
            $version = (int) $latest['version'] + 1;
            $json = Json::encode($definition);

            $this->db->insert('jofotara_tax_rule_versions', [
                'rule_id' => $definition['rule_id'],
                'version' => $version,
                'definition' => $json,
                'definition_hash' => hash('sha256', $json),
                'effective_from' => $definition['effective_from'],
                'effective_to' => $definition['effective_to'],
                'needs_legal_verification' => (int) $definition['needs_legal_verification'],
                'status' => 'draft',
                'created_by' => $actor->id,
                'created_at' => $this->db->timestamp(),
                'updated_at' => $this->db->timestamp(),
            ]);
            $details = ['rule_id' => $definition['rule_id'], 'version' => $version];
            $this->audit->record('tax_rule.version_created', $actor, $details);
            $this->outbox->add('TaxRuleVersionCreated', $details);

            return $this->get($definition['rule_id'], $version);
        });
    }

    public function submitForReview(Actor $actor, string $ruleId, int $version): TaxRule
    {
        $actor->authorize('tax_rule.write');

        return $this->transition($actor, $ruleId, $version, 'draft', 'pending_review');
    }

    /**
     * @param  string  $note  Basis of the approval. For a rule that needs legal verification: who verified it and against what.
     */
    public function approve(Actor $actor, string $ruleId, int $version, string $note): TaxRule
    {
        $actor->authorize('tax_rule.approve');
        $rule = $this->get($ruleId, $version);

        if ($rule->createdBy === $actor->id) {
            throw new ComplianceException('tax_rule_self_approval', 'A tax rule must be approved by someone other than its author');
        }
        if (trim($note) === '') {
            throw new ComplianceException('tax_rule_note_missing', 'State who verified the rule and against which source');
        }

        return $this->transition($actor, $ruleId, $version, 'pending_review', 'approved', [
            'approved_by' => $actor->id,
            'approved_at' => $this->db->timestamp(),
            'approval_note' => $note,
        ]);
    }

    /**
     * Withdraw a version from use for new documents
     */
    public function archive(Actor $actor, string $ruleId, int $version): TaxRule
    {
        $actor->authorize('tax_rule.approve');

        return $this->transition($actor, $ruleId, $version, $this->get($ruleId, $version)->status, 'archived');
    }

    public function get(string $ruleId, int $version): TaxRule
    {
        $row = $this->db->one('SELECT * FROM jofotara_tax_rule_versions WHERE rule_id = ? AND version = ?', [$ruleId, $version]);

        return $row ? $this->hydrate($row) : throw new ComplianceException('tax_rule_not_found', "Tax rule '$ruleId' version $version does not exist");
    }

    /**
     * @return list<TaxRule>
     */
    public function all(?string $ruleId = null): array
    {
        return array_map($this->hydrate(...), $ruleId === null
            ? $this->db->all('SELECT * FROM jofotara_tax_rule_versions ORDER BY rule_id, version')
            : $this->db->all('SELECT * FROM jofotara_tax_rule_versions WHERE rule_id = ? ORDER BY version', [$ruleId]));
    }

    /**
     * The approved version of each rule in force on a date: the newest approved
     * version that covers it
     *
     * @return array<string, TaxRule>
     */
    public function effectiveOn(string $date): array
    {
        $rows = $this->db->all("SELECT * FROM jofotara_tax_rule_versions WHERE status = 'approved' AND effective_from <= ?
            AND (effective_to IS NULL OR effective_to >= ?) ORDER BY rule_id, version", [$date, $date]);

        $rules = [];
        foreach ($rows as $row) {
            $rules[$row['rule_id']] = $this->hydrate($row);
        }

        return $rules;
    }

    /**
     * All versions as JSON, for review or for moving to another installation
     */
    public function export(Actor $actor): string
    {
        $actor->authorize('tax_rule.read');

        return json_encode(['format' => 'jofotara-tax-rules/1', 'rules' => array_map(fn (TaxRule $rule) => [
            'version' => $rule->version,
            'status' => $rule->status,
        ] + $rule->definition, $this->all())], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /**
     * Import rules as new drafts. Approval is never imported.
     *
     * @param  array<string, string>  $effectiveFrom  Dates for rules that leave effective_from open, by rule ID
     * @return list<TaxRule>
     */
    public function import(Actor $actor, string $json, array $effectiveFrom = []): array
    {
        $data = Json::decode($json);
        if (($data['format'] ?? null) !== 'jofotara-tax-rules/1') {
            throw new ComplianceException('tax_rule_format_unknown', 'Not a tax rule file');
        }

        return $this->db->transaction(fn () => array_map(
            fn (array $rule) => $this->create($actor, ['effective_from' => $rule['effective_from'] ?? $effectiveFrom[$rule['rule_id']] ?? null] + $rule),
            $data['rules']
        ));
    }

    private function transition(Actor $actor, string $ruleId, int $version, string $from, string $to, array $changes = []): TaxRule
    {
        return $this->db->transaction(function () use ($actor, $ruleId, $version, $from, $to, $changes) {
            $changes += ['status' => $to, 'updated_at' => $this->db->timestamp()];
            $changed = $this->db->execute(
                'UPDATE jofotara_tax_rule_versions SET '.implode(', ', array_map(fn ($column) => "$column = ?", array_keys($changes))).' WHERE rule_id = ? AND version = ? AND status = ?',
                [...array_values($changes), $ruleId, $version, $from]
            );
            if ($changed !== 1 || $from === $to) {
                throw new ComplianceException('tax_rule_status_invalid', "Tax rule '$ruleId' version $version cannot go to '$to' from '{$this->get($ruleId, $version)->status}'");
            }

            $details = ['rule_id' => $ruleId, 'version' => $version, 'from' => $from, 'to' => $to, 'note' => $changes['approval_note'] ?? null];
            $this->audit->record('tax_rule.'.$to, $actor, $details);
            if ($to === 'approved') {
                $this->outbox->add('TaxRuleApproved', $details);
            }

            return $this->get($ruleId, $version);
        });
    }

    private function hydrate(array $row): TaxRule
    {
        if (! hash_equals($row['definition_hash'], hash('sha256', $row['definition']))) {
            throw new ComplianceException('tax_rule_tampered', "Tax rule '{$row['rule_id']}' version {$row['version']} does not match its hash");
        }

        return TaxRule::define(Json::decode($row['definition']), (int) $row['version'], $row['status'], $row['created_by'], $row['approved_by'], $row['approved_at']);
    }
}

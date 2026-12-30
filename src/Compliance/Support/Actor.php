<?php

namespace JBadarneh\JoFotara\Compliance\Support;

/**
 * Who performs an operation: a person or a connected system, with its roles.
 *
 * Tax approval and invoice issuance are separate roles, and a rule can never be
 * approved by the actor who wrote it.
 */
final class Actor
{
    public const ROLE_ISSUER = 'issuer';

    public const ROLE_ACCOUNTANT = 'accountant';

    public const ROLE_TAX_AUTHOR = 'tax_author';

    public const ROLE_TAX_APPROVER = 'tax_approver';

    public const ROLE_AUDITOR = 'auditor';

    public const ROLE_WORKER = 'worker';

    public const PERMISSIONS = [
        self::ROLE_ISSUER => ['document.draft', 'document.issue', 'document.submit', 'document.correct', 'document.read'],
        self::ROLE_ACCOUNTANT => ['payment.record', 'exchange_rate.manage', 'document.read', 'reconciliation.read'],
        self::ROLE_TAX_AUTHOR => ['tax_rule.write', 'tax_rule.read'],
        self::ROLE_TAX_APPROVER => ['tax_rule.approve', 'tax_rule.read'],
        self::ROLE_AUDITOR => ['document.read', 'snapshot.read', 'audit.read', 'tax_rule.read', 'reconciliation.read'],
        self::ROLE_WORKER => ['outbox.process', 'document.read'],
    ];

    /**
     * @param  list<string>  $roles
     */
    public function __construct(public readonly string $id, public readonly array $roles)
    {
        if (trim($id) === '') {
            throw new ComplianceException('actor_missing', 'An actor needs an identifier');
        }

        if ($unknown = array_diff($roles, array_keys(self::PERMISSIONS))) {
            throw new ComplianceException('role_unknown', 'Unknown role: '.implode(', ', $unknown));
        }

        if (in_array(self::ROLE_ISSUER, $roles, true) && in_array(self::ROLE_TAX_APPROVER, $roles, true)) {
            throw new ComplianceException('roles_conflict', 'One actor cannot both issue invoices and approve tax rules');
        }
    }

    public function can(string $permission): bool
    {
        foreach ($this->roles as $role) {
            if (in_array($permission, self::PERMISSIONS[$role], true)) {
                return true;
            }
        }

        return false;
    }

    public function authorize(string $permission): void
    {
        if (! $this->can($permission)) {
            throw new ComplianceException('forbidden', "'{$this->id}' is not allowed to perform '$permission'");
        }
    }
}

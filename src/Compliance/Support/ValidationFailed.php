<?php

namespace JBadarneh\JoFotara\Compliance\Support;

/**
 * A document failed validation. Carries every finding, not just the first.
 */
final class ValidationFailed extends ComplianceException
{
    /**
     * @param  list<Issue>  $issues
     */
    public function __construct(public readonly array $issues)
    {
        parent::__construct('validation_failed', implode('; ', array_map(fn (Issue $issue) => $issue->message, $issues)));
    }
}

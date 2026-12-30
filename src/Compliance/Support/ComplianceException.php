<?php

namespace JBadarneh\JoFotara\Compliance\Support;

use RuntimeException;

/**
 * An operation was refused. errorCode is stable and safe to branch on.
 */
class ComplianceException extends RuntimeException
{
    public function __construct(public readonly string $errorCode, string $message)
    {
        parent::__construct($message);
    }
}

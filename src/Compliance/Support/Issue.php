<?php

namespace JBadarneh\JoFotara\Compliance\Support;

/**
 * One structured validation finding
 */
final class Issue
{
    /** The document must not be issued */
    public const BLOCKS_ISSUANCE = 'blocks_issuance';

    /** The document may be issued but must not be sent to JoFotara */
    public const BLOCKS_SUBMISSION = 'blocks_submission';

    /** A person should look at it */
    public const WARNING = 'warning';

    public function __construct(
        public readonly string $code,
        public readonly string $severity,
        public readonly string $message,
        public readonly ?string $path = null,
    ) {}

    /**
     * @return array{code: string, severity: string, message: string, path: string|null}
     */
    public function toArray(): array
    {
        return ['code' => $this->code, 'severity' => $this->severity, 'message' => $this->message, 'path' => $this->path];
    }
}

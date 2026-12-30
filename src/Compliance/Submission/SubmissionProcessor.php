<?php

namespace JBadarneh\JoFotara\Compliance\Submission;

use JBadarneh\JoFotara\Compliance\Invoice\InvoiceRepository;
use JBadarneh\JoFotara\Compliance\Invoice\InvoiceSnapshotManager;
use JBadarneh\JoFotara\Compliance\Storage\AuditLogger;
use JBadarneh\JoFotara\Compliance\Storage\Database;
use JBadarneh\JoFotara\Compliance\Storage\Outbox;
use JBadarneh\JoFotara\Compliance\Support\Actor;
use JBadarneh\JoFotara\Compliance\Support\ComplianceException;
use JBadarneh\JoFotara\Compliance\Support\Json;
use JBadarneh\JoFotara\Response\JoFotaraResponse;
use RuntimeException;

/**
 * Sends the stored payload of a document to JoFotara. The only code that does.
 *
 * Every attempt sends the same bytes, with the same number and UUID. If an answer
 * was lost, JoFotara replies ALREADY_SUBMITTED to the next attempt with the
 * original QR code, so repeating is safe and cannot create a second invoice.
 */
final class SubmissionProcessor
{
    public function __construct(
        private readonly Database $db,
        private readonly InvoiceRepository $documents,
        private readonly InvoiceSnapshotManager $snapshots,
        private readonly JoFotaraClient $client,
        private readonly AuditLogger $audit,
        private readonly Outbox $outbox,
    ) {}

    /**
     * Handler of InvoiceSubmissionRequested
     */
    public function handle(array $event): void
    {
        $id = $event['document_id'];
        $stored = $this->snapshots->read($id); // Refuses a document that was tampered with

        $send = $this->db->transaction(function () use ($id) {
            $status = $this->documents->get($id, lock: true)['status'];
            if (! in_array($status, ['pending_submission', 'submitted'], true)) {
                return false; // Already answered
            }
            $this->documents->transition($id, [$status], 'submitted');
            $this->outbox->add('InvoiceSubmitted', [], $id, "document-$id");

            return true;
        });
        if (! $send) {
            return;
        }

        try {
            $response = $this->client->send($stored['payload']);
        } catch (RuntimeException $e) {
            $this->backToPending($id, $stored['payload_hash'], 'no_answer', null, $e->getMessage(), $event);

            throw $e;
        }

        if ($response->isSuccess()) {
            $this->conclude($id, 'accepted', $stored['payload_hash'], $response, $event);

            return;
        }
        if ($response->getInvoiceStatus() === 'NOT_SUBMITTED') {
            $this->conclude($id, 'rejected', $stored['payload_hash'], $response, $event);

            return;
        }

        $error = $response->getErrorSummary() ?? 'Unknown answer from JoFotara';
        $this->backToPending($id, $stored['payload_hash'], 'failed', $response, $error, $event);

        // Wrong credentials or an answer we do not understand need a person. A 5xx
        // or a missing QR code may pass on its own.
        throw $response->getStatusCode() >= 500 || $response->getStatusCode() === 429 || $response->getStatusCode() === 200
            ? new RuntimeException($error)
            : new ComplianceException('submission_blocked', $error);
    }

    private function conclude(int $id, string $status, string $payloadHash, JoFotaraResponse $response, array $event): void
    {
        $this->db->transaction(function () use ($id, $status, $payloadHash, $response, $event) {
            $this->recordAttempt($id, $payloadHash, $status, $response, $response->getErrorSummary(), $event);
            $this->documents->transition($id, ['submitted'], $status, $status === 'accepted' ? [
                'jofotara_number' => $response->getInvoiceNumber(),
                'qr_code' => $response->getQrCode(),
            ] : []);
            $this->audit->record("document.$status", $this->actor(), ['already_submitted' => $response->isAlreadySubmitted()], $id);
            $this->outbox->add($status === 'accepted' ? 'InvoiceAccepted' : 'InvoiceRejected', [], $id, $event['correlation_id']);
        });
    }

    private function backToPending(int $id, string $payloadHash, string $outcome, ?JoFotaraResponse $response, string $error, array $event): void
    {
        $this->db->transaction(function () use ($id, $payloadHash, $outcome, $response, $error, $event) {
            $this->recordAttempt($id, $payloadHash, $outcome, $response, $error, $event);
            $this->documents->transition($id, ['submitted'], 'pending_submission');
            $this->audit->record('document.submission_failed', $this->actor(), ['attempt' => $event['attempt'], 'outcome' => $outcome], $id);
        });
    }

    private function recordAttempt(int $id, string $payloadHash, string $outcome, ?JoFotaraResponse $response, ?string $error, array $event): void
    {
        $this->db->insert('jofotara_submission_attempts', [
            'document_id' => $id,
            'payload_hash' => $payloadHash,
            'outcome' => $outcome,
            'http_status' => $response?->getStatusCode(),
            'response' => $response ? Json::encode($response->getRawResponse()) : null,
            'error' => $error,
            'correlation_id' => $event['correlation_id'],
            'created_at' => $this->db->timestamp(),
        ]);
    }

    private function actor(): Actor
    {
        return new Actor('submission-worker', [Actor::ROLE_WORKER]);
    }
}

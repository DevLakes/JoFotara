<?php

namespace JBadarneh\JoFotara\Compliance\Storage;

use Closure;
use JBadarneh\JoFotara\Compliance\Support\Actor;
use JBadarneh\JoFotara\Compliance\Support\ComplianceException;
use JBadarneh\JoFotara\Compliance\Support\Json;
use JBadarneh\JoFotara\Compliance\Support\Uuid;
use Throwable;

/**
 * Transactional outbox: an event is stored in the same transaction as the change
 * it announces and handled afterwards by run(), from cron or a worker.
 *
 * Delivery is at least once. A handler that finished is not run again for the
 * same event, but one interrupted half-way is, so handlers must be idempotent.
 *
 * A handler that throws is retried with growing delays. A ComplianceException
 * means that retrying cannot help: the event fails at once and waits for a person.
 */
final class Outbox
{
    /** Seconds before each retry; the event fails for good when they run out */
    private const BACKOFF = [30, 120, 600, 3600, 14400, 43200];

    /** A worker that has held an event this long is considered dead */
    private const LOCK_SECONDS = 600;

    /** @var array<string, array<string, Closure>> */
    private array $handlers = [];

    public function __construct(private readonly Database $db) {}

    public function add(string $type, array $payload, ?int $documentId = null, ?string $correlationId = null): string
    {
        $id = Uuid::v4();
        $this->db->insert('jofotara_outbox_events', [
            'event_id' => $id,
            'type' => $type,
            'document_id' => $documentId,
            'payload' => Json::encode($payload),
            'correlation_id' => $correlationId ?? $id,
            'status' => 'pending',
            'attempts' => 0,
            'available_at' => $this->db->timestamp(),
            'created_at' => $this->db->timestamp(),
            'updated_at' => $this->db->timestamp(),
        ]);

        return $id;
    }

    /**
     * @param  Closure(array{event_id: string, type: string, document_id: int|null, payload: array, correlation_id: string, attempt: int}): void  $handler
     */
    public function subscribe(string $type, string $handlerName, Closure $handler): void
    {
        $this->handlers[$type][$handlerName] = $handler;
    }

    /**
     * Handle due events
     *
     * @return array{done: int, retried: int, failed: int}
     */
    public function run(Actor $actor, int $limit = 50): array
    {
        $actor->authorize('outbox.process');
        $result = ['done' => 0, 'retried' => 0, 'failed' => 0];

        for ($i = 0; $i < $limit && ($event = $this->claim()); $i++) {
            $result[$this->process($event)]++;
        }

        return $result;
    }

    /**
     * Give a failed event another round, once its cause is fixed
     */
    public function retry(Actor $actor, string $eventId): void
    {
        $actor->authorize('outbox.process');
        if ($this->db->execute("UPDATE jofotara_outbox_events SET status = 'pending', attempts = 0, available_at = ?, updated_at = ? WHERE event_id = ? AND status = 'failed'",
            [$this->db->timestamp(), $this->db->timestamp(), $eventId]) !== 1) {
            throw new ComplianceException('event_not_failed', 'Only a failed event can be retried');
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function events(?string $status = null): array
    {
        return $status === null
            ? $this->db->all('SELECT * FROM jofotara_outbox_events ORDER BY id')
            : $this->db->all('SELECT * FROM jofotara_outbox_events WHERE status = ? ORDER BY id', [$status]);
    }

    private function claim(): ?array
    {
        return $this->db->transaction(function () {
            $event = $this->db->one("SELECT * FROM jofotara_outbox_events WHERE (status = 'pending' AND available_at <= ?) OR (status = 'processing' AND locked_at <= ?)
                ORDER BY id LIMIT 1".$this->db->forUpdate(), [$this->db->timestamp(), $this->db->timestamp(-self::LOCK_SECONDS)]);

            if ($event) {
                $event['attempts'] = (int) $event['attempts'] + 1;
                $this->db->execute("UPDATE jofotara_outbox_events SET status = 'processing', attempts = ?, locked_at = ?, updated_at = ? WHERE id = ?",
                    [$event['attempts'], $this->db->timestamp(), $this->db->timestamp(), $event['id']]);
            }

            return $event;
        });
    }

    private function process(array $event): string
    {
        $data = [
            'event_id' => $event['event_id'],
            'type' => $event['type'],
            'document_id' => $event['document_id'] === null ? null : (int) $event['document_id'],
            'payload' => Json::decode($event['payload']),
            'correlation_id' => $event['correlation_id'],
            'attempt' => $event['attempts'],
        ];

        try {
            foreach ($this->handlers[$event['type']] ?? [] as $name => $handler) {
                if ($this->db->one('SELECT event_id FROM jofotara_processed_events WHERE event_id = ? AND handler = ?', [$event['event_id'], $name])) {
                    continue;
                }
                $handler($data);
                $this->db->insert('jofotara_processed_events', ['event_id' => $event['event_id'], 'handler' => $name, 'processed_at' => $this->db->timestamp()]);
            }
        } catch (Throwable $e) {
            $delay = $e instanceof ComplianceException ? null : self::BACKOFF[$event['attempts'] - 1] ?? null;
            $this->finish($event, $delay === null ? 'failed' : 'pending', $e->getMessage(), $delay ?? 0);

            return $delay === null ? 'failed' : 'retried';
        }

        $this->finish($event, 'done', null, 0);

        return 'done';
    }

    private function finish(array $event, string $status, ?string $error, int $delay): void
    {
        $this->db->execute('UPDATE jofotara_outbox_events SET status = ?, last_error = ?, locked_at = NULL, available_at = ?, updated_at = ? WHERE id = ?',
            [$status, $error, $this->db->timestamp($delay), $this->db->timestamp(), $event['id']]);
    }
}

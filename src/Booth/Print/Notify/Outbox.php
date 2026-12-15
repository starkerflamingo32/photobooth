<?php

declare(strict_types=1);

namespace Photobooth\Booth\Print\Notify;

/**
 * Mail alerts waiting to be sent (FSD §8c): sent one at a time in queue order
 * (FR-8c.11), tried again {{T_mail_retry}} after a failure, dropped after
 * {{T_mail_keep}} (FR-8c.12), once its problem is over (FR-8c.20) or when more than {{MAIL_OUTBOX_MAX}} wait
 * (FR-8c.13). Pure: times are passed in; booth-printd keeps it in
 * data/booth-print/mail-outbox.json (FR-8c.14) and logs every change.
 */
final class Outbox
{
    /** {{MAIL_OUTBOX_MAX}} (Appendix A). */
    public const MAX = 10;

    /** @var list<array{id: string, kind: string, subject: string, body: string, queued: float, attempts: int, next: float, error: ?string, ref: string}> */
    private array $items = [];
    public ?float $lastSent = null;
    public ?string $lastError = null;

    public function __construct(
        private readonly int $max = self::MAX,
    ) {
    }

    /**
     * Queue an alert; returns the alert entry and the ones dropped to make room.
     *
     * @param array{kind: string, subject: string, body: string, t: float, ref?: string} $alert
     * @return array{0: array<string, mixed>, 1: list<array<string, mixed>>}
     */
    public function add(array $alert, float $now): array
    {
        $item = [
            'id' => date('His', (int) $now) . '-' . substr(bin2hex(random_bytes(3)), 0, 6),
            'kind' => $alert['kind'],
            'subject' => $alert['subject'],
            'body' => $alert['body'],
            'queued' => $now,
            'attempts' => 0,
            'next' => $now,
            'error' => null,
            'ref' => $alert['ref'] ?? '',
        ];
        $this->items[] = $item;
        $dropped = [];
        while (count($this->items) > $this->max) {
            $dropped[] = $this->items[0];
            $this->items = array_slice($this->items, 1);
        }
        return [$item, $dropped];
    }

    /**
     * The alert to send now: the oldest, once its next attempt is due.
     *
     * @return array<string, mixed>|null
     */
    public function due(float $now): ?array
    {
        $first = $this->items[0] ?? null;
        return $first !== null && $first['next'] <= $now ? $first : null;
    }

    /** @return array<string, mixed>|null the alert, now removed */
    public function sent(string $id, float $now): ?array
    {
        foreach ($this->items as $i => $item) {
            if ($item['id'] === $id) {
                array_splice($this->items, $i, 1);
                $item['attempts']++;
                $this->lastSent = $now;
                $this->lastError = null;
                return $item;
            }
        }
        return null;
    }

    /** @return array<string, mixed>|null the alert with its next attempt */
    public function failed(string $id, string $error, float $now, float $retry): ?array
    {
        foreach ($this->items as $i => $item) {
            if ($item['id'] === $id) {
                $item['attempts']++;
                $item['error'] = $error;
                $item['next'] = $now + $retry;
                $this->items[$i] = $item;
                $this->lastError = $error;
                return $item;
            }
        }
        return null;
    }

    /**
     * Drop alerts older than $keep (FR-8c.12); $busy (the alert being sent) is kept.
     *
     * @return list<array<string, mixed>>
     */
    public function expire(float $now, float $keep, ?string $busy = null): array
    {
        $dropped = [];
        $this->items = array_values(array_filter($this->items, function (array $item) use ($now, $keep, $busy, &$dropped): bool {
            if ($item['id'] !== $busy && $now - $item['queued'] > $keep) {
                $dropped[] = $item;
                return false;
            }
            return true;
        }));
        return $dropped;
    }

    /**
     * Drop alerts whose problem is over (FR-8c.20); $busy (the alert being sent) is kept.
     *
     * @param callable(string): bool $current
     * @return list<array<string, mixed>>
     */
    public function resolve(callable $current, ?string $busy = null): array
    {
        $dropped = [];
        $this->items = array_values(array_filter($this->items, function (array $item) use ($current, $busy, &$dropped): bool {
            if ($item['id'] !== $busy && !$current($item['ref'])) {
                $dropped[] = $item;
                return false;
            }
            return true;
        }));
        return $dropped;
    }

    public function count(): int
    {
        return count($this->items);
    }

    public function has(string $id): bool
    {
        foreach ($this->items as $item) {
            if ($item['id'] === $id) {
                return true;
            }
        }
        return false;
    }

    /** @return array<string, mixed>|null */
    public function item(string $id): ?array
    {
        foreach ($this->items as $item) {
            if ($item['id'] === $id) {
                return $item;
            }
        }
        return null;
    }

    public function nextAttempt(): ?float
    {
        return $this->items[0]['next'] ?? null;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['items' => $this->items, 'last_sent' => $this->lastSent, 'last_error' => $this->lastError];
    }

    /** @param array<string, mixed>|null $a */
    public static function fromArray(?array $a, int $max = self::MAX): self
    {
        $o = new self($max);
        foreach (is_array($a['items'] ?? null) ? $a['items'] : [] as $item) {
            if (!is_array($item) || !is_string($item['id'] ?? null) || !is_string($item['subject'] ?? null)) {
                continue;
            }
            $o->items[] = [
                'id' => $item['id'],
                'kind' => (string) ($item['kind'] ?? ''),
                'subject' => $item['subject'],
                'body' => (string) ($item['body'] ?? ''),
                'queued' => (float) ($item['queued'] ?? 0.0),
                'attempts' => (int) ($item['attempts'] ?? 0),
                'next' => (float) ($item['next'] ?? 0.0),
                'error' => isset($item['error']) ? (string) $item['error'] : null,
                'ref' => (string) ($item['ref'] ?? ''),
            ];
        }
        $o->lastSent = isset($a['last_sent']) ? (float) $a['last_sent'] : null;
        $o->lastError = isset($a['last_error']) ? (string) $a['last_error'] : null;
        return $o;
    }
}

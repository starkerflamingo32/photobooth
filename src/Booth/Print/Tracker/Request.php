<?php

declare(strict_types=1);

namespace Photobooth\Booth\Print\Tracker;

/**
 * One print request: one photo, N copies, sent one after another (FR-5.11).
 */
final class Request
{
    /** Copy k is being prepared and submitted; no CUPS job yet (FR-7.21). */
    public const PHASE_SUBMITTING = 'submitting';
    /** Copy k has a CUPS job (or is waiting for a decision). */
    public const PHASE_PRINTING = 'printing';
    /** Copy k < N is DONE; copy k+1 follows at $nextAt (FR-7.19). */
    public const PHASE_BETWEEN = 'between';
    /** Last copy DONE: "Fertig – bitte Foto entnehmen" until $nextAt (FR-7.18). */
    public const PHASE_FINISHING = 'finishing';
    public const PHASE_FINISHED = 'finished';

    public string $phase = self::PHASE_SUBMITTING;
    public ?float $nextAt = null;
    /** @var list<Copy> */
    public array $copies = [];
    public ?float $finishedAt = null;

    public function __construct(
        public readonly string $id,
        public readonly string $photo,
        public readonly int $n,
        public readonly float $createdAt,
    ) {
    }

    public function current(): Copy
    {
        return $this->copies[count($this->copies) - 1];
    }

    /**
     * Unfinished for the Busy Gate (FR-6.1): the last copy is neither DONE
     * nor CANCELLED.
     */
    public function isUnfinished(): bool
    {
        if ($this->phase === self::PHASE_FINISHING || $this->phase === self::PHASE_FINISHED) {
            return false;
        }
        return true;
    }

    /** The print screen is up (FR-7.1, FR-7.18). */
    public function screenOpen(): bool
    {
        return $this->phase !== self::PHASE_FINISHED;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'photo' => $this->photo,
            'n' => $this->n,
            'created_at' => $this->createdAt,
            'phase' => $this->phase,
            'next_at' => $this->nextAt,
            'finished_at' => $this->finishedAt,
            'copies' => array_map(fn (Copy $c) => $c->toArray(), $this->copies),
        ];
    }

    /** @param array<string, mixed> $a */
    public static function fromArray(array $a): self
    {
        $r = new self((string) $a['id'], (string) $a['photo'], (int) $a['n'], (float) $a['created_at']);
        $r->phase = (string) $a['phase'];
        $r->nextAt = isset($a['next_at']) ? (float) $a['next_at'] : null;
        $r->finishedAt = isset($a['finished_at']) ? (float) $a['finished_at'] : null;
        $r->copies = array_values(array_map(fn (array $c) => Copy::fromArray($c), $a['copies'] ?? []));
        return $r;
    }
}

<?php

declare(strict_types=1);

namespace Photobooth\Booth\Print\Supply;

/**
 * Supply counters (FSD §8): paper left in the tray and prints left on the ink
 * cassette. Pure; booth-printd keeps them in settings.json (FR-8.5) and logs
 * every change.
 *
 * A count is null while unknown (never set since installation, FR-8.7): no
 * warning, never lowered, never blocks. A count of 0 never blocks either
 * (FR-8.13); counts never go below 0 (FR-8.14).
 */
final class Supplies
{
    public const PAPER = 'paper';
    public const PRINTS = 'prints';

    /** Defaults offered for entry (FR-8.3, FR-8.11; OD3). */
    public const DEFAULTS = [self::PAPER => 18, self::PRINTS => 56];

    /** Upper bound for an entered count (a typo guard, not a limit). */
    public const MAX = 999;

    /** {{LOW_THRESHOLD}} (Appendix A, FR-8.2). */
    public const LOW_THRESHOLD = 3;

    public const LEVEL_UNKNOWN = 'unknown';
    public const LEVEL_OK = 'ok';
    public const LEVEL_LOW = 'low';
    public const LEVEL_EMPTY = 'empty';

    public function __construct(
        public ?int $paper = null,
        public ?int $prints = null,
    ) {
    }

    /** A copy reached DONE: one sheet and one ink panel set used (FR-8.1). */
    public function copyDone(): void
    {
        $this->lower(self::PAPER);
        $this->lower(self::PRINTS);
    }

    /** "Blatt verbraucht?" → Ja (FR-8.15): the ink only if `LAYER_1` was reported. */
    public function sheetUsed(bool $layer1Seen): void
    {
        $this->lower(self::PAPER);
        if ($layer1Seen) {
            $this->lower(self::PRINTS);
        }
    }

    /** Operator entry (FR-8.3, FR-8.11). */
    public function set(string $kind, int $value): void
    {
        $value = max(0, min(self::MAX, $value));
        if ($kind === self::PAPER) {
            $this->paper = $value;
        } elseif ($kind === self::PRINTS) {
            $this->prints = $value;
        } else {
            throw new \InvalidArgumentException('unknown supply: ' . $kind);
        }
    }

    public function get(string $kind): ?int
    {
        return $kind === self::PAPER ? $this->paper : $this->prints;
    }

    public static function level(?int $count): string
    {
        return match (true) {
            $count === null => self::LEVEL_UNKNOWN,
            $count <= 0 => self::LEVEL_EMPTY,
            $count <= self::LOW_THRESHOLD => self::LEVEL_LOW,
            default => self::LEVEL_OK,
        };
    }

    /** @return array{paper: ?int, prints: ?int} */
    public function toArray(): array
    {
        return [self::PAPER => $this->paper, self::PRINTS => $this->prints];
    }

    /** @param array<string, mixed>|null $a */
    public static function fromArray(?array $a): self
    {
        $n = fn (mixed $v): ?int => is_int($v) ? max(0, $v) : null;
        return new self($n($a[self::PAPER] ?? null), $n($a[self::PRINTS] ?? null));
    }

    private function lower(string $kind): void
    {
        if ($kind === self::PAPER && $this->paper !== null) {
            $this->paper = max(0, $this->paper - 1);
        } elseif ($kind === self::PRINTS && $this->prints !== null) {
            $this->prints = max(0, $this->prints - 1);
        }
    }
}

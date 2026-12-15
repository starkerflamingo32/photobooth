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

    /** {{LOW_THRESHOLD}} until the operator sets it (Appendix A, FR-8.2, FR-8.18). */
    public const LOW_THRESHOLD = 3;
    /** The range the operator may set it to (FR-8.18, FR-8.19). */
    public const THRESHOLD_MIN = 2;
    public const THRESHOLD_MAX = 60;

    public const LEVEL_UNKNOWN = 'unknown';
    public const LEVEL_OK = 'ok';
    public const LEVEL_LOW = 'low';
    /** Alert level only (FR-8c.24): a count of 1; the page shows it as low (FR-8.2). */
    public const LEVEL_LAST = 'last';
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

    /** The level the printer status page warns by (FR-8.2, FR-8.4): low from 1 to the threshold. */
    public static function level(?int $count, int $threshold = self::LOW_THRESHOLD): string
    {
        return match (true) {
            $count === null => self::LEVEL_UNKNOWN,
            $count <= 0 => self::LEVEL_EMPTY,
            $count <= $threshold => self::LEVEL_LOW,
            default => self::LEVEL_OK,
        };
    }

    /**
     * The level the mail alerts go by (§8c.1): low from 2 to the threshold
     * (FR-8c.4), last at 1 (FR-8c.24), empty at 0 (FR-8c.5).
     */
    public static function alertLevel(?int $count, int $threshold = self::LOW_THRESHOLD): string
    {
        return $count === 1 ? self::LEVEL_LAST : self::level($count, $threshold);
    }

    /** A threshold the operator may set (FR-8.18, FR-8.19): a whole number from 2 to 60. */
    public static function validThreshold(mixed $value): bool
    {
        return is_int($value) && $value >= self::THRESHOLD_MIN && $value <= self::THRESHOLD_MAX;
    }

    /**
     * The threshold in booth-printd's state or settings; 3 while unset or not valid.
     *
     * @param array<string, mixed>|null $a
     */
    public static function thresholdOf(?array $a): int
    {
        $t = $a['low_threshold'] ?? null;
        return self::validThreshold($t) ? (int) $t : self::LOW_THRESHOLD;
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

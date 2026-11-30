<?php

declare(strict_types=1);

namespace Photobooth\Booth\Print\Query;

/**
 * One printer status query answer (FSD FR-9.8, FR-9.9). Only the four kinds
 * are reported; layer names from the query are never used (R14). A *no
 * answer* keeps why: the printer was not found at all (unreachable, e.g.
 * switched off) or the query hung or failed on USB (FR-6.15 tells them apart).
 */
final class QueryResult
{
    public const PRINTING = 'printing';
    public const IDLE = 'idle';
    public const ERROR = 'error';
    public const NO_ANSWER = 'no-answer';

    public const WHY_UNREACHABLE = 'unreachable';
    public const WHY_HANG = 'hang';

    private function __construct(
        public readonly string $kind,
        public readonly ?string $text = null,
        public readonly ?string $why = null,
    ) {
    }

    /**
     * @param list<string> $lines stderr lines of `gutenprint53+usb -s`
     * @param int $exit its exit code; logged, not used to classify (FR-9.8)
     * @param bool $stopped the query was stopped after T_query_hang (FR-9.13)
     */
    public static function classify(array $lines, int $exit, bool $stopped = false): self
    {
        if ($stopped) {
            return new self(self::NO_ANSWER, 'stopped after T_query_hang', self::WHY_HANG);
        }
        $state = null;
        $error = null;
        $notFound = false;
        foreach ($lines as $line) {
            $line = trim($line);
            if (preg_match('/^INFO:\s*Printer state:\s*(.+)$/', $line, $m)) {
                $state = trim($m[1]);
            } elseif (preg_match('/^INFO:\s*Printer error:\s*(.+)$/', $line, $m)) {
                $error = trim($m[1]);
            } elseif (preg_match('/No matching printers found/i', $line)) {
                $notFound = true;
            }
        }
        if ($error !== null) {
            return new self(self::ERROR, $error);
        }
        // The state line counts whatever the exit code: the real backend
        // answers `Printer state: Idle` and `Media type: None`, then exits 1
        // (laptop, 2026-11-29, acceptance F-A1-2).
        if ($state !== null) {
            if ($state === 'Idle') {
                return new self(self::IDLE);
            }
            if ($state === 'Feeding Paper' || str_starts_with($state, 'Printing ')) {
                return new self(self::PRINTING);
            }
            // A state the query has never shown: not an error, not evidence.
            return new self(self::NO_ANSWER, 'unknown state: ' . $state, self::WHY_HANG);
        }
        if ($notFound) {
            return new self(self::NO_ANSWER, 'printer not found', self::WHY_UNREACHABLE);
        }
        $last = $lines === [] ? 'exit ' . $exit : trim((string) end($lines));
        foreach ($lines as $line) {
            if (str_starts_with(trim($line), 'ERROR:')) {
                $last = preg_replace('/^ERROR:\s*/', '', trim($line));
                break;
            }
        }
        return new self(self::NO_ANSWER, (string) $last, self::WHY_HANG);
    }

    /** Text for the evidence list and the log. */
    public function label(): string
    {
        return $this->kind . ($this->text !== null ? ' (' . $this->text . ')' : '');
    }
}

<?php

declare(strict_types=1);

namespace Photobooth\Booth\Print\Query;

/**
 * Printer status query results for the held copy since its error, in order
 * (FSD FR-9.12), and the auto-resume decision they allow (FR-6.15).
 */
final class HeldCopyEvidence
{
    public const PRINTED = 'printed';
    public const NOTHING_PRINTED = 'nothing-printed';

    /** What the phone shows when the operator chooses "Foto fehlt" (FR-12b.22, FR-12b.40). */
    public const PROMPT_POWER_CYCLE = 'power-cycle';
    public const PROMPT_WAIT = 'wait';
    public const PROMPT_CONFIRM = 'confirm';

    /** @var list<QueryResult> */
    private array $results = [];

    public function add(QueryResult $r): void
    {
        $this->results[] = $r;
    }

    public function latest(): ?QueryResult
    {
        return $this->results === [] ? null : $this->results[count($this->results) - 1];
    }

    /**
     * FR-7.27: the printer is printing the held copy now: the latest answer
     * that is not a query hang is *printing*. A hang while it prints
     * (libusb error -7 at layer changes, R14) keeps it; *idle*, an error or
     * *unreachable* end it.
     */
    public function printingNow(): bool
    {
        for ($i = count($this->results) - 1; $i >= 0; $i--) {
            $r = $this->results[$i];
            if ($r->kind === QueryResult::NO_ANSWER && $r->why === QueryResult::WHY_HANG) {
                continue;
            }
            return $r->kind === QueryResult::PRINTING;
        }
        return false;
    }

    /**
     * FR-9.12: *printed* when an *idle* follows *printing*; *nothing printed*
     * when the latest answer is *idle* and *printing* was never seen; else
     * null. The printer can report *idle* for a moment after a fix before it
     * starts the held photo, so an early *idle* decides nothing.
     */
    public function outcome(): ?string
    {
        $printing = false;
        $printed = false;
        foreach ($this->results as $r) {
            if ($r->kind === QueryResult::PRINTING) {
                $printing = true;
            } elseif ($r->kind === QueryResult::IDLE && $printing) {
                $printed = true;
            }
        }
        if ($printed) {
            return self::PRINTED;
        }
        return (!$printing && $this->latest()?->kind === QueryResult::IDLE) ? self::NOTHING_PRINTED : null;
    }

    /**
     * FR-6.15: the decision the booth may take by itself, or null when the
     * operator decides. Only with *idle* as the latest answer:
     * (a) *printing* seen, then *idle*, and the printer never *unreachable*
     *     from the first *printing* on → "Foto ist da"; a query hang while
     *     it prints (libusb error -7 at layer changes, R14) does not count
     *     against it (v0.47, acceptance A-2, F-A2-1);
     * (b) *printing* never seen, the printer unreachable (power cycle) at some
     *     point and no hang since the error → "Foto fehlt";
     * anything else → null.
     */
    public function autoDecision(): ?string
    {
        if ($this->latest()?->kind !== QueryResult::IDLE) {
            return null;
        }
        $printingSeen = false;
        $unreachableSincePrinting = false;
        $unreachable = false;
        $hang = false;
        foreach ($this->results as $r) {
            if ($r->kind === QueryResult::PRINTING) {
                $printingSeen = true;
            } elseif ($r->kind === QueryResult::NO_ANSWER) {
                if ($r->why === QueryResult::WHY_UNREACHABLE) {
                    // Switched off or unplugged after printing: the photo may be lost.
                    $unreachableSincePrinting = $unreachableSincePrinting || $printingSeen;
                    $unreachable = true;
                } else {
                    $hang = true;
                }
            }
        }
        if ($printingSeen) {
            return $unreachableSincePrinting ? null : 'foto-da';
        }
        return ($unreachable && !$hang) ? 'foto-fehlt' : null;
    }

    /**
     * The prompt before "Foto fehlt": the power-cycle prompt unless the latest
     * answer is *idle* with no printer error (FR-12b.22); the wait prompt when
     * it is, but *printing* was not seen and the printer was not unreachable
     * since the error, so it may still print the held photo by itself
     * (FR-12b.40); otherwise the normal confirmation.
     */
    public function fotoFehltPrompt(): string
    {
        if ($this->latest()?->kind !== QueryResult::IDLE) {
            return self::PROMPT_POWER_CYCLE;
        }
        foreach ($this->results as $r) {
            if ($r->kind === QueryResult::PRINTING || ($r->kind === QueryResult::NO_ANSWER && $r->why === QueryResult::WHY_UNREACHABLE)) {
                return self::PROMPT_CONFIRM;
            }
        }
        return self::PROMPT_WAIT;
    }
}

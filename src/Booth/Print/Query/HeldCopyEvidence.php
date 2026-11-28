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
     * (a) *printing* seen, then *idle*, with no *no answer* from the first
     *     *printing* on → "Foto ist da";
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
        $gapSincePrinting = false;
        $unreachable = false;
        $hang = false;
        foreach ($this->results as $r) {
            if ($r->kind === QueryResult::PRINTING) {
                $printingSeen = true;
            } elseif ($r->kind === QueryResult::NO_ANSWER) {
                // A gap once printing was seen stays a gap (FR-6.15 unit row: printing, hang, Idle).
                $gapSincePrinting = $gapSincePrinting || $printingSeen;
                if ($r->why === QueryResult::WHY_UNREACHABLE) {
                    $unreachable = true;
                } else {
                    $hang = true;
                }
            }
        }
        if ($printingSeen) {
            return $gapSincePrinting ? null : 'foto-da';
        }
        return ($unreachable && !$hang) ? 'foto-fehlt' : null;
    }
}

<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Booth\Print;

use Photobooth\Booth\Print\Query\HeldCopyEvidence;
use Photobooth\Booth\Print\Query\QueryResult;
use PHPUnit\Framework\TestCase;

/**
 * Printer status query, FSD FR-9.8, FR-9.9, FR-9.12 and the FR-6.15 unit rows.
 * Lines as the real query printed them in P-1 (and the simulator replays).
 */
final class QueryTest extends TestCase
{
    private const PREAMBLE = [
        'STATE: +connecting-to-device',
        'DEBUG: Initializing \'Canon SELPHY CP (new)\' backend (version 0.22)',
    ];

    private static function answer(string $state, ?string $error = null): QueryResult
    {
        $lines = array_merge(self::PREAMBLE, ['INFO: Printer state: ' . $state, 'INFO: Media type: P']);
        if ($error !== null) {
            $lines[] = 'INFO: Printer error: ' . $error;
        }
        return QueryResult::classify($lines, 0);
    }

    private static function hang(): QueryResult
    {
        return QueryResult::classify(array_merge(self::PREAMBLE, [
            'ERROR: Failure to receive data from printer (libusb error -7: (0/12 from 0x82))',
            'ERROR: Unable to attach to printer!',
        ]), 1);
    }

    private static function unreachable(): QueryResult
    {
        return QueryResult::classify(['STATE: +connecting-to-device', 'ERROR: Printer open failure (No matching printers found!)'], 1);
    }

    /** T-9-l, FR-9.8: a printing state is *printing*; the layer name is not reported. */
    public function testPrintingWithoutLayerName(): void
    {
        $r = self::answer('Printing MAGENTA');
        $this->assertSame(QueryResult::PRINTING, $r->kind);
        $this->assertNull($r->text);
        $this->assertSame(QueryResult::PRINTING, self::answer('Feeding Paper')->kind);
    }

    /**
     * T-9-r, FR-9.8: the event laptop's query (acceptance A-1, 2026-11-29) answers
     * with a valid state, `Media type: None` and exit 1; the state still counts.
     */
    public function testStateCountsWhateverTheExitCode(): void
    {
        $laptop = static fn (string $state, ?string $error = null): QueryResult => QueryResult::classify(array_merge(
            ['STATE: +connecting-to-device', 'STATE: +org.gutenprint.searching-for-device', 'DEBUG: Probing VID: 04A9 PID: 32db',
                'STATE: -org.gutenprint.searching-for-device', 'STATE: -offline-report', 'STATE: -connecting-to-device',
                'DEBUG: Initializing \'Canon SELPHY CP (new)\' backend (version 0.22)', 'PPD: StpUsbBackend="canonselphyneo"',
                'INFO: Printer state: ' . $state, 'INFO: Media type: None'],
            $error !== null ? ['INFO: Printer error: ' . $error] : [],
            ['STATE: -connecting-to-device']
        ), 1);
        $this->assertSame(QueryResult::IDLE, $laptop('Idle')->kind);
        $this->assertSame(QueryResult::PRINTING, $laptop('Printing CYAN')->kind);
        $this->assertSame(QueryResult::PRINTING, $laptop('Feeding Paper')->kind);
        $e = $laptop('Feeding Paper', 'Paper Feed');
        $this->assertSame(QueryResult::ERROR, $e->kind);
        $this->assertSame('Paper Feed', $e->text);
        // Printing, then Idle, all with exit 1: auto-resume decides (FR-6.15 (a)).
        $ev = new HeldCopyEvidence();
        foreach ([$laptop('Feeding Paper', 'Paper Feed'), $laptop('Printing YELLOW'), $laptop('Idle')] as $r) {
            $ev->add($r);
        }
        $this->assertSame('foto-da', $ev->autoDecision());
        // Without a state line it stays *no answer*.
        $this->assertSame(QueryResult::NO_ANSWER, QueryResult::classify(['STATE: +connecting-to-device', 'STATE: -connecting-to-device'], 1)->kind);
    }

    public function testIdleAndError(): void
    {
        $this->assertSame(QueryResult::IDLE, self::answer('Idle')->kind);
        $e = self::answer('Feeding Paper', 'Paper Feed');
        $this->assertSame(QueryResult::ERROR, $e->kind);
        $this->assertSame('Paper Feed', $e->text);
    }

    /** T-9-o, FR-9.9: a hang with libusb error -7 is *no answer*, never a printer error. */
    public function testHangIsNoAnswer(): void
    {
        $r = self::hang();
        $this->assertSame(QueryResult::NO_ANSWER, $r->kind);
        $this->assertSame(QueryResult::WHY_HANG, $r->why);
        $this->assertStringContainsString('libusb error -7', (string) $r->text);
        $stopped = QueryResult::classify([], -1, true);
        $this->assertSame(QueryResult::NO_ANSWER, $stopped->kind);
    }

    public function testUnreachable(): void
    {
        $r = self::unreachable();
        $this->assertSame(QueryResult::NO_ANSWER, $r->kind);
        $this->assertSame(QueryResult::WHY_UNREACHABLE, $r->why);
    }

    /** T-9-m, FR-9.12: Feeding, Printing, Idle → *printed*. */
    public function testPrinted(): void
    {
        $e = new HeldCopyEvidence();
        foreach ([self::answer('Feeding Paper'), self::answer('Printing YELLOW'), self::answer('Idle')] as $r) {
            $e->add($r);
        }
        $this->assertSame(HeldCopyEvidence::PRINTED, $e->outcome());
    }

    /** T-9-n, FR-9.12: Idle only (power cycle) → *nothing printed*. */
    public function testNothingPrinted(): void
    {
        $e = new HeldCopyEvidence();
        $e->add(self::unreachable());
        $e->add(self::answer('Idle'));
        $this->assertSame(HeldCopyEvidence::NOTHING_PRINTED, $e->outcome());
    }

    /** FR-6.15 (a): printing, Idle, no gap → "Foto ist da". */
    public function testAutoFotoDa(): void
    {
        $e = new HeldCopyEvidence();
        $e->add(self::answer('Feeding Paper', 'Paper Feed'));
        $e->add(self::answer('Printing YELLOW'));
        $e->add(self::answer('Printing CYAN'));
        $this->assertNull($e->autoDecision(), 'no decision before Idle');
        $e->add(self::answer('Idle'));
        $this->assertSame('foto-da', $e->autoDecision());
    }

    /** After a refill the printer reports Idle for a moment before it prints the held photo (T-6-d). */
    public function testIdleBeforeTheHeldPrintDecidesNothing(): void
    {
        $e = new HeldCopyEvidence();
        $e->add(self::answer('Feeding Paper', 'Paper Feed'));
        $e->add(self::answer('Idle'));
        $this->assertNull($e->autoDecision(), 'no power cycle: the operator would decide here');
        $this->assertSame(HeldCopyEvidence::NOTHING_PRINTED, $e->outcome());
        $e->add(self::answer('Printing YELLOW'));
        $this->assertNull($e->outcome(), 'printing again: not decided yet');
        $e->add(self::answer('Printing LAMINATE'));
        $e->add(self::answer('Idle'));
        $this->assertSame(HeldCopyEvidence::PRINTED, $e->outcome());
        $this->assertSame('foto-da', $e->autoDecision());
    }

    /**
     * T-6-n, FR-6.15 unit row (v0.47): printing, 17 s hang, printing, Idle →
     * "Foto ist da". The real SELPHY's query hangs at layer changes while it
     * prints (acceptance A-2, F-A2-1: printing, hang, printing, hang, Idle).
     */
    public function testHangBetweenPrintingAndIdleStillDecidesFotoDa(): void
    {
        $e = new HeldCopyEvidence();
        $e->add(self::answer('Printing YELLOW'));
        $e->add(self::hang());
        $e->add(self::answer('Printing MAGENTA'));
        $e->add(self::hang());
        $e->add(self::answer('Idle'));
        $this->assertSame(HeldCopyEvidence::PRINTED, $e->outcome());
        $this->assertSame('foto-da', $e->autoDecision());
    }

    /** T-6-s, FR-6.15 unit row (v0.47): printing, printer unreachable, Idle → operator asked. */
    public function testUnreachableBetweenPrintingAndIdleAsksOperator(): void
    {
        $e = new HeldCopyEvidence();
        $e->add(self::answer('Printing YELLOW'));
        $e->add(self::unreachable());
        $e->add(self::answer('Idle'));
        $this->assertNull($e->autoDecision());
        $this->assertSame(HeldCopyEvidence::PRINTED, $e->outcome(), 'still evidence for the operator');
    }

    /** FR-6.15 (b): unreachable (power cycle), Idle, never printing → "Foto fehlt". */
    public function testAutoFotoFehlt(): void
    {
        $e = new HeldCopyEvidence();
        $e->add(self::answer('Idle', 'Unknown Error'));
        $e->add(self::unreachable());
        $e->add(self::unreachable());
        $e->add(self::answer('Idle'));
        $this->assertSame('foto-fehlt', $e->autoDecision());
    }

    public function testIdleWithoutPowerCycleAsksOperator(): void
    {
        $e = new HeldCopyEvidence();
        $e->add(self::answer('Idle'));
        $this->assertNull($e->autoDecision());
        $e2 = new HeldCopyEvidence();
        $e2->add(self::unreachable());
        $e2->add(self::hang());
        $e2->add(self::answer('Idle'));
        $this->assertNull($e2->autoDecision(), 'a hang since the error rules (b) out');
    }

    public function testErrorStillActiveAsksOperator(): void
    {
        $e = new HeldCopyEvidence();
        $e->add(self::answer('Printing YELLOW'));
        $e->add(self::answer('Feeding Paper', 'Paper Feed'));
        $this->assertNull($e->autoDecision());
    }

    /** FR-12b.22: no result yet, error still active, printing or no answer → power-cycle prompt. */
    public function testPowerCyclePrompt(): void
    {
        $this->assertSame(HeldCopyEvidence::PROMPT_POWER_CYCLE, (new HeldCopyEvidence())->fotoFehltPrompt());
        foreach ([self::answer('Feeding Paper', 'Paper Feed'), self::answer('Printing YELLOW'), self::hang(), self::unreachable()] as $latest) {
            $e = new HeldCopyEvidence();
            $e->add($latest);
            $this->assertSame(HeldCopyEvidence::PROMPT_POWER_CYCLE, $e->fotoFehltPrompt(), $latest->label());
        }
    }

    /** FR-12b.40: Idle without error, no printing and no power cycle since the error → wait prompt. */
    public function testWaitPrompt(): void
    {
        $e = new HeldCopyEvidence();
        $e->add(self::answer('Feeding Paper', 'Paper Feed'));
        $e->add(self::hang());
        $e->add(self::answer('Idle'));
        $this->assertSame(HeldCopyEvidence::PROMPT_WAIT, $e->fotoFehltPrompt());
    }

    /** Idle after a power cycle, or after printing: the normal confirmation (FR-12b.22, FR-12b.40 second row). */
    public function testNormalConfirmation(): void
    {
        $e = new HeldCopyEvidence();
        $e->add(self::answer('Idle', 'Unknown Error'));
        $e->add(self::unreachable());
        $e->add(self::answer('Idle'));
        $this->assertSame(HeldCopyEvidence::PROMPT_CONFIRM, $e->fotoFehltPrompt());
        $p = new HeldCopyEvidence();
        $p->add(self::answer('Printing YELLOW'));
        $p->add(self::answer('Idle'));
        $this->assertSame(HeldCopyEvidence::PROMPT_CONFIRM, $p->fotoFehltPrompt());
    }

    /** T-7-ab: FR-7.27 printing now; a hang while printing keeps it, idle/error/unreachable end it. */
    public function testPrintingNow(): void
    {
        $e = new HeldCopyEvidence();
        $this->assertFalse($e->printingNow());
        $e->add(self::hang());
        $this->assertFalse($e->printingNow());
        $e->add(self::answer('Printing YELLOW'));
        $this->assertTrue($e->printingNow());
        $e->add(self::hang());
        $this->assertTrue($e->printingNow());
        $e->add(self::answer('Idle'));
        $this->assertFalse($e->printingNow());
        $e->add(self::answer('Printing CYAN'));
        $e->add(self::unreachable());
        $this->assertFalse($e->printingNow());
        $e->add(self::answer('Printing CYAN'));
        $e->add(self::answer('Idle', 'No Paper (03)'));
        $this->assertFalse($e->printingNow());
    }
}

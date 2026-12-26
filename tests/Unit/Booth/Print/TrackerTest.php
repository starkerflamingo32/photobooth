<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Booth\Print;

use Photobooth\Booth\Print\Cups\BackendMessage;
use Photobooth\Booth\Print\Tracker\Copy;
use Photobooth\Booth\Print\Tracker\Request;
use Photobooth\Booth\Print\Tracker\Stage;
use Photobooth\Booth\Print\Tracker\Tracker;
use PHPUnit\Framework\TestCase;

/**
 * Print Status Tracker, FSD §5.2 / §5.3 unit-tier contracts.
 */
final class TrackerTest extends TestCase
{
    private const JOB = 101;

    private function tracker(int $copies = 1): Tracker
    {
        $t = new Tracker();
        $this->assertSame([['submit', 1]], $t->start('r1', 'photo.jpg', $copies, 0.0));
        return $t;
    }

    private static function msg(string $text): BackendMessage
    {
        return BackendMessage::parse('INFO: ' . $text);
    }

    private function printThrough(Tracker $t, int $job, float $from, string ...$texts): float
    {
        $time = $from;
        foreach ($texts as $text) {
            $time += 10.0;
            $t->message($job, self::msg($text), $time);
        }
        return $time;
    }

    private function req(Tracker $t): Request
    {
        $this->assertNotNull($t->request);
        return $t->request;
    }

    private function copy(Tracker $t): Copy
    {
        $c = $t->currentCopy();
        $this->assertNotNull($c);
        return $c;
    }

    /** @phpstan-impure the tracker moves on between calls */
    private function stage(Tracker $t): ?Stage
    {
        return $t->currentCopy()?->stage;
    }

    /** T-5-a, FR-5.1: SENT only after CUPS accepted the job. */
    public function testSentOnlyAfterAcceptance(): void
    {
        $t = $this->tracker();
        $this->assertNull($this->stage($t));
        $this->assertSame(Request::PHASE_SUBMITTING, $this->req($t)->phase);
        $t->accepted(self::JOB, 1.0);
        $this->assertSame(Stage::SENT, $this->stage($t));
    }

    /** FR-5.9: a refused job goes to ERROR with the CUPS reason. */
    public function testRefusedGoesToError(): void
    {
        $t = $this->tracker();
        $t->refused('Destination "selphy" is not accepting jobs.', 1.0);
        $this->assertSame(Stage::ERROR, $this->stage($t));
        $this->assertSame('Destination "selphy" is not accepting jobs.', $this->copy($t)->error);
    }

    /** T-5-c, FR-5.2: Feeding Paper, YELLOW … LAMINATE set FEEDING, LAYER_1 … LAYER_4 in order. */
    public function testStagesInOrder(): void
    {
        $t = $this->tracker();
        $t->accepted(self::JOB, 0.0);
        $seen = [];
        $time = 0.0;
        foreach (['Printer state: Feeding Paper', 'Printer state: Printing YELLOW', 'Printer state: Printing MAGENTA', 'Printer state: Printing CYAN', 'Printer state: Printing LAMINATE'] as $text) {
            $t->message(self::JOB, self::msg($text), $time += 5.0);
            $seen[] = $this->stage($t);
        }
        $this->assertSame([Stage::FEEDING, Stage::LAYER_1, Stage::LAYER_2, Stage::LAYER_3, Stage::LAYER_4], $seen);
    }

    /** T-5-d, FR-5.19: a message naming the same or an earlier stage is logged, the stage stays. */
    public function testEarlierStageIsLoggedNotApplied(): void
    {
        $t = $this->tracker();
        $t->accepted(self::JOB, 0.0);
        $this->printThrough($t, self::JOB, 0.0, 'Printer state: Printing YELLOW', 'Printer state: Printing MAGENTA', 'Printer state: Printing CYAN');
        $t->drainLog();
        $t->message(self::JOB, self::msg('Printer state: Printing MAGENTA'), 40.0);
        $this->assertSame(Stage::LAYER_3, $this->stage($t));
        $log = $t->drainLog();
        $this->assertSame('message-stage-not-later', $log[0]['event']);
        $this->assertSame('Printer state: Printing MAGENTA', $log[0]['text']);
    }

    /** T-5-e, FR-5.3: Print complete after LAYER_4 sets DONE. */
    public function testCompleteAfterLayer4IsDone(): void
    {
        $t = $this->tracker();
        $t->accepted(self::JOB, 0.0);
        $time = $this->printThrough($t, self::JOB, 0.0, 'Printer state: Printing YELLOW', 'Printer state: Printing MAGENTA', 'Printer state: Printing CYAN', 'Printer state: Printing LAMINATE');
        $effects = $t->message(self::JOB, self::msg('Print complete (0 copies remaining)'), $time + 12.0);
        $this->assertSame(Stage::DONE, $this->stage($t));
        $this->assertSame([['done', 1], ['finished']], $effects);
        $this->assertFalse($this->req($t)->isUnfinished());
    }

    /** FR-5.3: CUPS completed after LAYER_4, whichever comes first, also sets DONE. */
    public function testCupsCompletedAfterLayer4IsDone(): void
    {
        $t = $this->tracker();
        $t->accepted(self::JOB, 0.0);
        $this->printThrough($t, self::JOB, 0.0, 'Printer state: Printing YELLOW', 'Printer state: Printing MAGENTA', 'Printer state: Printing CYAN', 'Printer state: Printing LAMINATE');
        $t->completed(self::JOB, 60.0);
        $this->assertSame(Stage::DONE, $this->stage($t));
        $t->message(self::JOB, self::msg('Print complete (0 copies remaining)'), 60.5);
        $this->assertSame(Stage::DONE, $this->stage($t));
    }

    /** T-5-f, FR-5.4 / FR-5.6: completed before LAYER_4 goes to AWAIT_OPERATOR, status unclear, never DONE. */
    public function testCompletedBeforeLayer4IsUnclear(): void
    {
        $t = $this->tracker();
        $t->accepted(self::JOB, 0.0);
        $t->message(self::JOB, self::msg('Printer state: Printing YELLOW'), 10.0);
        $t->completed(self::JOB, 10.4);
        $this->assertSame(Stage::AWAIT_OPERATOR, $this->stage($t));
        $this->assertSame('status-unclear', $this->copy($t)->cause);
        $this->assertTrue($this->req($t)->isUnfinished());
    }

    /** T-5-h, FR-5.5: a stage longer than its limit sets AWAIT_OPERATOR / stall, not before. */
    public function testStallAfterLimitsOnly(): void
    {
        $t = $this->tracker();
        $t->accepted(self::JOB, 0.0);
        $t->message(self::JOB, self::msg('Printer state: Feeding Paper'), 5.0);
        $t->tick(40.0);
        $this->assertSame(Stage::FEEDING, $this->stage($t), 'T_sent_to_layer1 runs from SENT through FEEDING');
        $t->tick(40.5);
        $this->assertSame(Stage::AWAIT_OPERATOR, $this->stage($t));
        $this->assertSame('stall', $this->copy($t)->cause);
    }

    public function testLayerStallLimit(): void
    {
        $t = $this->tracker();
        $t->accepted(self::JOB, 0.0);
        $t->message(self::JOB, self::msg('Printer state: Printing YELLOW'), 10.0);
        $t->tick(30.0);
        $this->assertSame(Stage::LAYER_1, $this->stage($t));
        $t->tick(30.5);
        $this->assertSame(Stage::AWAIT_OPERATOR, $this->stage($t));
    }

    /** T-9-h, FR-9.14 / R17: an unknown message is logged with its text, stage unchanged. */
    public function testUnknownMessageDoesNotMove(): void
    {
        $t = $this->tracker();
        $t->accepted(self::JOB, 0.0);
        $t->message(self::JOB, self::msg('Printer state: Printing YELLOW'), 10.0);
        $t->drainLog();
        $t->message(self::JOB, self::msg('Printer state: Printing BLACK'), 11.0);
        $this->assertSame(Stage::LAYER_1, $this->stage($t));
        $log = $t->drainLog();
        $this->assertSame('message-unknown', $log[0]['event']);
        $this->assertSame('Printer state: Printing BLACK', $log[0]['text']);
    }

    /** T-5-l, FR-5.14: query results and messages in ERROR are evidence with timestamps. */
    public function testEvidenceInError(): void
    {
        $t = $this->tracker();
        $t->accepted(self::JOB, 0.0);
        $t->printerError('Paper Feed (02)', 14.0);
        $this->assertSame(Stage::ERROR, $this->stage($t));
        $t->query('printing', 30.0);
        $t->query('idle', 90.0);
        $ev = $this->copy($t)->evidence;
        $this->assertSame([[30.0, 'printing'], [90.0, 'idle']], array_map(fn ($e) => [$e['t'], $e['text']], $ev));
    }

    /** T-12b-n, FR-12b.17: a decision outside ERROR / AWAIT_OPERATOR is ignored and logged. */
    public function testDecisionOnlyWhileWaiting(): void
    {
        $t = $this->tracker();
        $t->accepted(self::JOB, 0.0);
        $t->message(self::JOB, self::msg('Printer state: Printing MAGENTA'), 20.0);
        $t->drainLog();
        $this->assertSame([], $t->decide(Tracker::FOTO_DA, Tracker::SRC_OPERATOR, 21.0));
        $this->assertSame(Stage::LAYER_2, $this->stage($t));
        $this->assertSame('decision-ignored', $t->drainLog()[0]['event']);
    }

    /** §5.4 held photo printed: ERROR → "Foto ist da" → DONE, job cancelled before re-enable. */
    public function testFotoIstDaReconcilesByCancel(): void
    {
        $t = $this->tracker();
        $t->accepted(self::JOB, 0.0);
        $t->printerError('Paper Feed (02)', 14.0);
        $effects = $t->decide(Tracker::FOTO_DA, Tracker::SRC_OPERATOR, 100.0);
        $this->assertSame([['reconcile', 'cancel', self::JOB], ['done', 1], ['finished']], $effects);
        $this->assertSame(Stage::DONE, $this->stage($t));
    }

    /** §5.4 held photo lost: ERROR → "Foto fehlt" → SENT with the same job kept. */
    public function testFotoFehltKeepsJob(): void
    {
        $t = $this->tracker();
        $t->accepted(self::JOB, 0.0);
        $t->message(self::JOB, self::msg('Printer state: Printing YELLOW'), 10.0);
        $t->printerError('Unknown Error (0c)', 35.0);
        $effects = $t->decide(Tracker::FOTO_FEHLT, Tracker::SRC_OPERATOR, 100.0);
        $this->assertSame([['reconcile', 'keep', self::JOB]], $effects);
        $this->assertSame(Stage::SENT, $this->stage($t));
        $this->assertTrue($this->copy($t)->sheetQuestion['layer1'] ?? false, 'kept for "Blatt verbraucht?" (FR-8.15)');
        $t->tick(140.0);
        $this->assertSame(Stage::SENT, $this->stage($t), 'stall limit restarts at the decision');
    }

    /** FR-12b.18 / FR-12b.34: only the first decision is applied. */
    public function testSecondDecisionIgnored(): void
    {
        $t = $this->tracker();
        $t->accepted(self::JOB, 0.0);
        $t->printerError('Paper Feed (02)', 14.0);
        $t->decide(Tracker::FOTO_DA, Tracker::SRC_OPERATOR, 100.0);
        $t->drainLog();
        $this->assertSame([], $t->decide(Tracker::FOTO_FEHLT, Tracker::SRC_OPERATOR, 101.0));
        $this->assertSame(Stage::DONE, $this->stage($t));
        $this->assertSame('decision-ignored', $t->drainLog()[0]['event']);
    }

    /** FR-5.18 / FR-5.20: 0x0A cancel is ERROR, only "Behoben" applies, it resends as a new job. */
    public function testMediaMismatch(): void
    {
        $t = $this->tracker();
        $t->accepted(self::JOB, 0.0);
        $t->cancelled(self::JOB, 'Printer error: Incorrect media for job (0a)', 3.0);
        $this->assertSame(Stage::ERROR, $this->stage($t));
        $this->assertTrue($this->copy($t)->mediaMismatch);
        $this->assertNull($this->copy($t)->job);
        $logged = array_values(array_filter($t->drainLog(), fn ($e) => $e['event'] === 'media-mismatch'));
        $this->assertSame(self::JOB, $logged[0]['job'], 'logged with the cancelled job (FR-14.1)');
        $this->assertSame([], $t->decide(Tracker::FOTO_DA, Tracker::SRC_OPERATOR, 10.0));
        $this->assertSame([['submit', 1]], $t->decide(Tracker::BEHOBEN, Tracker::SRC_OPERATOR, 11.0));
        $t->accepted(self::JOB + 1, 12.0);
        $this->assertSame(Stage::SENT, $this->stage($t));
    }

    public function testBehobenNotOfferedForOtherErrors(): void
    {
        $t = $this->tracker();
        $t->accepted(self::JOB, 0.0);
        $t->printerError('Paper Feed (02)', 14.0);
        $this->assertSame([], $t->decide(Tracker::BEHOBEN, Tracker::SRC_OPERATOR, 20.0));
        $this->assertSame(Stage::ERROR, $this->stage($t));
    }

    /** A plain cancel ends the request (CANCELLED). */
    public function testCancelled(): void
    {
        $t = $this->tracker(2);
        $t->accepted(self::JOB, 0.0);
        $this->assertSame([['finished']], $t->cancelled(self::JOB, 'Printer state: Printing CYAN', 30.0));
        $this->assertSame(Stage::CANCELLED, $this->stage($t));
        $this->assertFalse($this->req($t)->isUnfinished());
    }

    /** FR-5.11 / FR-7.19: copy k+1 only after copy k DONE plus T_take_hint. */
    public function testCopiesOneAfterAnother(): void
    {
        $t = $this->tracker(2);
        $t->accepted(self::JOB, 0.0);
        $time = $this->printThrough($t, self::JOB, 0.0, 'Printer state: Printing YELLOW', 'Printer state: Printing MAGENTA', 'Printer state: Printing CYAN', 'Printer state: Printing LAMINATE');
        $this->assertSame([['done', 1]], $t->message(self::JOB, self::msg('Print complete (0 copies remaining)'), $time));
        $this->assertSame(Request::PHASE_BETWEEN, $this->req($t)->phase);
        $this->assertTrue($this->req($t)->isUnfinished());
        $this->assertSame([], $t->tick($time + 2.9));
        $this->assertSame([['submit', 2]], $t->tick($time + 3.0));
        $this->assertSame(2, $this->copy($t)->k);
    }

    /** FR-5.13: restart with an unfinished job → AWAIT_OPERATOR, cause restart. */
    public function testRestartHoldsUnfinishedJob(): void
    {
        $t = new Tracker();
        $t->restart([77], 5.0);
        $this->assertSame(Stage::AWAIT_OPERATOR, $this->stage($t));
        $this->assertSame('restart', $this->copy($t)->cause);
        $this->assertSame(77, $this->copy($t)->job);
        $this->assertTrue($this->req($t)->isUnfinished());
    }

    public function testRestartMidPrintKeepsRequest(): void
    {
        $t = $this->tracker(3);
        $t->accepted(self::JOB, 0.0);
        $t->message(self::JOB, self::msg('Printer state: Printing CYAN'), 30.0);
        $restored = new Tracker();
        $restored->request = Request::fromArray(json_decode((string) json_encode($t->request?->toArray()), true));
        $restored->restart([self::JOB], 100.0);
        $this->assertSame(Stage::AWAIT_OPERATOR, $this->copy($restored)->stage);
        $this->assertSame(3, $this->req($restored)->n);
    }

    /** "Foto fehlt" for a copy without a CUPS job sends it anew. */
    public function testFotoFehltWithoutJobResends(): void
    {
        $t = $this->tracker();
        $t->refused('client-error-not-possible', 1.0);
        $this->assertSame([['submit', 1]], $t->decide(Tracker::FOTO_FEHLT, Tracker::SRC_OPERATOR, 5.0));
        $this->assertSame(Request::PHASE_SUBMITTING, $this->req($t)->phase);
    }

    public function testLogCarriesFields(): void
    {
        $t = $this->tracker(2);
        $t->accepted(self::JOB, 1.5);
        $entry = $t->drainLog()[1];
        $this->assertSame(['t' => 1.5, 'source' => 'cups', 'event' => 'accepted', 'request' => 'r1', 'copy' => '1/2', 'job' => self::JOB], array_intersect_key($entry, array_flip(['t', 'source', 'event', 'request', 'copy', 'job'])));
    }

    /** FR-8.10, FR-8.15: operator "Foto fehlt" after `LAYER_1` opens the question with layer1; "Ja" asks for both counts. */
    public function testSheetQuestionAfterLayer1(): void
    {
        $t = $this->tracker();
        $t->accepted(self::JOB, 0.0);
        $time = $this->printThrough($t, self::JOB, 0.0, 'Printer state: Printing YELLOW', 'Printer state: Printing MAGENTA');
        $t->printerError('Paper jam (0b)', $time + 1);
        $t->decide(Tracker::FOTO_FEHLT, Tracker::SRC_OPERATOR, $time + 5);
        $this->assertSame('open', $this->copy($t)->sheetQuestion['state'] ?? null);
        $this->assertTrue($this->copy($t)->sheetQuestion['layer1']);
        $this->assertFalse($this->copy($t)->layer1Seen, 'the resent attempt reports its own layers');
        $this->assertNull($t->answerSheet('other', 1, true, $time + 6), 'another request: ignored');
        $this->assertSame([['sheet-used', true]], $t->answerSheet('r1', 1, true, $time + 7));
        $this->assertSame('yes', $this->copy($t)->sheetQuestion['state'] ?? null);
        $this->assertNull($t->answerSheet('r1', 1, true, $time + 8), 'answered once only');
    }

    /** T-8-q, FR-8.15 unit row: `Paper Feed (02)` in SENT, no layer reported → "Ja" lowers paper only. */
    public function testSheetQuestionWithoutLayer(): void
    {
        $t = $this->tracker();
        $t->accepted(self::JOB, 0.0);
        $t->printerError('Paper Feed (02)', 2.0);
        $t->decide(Tracker::FOTO_FEHLT, Tracker::SRC_OPERATOR, 5.0);
        $this->assertSame([['sheet-used', false]], $t->answerSheet('r1', 1, true, 6.0));
    }

    /** FR-8.10, FR-8.16: no question after an automatic decision; an open one is dropped when the request finishes. */
    public function testSheetQuestionDroppedAtFinish(): void
    {
        $t = $this->tracker();
        $t->accepted(self::JOB, 0.0);
        $t->printerError('Paper Feed (02)', 2.0);
        $t->decide(Tracker::FOTO_FEHLT, Tracker::SRC_QUERY, 5.0);
        $this->assertNull($this->copy($t)->sheetQuestion, 'automatic decision: no question');
        $t->printerError('Paper Feed (02)', 6.0);
        $t->decide(Tracker::FOTO_FEHLT, Tracker::SRC_OPERATOR, 7.0);
        $this->assertSame([], $t->answerSheet('r1', 1, false, 7.5), '"Nein": no effect');
        $t->printerError('Paper Feed (02)', 8.0);
        $t->decide(Tracker::FOTO_FEHLT, Tracker::SRC_OPERATOR, 9.0);
        $time = $this->printThrough($t, self::JOB, 9.0, 'Printer state: Printing YELLOW', 'Printer state: Printing MAGENTA', 'Printer state: Printing CYAN', 'Printer state: Printing LAMINATE');
        $t->message(self::JOB, self::msg('Print complete (0 copies remaining)'), $time + 1);
        $this->assertSame('dropped', $this->copy($t)->sheetQuestion['state'] ?? null);
        $this->assertNull($t->answerSheet('r1', 1, true, $time + 2), 'too late');
        $this->assertContains('sheet-question-dropped', array_column($t->drainLog(), 'event'));
    }
}

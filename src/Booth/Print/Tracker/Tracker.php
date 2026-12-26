<?php

declare(strict_types=1);

namespace Photobooth\Booth\Print\Tracker;

use Photobooth\Booth\Print\Cups\BackendMessage;
use Photobooth\Booth\Print\Timing;

/**
 * Print Status Tracker (FSD §5): the job state model of §5.2 for the current
 * print request. Pure: every method takes the event time, changes the state
 * and returns effects for the service to carry out; nothing here does I/O.
 *
 * Effects:
 *   ['submit', k]                 send copy k (prepare + new CUPS job)
 *   ['reconcile', 'cancel', job]  "Foto ist da": cancel the job if pending, re-enable (FR-6.4)
 *   ['reconcile', 'keep', job]    "Foto fehlt": keep the job, re-enable (FR-6.4)
 *   ['done', k]                   copy k reached DONE (supply counters, FR-8.1)
 *   ['sheet-used', layer1]        "Blatt verbraucht?" answered Ja (FR-8.15)
 *   ['finished']                  the request is finished (FR-6.1)
 */
final class Tracker
{
    public const FOTO_DA = 'foto-da';
    public const FOTO_FEHLT = 'foto-fehlt';
    public const BEHOBEN = 'behoben';

    public const SRC_CUPS = 'cups';
    public const SRC_BACKEND = 'backend';
    public const SRC_QUERY = 'printer-query';
    public const SRC_OPERATOR = 'operator';
    public const SRC_TIMEOUT = 'timeout';
    public const SRC_BOOTH = 'booth';

    public ?Request $request = null;

    /** @var list<array<string, mixed>> log entries since the last drain (FR-14.1) */
    private array $log = [];

    public function __construct(
        private readonly Timing $timing = new Timing(),
    ) {
    }

    /** @return list<array<string, mixed>> */
    public function drainLog(): array
    {
        $log = $this->log;
        $this->log = [];
        return $log;
    }

    /**
     * A new request (the Busy Gate has let it through).
     *
     * @return list<array<int, mixed>>
     */
    public function start(string $id, string $photo, int $n, float $t): array
    {
        $this->request = new Request($id, $photo, max(1, $n), $t);
        $this->req()->copies[] = new Copy(1);
        $this->log($t, self::SRC_BOOTH, 'request', ['photo' => $photo, 'copies' => $this->req()->n]);
        return [['submit', 1]];
    }

    /**
     * E1: CUPS accepted the current copy's job.
     *
     * @return list<array<int, mixed>>
     */
    public function accepted(int $job, float $t): array
    {
        $copy = $this->currentCopy();
        if ($copy === null || $copy->stage !== null) {
            $this->log($t, self::SRC_CUPS, 'accepted-ignored', ['job' => $job]);
            return [];
        }
        $copy->job = $job;
        $this->req()->phase = Request::PHASE_PRINTING;
        $this->enter($copy, Stage::SENT, $t, self::SRC_CUPS, 'accepted');
        return [];
    }

    /**
     * E2: CUPS refused the current copy's job.
     *
     * @return list<array<int, mixed>>
     */
    public function refused(string $reason, float $t): array
    {
        $copy = $this->currentCopy();
        if ($copy === null || $copy->stage !== null) {
            return [];
        }
        $this->req()->phase = Request::PHASE_PRINTING;
        $copy->error = $reason;
        $this->enter($copy, Stage::ERROR, $t, self::SRC_CUPS, 'refused', ['reason' => $reason]);
        return [];
    }

    /**
     * E3 / E4 (message) / unknown: a backend printer-state message for $job.
     *
     * @return list<array<int, mixed>>
     */
    public function message(int $job, BackendMessage $msg, float $t): array
    {
        $copy = $this->copyForJob($job);
        if ($copy === null) {
            $this->log($t, self::SRC_BACKEND, 'message-other-job', ['job' => $job, 'text' => $msg->text]);
            return [];
        }
        $copy->lastMessage = $msg->text;
        if ($msg->kind === BackendMessage::KIND_COMPLETE) {
            return $this->complete($copy, $t, self::SRC_BACKEND, $msg->text);
        }
        if ($msg->kind !== BackendMessage::KIND_STAGE) {
            // Unknown messages never move a copy (FR-9.14, R17); info lines are only logged.
            $this->log($t, self::SRC_BACKEND, $msg->kind === BackendMessage::KIND_UNKNOWN ? 'message-unknown' : 'message', ['job' => $job, 'text' => $msg->text], $copy);
            if ($copy->stage?->isWaiting()) {
                $this->evidence($copy, $t, self::SRC_BACKEND, $msg->text);
            }
            return [];
        }
        $stage = $msg->stage;
        $current = $copy->stage;
        if ($stage === null || $current === null || $current->isFinal()) {
            $this->log($t, self::SRC_BACKEND, 'message', ['job' => $job, 'text' => $msg->text], $copy);
            return [];
        }
        if ($current->isWaiting()) {
            $this->evidence($copy, $t, self::SRC_BACKEND, $msg->text);
            $this->log($t, self::SRC_BACKEND, 'evidence', ['job' => $job, 'text' => $msg->text], $copy);
            return [];
        }
        if ($stage->rank() <= $current->rank()) {
            // Same or earlier stage, e.g. a wrong layer after a query hang (FR-5.19).
            $this->log($t, self::SRC_BACKEND, 'message-stage-not-later', ['job' => $job, 'text' => $msg->text], $copy);
            return [];
        }
        $skipped = (int) $stage->rank() - (int) $current->rank() - 1;
        // A skipped YELLOW still means the first ink panel was used (A7).
        $copy->layer1Seen = $copy->layer1Seen || $stage->rank() >= Stage::LAYER_1->rank();
        $this->enter($copy, $stage, $t, self::SRC_BACKEND, 'stage', ['job' => $job, 'text' => $msg->text, 'skipped' => $skipped]);
        return [];
    }

    /**
     * E4 (CUPS): the job reached *completed* in CUPS.
     *
     * @return list<array<int, mixed>>
     */
    public function completed(int $job, float $t): array
    {
        $copy = $this->copyForJob($job);
        if ($copy === null) {
            return [];
        }
        return $this->complete($copy, $t, self::SRC_CUPS, 'job completed');
    }

    /**
     * E5: CUPS printer error / queue stopped while the current copy is active.
     *
     * @param array{paper: ?int}|null $counts the supply counts at this moment (FR-8.6)
     * @return list<array<int, mixed>>
     */
    public function printerError(string $text, float $t, ?array $counts = null): array
    {
        $copy = $this->currentCopy();
        if ($copy === null || $copy->stage === null || $copy->stage->isFinal()) {
            $this->log($t, self::SRC_CUPS, 'printer-error-no-job', ['text' => $text]);
            return [];
        }
        if ($copy->stage === Stage::ERROR) {
            $this->log($t, self::SRC_CUPS, 'printer-error', ['text' => $text], $copy);
            return [];
        }
        $copy->error = $text;
        $copy->cause = null;
        $copy->atError = $counts;
        $this->enter($copy, Stage::ERROR, $t, self::SRC_CUPS, 'printer-error', ['text' => $text]);
        return [];
    }

    /**
     * E7: the job was cancelled or aborted in CUPS. With the last message
     * `Printer error: Incorrect media for job (0a)` it is a printer error
     * instead (FR-5.18).
     * @return list<array<int, mixed>>
     */
    public function cancelled(int $job, ?string $lastMessage, float $t): array
    {
        $copy = $this->copyForJob($job);
        if ($copy === null || $copy->stage === null || $copy->stage->isFinal()) {
            return [];
        }
        $msg = $lastMessage !== null ? BackendMessage::parse($lastMessage) : null;
        if ($msg !== null && $msg->isMediaMismatch()) {
            $copy->error = $msg->error;
            $copy->mediaMismatch = true;
            // Logged with the cancelled job (FR-14.1), then dropped: the retry is a new job.
            $this->enter($copy, Stage::ERROR, $t, self::SRC_BACKEND, 'media-mismatch', ['text' => $msg->text]);
            $copy->job = null;
            return [];
        }
        $this->enter($copy, Stage::CANCELLED, $t, self::SRC_CUPS, 'cancelled', ['job' => $job]);
        return $this->finish($t);
    }

    /** E14: a printer status query result while the queue is stopped. */
    /**
     * @param array<string, mixed> $extra logged only (e.g. the query's start and end)
     * @return list<array<int, mixed>>
     */
    public function query(string $result, float $t, ?string $text = null, array $extra = []): array
    {
        $copy = $this->currentCopy();
        $detail = ['result' => $result] + ($text !== null ? ['text' => $text] : []) + $extra;
        if ($copy !== null && $copy->stage?->isWaiting()) {
            $this->evidence($copy, $t, self::SRC_QUERY, $result . ($text !== null ? ': ' . $text : ''));
            $this->log($t, self::SRC_QUERY, 'evidence', $detail, $copy);
        } else {
            $this->log($t, self::SRC_QUERY, 'query', $detail, $copy);
        }
        return [];
    }

    /**
     * E10 / E11 / E15: a decision from the operator web UI, or from
     * auto-resume (source printer-query). Only accepted while the current copy
     * waits (FR-12b.17); the first one wins (FR-12b.18, FR-12b.34).
     *
     * @param array<string, mixed> $extra logged with the decision (browser, power-cycle confirmation)
     * @return list<array<int, mixed>>
     */
    public function decide(string $decision, string $source, float $t, array $extra = []): array
    {
        $copy = $this->currentCopy();
        $detail = ['decision' => $decision] + $extra;
        if ($copy === null || !($copy->stage?->isWaiting() ?? false)) {
            $this->log($t, $source, 'decision-ignored', $detail + ['reason' => 'no copy waiting'], $copy);
            return [];
        }
        if ($copy->mediaMismatch !== ($decision === self::BEHOBEN)) {
            $this->log($t, $source, 'decision-ignored', $detail + ['reason' => 'not offered'], $copy);
            return [];
        }
        $copy->decision = $decision;
        $copy->decisionSource = $source;
        $copy->decisions[] = ['t' => $t, 'decision' => $decision, 'source' => $source] + $extra;
        $copy->evidence = [];
        $copy->error = null;
        $copy->cause = null;
        switch ($decision) {
            case self::FOTO_DA:
                $job = $copy->job;
                $this->enter($copy, Stage::DONE, $t, $source, 'decision', $detail);
                return array_merge([['reconcile', 'cancel', $job], ['done', $copy->k]], $this->afterDone($t));
            case self::FOTO_FEHLT:
                if ($source === self::SRC_OPERATOR) {
                    // FR-8.10: asked about the attempt that failed; the resend does not wait (FR-8.17).
                    $copy->sheetQuestion = ['state' => 'open', 't' => $t, 'layer1' => $copy->layer1Seen];
                }
                // The resent attempt reports its own layers.
                $copy->layer1Seen = false;
                if ($copy->job === null) {
                    // No CUPS job to keep (refused, or restart before acceptance): send it anew.
                    $copy->stage = null;
                    $this->req()->phase = Request::PHASE_SUBMITTING;
                    $this->log($t, $source, 'decision', $detail, $copy);
                    return [['submit', $copy->k]];
                }
                $this->enter($copy, Stage::SENT, $t, $source, 'decision', $detail);
                return [['reconcile', 'keep', $copy->job]];
            case self::BEHOBEN:
                $copy->mediaMismatch = false;
                $copy->stage = null;
                $copy->job = null;
                $this->req()->phase = Request::PHASE_SUBMITTING;
                $this->log($t, $source, 'decision', $detail, $copy);
                return [['submit', $copy->k]];
        }
        $this->log($t, $source, 'decision-ignored', $detail + ['reason' => 'unknown decision'], $copy);
        return [];
    }

    /**
     * The operator's answer to "Blatt verbraucht?" (FR-8.15, FR-8.16). Only an
     * open question of the current, unfinished request counts; anything else
     * is logged as ignored.
     *
     * @param array<string, mixed> $extra logged with the answer (browser)
     * @return list<array<int, mixed>>|null effects, or null when the answer was ignored
     */
    public function answerSheet(string $requestId, int $k, bool $used, float $t, array $extra = []): ?array
    {
        $r = $this->request;
        $copy = null;
        foreach ($r->copies ?? [] as $c) {
            if ($c->k === $k) {
                $copy = $c;
            }
        }
        $detail = ['used' => $used, 'answer_request' => $requestId] + $extra;
        if ($r === null || $r->id !== $requestId || !self::questionOpen($r) || $copy === null || ($copy->sheetQuestion['state'] ?? null) !== 'open') {
            $this->log($t, self::SRC_OPERATOR, 'sheet-answer-ignored', $detail, $copy);
            return null;
        }
        $q = $copy->sheetQuestion;
        $copy->sheetQuestion = ['state' => $used ? 'yes' : 'no'] + $q;
        $this->log($t, self::SRC_OPERATOR, 'sheet-answer', $detail + ['layer1' => $q['layer1']], $copy);
        return $used ? [['sheet-used', $q['layer1']]] : [];
    }

    /** Whether the request still takes answers to "Blatt verbraucht?" (dropped when it finishes, FR-8.10). */
    public static function questionOpen(Request $r): bool
    {
        return $r->isUnfinished();
    }

    /** A decision that was ignored because one was already applied (FR-12b.34). */
    public function lateDecision(string $decision, string $source, float $t, array $extra = []): void
    {
        $this->log($t, $source, 'decision-ignored', ['decision' => $decision, 'reason' => 'already decided'] + $extra);
    }

    /**
     * E9 (stall) and the timed steps between copies (FR-7.18, FR-7.19).
     *
     * @return list<array<int, mixed>>
     */
    public function tick(float $t): array
    {
        $r = $this->request;
        if ($r === null) {
            return [];
        }
        if ($r->phase === Request::PHASE_BETWEEN && $t >= (float) $r->nextAt) {
            $r->copies[] = new Copy(count($r->copies) + 1);
            $r->phase = Request::PHASE_SUBMITTING;
            $r->nextAt = null;
            return [['submit', count($r->copies)]];
        }
        if ($r->phase === Request::PHASE_FINISHING && $t >= (float) $r->nextAt) {
            $r->phase = Request::PHASE_FINISHED;
            $r->nextAt = null;
            return [];
        }
        $copy = $this->currentCopy();
        if ($copy !== null && $copy->stage?->isPrinting() && $t - $copy->stageSince > $this->limitFor($copy->stage)) {
            $copy->cause = 'stall';
            $this->enter($copy, Stage::AWAIT_OPERATOR, $t, self::SRC_TIMEOUT, 'stall', ['stage' => $copy->stage->value]);
        }
        return [];
    }

    /**
     * E12: booth restart. $unfinishedJobs are the jobs CUPS still has not
     * completed. The current copy, or a new request for an unknown job, goes
     * to AWAIT_OPERATOR (FR-5.13); the service keeps the queue disabled.
     *
     * @param list<int> $unfinishedJobs
     * @return list<array<int, mixed>>
     */
    public function restart(array $unfinishedJobs, float $t): array
    {
        $r = $this->request;
        if ($r !== null && $r->isUnfinished()) {
            if ($r->phase === Request::PHASE_BETWEEN) {
                // Copy k is DONE and k+1 not sent yet: nothing in CUPS to hold.
                return [];
            }
            $copy = $r->current();
            if ($copy->job === null && $unfinishedJobs !== []) {
                $copy->job = $unfinishedJobs[0];
            }
            $r->phase = Request::PHASE_PRINTING;
            if (!($copy->stage?->isWaiting() ?? false)) {
                $copy->cause = 'restart';
                $this->enter($copy, Stage::AWAIT_OPERATOR, $t, self::SRC_BOOTH, 'restart');
            } else {
                $this->log($t, self::SRC_BOOTH, 'restart', ['stage' => $copy->stage->value], $copy);
            }
            return [];
        }
        if ($r !== null && $r->phase === Request::PHASE_FINISHING) {
            $r->phase = Request::PHASE_FINISHED;
        }
        if ($unfinishedJobs !== []) {
            $this->request = new Request('restart-' . $unfinishedJobs[0], '', 1, $t);
            $copy = new Copy(1);
            $copy->job = $unfinishedJobs[0];
            $copy->cause = 'restart';
            $this->req()->copies[] = $copy;
            $this->req()->phase = Request::PHASE_PRINTING;
            $this->enter($copy, Stage::AWAIT_OPERATOR, $t, self::SRC_BOOTH, 'restart', ['job' => $unfinishedJobs[0]]);
        }
        return [];
    }

    /** The current request; only called where one exists. */
    private function req(): Request
    {
        if ($this->request === null) {
            throw new \LogicException('no print request');
        }
        return $this->request;
    }

    public function currentCopy(): ?Copy
    {
        if ($this->request === null || $this->req()->copies === []) {
            return null;
        }
        return $this->request->current();
    }

    private function copyForJob(int $job): ?Copy
    {
        $copy = $this->currentCopy();
        return $copy !== null && $copy->job === $job ? $copy : null;
    }

    /** @return list<array<int, mixed>> */
    private function complete(Copy $copy, float $t, string $source, string $text): array
    {
        $stage = $copy->stage;
        if ($stage === null || $stage->isFinal()) {
            $this->log($t, $source, 'complete', ['text' => $text], $copy);
            return [];
        }
        if ($stage->isWaiting()) {
            $this->evidence($copy, $t, $source, $text);
            $this->log($t, $source, 'evidence', ['text' => $text], $copy);
            return [];
        }
        if ($stage !== Stage::LAYER_4) {
            // Completed before LAMINATE: never "Fertig" (FR-5.4, R2).
            $copy->cause = 'status-unclear';
            $this->enter($copy, Stage::AWAIT_OPERATOR, $t, $source, 'complete-early', ['text' => $text, 'stage' => $stage->value]);
            return [];
        }
        $this->enter($copy, Stage::DONE, $t, $source, 'done', ['text' => $text]);
        return array_merge([['done', $copy->k]], $this->afterDone($t));
    }

    /** @return list<array<int, mixed>> */
    private function afterDone(float $t): array
    {
        $r = $this->req();
        $r->nextAt = $t + $this->timing->takeHint;
        if (count($r->copies) < $r->n) {
            $r->phase = Request::PHASE_BETWEEN;
            return [];
        }
        $r->phase = Request::PHASE_FINISHING;
        $r->finishedAt = $t;
        $this->log($t, self::SRC_BOOTH, 'request-finished', ['copies' => $r->n]);
        $this->dropSheetQuestions($t);
        return [['finished']];
    }

    /** FR-8.10, FR-8.16: an unanswered "Blatt verbraucht?" goes with the request, counts unchanged. */
    private function dropSheetQuestions(float $t): void
    {
        foreach ($this->req()->copies as $c) {
            if ($c->sheetQuestion !== null && $c->sheetQuestion['state'] === 'open') {
                $c->sheetQuestion = ['state' => 'dropped'] + $c->sheetQuestion;
                $this->log($t, self::SRC_BOOTH, 'sheet-question-dropped', [], $c);
            }
        }
    }

    /** @return list<array<int, mixed>> */
    private function finish(float $t): array
    {
        $r = $this->req();
        $r->phase = Request::PHASE_FINISHING;
        $r->nextAt = $t + $this->timing->takeHint;
        $r->finishedAt = $t;
        $this->log($t, self::SRC_BOOTH, 'request-finished', ['copies' => $r->n, 'cancelled' => true]);
        $this->dropSheetQuestions($t);
        return [['finished']];
    }

    private function limitFor(Stage $stage): float
    {
        return match ($stage) {
            Stage::SENT, Stage::FEEDING => $this->timing->sentToLayer1,
            Stage::LAYER_4 => $this->timing->layer4ToComplete,
            default => $this->timing->layer,
        };
    }

    private function enter(Copy $copy, Stage $stage, float $t, string $source, string $event, array $detail = []): void
    {
        // SENT -> FEEDING keeps the SENT clock: T_sent_to_layer1 runs through FEEDING.
        if (!($copy->stage === Stage::SENT && $stage === Stage::FEEDING)) {
            $copy->stageSince = $t;
        }
        $from = $copy->stage;
        $copy->stage = $stage;
        if ($stage->isWaiting() && !($from?->isWaiting() ?? false)) {
            // A new wait: the decision of an earlier one does not answer it.
            $copy->decision = null;
            $copy->decisionSource = null;
        }
        $this->log($t, $source, $event, $detail + ['from' => $from?->value, 'to' => $stage->value], $copy);
    }

    private function evidence(Copy $copy, float $t, string $source, string $text): void
    {
        $copy->evidence[] = ['t' => $t, 'source' => $source, 'text' => $text];
    }

    private function log(float $t, string $source, string $event, array $detail = [], ?Copy $copy = null): void
    {
        $copy ??= $this->currentCopy();
        $this->log[] = [
            't' => $t,
            'source' => $source,
            'event' => $event,
            'request' => $this->request?->id,
            'copy' => $copy !== null ? $copy->k . '/' . $this->req()->n : null,
            'job' => $copy?->job,
        ] + $detail;
    }
}

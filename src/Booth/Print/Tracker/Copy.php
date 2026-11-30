<?php

declare(strict_types=1);

namespace Photobooth\Booth\Print\Tracker;

/**
 * One copy of a print request and its CUPS job (FSD §5.2).
 */
final class Copy
{
    public ?int $job = null;
    public ?Stage $stage = null;
    /** When the current stage was entered (stall limits, FR-5.5). */
    public float $stageSince = 0.0;
    /** AWAIT_OPERATOR cause: stall | status-unclear | restart. */
    public ?string $cause = null;
    /** CUPS / backend error text while in ERROR, e.g. "Paper Feed (02)". */
    public ?string $error = null;
    /**
     * Counts when the copy entered ERROR, e.g. ['paper' => 0]: the `Paper Feed (02)`
     * text keeps the cause of that moment after a refill (FR-8.6, acceptance F-A1-4).
     *
     * @var array{paper: ?int}|null
     */
    public ?array $atError = null;
    /** ERROR after a backend cancel with 0x0A: only E15 is offered (FR-5.18). */
    public bool $mediaMismatch = false;
    /** `Printing YELLOW` was reported for this copy (A7, FR-8.15). */
    public bool $layer1Seen = false;
    public ?string $lastMessage = null;
    /** @var list<array{t: float, source: string, text: string}> evidence while waiting (FR-5.14) */
    public array $evidence = [];
    /** The applied decision for the current wait: foto-da | foto-fehlt | behoben. */
    public ?string $decision = null;
    public ?string $decisionSource = null;
    /** @var list<array<string, mixed>> every applied decision for this copy, oldest first (FR-12b.10) */
    public array $decisions = [];
    /**
     * "Blatt verbraucht?" after an operator "Foto fehlt" (FR-8.10): state
     * open | yes | no | dropped, when it was asked, and whether `LAYER_1` was
     * reported for the attempt it is about (FR-8.15).
     *
     * @var array{state: string, t: float, layer1: bool}|null
     */
    public ?array $sheetQuestion = null;

    public function __construct(
        public readonly int $k,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'k' => $this->k,
            'job' => $this->job,
            'stage' => $this->stage?->value,
            'stage_since' => $this->stageSince,
            'cause' => $this->cause,
            'error' => $this->error,
            'at_error' => $this->atError,
            'media_mismatch' => $this->mediaMismatch,
            'layer1_seen' => $this->layer1Seen,
            'last_message' => $this->lastMessage,
            'evidence' => $this->evidence,
            'decision' => $this->decision,
            'decision_source' => $this->decisionSource,
            'decisions' => $this->decisions,
            'sheet_question' => $this->sheetQuestion,
        ];
    }

    /** @param array<string, mixed> $a */
    public static function fromArray(array $a): self
    {
        $c = new self((int) $a['k']);
        $c->job = isset($a['job']) ? (int) $a['job'] : null;
        $c->stage = isset($a['stage']) ? Stage::from((string) $a['stage']) : null;
        $c->stageSince = (float) ($a['stage_since'] ?? 0.0);
        $c->cause = $a['cause'] ?? null;
        $c->error = $a['error'] ?? null;
        $at = $a['at_error'] ?? null;
        $c->atError = is_array($at) ? ['paper' => isset($at['paper']) ? (int) $at['paper'] : null] : null;
        $c->mediaMismatch = (bool) ($a['media_mismatch'] ?? false);
        $c->layer1Seen = (bool) ($a['layer1_seen'] ?? false);
        $c->lastMessage = $a['last_message'] ?? null;
        $c->evidence = $a['evidence'] ?? [];
        $c->decision = $a['decision'] ?? null;
        $c->decisionSource = $a['decision_source'] ?? null;
        $c->decisions = $a['decisions'] ?? [];
        $q = $a['sheet_question'] ?? null;
        $c->sheetQuestion = is_array($q) ? ['state' => (string) ($q['state'] ?? 'dropped'), 't' => (float) ($q['t'] ?? 0.0), 'layer1' => (bool) ($q['layer1'] ?? false)] : null;
        return $c;
    }
}

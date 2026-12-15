<?php

declare(strict_types=1);

namespace Photobooth\Booth\Print\Notify;

use Photobooth\Booth\Print\Cups\BackendMessage;
use Photobooth\Booth\Print\Supply\Supplies;
use Photobooth\Booth\Print\Tracker\Request;
use Photobooth\Booth\Print\Tracker\Stage;
use Photobooth\Booth\Print\Web\ScreenText;

/**
 * Which mail alerts the booth queues (FSD §8c, FR-8c.1–8c.7) and their texts
 * (Appendix C). Pure: booth-printd's state in, alerts out; it remembers only
 * what it alerted last, so a state that lasts queues nothing more (FR-8c.7).
 *
 * An alert is ['kind' => …, 'subject' => …, 'body' => …, 't' => …, 'ref' => …];
 * `ref` names the problem it is about, so a waiting alert can be dropped once
 * that problem is over (FR-8c.20, current()).
 */
final class MailAlerts
{
    public const KIND_ERROR = 'printer-error';
    public const KIND_WAITING = 'await-operator';
    public const KIND_QUEUE = 'queue-stopped';
    public const KIND_LOW = 'low';
    public const KIND_LAST = 'last';
    public const KIND_EMPTY = 'empty';

    public const SUBJECT_PREFIX = 'Photobooth: ';
    /** FR-8c.21: an alert sent later than this after it was queued says so. */
    public const LATE = 60.0;
    private const DECIDE = 'Entscheiden auf der Druckerseite (Menü → Drucker).';
    private const REFILL = 'Nach dem Nachfüllen die Anzahl auf der Druckerseite eingeben.';
    private const RELEASE = 'Kein Druckauftrag betroffen. Drucker prüfen, dann auf der Druckerseite „Warteschlange freigeben“.';

    /** request/k@stage_since of the waiting copy last alerted. */
    private ?string $copyKey = null;
    /** The queue stop of FR-8c.3 is alerted (until the queue runs again or a request starts). */
    private bool $queueAlerted = false;

    /**
     * What was alerted last, kept with the outbox so a restart does not alert
     * a lasting queue stop again (FR-8c.7).
     *
     * @return array{copy: ?string, queue: bool}
     */
    public function toArray(): array
    {
        return ['copy' => $this->copyKey, 'queue' => $this->queueAlerted];
    }

    /** @param array<string, mixed>|null $a */
    public static function fromArray(?array $a): self
    {
        $m = new self();
        $m->copyKey = is_string($a['copy'] ?? null) ? $a['copy'] : null;
        $m->queueAlerted = (bool) ($a['queue'] ?? false);
        return $m;
    }

    /**
     * Alerts for the copy and queue in booth-printd's state (FR-8c.1, 8c.2, 8c.3, 8c.7).
     *
     * @param array<string, mixed> $state PrintService::state()
     * @return list<array{kind: string, subject: string, body: string, t: float, ref: string}>
     */
    public function observe(array $state, float $now): array
    {
        $out = [];
        $r = is_array($state['request'] ?? null) ? $state['request'] : null;
        $supplies = is_array($state['supplies'] ?? null) ? $state['supplies'] : [];
        $key = self::waitingCopyKey($state);
        if ($key !== null && $key !== $this->copyKey && $r !== null) {
            $this->copyKey = $key;
            $copies = $r['copies'];
            $copy = $copies[array_key_last($copies)];
            $out[] = ($copy['stage'] ?? null) === Stage::ERROR->value
                ? self::errorAlert($r, $copy, $supplies, $now) + ['ref' => 'copy:' . $key]
                : self::waitingAlert($r, $copy, $supplies, $now) + ['ref' => 'copy:' . $key];
        }

        $cups = is_array($state['cups'] ?? null) ? $state['cups'] : [];
        $phase = $r['phase'] ?? Request::PHASE_FINISHED;
        $noRequest = $r === null || $phase === Request::PHASE_FINISHING || $phase === Request::PHASE_FINISHED;
        $message = (string) ($cups['printer_message'] ?? '');
        $errorStop = ($cups['queue_stopped'] ?? false) === true && BackendMessage::parse($message)->kind === BackendMessage::KIND_ERROR;
        if ($errorStop && $noRequest) {
            if (!$this->queueAlerted) {
                $this->queueAlerted = true;
                $out[] = self::queueAlert($message, $supplies, $now) + ['ref' => 'queue'];
            }
        } else {
            $this->queueAlerted = false;
        }
        return $out;
    }

    /**
     * Whether the problem an alert is about still lasts (FR-8c.20): the same
     * copy still in ERROR / AWAIT_OPERATOR, the queue stop still alerted, the
     * count still in the level it entered. Call after observe() with the same
     * state. An alert without a ref (saved before v0.52) counts as current.
     *
     * @param array<string, mixed> $state PrintService::state()
     */
    public function current(string $ref, array $state): bool
    {
        if ($ref === '') {
            return true;
        }
        if ($ref === 'queue') {
            return $this->queueAlerted;
        }
        if (str_starts_with($ref, 'copy:')) {
            return self::waitingCopyKey($state) === substr($ref, 5);
        }
        if (preg_match('/^supply:(\w+):(\w+)$/', $ref, $m) === 1) {
            $supplies = is_array($state['supplies'] ?? null) ? $state['supplies'] : [];
            $n = $supplies[$m[1]] ?? null;
            // FR-8.22: by the threshold in force now.
            return is_int($n) && Supplies::alertLevel($n, Supplies::thresholdOf($supplies)) === $m[2];
        }
        return true;
    }

    /**
     * request/k@stage_since of the newest copy while it is in ERROR or AWAIT_OPERATOR.
     *
     * @param array<string, mixed> $state
     */
    private static function waitingCopyKey(array $state): ?string
    {
        $r = is_array($state['request'] ?? null) ? $state['request'] : null;
        $copies = is_array($r['copies'] ?? null) ? $r['copies'] : [];
        $copy = $copies === [] ? null : $copies[array_key_last($copies)];
        $stage = is_array($copy) ? ($copy['stage'] ?? null) : null;
        if ($r === null || !is_array($copy) || ($stage !== Stage::ERROR->value && $stage !== Stage::AWAIT_OPERATOR->value)) {
            return null;
        }
        return $r['id'] . '/' . $copy['k'] . '@' . $copy['stage_since'];
    }

    /**
     * The booth lowered a count (FR-8.1, FR-8.15): an alert when it entered
     * the low, the last or the empty level (FR-8c.4, FR-8c.24, FR-8c.5).
     * Operator entries and threshold changes never come here (FR-8c.6, FR-8.22).
     *
     * @param array<string, mixed> $supplies counts after the change, with `low_threshold`
     * @return array{kind: string, subject: string, body: string, t: float, ref: string}|null
     */
    public static function lowered(string $kind, ?int $before, ?int $after, array $supplies, float $now): ?array
    {
        if ($after === null || $before === null) {
            return null;
        }
        $threshold = Supplies::thresholdOf($supplies);
        $level = Supplies::alertLevel($after, $threshold);
        if ($level === Supplies::alertLevel($before, $threshold) || !in_array($level, [Supplies::LEVEL_LOW, Supplies::LEVEL_LAST, Supplies::LEVEL_EMPTY], true)) {
            return null;
        }
        $text = $level === Supplies::LEVEL_LAST ? ScreenText::lastNotice($kind) : (string) ScreenText::supplyNotice($kind, $after, $threshold);
        return [
            'kind' => match ($level) {
                Supplies::LEVEL_EMPTY => self::KIND_EMPTY,
                Supplies::LEVEL_LAST => self::KIND_LAST,
                default => self::KIND_LOW,
            },
            'subject' => self::SUBJECT_PREFIX . $text,
            'body' => self::body([$text, self::timeLine($now), ...self::countLines($supplies), self::REFILL]),
            't' => $now,
            'ref' => 'supply:' . $kind . ':' . $level,
        ];
    }

    /**
     * @param array<string, mixed> $r
     * @param array<string, mixed> $copy
     * @param array<string, mixed> $supplies
     * @return array{kind: string, subject: string, body: string, t: float}
     */
    private static function errorAlert(array $r, array $copy, array $supplies, float $now): array
    {
        // FR-8.6: the paper count when the error happened.
        $atError = is_array($copy['at_error'] ?? null) ? $copy['at_error'] : null;
        $paper = $atError !== null ? ($atError['paper'] ?? null) : ($supplies['paper'] ?? null);
        $raw = (string) ($copy['error'] ?? '');
        $e = ScreenText::error($raw, is_int($paper) ? $paper : null);
        return [
            'kind' => self::KIND_ERROR,
            'subject' => self::SUBJECT_PREFIX . $e['text'],
            'body' => self::body([
                $e['text'],
                $e['hint'] !== null ? 'Was tun: ' . $e['hint'] : null,
                $raw !== '' ? 'Druckermeldung: ' . $raw : null,
                self::photoLine($r, $copy),
                self::timeLine($now),
                ...self::countLines($supplies),
                self::DECIDE,
            ]),
            't' => $now,
        ];
    }

    /**
     * @param array<string, mixed> $r
     * @param array<string, mixed> $copy
     * @param array<string, mixed> $supplies
     * @return array{kind: string, subject: string, body: string, t: float}
     */
    private static function waitingAlert(array $r, array $copy, array $supplies, float $now): array
    {
        $text = ScreenText::awaitText(isset($copy['cause']) ? (string) $copy['cause'] : null);
        return [
            'kind' => self::KIND_WAITING,
            'subject' => self::SUBJECT_PREFIX . $text,
            'body' => self::body([$text, self::photoLine($r, $copy), self::timeLine($now), ...self::countLines($supplies), self::DECIDE]),
            't' => $now,
        ];
    }

    /**
     * @param array<string, mixed> $supplies
     * @return array{kind: string, subject: string, body: string, t: float}
     */
    private static function queueAlert(string $message, array $supplies, float $now): array
    {
        $paper = $supplies['paper'] ?? null;
        $e = ScreenText::error((string) BackendMessage::parse($message)->error, is_int($paper) ? $paper : null);
        return [
            'kind' => self::KIND_QUEUE,
            'subject' => self::SUBJECT_PREFIX . 'Druckwarteschlange angehalten – ' . $e['text'],
            'body' => self::body([$e['text'], 'Druckermeldung: ' . $message, self::RELEASE, self::timeLine($now), ...self::countLines($supplies)]),
            't' => $now,
        ];
    }

    /**
     * @param array<string, mixed> $r
     * @param array<string, mixed> $copy
     */
    private static function photoLine(array $r, array $copy): string
    {
        return 'Foto: ' . (string) ($r['photo'] ?? '?') . ', ' . ScreenText::copies((int) ($copy['k'] ?? 1), (int) ($r['n'] ?? 1));
    }

    /**
     * FR-8c.21: the first body line of an alert sent more than LATE seconds
     * after it was queued.
     */
    public static function lateLine(float $queued, float $sent): ?string
    {
        return $sent - $queued > self::LATE ? 'Gesendet verspätet um ' . date('H:i:s', (int) $sent) : null;
    }

    private static function timeLine(float $now): string
    {
        return 'Zeit: ' . date('d.m.Y H:i:s', (int) $now);
    }

    /**
     * @param array<string, mixed> $supplies
     * @return list<string>
     */
    private static function countLines(array $supplies): array
    {
        $n = fn (string $k): ?int => is_int($supplies[$k] ?? null) ? $supplies[$k] : null;
        return [
            'Papier: ' . ScreenText::countText(Supplies::PAPER, $n(Supplies::PAPER)),
            'Farbkassette: ' . ScreenText::countText(Supplies::PRINTS, $n(Supplies::PRINTS)),
        ];
    }

    /** @param list<?string> $lines */
    private static function body(array $lines): string
    {
        return implode("\n", array_values(array_filter($lines, fn (?string $l): bool => $l !== null && $l !== ''))) . "\n";
    }
}

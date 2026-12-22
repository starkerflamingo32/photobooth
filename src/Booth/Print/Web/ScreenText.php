<?php

declare(strict_types=1);

namespace Photobooth\Booth\Print\Web;

use Photobooth\Booth\Print\Cups\BackendMessage;
use Photobooth\Booth\Print\Supply\Supplies;
use Photobooth\Booth\Print\Tracker\Request;
use Photobooth\Booth\Print\Tracker\Stage;

/**
 * Print screen texts (FSD §7, Appendix B), computed from booth-printd's state.
 * One place for the wording, so the guest print screen and the phone show the
 * same text (FR-7.9).
 */
final class ScreenText
{
    public const STAGE_TEXT = [
        'SENT' => 'Druckauftrag gesendet',
        'FEEDING' => 'Papier wird eingezogen',
        'LAYER_1' => 'Druck gestartet – Gelb wird gedruckt (1/4)',
        'LAYER_2' => 'Magenta wird gedruckt (2/4)',
        'LAYER_3' => 'Cyan wird gedruckt (3/4)',
        'LAYER_4' => 'Schutzschicht wird aufgetragen (4/4)',
        'AWAIT_OPERATOR' => 'Druck wird geprüft – bitte Personal rufen',
        'CANCELLED' => 'Druck abgebrochen',
    ];

    public const DONE_LAST = 'Fertig – bitte Foto entnehmen';
    public const UNKNOWN_ERROR = 'Druckerproblem – bitte Personal rufen';
    public const STALL = 'Drucker reagiert nicht – bitte Personal rufen';
    public const STATUS_UNCLEAR = 'Druckstatus unklar – bitte Personal rufen';
    /** FR-7.27: ERROR while the printer status query reports printing (booth only). */
    public const PRINTING_AGAIN = 'Foto wird gedruckt';
    /** FR-7.28 / FR-7.29: what turns or is drawn below the booth's text. */
    public const SPINNER = 'spinner';
    public const CHECK = 'check';

    private const SELF_PRINT = ' – der Drucker druckt das Foto danach selbst. Druckt er nicht innerhalb einer Minute von selbst: Drucktaste am Drucker drücken. Dann am Handy bestätigen, ob das Foto da ist.';
    private const BUTTON_FALLBACK = ' Druckt der Drucker danach nicht innerhalb einer Minute von selbst: Drucktaste am Drucker drücken. Dann am Handy bestätigen, ob das Foto da ist.';

    /**
     * Known printer errors by their Gutenprint code (Appendix B): guest text, staff hint.
     * `02` depends on the paper count (FR-8.6) and is handled in error().
     *
     * @var array<string, array{0: string, 1: string}>
     */
    private const ERRORS = [
        '03' => ['Papierkassette fehlt', 'Papierkassette einsetzen' . self::SELF_PRINT],
        '07' => ['Farbkassette fehlt', 'Farbkassette einsetzen' . self::SELF_PRINT],
        '09' => ['Papier- oder Farbkassette fehlt', 'Beide Kassetten prüfen und einsetzen' . self::SELF_PRINT],
        '06' => ['Farbkassette leer', 'Farbkassette tauschen – der Drucker druckt das Foto danach meist selbst. Dann am Handy bestätigen, ob das Foto da ist.'],
        '0c' => ['Problem mit der Farbkassette', 'Drucker aus- und wieder einschalten, Farbkassette entnehmen, Farbfolie straffen oder Kassette tauschen. Erst wenn der Drucker wieder bereit ist: am Handy Foto fehlt bestätigen, dann wird neu gedruckt.'],
        '0b' => ['Papierstau', 'Drucker aus- und wieder einschalten, auch wenn die Farbkassette klemmt, und den Anweisungen am Druckerdisplay folgen. Erst wenn der Drucker frei und wieder bereit ist: am Handy Foto fehlt bestätigen, dann wird neu gedruckt.'],
        '0a' => ['Falsche Papier- oder Farbkassette', 'Papierkassette und Farbkassette für Postkarten einsetzen, dann am Handy Behoben – nochmal drucken bestätigen.'],
        '08' => ['Falsche Farbkassette', 'Farbkassette für Postkarten einsetzen.' . self::BUTTON_FALLBACK],
        '05' => ['Falsche Papierkassette', 'Papierkassette für Postkarten einsetzen.' . self::BUTTON_FALLBACK],
    ];

    /** FR-9.16: cable pulled or printer off mid-print (libusb error -4). */
    private const NOT_CONNECTED = ['Drucker nicht verbunden', 'USB-Kabel und Strom prüfen. Dann am Handy bestätigen, ob das Foto da ist.'];

    /** @var array<string, array{0: string, 1: string}> paper left 0 / > 0 / unknown (FR-8.6) */
    private const PAPER_FEED = [
        'empty' => ['Papier leer', 'Papier auffüllen und Anzahl am Handy eingeben' . self::SELF_PRINT],
        'left' => ['Papiereinzug gestört', 'Papier prüfen und neu einlegen, Anzahl am Handy eingeben' . self::SELF_PRINT],
        'unknown' => ['Papier leer oder Papiereinzug gestört', 'Papier prüfen oder auffüllen, Anzahl am Handy eingeben' . self::SELF_PRINT],
    ];

    /**
     * Counter warnings (FR-8.2, FR-8.4; Appendix B "Information"): shown on the
     * printer status page and, as a staff notice, on the print screen.
     *
     * @param array<string, mixed>|null $supplies booth-printd's `supplies`
     * @return list<string>
     */
    public static function supplyNotices(?array $supplies): array
    {
        $out = [];
        // FR-8.18, FR-8.21: the operator's threshold, as booth-printd reports it.
        $threshold = Supplies::thresholdOf($supplies);
        foreach ([Supplies::PAPER, Supplies::PRINTS] as $kind) {
            $n = $supplies[$kind] ?? null;
            // unknown: no warning (FR-8.7)
            $out[] = is_int($n) ? self::supplyNotice($kind, $n, $threshold) : null;
        }
        return array_values(array_filter($out));
    }

    /** The counter warning for one count (FR-8.2, FR-8.4), or null while it is not low. */
    public static function supplyNotice(string $kind, int $n, int $threshold = Supplies::LOW_THRESHOLD): ?string
    {
        return match (Supplies::level($n, $threshold)) {
            Supplies::LEVEL_EMPTY => $kind === Supplies::PAPER ? 'Papier laut Zähler leer – bitte nachfüllen' : 'Farbkassette laut Zähler leer – bitte nachfüllen',
            Supplies::LEVEL_LOW => $kind === Supplies::PAPER ? 'Papier fast leer – noch ' . $n . ' Blatt' : 'Farbkassette fast leer – noch ' . $n . ($n === 1 ? ' Druck' : ' Drucke'),
            default => null,
        };
    }

    /** The last alert's text (FR-8c.24, Appendix C). */
    public static function lastNotice(string $kind): string
    {
        return $kind === Supplies::PAPER ? 'Papier – nur noch 1 Blatt' : 'Farbkassette – nur noch 1 Druck';
    }

    /** "n Blatt" / "n Drucke" / "unbekannt", as the counter section shows a count (Appendix C). */
    public static function countText(string $kind, ?int $n): string
    {
        if ($n === null) {
            return 'unbekannt';
        }
        return $kind === Supplies::PAPER ? $n . ' Blatt' : $n . ($n === 1 ? ' Druck' : ' Drucke');
    }

    /**
     * The Appendix B text of a copy waiting in AWAIT_OPERATOR, by its cause.
     */
    public static function awaitText(?string $cause): string
    {
        return match ($cause) {
            'stall' => self::STALL,
            'status-unclear' => self::STATUS_UNCLEAR,
            default => self::STAGE_TEXT['AWAIT_OPERATOR'],
        };
    }

    /**
     * Guest text, staff hint and raw message for a CUPS printer error (FR-7.5, FR-7.6, FR-7.7, FR-7.13).
     *
     * @param ?int $paperLeft null while the count is unknown (FR-8.7)
     * @return array{text: string, hint: ?string, raw: ?string}
     */
    public static function error(string $message, ?int $paperLeft = null): array
    {
        if (BackendMessage::isNotConnected($message)) {
            return ['text' => self::NOT_CONNECTED[0], 'hint' => self::NOT_CONNECTED[1], 'raw' => null];
        }
        if (preg_match('/\((0[0-9a-f])\)\s*$/i', trim($message), $m)) {
            $code = strtolower($m[1]);
            if ($code === '02') {
                [$text, $hint] = self::PAPER_FEED[$paperLeft === null ? 'unknown' : ($paperLeft === 0 ? 'empty' : 'left')];
                return ['text' => $text, 'hint' => $hint, 'raw' => null];
            }
            if (isset(self::ERRORS[$code])) {
                [$text, $hint] = self::ERRORS[$code];
                return ['text' => $text, 'hint' => $hint, 'raw' => null];
            }
        }
        return ['text' => self::UNKNOWN_ERROR, 'hint' => null, 'raw' => $message];
    }

    /**
     * What the print screen shows for booth-printd's state, or null when it is closed.
     * `open` stays true until the request is finished: through ERROR and
     * AWAIT_OPERATOR (FR-7.14) and the take hint (FR-7.18).
     * `text`, `hint`, `raw` and `notice` are for the printer status page; the
     * booth shows only `guest`, `copies` and `indicator` (FR-7.26).
     *
     * @param array<string, mixed>|null $state
     * @return array{request: string, open: bool, stage: ?string, tone: string, text: string, guest: string, indicator: ?string, copies: ?string, hint: ?string, raw: ?string, notice: list<string>}|null
     */
    public static function forState(?array $state): ?array
    {
        $out = self::build($state);
        if ($out === null) {
            return null;
        }
        $guest = $out['text'];
        $indicator = null;
        $stage = $out['stage'];
        if ($out['tone'] === 'done') {
            // FR-7.29: only after the last copy, not between copies (FR-7.19).
            $indicator = $out['text'] === self::DONE_LAST ? self::CHECK : null;
        } elseif ($stage === Stage::ERROR->value) {
            $query = is_array($state['query'] ?? null) ? $state['query'] : [];
            if (($query['printing'] ?? false) === true) {
                $guest = self::PRINTING_AGAIN;
                $indicator = self::SPINNER;
            }
        } elseif ($stage !== Stage::AWAIT_OPERATOR->value && $stage !== Stage::CANCELLED->value) {
            // FR-7.28: SENT (also before it, FR-7.21), FEEDING, LAYER_1…4.
            $indicator = self::SPINNER;
        }
        $out['guest'] = $guest;
        $out['indicator'] = $indicator;
        return $out;
    }

    /**
     * @param array<string, mixed>|null $state
     * @return array{request: string, open: bool, stage: ?string, tone: string, text: string, copies: ?string, hint: ?string, raw: ?string, notice: list<string>}|null
     */
    private static function build(?array $state): ?array
    {
        $r = $state['request'] ?? null;
        $supplies = is_array($state['supplies'] ?? null) ? $state['supplies'] : null;
        $paperLeft = is_int($supplies['paper'] ?? null) ? $supplies['paper'] : null;
        if (!is_array($r) || ($r['phase'] ?? '') === Request::PHASE_FINISHED) {
            return null;
        }
        $n = (int) $r['n'];
        $copies = is_array($r['copies'] ?? null) ? $r['copies'] : [];
        $copy = $copies === [] ? null : $copies[array_key_last($copies)];
        $k = $copy === null ? 1 : (int) $copy['k'];
        $stage = $copy['stage'] ?? null;
        $out = [
            'request' => (string) $r['id'],
            'open' => true,
            'stage' => $stage,
            'tone' => 'info',
            'text' => self::STAGE_TEXT['SENT'],
            'copies' => $n > 1 ? self::copies($k, $n) : null,
            'hint' => null,
            'raw' => null,
            // Staff notice of the counters (FR-8.2, FR-8.4); printing goes on (FR-8.13).
            'notice' => self::supplyNotices($supplies),
        ];
        $phase = (string) $r['phase'];
        if ($phase === Request::PHASE_FINISHING || $phase === Request::PHASE_BETWEEN) {
            $out['stage'] = $stage;
            $out['tone'] = 'done';
            if ($stage === Stage::CANCELLED->value) {
                $out['tone'] = 'error';
                $out['text'] = self::STAGE_TEXT['CANCELLED'];
            } elseif ($phase === Request::PHASE_BETWEEN) {
                // FR-7.19: the count line is part of the text here.
                $out['text'] = self::copies($k, $n) . ' fertig – bitte Foto entnehmen';
                $out['copies'] = null;
            } else {
                $out['text'] = self::DONE_LAST;
            }
            return $out;
        }
        // Submitting (image preparation, FR-7.21) or no stage yet: the SENT text.
        if ($stage === null || $stage === Stage::SENT->value) {
            return $out;
        }
        if ($stage === Stage::ERROR->value) {
            // FR-8.6: the count when the error happened, not after a refill (F-A1-4).
            $atError = is_array($copy['at_error'] ?? null) ? $copy['at_error'] : null;
            $paperThen = $atError !== null ? (is_int($atError['paper'] ?? null) ? $atError['paper'] : null) : $paperLeft;
            $e = self::error((string) ($copy['error'] ?? ''), $paperThen);
            return array_merge($out, ['tone' => 'error'] + $e);
        }
        if ($stage === Stage::AWAIT_OPERATOR->value) {
            $out['tone'] = 'error';
            $out['text'] = self::awaitText(isset($copy['cause']) ? (string) $copy['cause'] : null);
            return $out;
        }
        if ($stage === Stage::DONE->value) {
            $out['tone'] = 'done';
            $out['text'] = self::DONE_LAST;
            return $out;
        }
        $out['text'] = self::STAGE_TEXT[$stage] ?? self::STAGE_TEXT['SENT'];
        if ($stage === Stage::CANCELLED->value) {
            $out['tone'] = 'error';
        }
        return $out;
    }

    public static function copies(int $k, int $n): string
    {
        return 'Kopie ' . $k . ' von ' . $n;
    }
}

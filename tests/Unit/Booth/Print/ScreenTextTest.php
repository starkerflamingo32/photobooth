<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Booth\Print;

use Photobooth\Booth\Print\Web\ScreenText;
use PHPUnit\Framework\TestCase;

/**
 * Print screen texts, FSD §7 unit rows (FR-7.4, 7.5, 7.6, 7.7, 7.9, 7.10, 7.13, FR-8.6)
 * against Appendix B.
 */
final class ScreenTextTest extends TestCase
{
    private const FSD = __DIR__ . '/../../../../docs/Functionality/fsd.md';

    /**
     * @param array<string, mixed> $copy
     * @return array<string, mixed>
     */
    private static function state(array $copy, int $n = 1, string $phase = 'printing', int $k = 1): array
    {
        return ['busy' => true, 'request' => [
            'id' => 'r1', 'photo' => 'p.jpg', 'n' => $n, 'phase' => $phase,
            'copies' => [$copy + ['k' => $k, 'cause' => null, 'error' => null]],
        ]];
    }

    /** @return array<string, string> Appendix B stage table: state → text */
    private static function appendixStages(): array
    {
        $fsd = (string) file_get_contents(self::FSD);
        $part = substr($fsd, (int) strpos($fsd, '## Appendix B'));
        preg_match_all('/^\| `([A-Z_0-9]+)` \| ([^|]+) \|$/m', substr($part, 0, (int) strpos($part, '**Printer errors')), $m, PREG_SET_ORDER);
        $out = [];
        foreach ($m as [, $state, $text]) {
            $out[$state] = trim($text);
        }
        return $out;
    }

    /**
     * Appendix B printer error rows: code → [guest text, staff hint] (markdown and remarks stripped).
     *
     * @return array<string, array{0: string, 1: string}>
     */
    private static function appendixErrors(): array
    {
        $fsd = (string) file_get_contents(self::FSD);
        $part = substr($fsd, (int) strpos($fsd, '**Printer errors'));
        $part = substr($part, 0, (int) strpos($part, '**Information'));
        $out = [];
        foreach (explode("\n", $part) as $line) {
            $cells = array_map('trim', explode('|', $line));
            if (count($cells) < 5 || !preg_match('/\((0[0-9a-f])\)`/', $cells[1], $m)) {
                continue;
            }
            $key = $m[1];
            if ($key === '02') {
                $key .= str_contains($cells[1], 'paper left 0') ? '-empty' : (str_contains($cells[1], '> 0') ? '-left' : '-unknown');
            }
            $hint = trim((string) preg_replace('/\s*\*\(.*\)\*\s*$/', '', $cells[3]));
            $out[$key] = [$cells[2], str_replace('*', '', $hint)];
        }
        return $out;
    }

    /** T-7-r, FR-7.9: each stage text equals Appendix B character for character. */
    public function testStageTextsMatchAppendixB(): void
    {
        $b = self::appendixStages();
        foreach (['SENT', 'FEEDING', 'LAYER_1', 'LAYER_2', 'LAYER_3', 'LAYER_4', 'AWAIT_OPERATOR', 'CANCELLED'] as $stage) {
            $this->assertSame($b[$stage], ScreenText::forState(self::state(['stage' => $stage]))['text'] ?? null, $stage);
        }
    }

    /** T-5-g (FR-5.6): "Fertig" only for a copy in DONE, whatever the other state (incl. CUPS completed before LAYER_4). */
    public function testFertigOnlyForDone(): void
    {
        foreach (['SENT', 'FEEDING', 'LAYER_1', 'LAYER_2', 'LAYER_3', 'LAYER_4', 'ERROR', 'AWAIT_OPERATOR', 'CANCELLED'] as $stage) {
            foreach ([null, 'unclear', 'stall', 'restart'] as $cause) {
                $s = ScreenText::forState(self::state(['stage' => $stage, 'cause' => $cause, 'error' => $stage === 'ERROR' ? 'Paper Feed (02)' : null]));
                $this->assertStringNotContainsString('Fertig', json_encode($s, JSON_UNESCAPED_UNICODE) ?: '', $stage . ' / ' . ($cause ?? '-'));
            }
        }
        $done = ScreenText::forState(self::state(['stage' => 'DONE']));
        $this->assertStringContainsString('Fertig', (string) ($done['text'] ?? ''));
    }

    /** T-7-k, FR-7.4: the 4th layer is Schutzschicht, never black. */
    public function testLayer4IsSchutzschicht(): void
    {
        $text = (string) (ScreenText::forState(self::state(['stage' => 'LAYER_4']))['text'] ?? '');
        $this->assertStringContainsString('Schutzschicht', $text);
        $this->assertDoesNotMatchRegularExpression('/Schwarz|\bK\b|Laminate/i', $text);
    }

    /** T-7-l, T-7-n, T-7-r, T-7-u, FR-7.5, FR-7.7, FR-7.9, FR-7.13: every known error with its own guest text and hint, as in Appendix B. */
    public function testKnownErrorsMatchAppendixB(): void
    {
        $rows = self::appendixErrors();
        $this->assertCount(12, $rows, 'Appendix B error rows parsed');
        $hints = [];
        foreach ($rows as $key => [$text, $hint]) {
            [$code, $count] = array_pad(explode('-', $key), 2, null);
            $paper = match ($count) {
                'empty' => 0, 'left' => 5, default => null
            };
            $e = ScreenText::error('Printer error: Something (' . $code . ')', $paper);
            $this->assertSame($text, $e['text'], $key);
            $this->assertSame($hint, $e['hint'], $key);
            $this->assertNull($e['raw']);
            $hints[] = $e['hint'];
        }
        $this->assertSame($hints, array_unique($hints), 'each error has its own hint');
    }

    /** T-9-s, FR-9.16: libusb error -4 → "Drucker nicht verbunden" with the Appendix B hint. */
    public function testNotConnectedMatchesAppendixB(): void
    {
        $fsd = (string) file_get_contents(self::FSD);
        preg_match('/^\| printer not connected: [^|]*libusb error -4[^|]*\| ([^|]+) \| ([^|]+) \|$/m', $fsd, $m);
        if (!isset($m[1], $m[2])) {
            $this->fail('Appendix B row for libusb error -4 not found');
        }
        $e = ScreenText::error('Failure to receive data from printer (libusb error -4: (12/12 from 0x82))', 3);
        $this->assertSame(trim($m[1]), $e['text']);
        $this->assertSame(trim($m[2]), $e['hint']);
        $this->assertSame('Drucker nicht verbunden', $e['text']);
        $this->assertNull($e['raw']);
        $this->assertSame(ScreenText::UNKNOWN_ERROR, ScreenText::error('Failure to receive data from printer (libusb error -7: (0/12 from 0x82))')['text']);
    }

    /** T-7-l. */
    public function testInkCassetteEmpty(): void
    {
        $this->assertSame('Farbkassette leer', ScreenText::error('Ink Cassette Empty (06)')['text']);
    }

    /** T-7-n, FR-7.7: no "Drucktaste" as the first step for paper / ink errors. */
    public function testPrintButtonNeverFirstStep(): void
    {
        foreach (['02', '03', '07', '09', '06'] as $code) {
            $hint = (string) ScreenText::error('X (' . $code . ')')['hint'];
            $this->assertStringStartsNotWith('Drucktaste', $hint);
            $this->assertStringEndsWith('ob das Foto da ist.', $hint);
        }
    }

    /** T-7-v, FR-7.6: unknown error → generic text large, the CUPS message small. */
    public function testUnknownError(): void
    {
        $e = ScreenText::error('Unknown Error (0d)');
        $this->assertSame('Druckerproblem – bitte Personal rufen', $e['text']);
        $this->assertSame('Unknown Error (0d)', $e['raw']);
        $s = ScreenText::forState(self::state(['stage' => 'ERROR', 'error' => 'Unknown Error (0d)']));
        $this->assertSame('error', $s['tone'] ?? null);
        $this->assertSame('Unknown Error (0d)', $s['raw'] ?? null);
    }

    /** `Unknown Error (08)` is known: the event's wrong ink (Appendix B). */
    public function testUnknownError08IsKnown(): void
    {
        $this->assertSame('Falsche Farbkassette', ScreenText::error('Unknown Error (08)')['text']);
    }

    /** T-8-l, FR-8.6: Paper Feed (02) by paper count. */
    public function testPaperFeedByCount(): void
    {
        $this->assertSame('Papier leer', ScreenText::error('Paper Feed (02)', 0)['text']);
        $this->assertSame('Papiereinzug gestört', ScreenText::error('Paper Feed (02)', 5)['text']);
        $this->assertSame('Papier leer oder Papiereinzug gestört', ScreenText::error('Paper Feed (02)')['text']);
    }

    /** T-7-o, FR-7.10: "Kopie k von N" with N > 1 only. */
    public function testCopyCount(): void
    {
        $this->assertSame('Kopie 2 von 3', ScreenText::forState(self::state(['stage' => 'LAYER_2'], 3, 'printing', 2))['copies'] ?? null);
        $one = ScreenText::forState(self::state(['stage' => 'LAYER_2']));
        $this->assertNotNull($one);
        $this->assertNull($one['copies']);
    }

    /** FR-7.18, FR-7.19: take hints; the screen closes when the request is finished. */
    public function testTakeHintsAndClose(): void
    {
        $this->assertSame('Fertig – bitte Foto entnehmen', ScreenText::forState(self::state(['stage' => 'DONE'], 1, 'finishing'))['text'] ?? null);
        $this->assertSame('Kopie 1 von 2 fertig – bitte Foto entnehmen', ScreenText::forState(self::state(['stage' => 'DONE'], 2, 'between'))['text'] ?? null);
        $this->assertNull(ScreenText::forState(self::state(['stage' => 'DONE'], 1, 'finished')));
        $this->assertNull(ScreenText::forState(['busy' => false, 'request' => null]));
        $this->assertNull(ScreenText::forState(null));
    }

    /** FR-7.21: during image preparation (no job yet) the SENT text. */
    public function testPreparationShowsSent(): void
    {
        $s = ['busy' => true, 'request' => ['id' => 'r', 'photo' => 'p', 'n' => 1, 'phase' => 'submitting', 'copies' => [['k' => 1, 'stage' => null]]]];
        $this->assertSame('Druckauftrag gesendet', ScreenText::forState($s)['text'] ?? null);
    }

    /** Appendix B information texts for AWAIT_OPERATOR causes (FR-5.4, FR-5.5). */
    public function testAwaitOperatorCauses(): void
    {
        $this->assertSame('Drucker reagiert nicht – bitte Personal rufen', ScreenText::forState(self::state(['stage' => 'AWAIT_OPERATOR', 'cause' => 'stall']))['text'] ?? null);
        $this->assertSame('Druckstatus unklar – bitte Personal rufen', ScreenText::forState(self::state(['stage' => 'AWAIT_OPERATOR', 'cause' => 'status-unclear']))['text'] ?? null);
    }

    /** FR-8.6 through the state: the count booth-printd reports picks the `02` text. */
    public function testPaperFeedFromStateCount(): void
    {
        $s = self::state(['stage' => 'ERROR', 'error' => 'Paper Feed (02)']);
        $this->assertSame('Papier leer', ScreenText::forState($s + ['supplies' => ['paper' => 0, 'prints' => 5]])['text'] ?? null);
        $this->assertSame('Papiereinzug gestört', ScreenText::forState($s + ['supplies' => ['paper' => 5, 'prints' => 5]])['text'] ?? null);
        $this->assertSame('Papier leer oder Papiereinzug gestört', ScreenText::forState($s + ['supplies' => ['paper' => null, 'prints' => null]])['text'] ?? null);
    }

    /**
     * T-8-u, FR-8.6 (acceptance A-1, F-A1-4): the text follows the count when the error
     * happened; a refill entered on the phone during ERROR does not turn "Papier leer"
     * into "Papiereinzug gestört".
     */
    public function testPaperFeedTextKeepsTheCountOfTheError(): void
    {
        $empty = self::state(['stage' => 'ERROR', 'error' => 'Paper Feed (02)', 'at_error' => ['paper' => 0]]);
        $this->assertSame('Papier leer', ScreenText::forState($empty + ['supplies' => ['paper' => 2, 'prints' => 5]])['text'] ?? null);
        $left = self::state(['stage' => 'ERROR', 'error' => 'Paper Feed (02)', 'at_error' => ['paper' => 5]]);
        $this->assertSame('Papiereinzug gestört', ScreenText::forState($left + ['supplies' => ['paper' => 0, 'prints' => 5]])['text'] ?? null);
        $unknown = self::state(['stage' => 'ERROR', 'error' => 'Paper Feed (02)', 'at_error' => ['paper' => null]]);
        $this->assertSame('Papier leer oder Papiereinzug gestört', ScreenText::forState($unknown + ['supplies' => ['paper' => 18, 'prints' => 5]])['text'] ?? null);
    }

    /** T-8-u: the tracker keeps the counts it is given with the copy entering ERROR. */
    public function testTrackerKeepsTheCountOfTheError(): void
    {
        $c = new \Photobooth\Booth\Print\Tracker\Copy(1);
        $c->atError = ['paper' => 0];
        $this->assertSame(['paper' => 0], \Photobooth\Booth\Print\Tracker\Copy::fromArray($c->toArray())->atError);
        $this->assertNull(\Photobooth\Booth\Print\Tracker\Copy::fromArray((new \Photobooth\Booth\Print\Tracker\Copy(1))->toArray())->atError);
    }

    /** FR-8.2, FR-8.4, FR-8.7: counter notices match Appendix B "Information", none for unknown or plenty. */
    public function testSupplyNotices(): void
    {
        $fsd = (string) file_get_contents(self::FSD);
        $this->assertStringContainsString('| Counter | low (FR-8.2) | Papier fast leer – noch n Blatt / Farbkassette fast leer – noch n Drucke', $fsd);
        $this->assertStringContainsString('| Counter | zero (FR-8.4) | Papier laut Zähler leer / Farbkassette laut Zähler leer – bitte nachfüllen', $fsd);
        $this->assertSame(['Papier fast leer – noch 3 Blatt', 'Farbkassette fast leer – noch 2 Drucke'], ScreenText::supplyNotices(['paper' => 3, 'prints' => 2]));
        $this->assertSame(['Farbkassette fast leer – noch 1 Druck'], ScreenText::supplyNotices(['paper' => 4, 'prints' => 1]));
        $this->assertSame(['Papier laut Zähler leer – bitte nachfüllen', 'Farbkassette laut Zähler leer – bitte nachfüllen'], ScreenText::supplyNotices(['paper' => 0, 'prints' => 0]));
        $this->assertSame([], ScreenText::supplyNotices(['paper' => null, 'prints' => 40]));
        $this->assertSame(['Papier fast leer – noch 1 Blatt'], ScreenText::forState(self::state(['stage' => 'LAYER_2']) + ['supplies' => ['paper' => 1, 'prints' => null]])['notice'] ?? null);
    }

    /** T-7-ac: FR-7.26–FR-7.29 the booth's text and indicator per state; staff data kept for the printer page. */
    public function testGuestTextAndIndicator(): void
    {
        $s = static fn (array $state): array => ScreenText::forState($state) ?? [];
        $ind = static fn (array $state): ?string => (ScreenText::forState($state) ?? ['indicator' => 'closed'])['indicator'];
        foreach (['SENT', 'FEEDING', 'LAYER_1', 'LAYER_4'] as $stage) {
            $this->assertSame(ScreenText::SPINNER, $s(self::state(['stage' => $stage]))['indicator'] ?? null, $stage);
        }
        $this->assertSame(ScreenText::SPINNER, $s(self::state([]))['indicator'] ?? null, 'before SENT');
        $err = self::state(['stage' => 'ERROR', 'error' => 'Paper Feed (02)']) + ['supplies' => ['paper' => 2, 'prints' => null]];
        $e = $s($err);
        $this->assertNull($ind($err));
        $this->assertSame($e['text'] ?? null, $e['guest'] ?? null);
        $this->assertNotNull($e['hint'] ?? null, 'hint kept for the printer page');
        $p = $s($err + ['query' => ['printing' => true]]);
        $this->assertSame(ScreenText::PRINTING_AGAIN, $p['guest'] ?? null);
        $this->assertSame(ScreenText::SPINNER, $p['indicator'] ?? null);
        $this->assertSame(['Papiereinzug gestört', 'Papiereinzug gestört'], [$e['guest'], $p['text']], 'printer page keeps the error');
        $this->assertNull($ind(self::state(['stage' => 'AWAIT_OPERATOR', 'cause' => 'stall']) + ['query' => ['printing' => true]]));
        $this->assertSame(ScreenText::CHECK, $s(self::state(['stage' => 'DONE'], 1, 'finishing'))['indicator'] ?? null);
        $this->assertNull($ind(self::state(['stage' => 'DONE'], 2, 'between')));
        $this->assertNull($ind(self::state(['stage' => 'CANCELLED'], 1, 'finishing')));
    }

    /** FR-8.18, FR-8.21: the page warnings follow the threshold booth-printd reports. */
    public function testSupplyNoticesFollowThreshold(): void
    {
        $this->assertSame(['Papier fast leer – noch 5 Blatt'], ScreenText::supplyNotices(['paper' => 5, 'prints' => 6, 'low_threshold' => 5]));
        $this->assertSame([], ScreenText::supplyNotices(['paper' => 3, 'prints' => 4, 'low_threshold' => 2]));
        $this->assertSame(['Papier fast leer – noch 1 Blatt'], ScreenText::supplyNotices(['paper' => 1, 'prints' => 4, 'low_threshold' => 2]), 'the page warns at 1 as before');
    }
}

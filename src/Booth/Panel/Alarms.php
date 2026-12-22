<?php

declare(strict_types=1);

namespace Photobooth\Booth\Panel;

use Photobooth\Booth\Print\Supply\Supplies;
use Photobooth\Booth\Print\Web\ScreenText;

/**
 * What is worth an alarm sound and a push message, once per problem (FSD FR-12c.26). Pure: the
 * caller keeps the memory between calls. The texts are the panel's own: no photo name, no guest
 * data (FR-12c.27).
 *
 * @phpstan-import-type Laptop from PanelAnswer
 */
final class Alarms
{
    /** A problem gone for this long is over; coming back sooner it is the same one (a loose cable). */
    public const FORGET = 30.0;
    /** Camera and power must be away this long: a camera going to sleep or a short dip is none. */
    public const PERSIST = 10.0;
    /** After the laptop's start the kiosk and the camera get this long to appear. */
    public const BOOT = 180;

    /**
     * @param array<string, mixed>|null $state booth-printd's state
     * @param Laptop $laptop
     * @param array{gone: bool, since: ?float} $kiosk
     * @return array<string, array{text: string, after: float}> problem => text, and how long it must last
     */
    public static function problems(?array $state, array $laptop, array $kiosk, string $mode): array
    {
        $out = [];
        $problem = StaffAccess::problem($state);
        if ($problem !== null) {
            // A new error of the same copy after a decision is a new problem: its stage began anew.
            $copies = $state['request']['copies'] ?? [];
            $copy = is_array($copies) ? end($copies) : false;
            $since = is_array($copy) ? ($copy['stage_since'] ?? '') : '';
            $key = $problem['kind'] === 'queue' ? 'queue' : 'copy:' . $problem['request'] . '/' . $problem['k'] . '@' . $since;
            $text = $problem['kind'] === 'queue' ? 'Druckwarteschlange angehalten' : (string) (ScreenText::forState($state)['text'] ?? 'Druck wartet auf Entscheidung');
            $out[$key] = ['text' => $text, 'after' => 0.0];
        }
        $supplies = is_array($state['supplies'] ?? null) ? $state['supplies'] : [];
        foreach (['paper' => 'Papier', 'prints' => 'Farbkassette'] as $kind => $name) {
            $n = $supplies[$kind] ?? null;
            if (!is_int($n) || Supplies::level($n, Supplies::thresholdOf($supplies)) === Supplies::LEVEL_OK) {
                continue;
            }
            $out['supply:' . $kind . ($n === 0 ? ':empty' : ':low')] = [
                'text' => $n === 0 ? $name . ' laut Zähler leer' : $name . ' fast leer – noch ' . $n . ($kind === 'paper' ? ' Blatt' : ($n === 1 ? ' Druck' : ' Drucke')),
                'after' => 0.0,
            ];
        }
        if ($mode === 'event' && $laptop['mains'] === false) {
            $out['power'] = ['text' => 'Stromausfall', 'after' => self::PERSIST];
        }
        $started = $laptop['uptime'] === null || $laptop['uptime'] >= self::BOOT;
        // A kiosk that never reported is one that was never opened.
        if ($kiosk['gone'] && $kiosk['since'] !== null && $started) {
            $out['kiosk'] = ['text' => 'Booth-Bildschirm antwortet nicht', 'after' => 0.0];
        }
        if ($laptop['camera'] === false && $started) {
            $out['camera'] = ['text' => 'Kamera nicht verbunden', 'after' => self::PERSIST];
        }
        return $out;
    }

    /**
     * @param array<string, array{text: string, after: float}> $there the problems there are at $now
     * @param array<string, array{first: float, last: float, told: bool}> $memory
     * @return array{0: list<string>, 1: array<string, array{first: float, last: float, told: bool}>} texts to tell now, and the memory to keep
     */
    public static function news(array $there, array $memory, float $now): array
    {
        $texts = [];
        foreach ($there as $key => $p) {
            $m = $memory[$key] ?? ['first' => $now, 'last' => $now, 'told' => false];
            $m['last'] = $now;
            if (!$m['told'] && $now - $m['first'] >= $p['after']) {
                $m['told'] = true;
                $texts[] = $p['text'];
            }
            $memory[$key] = $m;
        }
        foreach ($memory as $key => $m) {
            // Not told yet and already gone: it did not last.
            if (!isset($there[$key]) && (!$m['told'] || $now - $m['last'] >= self::FORGET)) {
                unset($memory[$key]);
            }
        }
        return [$texts, $memory];
    }
}

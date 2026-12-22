<?php

declare(strict_types=1);

namespace Photobooth\Booth\Panel;

/**
 * The status header of the operator panel (FSD FR-12c.3) and its warnings (FR-12c.21): the overall
 * state is the most urgent problem, or „Alles in Ordnung“.
 *
 * @phpstan-type Seen array{kiosk: array{gone: bool}, screen: array<string, mixed>|null, busy: bool, waiting: bool, service: bool, printer: ?bool, camera: ?bool, internet: ?bool, mains: ?bool, charge: ?int, disk: ?float, supplies: list<string>, paused: bool, stuck: list<string>}
 */
final class PanelStatus
{
    public const DISK_LOW_GB = 10.0;

    /**
     * Problems, most urgent first.
     *
     * @param Seen $s
     * @return list<array{id: string, level: string, text: string}>
     */
    public static function problems(array $s): array
    {
        $out = [];
        $add = static function (string $id, string $level, string $text) use (&$out): void {
            $out[] = ['id' => $id, 'level' => $level, 'text' => $text];
        };
        if (!$s['service']) {
            $add('service', 'error', 'Druckdienst antwortet nicht');
        }
        if ($s['waiting'] && is_array($s['screen'])) {
            $add('print', 'error', (string) ($s['screen']['text'] ?? 'Druck wartet auf Entscheidung'));
        }
        if ($s['kiosk']['gone']) {
            $add('kiosk', 'error', 'Booth-Bildschirm antwortet nicht');
        }
        // FR-12c.7: while a print runs, the printer's own messages count.
        if ($s['printer'] === false && !$s['busy']) {
            $add('printer', 'error', 'Drucker aus oder nicht verbunden');
        }
        if ($s['camera'] === false) {
            $add('camera', 'error', 'Kamera nicht verbunden');
        }
        if ($s['mains'] === false) {
            $add('power', 'error', 'Akkubetrieb' . ($s['charge'] === null ? '' : ' – ' . $s['charge'] . ' %'));
        }
        foreach ($s['supplies'] as $text) {
            $add('supplies', str_contains($text, 'leer') && !str_contains($text, 'fast leer') ? 'error' : 'warn', $text);
        }
        if ($s['internet'] === false) {
            $add('internet', 'warn', 'Kein Internet');
        }
        foreach ($s['stuck'] as $text) {
            $add('stuck', 'warn', $text);
        }
        if ($s['disk'] !== null && $s['disk'] < self::DISK_LOW_GB) {
            $add('disk', 'warn', 'Wenig Speicherplatz: ' . number_format($s['disk'], 1, ',', '.') . ' GB frei');
        }
        if ($s['paused']) {
            $add('paused', 'warn', 'Booth pausiert');
        }
        usort($out, static fn (array $a, array $b): int => ($a['level'] === 'error' ? 0 : 1) <=> ($b['level'] === 'error' ? 0 : 1));
        return $out;
    }
}

<?php

declare(strict_types=1);

namespace Photobooth\Booth\Panel;

use Photobooth\Booth\Print\Service\StateStore;
use Photobooth\Booth\Upload\UploadQueue;

/**
 * Counts for the operator panel: photos and prints since the event start (else since midnight), the
 * last photo's time, uploads and mails waiting (FSD §12c.2, tabs Übersicht and Teilen; FR-12c.21).
 * Numbers and times only, no photo names (NFR-12c.22).
 */
final class Today
{
    /** T_stuck (Appendix A). */
    public const T_STUCK = 600.0;
    /** The panel polls twice a second; the folders are read only this often. */
    private const CACHE = 5.0;

    public function __construct(
        private readonly string $data,
        private readonly PanelStore $store,
    ) {
    }

    /** @return array{since: float, photos: int, prints: int, last_photo: ?int, uploads: int, mails: int, stuck: list<string>} */
    public function get(?float $eventStart, float $now): array
    {
        $since = $eventStart ?? (float) strtotime('today', (int) $now);
        $cached = $this->store->read('today');
        if (abs($now - (float) ($cached['t'] ?? 0)) < self::CACHE && ($cached['counts']['since'] ?? null) === $since) {
            return $cached['counts'];
        }
        $counts = $this->count($since, $now);
        $this->store->write('today', ['t' => $now, 'counts' => $counts]);
        return $counts;
    }

    /** @return array{since: float, photos: int, prints: int, last_photo: ?int, uploads: int, mails: int, stuck: list<string>} */
    private function count(float $since, float $now): array
    {
        $photos = 0;
        $last = null;
        foreach (glob($this->data . '/images/*.{jpg,mp4}', GLOB_BRACE | GLOB_NOSORT) ?: [] as $file) {
            $t = @filemtime($file);
            if ($t === false || $t < $since) {
                continue;
            }
            $photos++;
            $last = max($last ?? 0, $t);
        }
        $prints = 0;
        // print.log (FR-14.1): one entry "to": "DONE" per printed copy.
        $log = @fopen($this->data . '/booth-print/print.log', 'r');
        while ($log !== false && ($line = fgets($log)) !== false) {
            if (str_contains($line, '"to":"DONE"')) {
                $e = json_decode($line, true);
                $prints += is_array($e) && (float) ($e['t'] ?? 0) >= $since ? 1 : 0;
            }
        }
        if ($log !== false) {
            fclose($log);
        }
        $jobs = (new UploadQueue($this->data . '/booth-upload'))->jobs();
        $outbox = (new StateStore($this->data . '/booth-print'))->readOutbox();
        $mails = is_array($outbox['items'] ?? null) ? $outbox['items'] : [];
        $stuck = [];
        $minutes = static fn (float $t): string => (string) (int) floor(($now - $t) / 60);
        $oldest = $jobs === [] ? false : @filemtime($jobs[0]);
        if ($oldest !== false && $now - $oldest > self::T_STUCK) {
            $stuck[] = 'Upload wartet seit ' . $minutes((float) $oldest) . ' min';
        }
        $queued = $mails === [] ? $now : min(array_map(static fn (array $m): float => (float) ($m['queued'] ?? $now), $mails));
        if ($now - $queued > self::T_STUCK) {
            $stuck[] = 'E-Mail wartet seit ' . $minutes($queued) . ' min';
        }
        return ['since' => $since, 'photos' => $photos, 'prints' => $prints, 'last_photo' => $last, 'uploads' => count($jobs), 'mails' => count($mails), 'stuck' => $stuck];
    }
}

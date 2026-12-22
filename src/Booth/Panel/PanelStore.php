<?php

declare(strict_types=1);

namespace Photobooth\Booth\Panel;

use Photobooth\Booth\Print\Service\StateStore;

/**
 * The operator panel's files below data/booth-print/panel/ (FSD §12c; the web server serves
 * nothing below data/booth-print/, NFR-15.8):
 *   panel.json    held changes, "Aktiv seit" times, pause, at-once switches, event start
 *   kiosk.json    the kiosk's last report (KioskScreen)
 *   staff.json    standalone mode: wrong PINs, lock, open key (StaffAccess)
 *   laptop.json   what booth-printd's PanelWatch last saw (LaptopStatus)
 *   alarm.json    alarms so far (its count `n` plays the sound) and the problems already told (Alarms)
 *   log.jsonl     changes and actions of the panel (FR-12c.24)
 */
final class PanelStore
{
    public function __construct(
        public readonly string $dir,
    ) {
    }

    public static function create(): self
    {
        return new self(StateStore::defaultDir() . '/panel');
    }

    /** @return array<string, mixed> */
    public function read(string $name): array
    {
        $data = json_decode((string) @file_get_contents($this->dir . '/' . $name . '.json'), true);
        return is_array($data) ? $data : [];
    }

    /** @param array<string, mixed> $data */
    public function write(string $name, array $data): void
    {
        $this->ensureDir();
        $tmp = $this->dir . '/.' . $name . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($tmp, json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)) === false) {
            throw new \RuntimeException('cannot write ' . $tmp);
        }
        @chmod($tmp, 0664);
        rename($tmp, $this->dir . '/' . $name . '.json');
    }

    /**
     * Runs $change on one file (panel.json) while no other request does: read, change, write.
     * Written only when something changed.
     *
     * @template T
     * @param callable(array<string, mixed>&): T $change
     * @return T
     */
    public function update(callable $change, string $name = 'panel'): mixed
    {
        $this->ensureDir();
        $lock = fopen($this->dir . '/panel.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            throw new \RuntimeException('cannot lock ' . $this->dir . '/panel.lock');
        }
        try {
            $before = $this->read($name);
            $data = $before;
            $result = $change($data);
            if ($data !== $before) {
                $this->write($name, $data);
            }
            return $result;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** @param array<string, mixed> $entry */
    public function log(array $entry): void
    {
        $this->ensureDir();
        $line = json_encode($entry, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        file_put_contents($this->dir . '/log.jsonl', $line . "\n", FILE_APPEND | LOCK_EX);
    }

    /**
     * Log entries from $since on, newest first, at most $max.
     *
     * @return list<array<string, mixed>>
     */
    public function entries(float $since, int $max = 100): array
    {
        $lines = @file($this->dir . '/log.jsonl', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
        $out = [];
        foreach (array_reverse($lines) as $line) {
            $e = json_decode($line, true);
            if (!is_array($e)) {
                continue;
            }
            if ((float) ($e['t'] ?? 0) < $since || count($out) >= $max) {
                break;
            }
            $out[] = $e;
        }
        return $out;
    }

    private function ensureDir(): void
    {
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0775, true) && !is_dir($this->dir)) {
            throw new \RuntimeException('cannot create ' . $this->dir);
        }
    }
}

<?php

declare(strict_types=1);

namespace Photobooth\Booth\Print\Service;

/**
 * The print service's files under data/booth-print/: the state the web side
 * reads (written atomically), the settings that survive a restart, and the
 * print log (JSON lines, FR-14.1).
 */
final class StateStore
{
    public function __construct(
        public readonly string $dir,
    ) {
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
    }

    public static function defaultDir(): string
    {
        $env = getenv('BOOTH_PRINT_DIR');
        if (is_string($env) && $env !== '') {
            return $env;
        }
        return dirname(__DIR__, 4) . '/data/booth-print';
    }

    public function socketPath(): string
    {
        return $this->dir . '/printd.sock';
    }

    /** @param array<string, mixed> $state */
    public function writeState(array $state): void
    {
        $this->writeJson('state.json', $state);
    }

    /** @return array<string, mixed>|null */
    public function readState(): ?array
    {
        return $this->readJson('state.json');
    }

    /** @param array<string, mixed> $settings */
    public function writeSettings(array $settings): void
    {
        $this->writeJson('settings.json', $settings);
    }

    /** @return array<string, mixed> */
    public function readSettings(): array
    {
        return $this->readJson('settings.json') ?? [];
    }

    /** @param array<string, mixed> $outbox mail alerts waiting (FR-8c.14) */
    public function writeOutbox(array $outbox): void
    {
        $this->writeJson('mail-outbox.json', $outbox);
    }

    /** @return array<string, mixed>|null */
    public function readOutbox(): ?array
    {
        return $this->readJson('mail-outbox.json');
    }

    /** @param list<array<string, mixed>> $entries */
    public function appendLog(array $entries): void
    {
        if ($entries === []) {
            return;
        }
        $lines = '';
        foreach ($entries as $e) {
            $e = ['time' => self::iso((float) ($e['t'] ?? microtime(true)))] + $e;
            $lines .= json_encode($e, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
        }
        file_put_contents($this->dir . '/print.log', $lines, FILE_APPEND | LOCK_EX);
    }

    /**
     * The last $n entries of print.log (test stack evidence).
     *
     * @return list<array<string, mixed>>
     */
    public function tailLog(int $n): array
    {
        $lines = @file($this->dir . '/print.log', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
        $out = [];
        foreach (array_slice($lines, -$n) as $line) {
            $e = json_decode($line, true);
            if (is_array($e)) {
                $out[] = $e;
            }
        }
        return $out;
    }

    public static function iso(float $t): string
    {
        $dt = \DateTimeImmutable::createFromFormat('U.u', sprintf('%.6F', $t));
        return $dt === false ? (string) $t : $dt->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format('Y-m-d\TH:i:s.vP');
    }

    /** @param array<string, mixed> $data */
    private function writeJson(string $name, array $data): void
    {
        $tmp = $this->dir . '/.' . $name . '.' . getmypid() . '.tmp';
        file_put_contents($tmp, json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        @chmod($tmp, 0664);
        rename($tmp, $this->dir . '/' . $name);
    }

    /** @return array<string, mixed>|null */
    private function readJson(string $name): ?array
    {
        $raw = @file_get_contents($this->dir . '/' . $name);
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $data = json_decode($raw, true);
        return is_array($data) ? $data : null;
    }
}

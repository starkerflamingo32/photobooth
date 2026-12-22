<?php

declare(strict_types=1);

namespace Photobooth\Booth\Mail;

/**
 * The pause of the main guest mail account after the backup account had to take over (FSD §8e,
 * FR-8e.14), shared by the guests' photo mails (web server) and the mail alerts (booth-printd,
 * FR-8c.36) through one file. Saving the admin panel ends it: the account may have been repaired.
 */
final class GuestAccountPause
{
    /** T_mail_pause */
    public const PAUSE_S = 900;

    public function __construct(
        private readonly string $file,
        private readonly string $configFile,
    ) {
    }

    public static function forBooth(): self
    {
        $root = dirname(__DIR__, 3);
        return new self($root . '/data/booth-print/guest-mail-pause.json', $root . '/config/my.config.inc.php');
    }

    public function active(float $now): bool
    {
        $raw = is_file($this->file) ? @file_get_contents($this->file) : false;
        $p = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($p) || !is_numeric($p['since'] ?? null) || ($p['config'] ?? null) !== $this->configStamp()) {
            return false;
        }
        $age = $now - (float) $p['since'];
        return $age >= 0 && $age < self::PAUSE_S;
    }

    /** From when the main account failed. */
    public function start(float $since): void
    {
        file_put_contents($this->file, json_encode(['since' => $since, 'config' => $this->configStamp()]) . "\n", LOCK_EX);
    }

    public function clear(): void
    {
        if (is_file($this->file)) {
            @unlink($this->file);
        }
    }

    /** Test stack only: as if $seconds more had passed. */
    public function age(float $seconds): bool
    {
        $p = json_decode((string) @file_get_contents($this->file), true);
        if (!is_array($p) || !is_numeric($p['since'] ?? null)) {
            return false;
        }
        $this->start((float) $p['since'] - $seconds);
        return true;
    }

    private function configStamp(): string
    {
        clearstatcache(true, $this->configFile);
        return is_file($this->configFile) ? filemtime($this->configFile) . '-' . filesize($this->configFile) : 'none';
    }
}

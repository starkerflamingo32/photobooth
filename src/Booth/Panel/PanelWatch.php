<?php

declare(strict_types=1);

namespace Photobooth\Booth\Panel;

/**
 * booth-printd's look at the laptop for the operator panel (FSD FR-12c.7, FR-12c.21): USB devices every
 * few seconds, the internet every half minute. Writes laptop.json when something changed.
 */
final class PanelWatch
{
    /** Below T_presence (10 s, Appendix A) with the panel's own poll on top. */
    public const EVERY = 3.0;

    /** laptop.json is written at least this often: its age tells whether booth-printd runs. */
    public const HEARTBEAT = 10.0;
    /** Older than this: booth-printd does not run (PanelStatus). */
    public const STALE = 25.0;

    private float $looked = -INF;
    private float $writtenAt = -INF;
    /** @var array<string, mixed>|null */
    private ?array $written = null;

    public function __construct(
        private readonly PanelStore $store,
        public readonly InternetProbe $probe,
        private readonly ?string $usbDir = null,
    ) {
    }

    public static function fromEnvironment(): self
    {
        return new self(PanelStore::create(), InternetProbe::fromEnvironment());
    }

    /** Test stack only: forget everything, as after a fresh installation. */
    public function reset(): void
    {
        foreach (['panel.json', 'staff.json', 'kiosk.json', 'laptop.json', 'log.jsonl'] as $file) {
            @unlink($this->store->dir . '/' . $file);
        }
        $this->looked = -INF;
        $this->written = null;
        $this->probe->targets(getenv('BOOTH_NET_PROBE') ?: InternetProbe::TARGETS);
    }

    public function step(float $now): void
    {
        $this->probe->step($now);
        if ($now - $this->looked < self::EVERY) {
            return;
        }
        $this->looked = $now;
        $seen = LaptopStatus::usb($this->usbDir) + ['internet' => $this->probe->reachable];
        if ($seen === $this->written && $now - $this->writtenAt < self::HEARTBEAT) {
            return;
        }
        try {
            $this->store->write('laptop', $seen + ['t' => $now]);
            $this->written = $seen;
            $this->writtenAt = $now;
        } catch (\RuntimeException) {
            // Tried again at the next look; the print service must go on.
        }
    }
}

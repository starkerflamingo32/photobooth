<?php

declare(strict_types=1);

namespace Photobooth\Booth\Panel;

use Photobooth\Booth\Mode\LaptopMode;

/**
 * booth-printd's look at the laptop for the operator panel (FSD FR-12c.7, FR-12c.21): USB devices every
 * few seconds, the internet every half minute. Writes laptop.json when something changed. Tells new
 * problems by sound and push (FR-12c.26).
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
        private readonly ?PushSender $push = null,
    ) {
    }

    public static function fromEnvironment(): self
    {
        return new self(PanelStore::create(), InternetProbe::fromEnvironment(), null, PushSender::fromEnvironment());
    }

    /** Test stack only: forget everything, as after a fresh installation. */
    public function reset(): void
    {
        foreach (['panel.json', 'staff.json', 'kiosk.json', 'laptop.json', 'alarm.json', 'log.jsonl'] as $file) {
            @unlink($this->store->dir . '/' . $file);
        }
        $this->looked = -INF;
        $this->written = null;
        $this->probe->targets(getenv('BOOTH_NET_PROBE') ?: InternetProbe::TARGETS);
    }

    /** @param (callable(): array<string, mixed>)|null $state booth-printd's state, for the alarms */
    public function step(float $now, ?callable $state = null): void
    {
        $this->probe->step($now);
        $this->push?->step();
        if ($now - $this->looked < self::EVERY) {
            return;
        }
        $this->looked = $now;
        $seen = LaptopStatus::usb($this->usbDir) + ['internet' => $this->probe->reachable, 'push' => $this->push?->url() !== null];
        $this->report($seen, $now);
        if ($state !== null) {
            $this->alarm($state(), $now);
        }
    }

    /** @param array<string, mixed> $seen */
    private function report(array $seen, float $now): void
    {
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

    /**
     * FR-12c.26: a new problem counts one alarm up (the sound) and sends its text (push).
     *
     * @param array<string, mixed> $state
     */
    private function alarm(array $state, float $now): void
    {
        $told = $this->store->read('alarm');
        $memory = is_array($told['memory'] ?? null) ? $told['memory'] : [];
        $there = Alarms::problems($state, PanelAnswer::laptop($this->store, $now), (new KioskScreen($this->store))->current($now), LaptopMode::current());
        [$texts, $memory] = Alarms::news($there, $memory, $now);
        if ($there === [] && $memory === [] && ($told['memory'] ?? []) === []) {
            return;
        }
        try {
            $this->store->write('alarm', ['n' => (int) ($told['n'] ?? 0) + ($texts === [] ? 0 : 1), 'memory' => $memory]);
        } catch (\RuntimeException) {
            // Not remembered: told at the next look instead of twice.
            return;
        }
        if ($texts === []) {
            return;
        }
        $pushed = ($this->store->read('panel')['push'] ?? true) && $this->push?->send(implode("\n", $texts));
        $this->store->log(['t' => $now, 'what' => 'alarm', 'new' => implode(', ', $texts), 'push' => (bool) $pushed, 'browser' => 'Booth']);
    }
}

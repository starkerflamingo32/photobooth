<?php

declare(strict_types=1);

namespace Photobooth\Booth\Panel;

use Photobooth\Booth\Print\Service\StateStore;

/**
 * What the operator panel's poll gets on top of the print state (api/booth/state.php, operator access
 * only): kiosk screen, laptop, problems, settings and log. No guest data (NFR-12c.22).
 *
 * @phpstan-type Laptop array{printer: ?bool, camera: ?bool, internet: ?bool, mains: ?bool, charge: ?int, disk: ?float, uptime: ?int}
 */
final class PanelAnswer
{
    /**
     * @param array<string, mixed>|null $state booth-printd's state
     * @param array<string, mixed>|null $screen the guest print screen's texts
     * @param list<string> $supplies counter warnings
     * @return array<string, mixed>
     */
    public static function build(Panel $panel, ?array $state, ?array $screen, array $supplies, float $now): array
    {
        $store = PanelStore::create();
        $kiosk = (new KioskScreen($store))->current($now);
        $laptop = self::laptop($store, $now);
        $forOperator = $panel->forOperator();
        $today = (new Today(dirname(StateStore::defaultDir()), $store))->get($forOperator['event_start'], $now);
        return $forOperator + [
            'today' => $today,
            'printing' => Actions::printing($state),
            'kiosk' => $kiosk,
            'laptop' => $laptop,
            'push_ready' => (bool) ($store->read('laptop')['push'] ?? false),
            'problems' => PanelStatus::problems([
                'kiosk' => $kiosk,
                'screen' => $screen,
                'busy' => (bool) ($state['busy'] ?? false),
                'waiting' => self::waiting($state),
                'service' => self::serviceRuns($store, $now),
                'supplies' => $supplies,
                'paused' => $forOperator['paused'] || $forOperator['pause_held'],
                'stuck' => $today['stuck'],
            ] + $laptop),
        ];
    }

    /** booth-printd writes laptop.json every few seconds. */
    private static function serviceRuns(PanelStore $store, float $now): bool
    {
        return $now - (float) ($store->read('laptop')['t'] ?? 0) <= PanelWatch::STALE;
    }

    /** @return Laptop */
    public static function laptop(PanelStore $store, float $now): array
    {
        $seen = self::serviceRuns($store, $now) ? $store->read('laptop') : [];
        $flag = static fn (string $key): ?bool => is_bool($seen[$key] ?? null) ? $seen[$key] : null;
        $power = LaptopStatus::power((int) $now);
        return [
            'printer' => $flag('printer'),
            'camera' => $flag('camera'),
            'internet' => $flag('internet'),
            'mains' => $power['mains'],
            'charge' => $power['charge'],
            'disk' => LaptopStatus::freeGb(StateStore::defaultDir()),
            'uptime' => LaptopStatus::uptime(),
        ];
    }

    /**
     * A copy waits for a decision (FR-12b.4).
     *
     * @param array<string, mixed>|null $state
     */
    private static function waiting(?array $state): bool
    {
        $request = $state['request'] ?? null;
        if (!is_array($request) || ($request['phase'] ?? '') === 'finished' || !is_array($request['copies'] ?? null)) {
            return false;
        }
        $copy = end($request['copies']);
        return is_array($copy) && in_array($copy['stage'] ?? '', ['ERROR', 'AWAIT_OPERATOR'], true);
    }
}

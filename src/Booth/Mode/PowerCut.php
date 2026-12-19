<?php

declare(strict_types=1);

namespace Photobooth\Booth\Mode;

/**
 * The red power cut message on the kiosk's booth pages, FSD FR-16b.17.
 * photobooth-setup's power watch `booth-power` (FR-16b.19) writes FILE every
 * T_power_poll (10 s): mains, since (first reading on battery), charge,
 * shutdown_at, updated (seconds since 1970). It also shuts the laptop down
 * (FR-16b.18); the app only shows the message.
 */
final class PowerCut
{
    public const FILE = '/run/booth-power/state.json';
    /** T_power_ignore: a shorter cut shows nothing. */
    public const T_POWER_IGNORE = 120;
    /** POWER_LOW: below it the message shows at once and says the booth shuts down now. */
    public const POWER_LOW = 20;
    /** A state older than three readings (3 × T_power_poll, 10 s since FSD v0.92) is not trusted: no message. */
    public const T_STALE = 30;

    /** @return array<string, mixed>|null */
    public static function read(string $file = self::FILE): ?array
    {
        $state = json_decode((string) @file_get_contents($file), true);
        return is_array($state) ? $state : null;
    }

    /**
     * What the booth page shows: show (bool), low (bool), shutdown_in (seconds or null), charge (% or null).
     *
     * @param array<string, mixed>|null $state
     * @return array{show: bool, low: bool, shutdown_in: ?int, charge: ?int}
     */
    public static function forScreen(?array $state, string $mode, int $now): array
    {
        $none = ['show' => false, 'low' => false, 'shutdown_in' => null, 'charge' => null];
        if ($mode !== 'event' || $state === null || ($state['mains'] ?? true) !== false) {
            return $none;
        }
        $updated = (int) ($state['updated'] ?? 0);
        $since = is_numeric($state['since'] ?? null) ? (int) $state['since'] : null;
        if ($since === null || $now - $updated > self::T_STALE) {
            return $none;
        }
        $charge = is_numeric($state['charge'] ?? null) ? (int) $state['charge'] : null;
        $low = $charge !== null && $charge < self::POWER_LOW;
        if (!$low && $now - $since < self::T_POWER_IGNORE) {
            return $none;
        }
        $at = is_numeric($state['shutdown_at'] ?? null) ? (int) $state['shutdown_at'] : null;
        return [
            'show' => true,
            'low' => $low,
            'shutdown_in' => $at === null ? null : max(0, $at - $now),
            'charge' => $charge,
        ];
    }
}

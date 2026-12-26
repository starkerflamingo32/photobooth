<?php

declare(strict_types=1);

namespace Photobooth\Booth\Mode;

/**
 * The laptop's mode, FSD §16b: `event`, `dev` or `none` (never switched).
 * photobooth-setup's `booth-mode` writes it to FILE; the app only reads it
 * (FR-16b.1), to show it on the printer page (FR-16b.3) and to mask guest mail
 * addresses in upstream's logs while in event mode (FR-16b.12).
 */
final class LaptopMode
{
    public const FILE = '/var/lib/photobooth-mode/mode';

    /** @phpstan-impure reads the mode file */
    public static function current(string $file = self::FILE): string
    {
        $mode = trim((string) @file_get_contents($file));
        return in_array($mode, ['event', 'dev'], true) ? $mode : 'none';
    }

    /** First character + `***@` + domain, e.g. `g***@gmail.com` (FR-16b.12). */
    public static function maskAddresses(string $text): string
    {
        return (string) preg_replace_callback(
            '/([A-Za-z0-9._%+-])[A-Za-z0-9._%+-]*@([A-Za-z0-9-]+(?:\.[A-Za-z0-9-]+)+)/',
            fn (array $m): string => $m[1] . '***@' . $m[2],
            $text,
        );
    }

    /**
     * Log context for the photo mail: in event mode every string in it with its
     * mail addresses masked; unchanged in dev mode and before the first switch.
     *
     * @param array<mixed> $data
     * @return array<mixed>
     */
    public static function forLog(array $data, ?string $mode = null): array
    {
        if (($mode ?? self::current()) !== 'event') {
            return $data;
        }
        array_walk_recursive($data, function (mixed &$v): void {
            if (is_string($v)) {
                $v = self::maskAddresses($v);
            }
        });
        return $data;
    }
}

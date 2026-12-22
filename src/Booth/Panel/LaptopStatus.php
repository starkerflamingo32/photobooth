<?php

declare(strict_types=1);

namespace Photobooth\Booth\Panel;

use Photobooth\Booth\Mode\PowerCut;

/**
 * The laptop itself (FSD FR-12c.3, FR-12c.7, FR-12c.21): USB devices, power, free disk space, uptime.
 * Every reading is null when it cannot be read; nothing is ever sent to a device.
 */
final class LaptopStatus
{
    public const USB_DIR = '/sys/bus/usb/devices';
    private const CANON = '04a9';
    /** USB interface class "still image" (PTP): cameras. The SELPHY never has it. */
    private const CLASS_CAMERA = '06';

    /**
     * Whether printer and camera are on the USB bus, read from sysfs.
     *
     * @return array{printer: ?bool, camera: ?bool}
     */
    public static function usb(?string $dir = null): array
    {
        $dir ??= getenv('BOOTH_USB_DIR') ?: self::USB_DIR;
        if (!is_dir($dir)) {
            return ['printer' => null, 'camera' => null];
        }
        $found = ['printer' => false, 'camera' => false];
        foreach (glob($dir . '/*/idVendor') ?: [] as $file) {
            $device = dirname($file);
            $classes = array_map(
                static fn (string $f): string => trim((string) @file_get_contents($f)),
                glob($device . ':*/bInterfaceClass') ?: glob($dir . '/' . basename($device) . '/*/bInterfaceClass') ?: [],
            );
            if (in_array(self::CLASS_CAMERA, $classes, true)) {
                $found['camera'] = true;
            } elseif (trim((string) @file_get_contents($file)) === self::CANON) {
                $found['printer'] = true;
            }
        }
        return $found;
    }

    /**
     * Mains or battery: from photobooth-setup's power watch, else from the kernel.
     *
     * @return array{mains: ?bool, charge: ?int}
     */
    public static function power(int $now, string $file = PowerCut::FILE, string $dir = '/sys/class/power_supply'): array
    {
        $s = PowerCut::read($file);
        if ($s !== null && $now - (int) ($s['updated'] ?? 0) <= PowerCut::T_STALE) {
            return ['mains' => (bool) ($s['mains'] ?? true), 'charge' => is_numeric($s['charge'] ?? null) ? (int) $s['charge'] : null];
        }
        $out = ['mains' => null, 'charge' => null];
        foreach (glob($dir . '/*/type') ?: [] as $type) {
            $supply = dirname($type);
            if (trim((string) @file_get_contents($type)) === 'Mains') {
                $out['mains'] = trim((string) @file_get_contents($supply . '/online')) === '1';
            } elseif (is_file($supply . '/capacity')) {
                $out['charge'] = (int) trim((string) @file_get_contents($supply . '/capacity'));
            }
        }
        return $out;
    }

    public static function freeGb(string $dir): ?float
    {
        $free = @disk_free_space($dir);
        return is_float($free) ? round($free / 1024 ** 3, 1) : null;
    }

    public static function uptime(string $file = '/proc/uptime'): ?int
    {
        $s = @file_get_contents($file);
        return is_string($s) && is_numeric(strtok($s, ' ')) ? (int) strtok($s, ' ') : null;
    }
}

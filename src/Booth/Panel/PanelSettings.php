<?php

declare(strict_types=1);

namespace Photobooth\Booth\Panel;

/**
 * The settings of the operator panel (FSD §12c.2, table "Tabs"): where each one is in
 * Photobooth's configuration, on which tab it is shown and which values it takes.
 * `print.allowed` and the `booth.` ones are the booth's own switches (OWN): they act at once and have
 * no place in the configuration.
 */
final class PanelSettings
{
    public const PRINT_ALLOWED = 'print.allowed';
    public const STANDALONE = 'booth.standalone';
    public const ALARM_SOUND = 'booth.alarm_sound';
    public const PUSH = 'booth.push';
    public const OWN = [self::PRINT_ALLOWED, self::STANDALONE, self::ALARM_SOUND, self::PUSH];
    public const MAIL = 'mail.enabled';
    public const PHOTO = 'picture.enabled';
    public const COLLAGE = 'collage.enabled';
    public const HIDE_BUTTONS = 'button.force_buzzer';

    /** @var array<string, array{tab: string, label: string, min?: int, max?: int, unit?: string}> */
    public const ALL = [
        self::STANDALONE => ['tab' => 'uebersicht', 'label' => 'Standalone-Modus'],
        self::PRINT_ALLOWED => ['tab' => 'drucker', 'label' => 'Drucken erlauben'],
        'print.from_result' => ['tab' => 'drucker', 'label' => 'Drucken von Ergebnisseite erlauben'],
        'print.from_gallery' => ['tab' => 'drucker', 'label' => 'Drucken von Galerie erlauben'],
        'print.max_multi' => ['tab' => 'drucker', 'label' => 'Kopien höchstens', 'min' => 1, 'max' => 10],
        self::PHOTO => ['tab' => 'aufnahme', 'label' => 'Fotoaufnahme erlauben'],
        self::COLLAGE => ['tab' => 'aufnahme', 'label' => 'Foto-Collage erlauben'],
        'picture.take_frame' => ['tab' => 'aufnahme', 'label' => 'Bild mit Rahmen aufnehmen'],
        'picture.cntdwn_time' => ['tab' => 'aufnahme', 'label' => 'Countdown Timer', 'min' => 1, 'max' => 10, 'unit' => 's'],
        self::HIDE_BUTTONS => ['tab' => 'aufnahme', 'label' => 'Auslöse-Taste(n) verstecken'],
        'screensaver.enabled' => ['tab' => 'aufnahme', 'label' => 'Bildschirmschoner aktiv'],
        'picture.time_to_live' => ['tab' => 'aufnahme', 'label' => 'Ergebnisseite schließen nach', 'min' => 0, 'max' => 90, 'unit' => 's'],
        'qr.enabled' => ['tab' => 'teilen', 'label' => 'QR-Codes aktivieren'],
        self::MAIL => ['tab' => 'teilen', 'label' => 'E-Mail aktivieren'],
        'mail.attach_original' => ['tab' => 'teilen', 'label' => 'Original-Foto zusätzlich anhängen'],
        'ftp.enabled' => ['tab' => 'teilen', 'label' => 'FTP Upload einschalten'],
        'webdav.enabled' => ['tab' => 'teilen', 'label' => 'WebDAV Upload einschalten'],
        'synctodrive.enabled' => ['tab' => 'teilen', 'label' => 'USB-Sync aktivieren'],
        self::ALARM_SOUND => ['tab' => 'system', 'label' => 'Alarmton am Laptop'],
        self::PUSH => ['tab' => 'system', 'label' => 'Push-Nachrichten'],
    ];

    /** The value as the setting takes it, or null when it does not take it. */
    public static function valid(string $key, mixed $value): bool|int|null
    {
        $def = self::ALL[$key] ?? null;
        if ($def === null) {
            return null;
        }
        if (isset($def['min'], $def['max'])) {
            return is_int($value) && $value >= $def['min'] && $value <= $def['max'] ? $value : null;
        }
        return is_bool($value) ? $value : null;
    }

    /**
     * The value in effect in $config (defaults merged); null for the booth's own switches.
     *
     * @param array<string, mixed> $config
     */
    public static function fromConfig(string $key, array $config): bool|int|null
    {
        if (in_array($key, self::OWN, true)) {
            return null;
        }
        [$section, $name] = explode('.', $key, 2);
        $s = $config[$section] ?? [];
        $value = is_array($s) ? ($s[$name] ?? null) : null;
        return isset(self::ALL[$key]['min']) ? (int) $value : (bool) $value;
    }

    /**
     * Writes $value into $config, a configuration array as in config/my.config.inc.php.
     *
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    public static function intoConfig(string $key, bool|int $value, array $config): array
    {
        [$section, $name] = explode('.', $key, 2);
        $s = $config[$section] ?? [];
        $config[$section] = [$name => $value] + (is_array($s) ? $s : []);
        return $config;
    }

    /**
     * FR-12c.15: what $changes leave guests without, given the values before them ($now);
     * null when guests can still start a photo or could not before either.
     *
     * @param array<string, bool|int|null> $now
     * @param array<string, bool|int> $changes
     */
    public static function noPhotoReason(array $now, array $changes): ?string
    {
        $after = array_merge($now, $changes);
        $none = static fn (array $v): bool => !($v[self::PHOTO] ?? true) && !($v[self::COLLAGE] ?? true);
        if ($none($after) && !$none($now)) {
            return 'no-photo';
        }
        if (($after[self::HIDE_BUTTONS] ?? false) && !($now[self::HIDE_BUTTONS] ?? false)) {
            return 'no-buttons';
        }
        return null;
    }
}

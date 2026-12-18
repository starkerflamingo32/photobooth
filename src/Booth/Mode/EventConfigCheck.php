<?php

declare(strict_types=1);

namespace Photobooth\Booth\Mode;

/**
 * The Photobooth settings an event needs, checked on the effective configuration (defaults merged).
 * Run by bin/booth-config-check, which photobooth-setup's `install-booth.sh --check` calls; the event-mode
 * self-check runs that check (FR-16b.14).
 */
final class EventConfigCheck
{
    /**
     * @param array<string, mixed> $config
     * @return list<array{ok: bool, text: string}>
     */
    public static function run(array $config): array
    {
        $get = static function (string $section, string $key) use ($config): mixed {
            $s = $config[$section] ?? [];
            $v = is_array($s) ? ($s[$key] ?? null) : null;
            // Upstream keeps some choices as enums (ftp.type: RemoteStorageTypeEnum).
            return $v instanceof \BackedEnum ? $v->value : $v;
        };
        $lines = [];
        $add = static function (bool $ok, string $good, string $bad) use (&$lines): void {
            $lines[] = ['ok' => $ok, 'text' => $ok ? $good : $bad];
        };

        // FR-8h.10
        $add(
            $get('picture', 'naming') === 'random',
            'photo names random',
            'photo names: set Pictures > File naming to "Zufällig" (date names can be guessed, FSD FR-8h.10)',
        );
        // FR-8h.11
        foreach (['keying' => 'chroma keying', 'video' => 'video', 'filters' => 'filters'] as $section => $what) {
            $add(
                !$get($section, 'enabled'),
                $what . ' off',
                $what . ': turn it off in the admin panel (not used at the booth, FSD FR-8h.11)',
            );
        }
        // NFR-15.13
        if ($get('ftp', 'enabled')) {
            $add(
                $get('ftp', 'type') === 'sftp',
                'FTP upload over SFTP',
                'FTP upload: set its type to SFTP (plain FTP sends the password readable, FSD NFR-15.13)',
            );
        }
        // NFR-15.14, NFR-15.16
        if ($get('webdav', 'enabled')) {
            $url = trim((string) $get('webdav', 'url'));
            $add(
                str_starts_with(strtolower($url), 'https://'),
                'WebDAV upload over https://',
                'WebDAV upload: the address must start with https:// (FSD NFR-15.14)',
            );
        }
        return $lines;
    }
}

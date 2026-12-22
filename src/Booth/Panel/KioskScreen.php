<?php

declare(strict_types=1);

namespace Photobooth\Booth\Panel;

/**
 * What the booth shows now (FSD FR-12c.4, FR-12c.5): the kiosk page (assets/js/booth-kiosk.js)
 * reports its screen on every change and every few seconds.
 */
final class KioskScreen
{
    /** T_kiosk_gone (Appendix A). */
    public const T_KIOSK_GONE = 15.0;

    public const LABELS = [
        'start' => 'Startseite',
        'screensaver' => 'Bildschirmschoner',
        'countdown' => 'Countdown läuft',
        'capture' => 'Foto wird aufgenommen',
        'collage' => 'Collage: nächstes Foto',
        'processing' => 'Foto wird verarbeitet',
        'result' => 'Ergebnisseite',
        'qr' => 'QR-Code',
        'mail' => 'E-Mail-Eingabe',
        'gallery' => 'Galerie',
        'print' => 'Druckanzeige',
        'pause' => 'Pause – „Gleich geht\'s weiter“',
        'error' => 'Fehlermeldung',
        'other' => 'Andere Seite',
    ];

    public function __construct(private readonly PanelStore $store)
    {
    }

    /** False when $screen is not one of LABELS. */
    public function report(string $screen, float $now): bool
    {
        if (!isset(self::LABELS[$screen])) {
            return false;
        }
        $last = $this->store->read('kiosk');
        $since = ($last['screen'] ?? '') === $screen ? (float) ($last['since'] ?? $now) : $now;
        $this->store->write('kiosk', ['screen' => $screen, 'since' => $since, 't' => $now]);
        return true;
    }

    /** @return array{gone: bool, screen: ?string, text: string, since: ?float} */
    public function current(float $now): array
    {
        $last = $this->store->read('kiosk');
        $t = (float) ($last['t'] ?? 0);
        $screen = (string) ($last['screen'] ?? '');
        if ($now - $t > self::T_KIOSK_GONE || !isset(self::LABELS[$screen])) {
            return ['gone' => true, 'screen' => null, 'text' => 'Booth-Bildschirm antwortet nicht', 'since' => $t > 0 ? $t : null];
        }
        return ['gone' => false, 'screen' => $screen, 'text' => self::LABELS[$screen], 'since' => (float) ($last['since'] ?? $t)];
    }

    /**
     * Whether a request comes from the kiosk: the browser on the booth itself. BOOTH_KIOSK_ADDR=*
     * takes every browser (test stack, where the browser runs in its own container).
     *
     * @param array<string, mixed> $server
     */
    public static function isKiosk(array $server): bool
    {
        if (getenv('BOOTH_KIOSK_ADDR') === '*') {
            return true;
        }
        $ip = (string) ($server['REMOTE_ADDR'] ?? '');
        return $ip === '::1' || str_starts_with($ip, '127.') || ($ip !== '' && $ip === ($server['SERVER_ADDR'] ?? null));
    }
}

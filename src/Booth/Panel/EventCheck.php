<?php

declare(strict_types=1);

namespace Photobooth\Booth\Panel;

use Photobooth\Booth\Mail\GuestMailAccounts;
use Photobooth\Booth\Print\Web\PrintEntry;
use Photobooth\Enum\FolderEnum;
use Photobooth\Service\RemoteStorageService;
use PHPMailer\PHPMailer\PHPMailer;

/**
 * „Event-Check“ (FSD FR-12c.20): everything the booth needs, each with ok and its reason. Test photo and
 * test print only when asked for; the test photo never reaches the gallery and is deleted at once.
 *
 * @phpstan-import-type Laptop from PanelAnswer
 */
final class EventCheck
{
    private const MAIL_TIMEOUT = 8;
    private const PHOTO_TIMEOUT = 25;
    /** Kiosk screens on which the camera is free. */
    private const CAMERA_FREE = ['start', 'screensaver', 'result', 'pause', 'gallery', 'qr'];

    /** @param array<string, mixed> $config the effective configuration (defaults merged) */
    public function __construct(private readonly array $config)
    {
    }

    /**
     * @param Laptop $laptop
     * @param array<string, mixed>|null $state booth-printd's state
     * @param list<string> $supplies counter warnings
     * @return list<array{id: string, label: string, ok: bool, text: string}>
     */
    public function run(array $laptop, ?array $state, array $supplies): array
    {
        $line = static fn (string $id, string $label, bool $ok, string $text): array => ['id' => $id, 'label' => $label, 'ok' => $ok, 'text' => $text];
        $device = static fn (?bool $on): string => match ($on) {
            true => 'verbunden',
            false => 'nicht verbunden',
            null => 'nicht lesbar',
        };
        $s = is_array($state['supplies'] ?? null) ? $state['supplies'] : [];
        $known = is_int($s['paper'] ?? null) && is_int($s['prints'] ?? null);
        $out = [
            $line('camera', 'Kamera', $laptop['camera'] === true, $device($laptop['camera'])),
            $line('printer', 'Drucker', $laptop['printer'] === true, $laptop['printer'] === false ? 'aus oder nicht verbunden' : $device($laptop['printer'])),
            $line(
                'supplies',
                'Papier und Farbe',
                $known && $supplies === [],
                $known ? ($supplies === [] ? $s['paper'] . ' Blatt, ' . $s['prints'] . ' Drucke' : implode('; ', $supplies)) : 'Zähler nicht gesetzt',
            ),
            $line('internet', 'Internet', $laptop['internet'] === true, match ($laptop['internet']) {
                true => 'erreichbar',
                false => 'nicht erreichbar',
                null => 'noch nicht geprüft',
            }),
        ];
        if ($this->config['mail']['enabled'] ?? false) {
            $why = $this->mail();
            $out[] = $line('mail', 'E-Mail-Konto', $why === null, $why ?? 'Anmeldung in Ordnung');
        }
        foreach ([RemoteStorageService::SECTION_FTP => 'FTP Upload', RemoteStorageService::SECTION_WEBDAV => 'WebDAV Upload'] as $section => $label) {
            if ($this->config[$section]['enabled'] ?? false) {
                $why = $this->upload($section);
                $out[] = $line($section, $label, $why === null, $why ?? 'Server erreichbar');
            }
        }
        if ($this->config['synctodrive']['enabled'] ?? false) {
            $out[] = $this->usbSync($line);
        }
        $disk = $laptop['disk'];
        $out[] = $line('disk', 'Speicherplatz', $disk !== null && $disk >= PanelStatus::DISK_LOW_GB, $disk === null ? 'nicht lesbar' : number_format((float) $disk, 1, ',', '.') . ' GB frei');
        $charge = $laptop['charge'] === null ? '' : ', Akku ' . $laptop['charge'] . ' %';
        $out[] = $line('power', 'Strom', $laptop['mains'] === true, match ($laptop['mains']) {
            true => 'Netz' . $charge,
            false => 'Akkubetrieb' . $charge,
            null => 'nicht lesbar',
        });
        return $out;
    }

    /** Logs in to the guest mail account; null when it works. Nothing is sent. */
    private function mail(): ?string
    {
        $why = 'nicht eingerichtet';
        foreach (GuestMailAccounts::list($this->config['mail']) as $name => $account) {
            if ($account['host'] === '') {
                continue;
            }
            $mail = new PHPMailer(true);
            $mail->Host = $account['host'];
            $mail->Port = $account['port'];
            $mail->SMTPSecure = $account['secure'];
            $mail->SMTPAuth = $account['auth'];
            $mail->Username = $account['username'];
            $mail->Password = $account['password'];
            $mail->Timeout = self::MAIL_TIMEOUT;
            try {
                if ($mail->smtpConnect()) {
                    $mail->smtpClose();
                    return $name === 'main' ? null : 'Hauptkonto: ' . $why . ' – Ersatzkonto geht';
                }
                $why = 'Anmeldung fehlgeschlagen';
            } catch (\Throwable) {
                $why = 'Anmeldung fehlgeschlagen';
            }
        }
        return $why;
    }

    /** Reads the upload folder's list; null when it works. */
    private function upload(string $section): ?string
    {
        try {
            if ((new RemoteStorageService($section))->testConnection()) {
                return null;
            }
        } catch (\Throwable) {
            // Answered below.
        }
        return 'Server oder Anmeldung fehlgeschlagen';
    }

    /**
     * @param \Closure(string, string, bool, string): array{id: string, label: string, ok: bool, text: string} $line
     * @return array{id: string, label: string, ok: bool, text: string}
     */
    private function usbSync(\Closure $line): array
    {
        $target = trim((string) ($this->config['synctodrive']['target'] ?? ''));
        $found = $target !== '' && (file_exists('/dev/disk/by-label/' . $target) || (str_starts_with($target, '/') && file_exists($target)));
        return $line('synctodrive', 'USB-Sync', $found, $found ? 'USB-Stick da' : 'USB-Stick nicht gefunden');
    }

    /**
     * One photo with the booth's own command, deleted at once.
     *
     * @param array{gone: bool, screen: ?string} $kiosk
     * @return array{id: string, label: string, ok: bool, text: string}
     */
    public function photo(array $kiosk): array
    {
        $answer = static fn (bool $ok, string $text): array => ['id' => 'photo', 'label' => 'Testfoto', 'ok' => $ok, 'text' => $text];
        if (!$kiosk['gone'] && !in_array($kiosk['screen'], self::CAMERA_FREE, true)) {
            return $answer(false, 'Gerade wird ein Foto gemacht – bitte noch einmal');
        }
        $cmd = (string) ($this->config['commands']['take_picture'] ?? '');
        if ($cmd === '' || ($this->config['dev']['demo_images'] ?? false)) {
            return $answer(false, 'Keine Kamera eingerichtet');
        }
        $dir = sys_get_temp_dir() . '/booth-check-' . bin2hex(random_bytes(6));
        if (!mkdir($dir, 0700)) {
            return $answer(false, 'Kein Platz für das Testfoto');
        }
        $file = $dir . '/test.jpg';
        try {
            // gphoto2 writes next to the file: run it there, as upstream's capture does.
            exec('cd ' . escapeshellarg($dir) . ' && timeout ' . self::PHOTO_TIMEOUT . ' ' . sprintf($cmd, $file) . ' 2>&1', $out, $code);
            $size = is_file($file) ? @getimagesize($file) : false;
            return is_array($size) ? $answer(true, 'Foto aufgenommen (' . $size[0] . ' × ' . $size[1] . ') und gelöscht') : $answer(false, 'Kamera hat kein Foto geliefert');
        } finally {
            foreach (glob($dir . '/*') ?: [] as $f) {
                unlink($f);
            }
            rmdir($dir);
        }
    }

    /**
     * Sends a test page to the printer; how it ends shows on the Drucker tab.
     *
     * @return array{id: string, label: string, ok: bool, text: string}
     */
    public function print(float $now): array
    {
        $answer = static fn (bool $ok, string $text): array => ['id' => 'print', 'label' => 'Testdruck', 'ok' => $ok, 'text' => $text];
        $entry = PrintEntry::create();
        $gate = $entry->gate();
        if ($gate !== null) {
            return $answer(false, (string) $gate['error']);
        }
        $im = imagecreatetruecolor(1800, 1200);
        imagefill($im, 0, 0, (int) imagecolorallocate($im, 255, 255, 255));
        foreach ([[200, 30, 40], [30, 140, 60], [30, 70, 190], [20, 20, 20]] as $i => [$r, $g, $b]) {
            imagefilledrectangle($im, 200 + $i * 350, 500, 500 + $i * 350, 900, (int) imagecolorallocate($im, $r, $g, $b));
        }
        $small = imagecreatetruecolor(340, 40);
        imagefill($small, 0, 0, (int) imagecolorallocate($small, 255, 255, 255));
        imagestring($small, 5, 4, 12, 'Testdruck ' . date('d.m.Y H:i', (int) $now), (int) imagecolorallocate($small, 0, 0, 0));
        imagecopyresampled($im, $small, 200, 200, 0, 0, 1360, 160, 340, 40);
        $file = FolderEnum::PRINT->absolute() . '/testdruck-' . bin2hex(random_bytes(6)) . '.jpg';
        if (!imagejpeg($im, $file, 95)) {
            return $answer(false, 'Testbild nicht gespeichert');
        }
        $r = $entry->print($file, 'Testdruck', 1);
        return ($r['status'] ?? '') === 'ok' ? $answer(true, 'Läuft – Ergebnis im Tab Drucker') : $answer(false, (string) ($r['error'] ?? 'Druck nicht angenommen'));
    }
}

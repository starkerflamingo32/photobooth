<?php

declare(strict_types=1);

namespace Photobooth\Booth\Print\Notify;

use PHPMailer\PHPMailer\PHPMailer;

/**
 * FR-8c.18: the admin panel's mail section can send a mail alert when its SMTP
 * host and sender address are set, valid and not upstream's example values.
 * Pure.
 */
final class MailSettings
{
    public const EXAMPLE_HOST = 'smtp.example.com';
    public const EXAMPLE_ADDRESS = 'photobooth@example.com';

    /** No account can send (settings unreadable). */
    public const NONE = ['configured' => false, 'guest' => false, 'admin' => false, 'admin_on' => false, 'admin_incomplete' => false, 'guest_from' => null, 'admin_from' => null, 'to' => null];

    /**
     * @param array<string, mixed> $mail the `mail` section of the configuration
     * @return array{configured: bool, to: ?string}
     */
    public static function check(array $mail): array
    {
        $host = trim((string) ($mail['host'] ?? ''));
        $from = trim((string) ($mail['fromAddress'] ?? ''));
        $hostOk = $host !== '' && $host !== self::EXAMPLE_HOST && preg_match('/^[A-Za-z0-9.:\[\]-]+$/', $host) === 1;
        $fromOk = $from !== '' && $from !== self::EXAMPLE_ADDRESS && PHPMailer::validateAddress($from);
        return ['configured' => $hostOk && $fromOk, 'to' => $fromOk ? $from : null];
    }

    /**
     * FR-8c.28–8c.32, FR-8c.35: which accounts can send an admin mail and to
     * whom. `guest`: upstream's SMTP settings (FR-8c.18); `admin`: the switch
     * on and the admin account complete; `admin_incomplete`: the switch on
     * but the account not complete (sent through the guest account,
     * FR-8c.32); `to`: the admin panel's recipient, null while empty or not
     * valid (then each attempt goes to its account's sender address).
     *
     * @param array<string, mixed> $mail the `mail` section of the configuration
     * @return array{configured: bool, guest: bool, admin: bool, admin_on: bool, admin_incomplete: bool, guest_from: ?string, admin_from: ?string, to: ?string}
     */
    public static function accounts(array $mail): array
    {
        $guest = self::check($mail);
        $on = (bool) ($mail['admin_account'] ?? false);
        $admin = self::check(['host' => $mail['admin_host'] ?? '', 'fromAddress' => $mail['admin_fromAddress'] ?? '']);
        $adminOk = $on && $admin['configured'];
        $to = trim((string) ($mail['admin_to'] ?? ''));
        return [
            'configured' => $guest['configured'] || $adminOk,
            'guest' => $guest['configured'],
            'admin' => $adminOk,
            'admin_on' => $on,
            'admin_incomplete' => $on && !$admin['configured'],
            'guest_from' => $guest['to'],
            'admin_from' => $adminOk ? $admin['to'] : null,
            'to' => self::validRecipient($to) ? $to : null,
        ];
    }

    /**
     * FR-8c.29, FR-8c.31: the account of attempt $n (0 = the first) of an
     * admin mail: the admin account first, then the guest account, then
     * alternating; only the one that can send while the other cannot.
     *
     * @param array{guest: bool, admin: bool} $accounts
     */
    public static function accountFor(array $accounts, int $n): ?string
    {
        if ($accounts['admin'] && $accounts['guest']) {
            return $n % 2 === 0 ? 'admin' : 'guest';
        }
        return $accounts['admin'] ? 'admin' : ($accounts['guest'] ? 'guest' : null);
    }

    /**
     * FR-8c.35: a recipient of the admin mails (admin panel):
     * a valid address, not upstream's example, at most 254 characters.
     */
    public static function validRecipient(string $to): bool
    {
        return $to !== '' && strlen($to) <= 254 && $to !== self::EXAMPLE_ADDRESS && PHPMailer::validateAddress($to);
    }
}

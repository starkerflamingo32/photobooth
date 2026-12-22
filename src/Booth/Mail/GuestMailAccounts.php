<?php

declare(strict_types=1);

namespace Photobooth\Booth\Mail;

use Photobooth\Booth\Print\Notify\MailSettings;

/**
 * The SMTP accounts of the guest photo mail (FSD §8e, FR-8e.10, FR-8e.11): upstream's
 * settings (`main`), then the backup account while its switch is on and it is complete.
 * Pure.
 *
 * @phpstan-type Account array{host: string, port: int, secure: string, auth: bool, username: string, password: string, from: string}
 */
final class GuestMailAccounts
{
    /**
     * @param array<string, mixed> $mail the `mail` section of the configuration
     * @return array<string, Account> in the order they are tried
     */
    public static function list(array $mail): array
    {
        $accounts = ['main' => self::account($mail, '')];
        if ((bool) ($mail['backup_account'] ?? false) && self::backupComplete($mail)) {
            $accounts['backup'] = self::account($mail, 'backup_');
        }
        return $accounts;
    }

    /**
     * The backup account's switch is on, but it cannot send (FR-8e.11).
     *
     * @param array<string, mixed> $mail
     */
    public static function backupIncomplete(array $mail): bool
    {
        return (bool) ($mail['backup_account'] ?? false) && !self::backupComplete($mail);
    }

    /** @param array<string, mixed> $mail */
    private static function backupComplete(array $mail): bool
    {
        return MailSettings::check(['host' => $mail['backup_host'] ?? '', 'fromAddress' => $mail['backup_fromAddress'] ?? ''])['configured'];
    }

    /**
     * @param array<string, mixed> $mail
     * @return Account
     */
    private static function account(array $mail, string $p): array
    {
        // PHPMailer compares strings: the enum itself would switch SSL off without a word.
        $secure = $mail[$p . 'secure'] ?? 'tls';
        $username = (string) ($mail[$p . 'username'] ?? '');
        return [
            'host' => trim((string) ($mail[$p . 'host'] ?? '')),
            'port' => (int) ($mail[$p . 'port'] ?? 587),
            'secure' => $secure instanceof \BackedEnum ? (string) $secure->value : (string) $secure,
            // Upstream's account always logs in; the backup account may be one without a login.
            'auth' => $p === '' || $username !== '',
            'username' => $username,
            'password' => (string) ($mail[$p . 'password'] ?? ''),
            'from' => trim((string) ($mail[$p . 'fromAddress'] ?? '')),
        ];
    }
}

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
     * FR-8c.22: a recipient the operator may enter on the printer status page:
     * a valid address, not upstream's example, at most 254 characters.
     */
    public static function validRecipient(string $to): bool
    {
        return $to !== '' && strlen($to) <= 254 && $to !== self::EXAMPLE_ADDRESS && PHPMailer::validateAddress($to);
    }
}

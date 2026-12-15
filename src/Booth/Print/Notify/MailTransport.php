<?php

declare(strict_types=1);

namespace Photobooth\Booth\Print\Notify;

/**
 * How booth-printd sends a mail alert (FSD §8c) without blocking its loop
 * (FR-8c.9): start an attempt, poll it, stop it after {{T_mail_send}}.
 */
interface MailTransport
{
    /**
     * Which accounts can send an admin mail and to whom (FR-8c.18, FR-8c.28–8c.32,
     * FR-8c.35; MailSettings::accounts()).
     *
     * @return array{configured: bool, guest: bool, admin: bool, admin_on: bool, admin_incomplete: bool, guest_from: ?string, admin_from: ?string, to: ?string}
     */
    public function settings(): array;

    /**
     * @param array{subject: string, body: string, to: string, account: string} $mail
     *        `to`: the recipient (FR-8c.35); `account`: "admin" or "guest" (FR-8c.29, FR-8c.31)
     */
    public function start(array $mail): void;

    /**
     * Null while the attempt runs; its result once it has ended.
     *
     * @return array{ok: bool, error: string}|null
     */
    public function poll(): ?array;

    /** Stop a running attempt. */
    public function stop(): void;
}

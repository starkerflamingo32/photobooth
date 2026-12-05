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
     * Whether the admin panel's mail settings can send (FR-8c.18), and its sender address (FR-8c.8).
     *
     * @return array{configured: bool, to: ?string}
     */
    public function settings(): array;

    /** @param array{subject: string, body: string, to: string} $mail `to`: the recipient (FR-8c.8, FR-8c.22) */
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

<?php

declare(strict_types=1);

namespace Photobooth\Booth\Mail;

/**
 * Sends the photo mails of one guest request (FSD §8e, FR-8e.11–8e.14): through the main
 * account, and at once through the backup account when that failed for a cause another account
 * can help with. Then the main account pauses, and mails go straight to the backup account.
 *
 * @phpstan-import-type Account from GuestMailAccounts
 * @phpstan-type Result array{sent: bool, kind: string, error: string}
 */
final class GuestMailFailover
{
    /** T_mail_connect: each wait for an account's connection and login while two accounts are tried. */
    public const CONNECT_S = 8;
    /** T_mail_failover: the backup account is not started later than this after the guest's send. */
    public const FAILOVER_S = 15;

    /** @var array<string, array{kind: string, error: string}> by account, of the last send() */
    private array $failures = [];

    /**
     * @param array<string, Account> $accounts GuestMailAccounts::list()
     * @param \Closure(string, Account, bool): Result $attempt one attempt: recipient, account, short waits
     * @param float $start when the guest's request came in
     * @param \Closure(): float $clock
     */
    public function __construct(
        private readonly array $accounts,
        private readonly \Closure $attempt,
        private readonly GuestAccountPause $pause,
        private readonly float $start,
        private readonly \Closure $clock,
    ) {
    }

    /** The account that sent the mail, or null when none did (reasons: failures()). */
    public function send(string $recipient): ?string
    {
        $this->failures = [];
        $order = $this->accounts;
        if (isset($order['backup']) && $this->pause->active(($this->clock)())) {
            unset($order['main']);
        }
        $mainFailedAt = null;
        foreach ($order as $name => $account) {
            if ($mainFailedAt !== null && $mainFailedAt - $this->start > self::FAILOVER_S) {
                break;
            }
            $result = ($this->attempt)($recipient, $account, count($order) > 1);
            if ($result['sent']) {
                if ($mainFailedAt !== null) {
                    // Only now: without internet both fail, and the main account is not to blame.
                    $this->pause->start($mainFailedAt);
                }
                return $name;
            }
            $this->failures[$name] = ['kind' => $result['kind'], 'error' => $result['error']];
            if (in_array($result['kind'], [SmtpFailure::RECIPIENT, SmtpFailure::MAYBE_SENT], true)) {
                break;
            }
            $mainFailedAt = ($this->clock)();
        }
        return null;
    }

    /** @return array<string, array{kind: string, error: string}> by account, of the last send() */
    public function failures(): array
    {
        return $this->failures;
    }
}

<?php

declare(strict_types=1);

namespace Photobooth\Booth\Mail;

/**
 * Sends the photo mails of one guest request through the guest accounts in order
 * (FSD §8e, FR-8e.11–8e.13): the next account is tried at once after a failure, unless the
 * failed one may have taken the mail or too much of the guest's waiting time is used up.
 * One object per request: every request starts with the main account again (FR-8e.14).
 *
 * @phpstan-import-type Account from GuestMailAccounts
 * @phpstan-type Result array{sent: bool, maybe_sent: bool, error: string}
 */
final class GuestMailFailover
{
    /** T_mail_connect: each wait for an account's connection and login while another account is left. */
    public const CONNECT_S = 8;
    /** T_mail_failover: no further account is started later than this after the guest's send. */
    public const FAILOVER_S = 15;

    /** @var array<string, string> account => reason, of the last send() */
    private array $failures = [];

    /**
     * @param array<string, Account> $accounts GuestMailAccounts::list()
     * @param \Closure(string, Account, bool): Result $attempt one attempt: recipient, account, another account left
     * @param float $start when the guest's request came in
     * @param \Closure(): float $clock
     */
    public function __construct(
        private array $accounts,
        private readonly \Closure $attempt,
        private readonly float $start,
        private readonly \Closure $clock,
    ) {
    }

    /** The account that sent the mail, or null when none did (reasons: failures()). */
    public function send(string $recipient): ?string
    {
        $this->failures = [];
        $left = count($this->accounts);
        foreach ($this->accounts as $name => $account) {
            if ($this->failures !== [] && ($this->clock)() - $this->start > self::FAILOVER_S) {
                break;
            }
            $left--;
            $result = ($this->attempt)($recipient, $account, $left > 0);
            if ($result['sent']) {
                // The request's other recipients start with the account that works.
                $this->accounts = [$name => $account] + $this->accounts;
                return $name;
            }
            $this->failures[$name] = $result['error'];
            if ($result['maybe_sent']) {
                break;
            }
        }
        return null;
    }

    /** @return array<string, string> account => reason, of the last send() */
    public function failures(): array
    {
        return $this->failures;
    }
}

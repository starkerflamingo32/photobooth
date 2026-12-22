<?php

declare(strict_types=1);

namespace Photobooth\Booth\Mail;

/**
 * Why an account did not send a mail (FSD §8e, FR-8e.11, FR-8e.12, FR-8e.15). Decided by the
 * server's words first: providers use one code for several causes (IONOS answers "mailbox
 * unavailable" to an unknown address and to a used-up send limit). Pure.
 */
final class SmtpFailure
{
    /** The provider's send limit. */
    public const LIMIT = 'limit';
    /** The recipient's address is unknown, invalid or its mailbox full: no account can deliver. */
    public const RECIPIENT = 'recipient';
    /** The server has the whole mail but did not answer. */
    public const MAYBE_SENT = 'maybe-sent';
    /** No connection or no answer. */
    public const UNREACHABLE = 'unreachable';
    /** Refused for any other cause, e.g. the account's login or sender address. */
    public const REFUSED = 'refused';

    private const LIMIT_WORDS = '/\b(send|sending|mail|e-?mail|message|rate|hourly|daily|sender|submission)s?[ -]+(send[ -]+)?(limit|quota)|\blimits? (reached|exceeded)|too many (e-?mails|mails|messages|recipients)|too much mail|throttl/i';
    private const RECIPIENT_WORDS = '/mailbox (is )?(unavailable|not found|full|disabled)|(user|recipient|mailbox|address|account)( address)? (is )?(unknown|not found|does(n.t| not) exist)|(unknown|no such|invalid|bad) (user|recipient|mailbox|address|destination)|null MX|over ?quota|quota exceeded|exceeded storage|(domain|host) not found/i';
    private const SENDER_WORDS = '/relay|authenti|policy|spam|sender|block|denied|reject due/i';

    /** @param array{error: string, detail: string, code: int, code_ex: string} $failure RecordingSmtp::failure() */
    public static function kind(array $failure): string
    {
        $command = $failure['error'];
        $detail = $failure['detail'];
        $code = $failure['code'];
        // "Failed to connect" carries the system's error number, not an SMTP code.
        if ($code === 0 || str_starts_with($command, 'Failed to connect')) {
            return str_contains($command, 'DATA END') ? self::MAYBE_SENT : self::UNREACHABLE;
        }
        if (preg_match(self::LIMIT_WORDS, $detail) === 1) {
            return self::LIMIT;
        }
        $atRecipient = str_starts_with($command, 'RCPT');
        if ($atRecipient || str_contains($command, 'DATA')) {
            // 5.1.x / 4.1.x: address; 5.2.1, 5.2.2: mailbox off or full (5.1.7, 5.1.8: the sender's address).
            if (preg_match('/^[45]\.(1\.(?![78]$)|2\.[12]$)/', $failure['code_ex']) === 1 || preg_match(self::RECIPIENT_WORDS, $detail) === 1) {
                return self::RECIPIENT;
            }
        }
        if ($atRecipient && in_array($code, [501, 550, 551, 553, 556], true) && preg_match(self::SENDER_WORDS, $detail) !== 1) {
            return self::RECIPIENT;
        }
        return self::REFUSED;
    }
}

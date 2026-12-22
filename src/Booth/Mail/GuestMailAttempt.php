<?php

declare(strict_types=1);

namespace Photobooth\Booth\Mail;

use PHPMailer\PHPMailer\PHPMailer;

/**
 * One attempt to send a finished photo mail through one account (FSD §8e, FR-8e.6,
 * FR-8e.11–8e.13, NFR-8e.16).
 *
 * @phpstan-import-type Account from GuestMailAccounts
 * @phpstan-import-type Result from GuestMailFailover
 */
final class GuestMailAttempt
{
    /** T_mail_send (FR-8e.6): each wait for the mail server. */
    public const REPLY_S = 20;

    /**
     * @param PHPMailer $mail recipient, subject, body and attachments set
     * @param Account $account
     * @param bool $quick another account is left: do not wait long for this one's connection and login
     * @return Result
     */
    public static function send(PHPMailer $mail, array $account, string $fromName, bool $quick): array
    {
        // Timeout bounds the connect only; a reply is waited for up to SMTP::Timelimit (default 300 s,
        // found by T-8e-j with a mail server that never answers). PHPMailer doubles it for the end of DATA.
        $wait = $quick ? GuestMailFailover::CONNECT_S : self::REPLY_S;
        $smtp = $mail->getSMTPInstance();
        $mail->Timeout = $wait;
        $smtp->Timelimit = $wait;
        $mail->isSMTP();
        $mail->SMTPDebug = 0;
        $mail->Host = $account['host'];
        $mail->Port = $account['port'];
        $mail->SMTPSecure = $account['secure'];
        $mail->SMTPAuth = $account['auth'];
        $mail->Username = $account['username'];
        $mail->Password = $account['password'];

        try {
            $mail->setFrom($account['from'], $fromName);
            if (!$mail->smtpConnect()) {
                $e = $smtp->getError();
                $why = trim(implode(' ', array_filter([$e['error'], $e['detail'], (string) $e['smtp_code']])));
                return self::failed('connection or login: ' . ($why !== '' ? $why : trim($smtp->getLastReply())), $account);
            }
            $smtp->Timelimit = self::REPLY_S;
            if ($mail->send()) {
                return ['sent' => true, 'maybe_sent' => false, 'error' => ''];
            }
            return self::failed($mail->ErrorInfo, $account, self::maybeSent($smtp->getError()));
        } catch (\Throwable $e) {
            return self::failed($e->getMessage(), $account, self::maybeSent($smtp->getError()));
        }
    }

    /**
     * FR-8e.12: the whole mail went out, but the server's answer to it never came: it may
     * have been taken. With an answer (any code) it was refused.
     *
     * @param array<string, mixed> $error SMTP::getError()
     */
    public static function maybeSent(array $error): bool
    {
        return str_contains((string) ($error['error'] ?? ''), 'DATA END') && (int) ($error['smtp_code'] ?? 0) === 0;
    }

    /**
     * @param Account $account
     * @return Result
     */
    private static function failed(string $why, array $account, bool $maybeSent = false): array
    {
        // One readable UTF-8 line (json_encode fails on anything else), never a password (NFR-8e.16).
        $why = trim((string) preg_replace('/[\s\x00-\x1F\x7F]+/u', ' ', mb_scrub($why, 'UTF-8')));
        if ($account['password'] !== '') {
            $why = str_replace($account['password'], '***', $why);
        }
        return ['sent' => false, 'maybe_sent' => $maybeSent, 'error' => $why !== '' ? mb_substr($why, 0, 400) : 'no answer'];
    }
}

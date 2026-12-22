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
     * @param bool $quick two accounts are tried: do not wait long for this one's connection and login
     * @return Result
     */
    public static function send(PHPMailer $mail, array $account, string $fromName, bool $quick): array
    {
        // Timeout bounds the connect only; a reply is waited for up to SMTP::Timelimit (default 300 s,
        // found by T-8e-j with a mail server that never answers). PHPMailer doubles it for the end of DATA.
        $wait = $quick ? GuestMailFailover::CONNECT_S : self::REPLY_S;
        $smtp = new RecordingSmtp();
        $mail->setSMTPInstance($smtp);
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
                $f = $smtp->failure();
                if ($f['error'] === '') {
                    // A server that greets with a refusal: PHPMailer keeps only its reply.
                    $reply = trim($smtp->getLastReply());
                    $f = ['error' => 'connect', 'detail' => $reply, 'code' => (int) substr($reply, 0, 3), 'code_ex' => ''];
                }
                return self::failed('connection or login: ' . implode(' ', array_filter([$f['error'], $f['detail'], $f['code'] ?: null])), $account, SmtpFailure::kind($f));
            }
            $smtp->Timelimit = self::REPLY_S;
            if ($mail->send()) {
                return ['sent' => true, 'kind' => '', 'error' => ''];
            }
            return self::failed(self::text($mail, $smtp), $account, self::kind($smtp));
        } catch (\Throwable $e) {
            return self::failed($e->getMessage(), $account, self::kind($smtp));
        }
    }

    /** The cause; a mail that failed before the server was asked anything is "refused". */
    public static function kind(RecordingSmtp $smtp): string
    {
        $f = $smtp->failure();
        return $f['error'] === '' ? SmtpFailure::REFUSED : SmtpFailure::kind($f);
    }

    /** PHPMailer's message with the server's code, which it leaves out for a refused recipient. */
    private static function text(PHPMailer $mail, RecordingSmtp $smtp): string
    {
        $code = $smtp->failure()['code'];
        return $mail->ErrorInfo . ($code !== 0 && !str_contains($mail->ErrorInfo, (string) $code) ? ' (' . $code . ')' : '');
    }

    /**
     * @param Account $account
     * @return Result
     */
    private static function failed(string $why, array $account, string $kind): array
    {
        // One readable UTF-8 line (json_encode fails on anything else), never a password (NFR-8e.16).
        $why = trim((string) preg_replace('/[\s\x00-\x1F\x7F]+/u', ' ', mb_scrub($why, 'UTF-8')));
        if ($account['password'] !== '') {
            $why = str_replace($account['password'], '***', $why);
        }
        return ['sent' => false, 'kind' => $kind, 'error' => $why !== '' ? mb_substr($why, 0, 400) : 'no answer'];
    }
}

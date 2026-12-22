<?php

declare(strict_types=1);

namespace Photobooth\Booth\Mail;

use PHPMailer\PHPMailer\SMTP;

/**
 * PHPMailer's SMTP client that remembers the last failed command. PHPMailer itself forgets it
 * when it closes the connection, so the reason for a refused recipient is only in its text.
 */
final class RecordingSmtp extends SMTP
{
    /** @var array{error: string, detail: string, code: int, code_ex: string} */
    private array $failure = ['error' => '', 'detail' => '', 'code' => 0, 'code_ex' => ''];

    /** @return array{error: string, detail: string, code: int, code_ex: string} */
    public function failure(): array
    {
        return $this->failure;
    }

    /**
     * @param string $message
     * @param string $detail
     * @param string|int $smtp_code
     * @param string|null $smtp_code_ex
     */
    protected function setError($message, $detail = '', $smtp_code = '', $smtp_code_ex = ''): void
    {
        parent::setError($message, $detail, (string) $smtp_code, (string) $smtp_code_ex);
        if ($message !== '' && preg_match('/\b(QUIT|RSET)\b/', $message) !== 1) {
            $this->failure = ['error' => $message, 'detail' => $detail, 'code' => (int) $smtp_code, 'code_ex' => (string) $smtp_code_ex];
        }
    }
}

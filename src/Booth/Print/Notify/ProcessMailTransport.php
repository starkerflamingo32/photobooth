<?php

declare(strict_types=1);

namespace Photobooth\Booth\Print\Notify;

use Photobooth\Booth\Print\Service\Process;
use Photobooth\Service\ConfigurationService;

/**
 * Sends a mail alert with bin/booth-print-mail as a child process (PHPMailer,
 * the admin panel's SMTP settings), so booth-printd keeps polling while the
 * SMTP server is slow or unreachable (FR-8c.9). The settings are read again
 * whenever the configuration file changes.
 */
final class ProcessMailTransport implements MailTransport
{
    private ?Process $process = null;
    private ?string $configStamp = null;
    /** @var array{configured: bool, guest: bool, admin: bool, admin_on: bool, admin_incomplete: bool, guest_from: ?string, admin_from: ?string, backup: bool, backup_from: ?string, to: ?string} */
    private array $settings = MailSettings::NONE;

    /**
     * @param list<string> $command the sender and leading arguments; the message file is appended
     */
    public function __construct(
        private readonly array $command,
        private readonly string $messageFile,
        private readonly string $configFile,
    ) {
    }

    public static function forBooth(string $dir): self
    {
        $root = dirname(__DIR__, 4);
        return new self([PHP_BINARY, $root . '/bin/booth-print-mail'], $dir . '/mail-sending.json', $root . '/config/my.config.inc.php');
    }

    public function settings(): array
    {
        clearstatcache(true, $this->configFile);
        $stamp = is_file($this->configFile) ? filemtime($this->configFile) . '-' . filesize($this->configFile) : 'none';
        if ($stamp !== $this->configStamp) {
            $this->configStamp = $stamp;
            try {
                $config = (new ConfigurationService())->getConfiguration();
                $this->settings = MailSettings::accounts(is_array($config['mail'] ?? null) ? $config['mail'] : []);
            } catch (\Throwable $e) {
                $this->settings = MailSettings::NONE;
            }
        }
        return $this->settings;
    }

    public function start(array $mail): void
    {
        $this->stop();
        file_put_contents($this->messageFile, json_encode(['subject' => $mail['subject'], 'body' => $mail['body'], 'to' => $mail['to'], 'account' => $mail['account']], JSON_UNESCAPED_UNICODE));
        @chmod($this->messageFile, 0640);
        $this->process = new Process(array_merge($this->command, [$this->messageFile]));
    }

    public function poll(): ?array
    {
        if ($this->process === null) {
            return ['ok' => false, 'error' => 'not started'];
        }
        if (!$this->process->poll()) {
            return null;
        }
        $exit = (int) $this->process->exit();
        $err = trim($this->process->stderr());
        $kind = preg_match('/^failed \w+ ([\w-]+)$/m', $this->process->stdout(), $m) === 1 ? $m[1] : '';
        $this->process = null;
        @unlink($this->messageFile);
        if ($exit === 0) {
            return ['ok' => true, 'error' => ''];
        }
        $lines = preg_split('/\R/', $err) ?: [];
        $last = trim((string) end($lines));
        return ['ok' => false, 'error' => $last !== '' ? $last : 'exit ' . $exit, 'kind' => $kind];
    }

    public function stop(): void
    {
        $this->process?->kill();
        $this->process = null;
        @unlink($this->messageFile);
    }
}

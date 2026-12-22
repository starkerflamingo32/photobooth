<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Booth\Mail;

use Photobooth\Booth\Mail\GuestMailAccounts;
use Photobooth\Booth\Mail\GuestMailAttempt;
use Photobooth\Booth\Mail\GuestMailFailover;
use Photobooth\Configuration\PhotoboothConfiguration;
use Photobooth\Enum\MailSecurityTypeEnum;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Processor;

/** The guest backup mail account, FSD §8e FR-8e.10–8e.14. */
final class GuestMailAccountsTest extends TestCase
{
    private const BACKUP = ['backup_account' => true, 'backup_host' => 'two.test', 'backup_fromAddress' => 'b@two.test', 'backup_secure' => MailSecurityTypeEnum::SSL, 'backup_port' => 465];
    private const MAIN = ['host' => 'one.test', 'fromAddress' => 'a@one.test', 'username' => 'a', 'password' => 'pw', 'secure' => MailSecurityTypeEnum::TLS, 'port' => 587];

    /** The "fresh config" half of T-8e-q; the integration test checks the admin panel. */
    public function testFreshDefaults(): void
    {
        $mail = (new Processor())->processConfiguration(new PhotoboothConfiguration(), [[]])['mail'];
        $this->assertFalse($mail['backup_account']);
        $this->assertSame(587, $mail['backup_port']);
        $this->assertSame(MailSecurityTypeEnum::TLS, $mail['backup_secure']);
        foreach (['backup_host', 'backup_username', 'backup_password', 'backup_fromAddress'] as $key) {
            $this->assertSame('', $mail[$key], $key);
        }
    }

    public function testBackupOnlyWhileOnAndComplete(): void
    {
        $this->assertSame(['main', 'backup'], array_keys(GuestMailAccounts::list(self::BACKUP + self::MAIN)));
        foreach ([['backup_account' => false], ['backup_host' => ''], ['backup_host' => 'smtp.example.com'], ['backup_fromAddress' => ''], ['backup_fromAddress' => 'photobooth@example.com']] as $change) {
            $mail = $change + self::BACKUP + self::MAIN;
            $this->assertSame(['main'], array_keys(GuestMailAccounts::list($mail)));
            $this->assertSame($mail['backup_account'], GuestMailAccounts::backupIncomplete($mail));
        }
    }

    public function testAccountValuesForPhpMailer(): void
    {
        $a = GuestMailAccounts::list(self::BACKUP + self::MAIN);
        $this->assertSame(['host' => 'one.test', 'port' => 587, 'secure' => 'tls', 'auth' => true, 'username' => 'a', 'password' => 'pw', 'from' => 'a@one.test'], $a['main']);
        $this->assertSame(['host' => 'two.test', 'port' => 465, 'secure' => 'ssl', 'auth' => false, 'username' => '', 'password' => '', 'from' => 'b@two.test'], $a['backup'] ?? null);
    }

    /**
     * T-8e-w: the backup account is started up to T_mail_failover after the guest's send, not later.
     */
    public function testBackupNotStartedTooLate(): void
    {
        foreach ([[14.0, 'backup', ['one.test', 'two.test']], [16.0, null, ['one.test']]] as [$failsAt, $sentVia, $tried]) {
            $now = 100.0;
            $hosts = [];
            $failover = new GuestMailFailover(
                GuestMailAccounts::list(self::BACKUP + self::MAIN),
                function (string $to, array $account, bool $quick) use (&$now, &$hosts, $failsAt): array {
                    $hosts[] = $account['host'];
                    $this->assertSame($account['host'] === 'one.test', $quick, 'short waits only while another account is left');
                    $now = 100.0 + $failsAt;
                    return ['sent' => $account['host'] === 'two.test', 'maybe_sent' => false, 'error' => 'refused'];
                },
                100.0,
                function () use (&$now): float {
                    return $now;
                },
            );
            $this->assertSame($sentVia, $failover->send('g@x.test'));
            $this->assertSame($tried, $hosts);
            $this->assertSame(['main' => 'refused'], $failover->failures());
        }
    }

    public function testFurtherRecipientsStartWithTheAccountThatWorks(): void
    {
        $tried = [];
        $failover = new GuestMailFailover(
            GuestMailAccounts::list(self::BACKUP + self::MAIN),
            function (string $to, array $account, bool $quick) use (&$tried): array {
                $tried[] = $to . ' ' . $account['host'];
                return ['sent' => $account['host'] === 'two.test', 'maybe_sent' => false, 'error' => 'refused'];
            },
            0.0,
            fn (): float => 1.0,
        );
        $this->assertSame('backup', $failover->send('g'));
        $this->assertSame('backup', $failover->send('h'));
        $this->assertSame([], $failover->failures());
        $this->assertSame(['g one.test', 'g two.test', 'h two.test'], $tried);
    }

    /** FR-8e.12: unanswered whole mail = maybe sent; any answer = refused. */
    public function testMaybeSent(): void
    {
        $this->assertTrue(GuestMailAttempt::maybeSent(['error' => 'DATA END command failed', 'smtp_code' => '0']));
        $this->assertTrue(GuestMailAttempt::maybeSent(['error' => 'Called DATA END without being connected', 'smtp_code' => '']));
        $this->assertFalse(GuestMailAttempt::maybeSent(['error' => 'DATA END command failed', 'smtp_code' => '552']));
        $this->assertFalse(GuestMailAttempt::maybeSent(['error' => 'MAIL FROM command failed', 'smtp_code' => '0']));
        $this->assertFalse(GuestMailAttempt::maybeSent([]));
    }
}

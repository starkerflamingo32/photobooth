<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Booth\Mail;

use Photobooth\Booth\Mail\GuestAccountPause;
use Photobooth\Booth\Mail\GuestMailAccounts;
use Photobooth\Booth\Mail\GuestMailFailover;
use Photobooth\Booth\Mail\SmtpFailure;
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

    private float $now = 1000.0;
    /** @var list<string> */
    private array $tried = [];
    private string $file = '';

    protected function setUp(): void
    {
        $this->file = (string) tempnam(sys_get_temp_dir(), 'pause-');
    }

    protected function tearDown(): void
    {
        foreach ([$this->file, $this->file . '.config'] as $f) {
            if (is_file($f)) {
                unlink($f);
            }
        }
    }

    private function pause(): GuestAccountPause
    {
        return new GuestAccountPause($this->file, $this->file . '.config');
    }

    /**
     * @param array<string, string> $fails host => cause; a host not listed sends
     */
    private function failover(array $fails, float $took = 1.0): GuestMailFailover
    {
        $this->tried = [];
        return new GuestMailFailover(
            GuestMailAccounts::list(self::BACKUP + self::MAIN),
            function (string $to, array $account, bool $quick) use ($fails, $took): array {
                $this->tried[] = $account['host'];
                $this->now += $took;
                $kind = $fails[$account['host']] ?? null;
                return ['sent' => $kind === null, 'kind' => (string) $kind, 'error' => (string) $kind];
            },
            $this->pause(),
            $this->now,
            fn (): float => $this->now,
        );
    }

    /** T-8e-w: the backup account is started up to T_mail_failover after the guest's send, not later. */
    public function testBackupNotStartedTooLate(): void
    {
        $this->assertSame('backup', $this->failover(['one.test' => 'refused'], 14.0)->send('g@x.test'));
        $this->pause()->clear();
        $this->assertNull($this->failover(['one.test' => 'refused'], 16.0)->send('g@x.test'));
        $this->assertSame(['one.test'], $this->tried);
        $this->assertFalse($this->pause()->active($this->now));
    }

    /** FR-8e.11, FR-8e.12, FR-8e.14: which causes go to the backup account and start the pause. */
    public function testCauses(): void
    {
        foreach (['limit' => true, 'refused' => true, 'unreachable' => true, 'recipient' => false, 'maybe-sent' => false] as $kind => $backup) {
            $this->pause()->clear();
            $f = $this->failover(['one.test' => $kind]);
            $this->assertSame($backup ? 'backup' : null, $f->send('g@x.test'), $kind);
            $this->assertSame($backup ? ['one.test', 'two.test'] : ['one.test'], $this->tried, $kind);
            $this->assertSame(['main' => ['kind' => $kind, 'error' => $kind]], $f->failures());
            $this->assertSame($backup, $this->pause()->active($this->now), $kind);
        }
    }

    /** FR-8e.14: 15 min from the failure straight to the backup account, then the main account once more. */
    public function testPause(): void
    {
        $this->assertSame('backup', $this->failover(['one.test' => 'limit'])->send('g@x.test'));
        $failedAt = $this->now - 1.0;
        $f = $this->failover([]);
        $this->assertSame('backup', $f->send('g@x.test'));
        $this->assertSame('backup', $f->send('h@x.test'));
        $this->assertSame(['two.test', 'two.test'], $this->tried);
        $this->assertNull($this->failover(['two.test' => 'refused'])->send('g@x.test'));
        $this->assertSame(['two.test'], $this->tried, 'the main account is not tried in the pause');

        $this->now = $failedAt + 899.0;
        $this->assertTrue($this->pause()->active($this->now));
        $this->now = $failedAt + 900.0;
        $this->assertSame('backup', $this->failover(['one.test' => 'limit'])->send('g@x.test'));
        $this->assertSame(['one.test', 'two.test'], $this->tried);
        $this->assertTrue($this->pause()->active($this->now + 890.0), 'the next pause');
        $this->now += 900.0;
        $this->assertSame('main', $this->failover([])->send('g@x.test'));
        $this->assertSame(['one.test'], $this->tried);
    }

    /** T-8e-ac: no internet: neither account reached, no pause; back: the main account. */
    public function testNoInternet(): void
    {
        $this->assertNull($this->failover(['one.test' => 'unreachable', 'two.test' => 'unreachable'])->send('g@x.test'));
        $this->assertFalse($this->pause()->active($this->now));
        $this->assertSame('main', $this->failover([])->send('g@x.test'));
    }

    /** FR-8e.14: a saved admin panel ends the pause; a clock set back does too. */
    public function testPauseEnds(): void
    {
        $this->pause()->start($this->now);
        $this->assertTrue($this->pause()->active($this->now));
        $this->assertFalse($this->pause()->active($this->now - 5.0));
        file_put_contents($this->file . '.config', 'saved');
        $this->assertFalse($this->pause()->active($this->now));
    }

    /**
     * T-8e-ab: the cause of a refusal, by the server's words before its code (FR-8e.11, FR-8e.12).
     */
    public function testKinds(): void
    {
        foreach ([
            ['RCPT TO command failed', 'Requested mail action not taken: mailbox unavailable. Mail send limit exceeded.', 450, '', 'limit'],
            ['MAIL FROM command failed', "Requested mail action not taken: mailbox unavailable\nMail send limit exceeded.", 450, '', 'limit'],
            ['connect', '421 Rate limit reached. Please try again later', 421, '', 'limit'],
            ['DATA END command failed', 'Daily user sending limit exceeded.', 550, '5.4.5', 'limit'],
            ['RCPT TO command failed', 'Too many recipients received this hour', 452, '4.5.3', 'limit'],
            ['RCPT TO command failed', 'Requested action not taken: mailbox unavailable', 550, '', 'recipient'],
            ['RCPT TO command failed', 'The email account that you tried to reach does not exist.', 550, '5.1.1', 'recipient'],
            ['RCPT TO command failed', 'Recipient address has null MX', 556, '', 'recipient'],
            ['RCPT TO command failed', 'Requested mail action aborted: exceeded storage allocation, quota exceeded', 552, '', 'recipient'],
            ['DATA END command failed', 'The recipient is over quota', 452, '4.2.2', 'recipient'],
            ['RCPT TO command failed', 'no thanks', 550, '', 'recipient'],
            ['RCPT TO command failed', 'Relaying denied', 550, '5.7.1', 'refused'],
            ['RCPT TO command failed', 'Greylisted, try again later', 451, '4.7.1', 'refused'],
            ['RCPT TO command failed', 'Reject due to policy restrictions', 554, '', 'refused'],
            ['Password command failed', 'Authentication credentials invalid', 535, '', 'refused'],
            ['MAIL FROM command failed', 'Sender address is not allowed', 550, '', 'refused'],
            ['MAIL FROM command failed', 'mail-sink temporary failure', 451, '', 'refused'],
            ['DATA END command failed', '', 0, '', 'maybe-sent'],
            ['Called DATA END without being connected', '', 0, '', 'maybe-sent'],
            ['MAIL FROM command failed', '', 0, '', 'unreachable'],
            ['Failed to connect to server', '', 111, 'Connection refused', 'unreachable'],
            ['Failed to connect to server', '', 0, 'getaddrinfo failed', 'unreachable'],
        ] as [$error, $detail, $code, $ex, $kind]) {
            $this->assertSame($kind, SmtpFailure::kind(['error' => $error, 'detail' => $detail, 'code' => $code, 'code_ex' => $ex]), $code . ' ' . $detail);
        }
    }
}

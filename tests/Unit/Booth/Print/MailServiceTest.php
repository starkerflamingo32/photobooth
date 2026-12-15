<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Booth\Print;

use Photobooth\Booth\Print\Notify\MailTransport;
use Photobooth\Booth\Print\Service\PrintService;
use Photobooth\Booth\Print\Service\StateStore;
use Photobooth\Booth\Print\Timing;
use PHPUnit\Framework\TestCase;

/**
 * booth-printd's mail alerts (FSD §8c) against a fake CUPS and a fake mail
 * transport: what is queued, sent, retried and logged.
 */
final class MailServiceTest extends TestCase
{
    private string $dir;
    private FakeCups $cups;
    private FakeMail $mail;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/booth-mail-test-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
        file_put_contents($this->dir . '/photo.jpg', 'x');
        $this->cups = new FakeCups();
        $this->mail = new FakeMail();
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/{,.}*', GLOB_BRACE) ?: [] as $f) {
            if (is_file($f)) {
                unlink($f);
            }
        }
        rmdir($this->dir);
    }

    private function service(float $mailSend = 30.0): PrintService
    {
        $timing = new Timing(cupsPoll: 0.0, printerPoll: 0.0, queryHang: 5.0, mailSend: $mailSend, mailRetry: 60.0);
        $lines = 'INFO: Printer state: Idle';
        return new PrintService($this->cups, new StateStore($this->dir), $timing, ['sh', '-c', 'printf "' . $lines . '\n" >&2'], null, null, $this->mail);
    }

    /** @return list<array<string, mixed>> */
    private function log(string $event): array
    {
        $lines = @file($this->dir . '/print.log', FILE_IGNORE_NEW_LINES) ?: [];
        $all = array_map(fn ($l) => (array) json_decode($l, true), $lines);
        return array_values(array_filter($all, fn ($e) => ($e['event'] ?? '') === $event));
    }

    private function steps(PrintService $s, int $n, float $t0, float $dt = 1.0): float
    {
        $t = $t0;
        for ($i = 0; $i < $n; $i++) {
            $t += $dt;
            $s->step($t);
        }
        return $t;
    }

    /** T-8c-h, FR-8c.6: counts the operator enters (2, then 0) queue no alert. */
    public function testOperatorCountsQueueNothing(): void
    {
        $s = $this->service();
        $t = 1000.0;
        $s->handle(['op' => 'set-supply', 'kind' => 'paper', 'value' => 10], $t);
        $s->handle(['op' => 'set-supply', 'kind' => 'paper', 'value' => 2], $t + 1);
        $s->handle(['op' => 'set-supply', 'kind' => 'prints', 'value' => 0], $t + 2);
        $this->steps($s, 5, $t + 2);
        $this->assertSame([], $this->log('mail-queued'));
        $this->assertSame([], $this->mail->started);
    }

    /** FR-8c.1, FR-8c.7: a printer error over many polls → one alert, sent once, logged. */
    public function testErrorQueuedOnceAndSent(): void
    {
        $s = $this->service();
        $t = 1000.0;
        $s->handle(['op' => 'print', 'file' => $this->dir . '/photo.jpg', 'photo' => 'photo.jpg', 'copies' => 1], $t);
        $t = $this->steps($s, 2, $t);
        $this->cups->stop('Printer error: No Ink (07)');
        $this->mail->result = ['ok' => true, 'error' => ''];
        $t = $this->steps($s, 20, $t);
        $this->assertSame('ERROR', $s->state($t)['request']['copies'][0]['stage']);
        $this->assertCount(1, $this->log('mail-queued'));
        $this->assertSame(['Photobooth: Farbkassette fehlt'], array_column($this->mail->started, 'subject'));
        $sent = $this->log('mail-sent');
        $this->assertCount(1, $sent);
        $this->assertSame('booth@mail.test', $sent[0]['to'] ?? null);
        $this->assertSame(0, $s->state($t)['mail']['waiting']);
    }

    /** FR-8c.10, FR-8c.11, FR-8c.15: a hanging attempt is stopped after T_mail_send, retried T_mail_retry later. */
    public function testTimeoutAndRetry(): void
    {
        $s = $this->service(30.0);
        $t = 1000.0;
        $this->mail->result = null; // hangs
        // Another program's job stops the queue with a printer error: one alert, the stop lasts.
        $this->cups->stop('Printer error: No Paper (03)');
        $t = $this->steps($s, 32, $t);
        $failed = $this->log('mail-failed');
        $this->assertCount(1, $failed);
        $this->assertSame('warning', $failed[0]['level'] ?? null);
        $this->assertStringContainsString('no answer after 30 s', (string) ($failed[0]['error'] ?? ''));
        $this->assertSame(1, $this->mail->stops);
        $this->assertSame(1, $s->state($t)['mail']['waiting'], 'still waiting');
        // Not tried again before T_mail_retry.
        $this->mail->result = ['ok' => true, 'error' => ''];
        $t = $this->steps($s, 58, $t);
        $this->assertCount(1, $this->mail->started);
        $t = $this->steps($s, 4, $t);
        $this->assertCount(2, $this->mail->started);
        $this->assertCount(1, $this->log('mail-sent'));
        $this->assertSame(0, $s->state($t)['mail']['waiting']);
    }

    /**
     * T-8c-w, FR-8c.20: an alert whose problem is over is dropped, not sent: the
     * copy decided while its error alert hangs, then fails; the low alert is
     * still current and goes out. Logged as dropped (resolved), no warning.
     */
    public function testResolvedAlertDropped(): void
    {
        $s = $this->service(30.0);
        $t = 1000.0;
        $s->handle(['op' => 'set-supply', 'kind' => 'paper', 'value' => 4], $t);
        $s->handle(['op' => 'print', 'file' => $this->dir . '/photo.jpg', 'photo' => 'photo.jpg', 'copies' => 1], $t);
        $this->mail->result = null; // hangs
        $t = $this->steps($s, 2, $t);
        $this->cups->stop('Printer error: No Ink (07)');
        $t = $this->steps($s, 2, $t);
        $id = $s->state($t)['request']['id'];
        // "Foto ist da" → DONE → paper 3 (low): the error alert's problem is over.
        $s->handle(['op' => 'decide', 'decision' => 'foto-da', 'request' => $id, 'copy' => 1], $t);
        $this->assertSame(['printer-error', 'low'], array_column($this->log('mail-queued'), 'kind'));
        $this->assertSame([], $this->log('mail-dropped'), 'the alert being sent is not dropped');
        $t = $this->steps($s, 31, $t);
        $this->assertCount(1, $this->log('mail-failed'));
        $this->mail->result = ['ok' => true, 'error' => ''];
        $t = $this->steps($s, 3, $t);
        $dropped = $this->log('mail-dropped');
        $this->assertSame([['printer-error', 'resolved']], array_map(fn ($d) => [$d['kind'] ?? null, $d['reason'] ?? null], $dropped));
        $this->assertArrayNotHasKey('level', $dropped[0], 'not a warning');
        $this->assertSame(['Photobooth: Farbkassette fehlt', 'Photobooth: Papier fast leer – noch 3 Blatt'], array_column($this->mail->started, 'subject'));
        $this->assertCount(1, $this->log('mail-sent'));
        $this->assertSame(0, $s->state($t)['mail']['waiting']);
    }

    /** T-8c-x, FR-8c.21: an alert sent more than 60 s after it was queued starts with "Gesendet verspätet um hh:mm:ss". */
    public function testLateLine(): void
    {
        $s = $this->service(30.0);
        $t = 1000.0;
        $this->mail->result = ['ok' => false, 'error' => '421 down'];
        $this->cups->stop('Printer error: No Paper (03)');
        $t = $this->steps($s, 2, $t);
        $this->assertStringStartsWith('Papierkassette fehlt', $this->mail->started[0]['body'], 'sent at once: no late line');
        $this->mail->result = ['ok' => true, 'error' => ''];
        $t = $this->steps($s, 62, $t);
        $this->assertCount(2, $this->mail->started);
        $body = $this->mail->started[1]['body'];
        $this->assertMatchesRegularExpression('/^Gesendet verspätet um \d\d:\d\d:\d\d\nPapierkassette fehlt/u', $body);
    }

    /**
     * T-8c-z, FR-8c.22, FR-8c.23: a valid recipient is used (up to 254 characters), an invalid one refused
     * (recipient unchanged, logged with the browser), empty = the sender address.
     */
    public function testRecipientSetting(): void
    {
        $s = $this->service();
        $t = 1000.0;
        $s->step($t);
        $m = $s->state($t)['mail'];
        $this->assertSame(['booth@mail.test', 'booth@mail.test', false], [$m['to'], $m['from'], $m['to_set']]);
        $this->assertTrue($s->handle(['op' => 'set-mail-to', 'to' => ' staff@mail.test ', 'browser' => 'A'], $t)['ok']);
        $m = $s->state($t)['mail'];
        $this->assertSame(['staff@mail.test', 'booth@mail.test', true], [$m['to'], $m['from'], $m['to_set']]);
        // 254 characters is the limit; the parts stay within their own limits (local 64, label 63).
        $long = fn (int $n): string => str_repeat('a', 64) . '@' . str_repeat('b', 63) . '.' . str_repeat('c', 63) . '.' . str_repeat('d', $n - 64 - 1 - 64 - 64 - 5) . '.test';
        $this->assertSame([254, 255], [strlen($long(254)), strlen($long(255))]);
        foreach (['nope', 'a@b', 'photobooth@example.com', $long(255), "x@mail.test\nBcc: y@mail.test"] as $bad) {
            $r = $s->handle(['op' => 'set-mail-to', 'to' => $bad, 'browser' => 'B'], $t);
            $this->assertSame([false, 'invalid'], [$r['ok'], $r['error'] ?? null], $bad);
        }
        $this->assertSame('staff@mail.test', $s->state($t)['mail']['to'], 'unchanged after refusals');
        // FR-8c.23: each refused entry logged with the browser.
        $refused = $this->log('mail-to-refused');
        $this->assertCount(5, $refused);
        $this->assertSame(array_fill(0, 5, 'B'), array_map(fn ($e) => $e['browser'] ?? null, $refused));
        $this->assertTrue($s->handle(['op' => 'set-mail-to', 'to' => $long(254), 'browser' => 'A'], $t)['ok'], '254 characters accepted');
        $this->assertSame($long(254), $s->state($t)['mail']['to']);
        $this->assertTrue($s->handle(['op' => 'set-mail-to', 'to' => '', 'browser' => 'A'], $t)['ok']);
        $m = $s->state($t)['mail'];
        $this->assertSame(['booth@mail.test', false], [$m['to'], $m['to_set']]);
    }

    /**
     * T-8c-ab, FR-8c.23: the recipient survives a restart; a waiting alert
     * goes to the recipient set while it waited; each change logged with old,
     * new value and browser; mail-sent names the recipient.
     */
    public function testRecipientAppliesAndPersists(): void
    {
        $s = $this->service();
        $t = 1000.0;
        $this->mail->result = ['ok' => false, 'error' => '421 down'];
        $this->cups->stop('Printer error: No Paper (03)');
        $t = $this->steps($s, 2, $t);
        $this->assertSame('booth@mail.test', $this->mail->started[0]['to']);
        $s->handle(['op' => 'set-mail-to', 'to' => 'staff@mail.test', 'browser' => 'phone-a'], $t);
        $this->mail->result = ['ok' => true, 'error' => ''];
        $s2 = $this->service();
        $this->assertSame('staff@mail.test', $s2->state($t)['mail']['to'], 'kept across a restart');
        $this->steps($s2, 62, $t);
        $this->assertSame('staff@mail.test', $this->mail->started[count($this->mail->started) - 1]['to'], 'the waiting alert goes to the new recipient');
        $this->assertSame('staff@mail.test', $this->log('mail-sent')[0]['to'] ?? null);
        $change = $this->log('mail-to')[0];
        $this->assertSame(['staff@mail.test', null, 'phone-a'], [$change['to'] ?? null, $change['old'] ?? null, $change['browser'] ?? null]);
    }

    /** FR-8c.16, FR-8c.17, FR-8c.18: switch off or mail not set up → nothing queued, skipped with the cause. */
    public function testSkipped(): void
    {
        $s = $this->service();
        $t = 1000.0;
        $s->handle(['op' => 'set-mail-alerts', 'on' => false, 'browser' => 'A'], $t);
        $this->assertSame([false, 'A'], [$this->log('mail-alerts')[0]['on'] ?? null, $this->log('mail-alerts')[0]['browser'] ?? null]);
        $this->assertFalse($this->service()->state($t)['mail']['on'], 'kept across a restart');
        $this->cups->stop('Printer error: No Paper (03)');
        $t = $this->steps($s, 3, $t);
        $this->assertSame('off', $this->log('mail-skipped')[0]['reason'] ?? null);

        $s->handle(['op' => 'set-mail-alerts', 'on' => true], $t);
        $this->mail->settings = ['configured' => false, 'to' => null];
        $this->cups->enable();
        $t = $this->steps($s, 2, $t);
        $this->cups->stop('Printer error: No Paper (03)');
        $t = $this->steps($s, 3, $t);
        $this->assertSame('not-set-up', $this->log('mail-skipped')[1]['reason'] ?? null);
        $this->assertSame([], $this->log('mail-queued'));
        $this->assertFalse($s->state($t)['mail']['configured']);
    }

    /**
     * One photo printed: a printer error, then "Foto ist da" (DONE lowers both
     * counts, FR-8.1), the queue enabled again and the request finished.
     */
    private function printOne(PrintService $s, float $t): float
    {
        $s->handle(['op' => 'print', 'file' => $this->dir . '/photo.jpg', 'photo' => 'photo.jpg', 'copies' => 1], $t);
        $t = $this->steps($s, 2, $t);
        $this->cups->stop('Printer error: No Paper (03)');
        $t = $this->steps($s, 2, $t);
        $id = $s->state($t)['request']['id'];
        $this->assertTrue($s->handle(['op' => 'decide', 'decision' => 'foto-da', 'request' => $id, 'copy' => 1], $t)['ok']);
        $this->cups->enable();
        return $this->steps($s, 10, $t);
    }

    /** @return list<string> kinds of the supply alerts queued (low, last, empty) */
    private function supplyQueued(): array
    {
        return array_values(array_filter(array_column($this->log('mail-queued'), 'kind'), fn ($k) => in_array($k, ['low', 'last', 'empty'], true)));
    }

    /** T-8-x, FR-8.19: 1, 0, 100, 2.5, "x", -3 refused, logged, threshold unchanged; then 2 used. */
    public function testThresholdRefused(): void
    {
        $s = $this->service();
        $t = 1000.0;
        foreach ([1, 0, 100, 2.5, 'x', -3] as $bad) {
            $r = $s->handle(['op' => 'set-low-threshold', 'value' => $bad, 'browser' => 'A'], $t);
            $this->assertSame(['ok' => false, 'error' => 'invalid'], $r, var_export($bad, true));
            $this->assertSame(3, $s->state($t)['supplies']['low_threshold']);
        }
        $refused = $this->log('low-threshold-refused');
        $this->assertCount(6, $refused);
        $this->assertSame('A', $refused[0]['browser'] ?? null);
        $this->assertSame([], $this->log('low-threshold'));
        $this->assertTrue($s->handle(['op' => 'set-low-threshold', 'value' => 2], $t)['ok']);
        $this->assertSame(2, $s->state($t)['supplies']['low_threshold']);
    }

    /** T-8-z, FR-8.20: the threshold kept across a restart; the change logged with old, new and browser. */
    public function testThresholdKeptAndLogged(): void
    {
        $s = $this->service();
        $this->assertSame(3, $s->state(1000.0)['supplies']['low_threshold'], 'until set');
        $s->handle(['op' => 'set-low-threshold', 'value' => 5, 'browser' => 'phone-a'], 1000.0);
        $this->assertSame(5, $this->service()->state(1001.0)['supplies']['low_threshold']);
        $change = $this->log('low-threshold');
        $this->assertSame([5, 3, 'phone-a'], [$change[0]['value'] ?? null, $change[0]['old'] ?? null, $change[0]['browser'] ?? null]);
        $this->assertArrayHasKey('t', $change[0]);
    }

    /**
     * T-8-ab, FR-8.22, FR-8c.20: threshold changes queue no alert; a waiting low
     * alert whose count is no longer low after a change is dropped (resolved).
     */
    public function testThresholdChangeQueuesNothingAndDropsStale(): void
    {
        $s = $this->service(30.0);
        $t = 1000.0;
        $s->handle(['op' => 'set-supply', 'kind' => 'paper', 'value' => 4], $t);
        $s->handle(['op' => 'set-low-threshold', 'value' => 5], $t);
        $s->handle(['op' => 'set-low-threshold', 'value' => 3], $t);
        $t = $this->steps($s, 3, $t);
        $this->assertSame([], $this->log('mail-queued'));
        $this->mail->result = ['ok' => false, 'error' => '421 down'];
        $t = $this->printOne($s, $t);
        $this->assertSame(['low'], $this->supplyQueued(), 'paper 4 → 3');
        $this->assertSame(3, $s->state($t)['supplies']['paper']);
        $s->handle(['op' => 'set-low-threshold', 'value' => 2], $t);
        $t = $this->steps($s, 2, $t);
        $dropped = array_values(array_filter($this->log('mail-dropped'), fn ($d) => ($d['kind'] ?? '') === 'low'));
        $this->assertSame('resolved', $dropped[0]['reason'] ?? null);
        $this->assertSame(['low'], $this->supplyQueued(), 'no alert queued by the change');
    }

    /** T-8c-af, FR-8c.25: low switch off · paper 4 → 0: no low alert (skipped low-off); last at 1, empty at 0. */
    public function testLowSwitchOff(): void
    {
        $s = $this->service();
        $t = 1000.0;
        $s->handle(['op' => 'set-supply', 'kind' => 'paper', 'value' => 4], $t);
        $s->handle(['op' => 'set-mail-low', 'on' => false, 'browser' => 'A'], $t);
        for ($i = 0; $i < 4; $i++) {
            $t = $this->printOne($s, $t);
        }
        $this->assertSame(0, $s->state($t)['supplies']['paper']);
        $this->assertSame(['last', 'empty'], $this->supplyQueued());
        $skipped = array_values(array_filter($this->log('mail-skipped'), fn ($e) => ($e['kind'] ?? '') === 'low'));
        $this->assertCount(1, $skipped);
        $this->assertSame('low-off', $skipped[0]['reason'] ?? null);
        $this->assertSame('Photobooth: Papier fast leer – noch 3 Blatt', $skipped[0]['subject'] ?? null);
        $this->assertContains('Photobooth: Papier – nur noch 1 Blatt', array_column($this->mail->started, 'subject'));
    }

    /** T-8c-ah, FR-8c.26: last switch off · paper 4 → 0: low at 3, no last alert (skipped last-off), empty at 0. */
    public function testLastSwitchOff(): void
    {
        $s = $this->service();
        $t = 1000.0;
        $s->handle(['op' => 'set-supply', 'kind' => 'paper', 'value' => 4], $t);
        $s->handle(['op' => 'set-mail-last', 'on' => false], $t);
        for ($i = 0; $i < 4; $i++) {
            $t = $this->printOne($s, $t);
        }
        $this->assertSame(['low', 'empty'], $this->supplyQueued());
        $skipped = array_values(array_filter($this->log('mail-skipped'), fn ($e) => ($e['kind'] ?? '') === 'last'));
        $this->assertSame(['last-off'], array_column($skipped, 'reason'));
    }

    /** T-8c-ai, FR-8c.27: both switches off · restart → still off; each change logged with time and browser. */
    public function testSupplySwitchesKept(): void
    {
        $s = $this->service();
        $this->assertSame([true, true], [$s->state(1000.0)['mail']['low'], $s->state(1000.0)['mail']['last']], 'on by default');
        $s->handle(['op' => 'set-mail-low', 'on' => false, 'browser' => 'A'], 1000.0);
        $s->handle(['op' => 'set-mail-last', 'on' => false, 'browser' => 'B'], 1001.0);
        $m = $this->service()->state(1002.0)['mail'];
        $this->assertSame([false, false], [$m['low'], $m['last']]);
        $low = $this->log('mail-low');
        $last = $this->log('mail-last');
        $this->assertSame([false, 'A'], [$low[0]['on'] ?? null, $low[0]['browser'] ?? null]);
        $this->assertSame([false, 'B'], [$last[0]['on'] ?? null, $last[0]['browser'] ?? null]);
        $this->assertArrayHasKey('t', $low[0]);
    }

    /** FR-8c.14: an alert waiting when booth-printd stops is sent by the next one. */
    public function testOutboxSurvivesRestart(): void
    {
        $s = $this->service();
        $t = 1000.0;
        $this->mail->result = ['ok' => false, 'error' => '421 down'];
        $this->cups->stop('Printer error: No Paper (03)');
        $t = $this->steps($s, 3, $t);
        $this->assertCount(1, $this->log('mail-failed'));
        $this->mail->result = ['ok' => true, 'error' => ''];
        $s2 = $this->service();
        $this->assertSame(1, $s2->state($t)['mail']['waiting']);
        $this->steps($s2, 62, $t);
        $this->assertCount(1, $this->log('mail-sent'));
        $this->assertCount(1, $this->log('mail-queued'), 'the restart queues no second alert for the same stop (FR-8c.7)');
    }
}

final class FakeMail implements MailTransport
{
    /** @var array{configured: bool, to: ?string} */
    public array $settings = ['configured' => true, 'to' => 'booth@mail.test'];
    /** @var array{ok: bool, error: string}|null result of every attempt; null hangs */
    public ?array $result = ['ok' => true, 'error' => ''];
    /** @var list<array{subject: string, body: string, to: string}> */
    public array $started = [];
    public int $stops = 0;
    private bool $running = false;

    public function settings(): array
    {
        return $this->settings;
    }

    public function start(array $mail): void
    {
        $this->started[] = $mail;
        $this->running = true;
    }

    public function poll(): ?array
    {
        if (!$this->running || $this->result === null) {
            return null;
        }
        $this->running = false;
        return $this->result;
    }

    public function stop(): void
    {
        if ($this->running) {
            $this->stops++;
        }
        $this->running = false;
    }
}

<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Booth\Print;

use Photobooth\Booth\Print\Notify\MailAlerts;
use Photobooth\Booth\Print\Notify\MailSettings;
use Photobooth\Booth\Print\Notify\Outbox;
use PHPUnit\Framework\TestCase;

/**
 * Mail alert rules and texts (FSD §8c, Appendix C) and the outbox, without I/O.
 */
final class MailAlertsTest extends TestCase
{
    /** @return array<string, mixed> a booth-printd state with one copy */
    private static function state(string $stage, ?string $error = null, ?array $atError = null, float $since = 100.0, ?string $cause = null): array
    {
        return [
            'request' => [
                'id' => 'r1', 'photo' => 'photo-1.jpg', 'n' => 2, 'phase' => 'printing',
                'copies' => [['k' => 2, 'stage' => $stage, 'stage_since' => $since, 'error' => $error, 'at_error' => $atError, 'cause' => $cause]],
            ],
            'supplies' => ['paper' => 0, 'prints' => 30],
            'cups' => ['queue_stopped' => $stage === 'ERROR', 'printer_message' => $error !== null ? 'Printer error: ' . $error : ''],
        ];
    }

    /** T-8c-b, FR-8c.1: Paper Feed (02) with paper 0 at the error → "Papier leer", body with hint, raw line, photo, copy, counts. */
    public function testErrorAlertUsesCountAtError(): void
    {
        $alerts = (new MailAlerts())->observe(self::state('ERROR', 'Paper Feed (02)', ['paper' => 0]), 1000.0);
        $this->assertCount(1, $alerts);
        $this->assertSame(MailAlerts::KIND_ERROR, $alerts[0]['kind']);
        $this->assertSame('Photobooth: Papier leer', $alerts[0]['subject']);
        $body = $alerts[0]['body'];
        $this->assertStringStartsWith("Papier leer\nWas tun: Papier auffüllen", $body);
        $this->assertStringContainsString("Druckermeldung: Paper Feed (02)\n", $body);
        $this->assertStringContainsString("Foto: photo-1.jpg, Kopie 2 von 2\n", $body);
        $this->assertStringContainsString("Papier: 0 Blatt\nFarbkassette: 30 Drucke\n", $body);
        $this->assertStringContainsString('Entscheiden auf der Druckerseite (Menü → Drucker).', $body);
        $this->assertStringNotContainsString('Papiereinzug gestört', $body);
    }

    /** FR-8c.1: with paper left at the error, the misfeed text. */
    public function testErrorAlertMisfeed(): void
    {
        $alerts = (new MailAlerts())->observe(self::state('ERROR', 'Paper Feed (02)', ['paper' => 5]), 1000.0);
        $this->assertSame('Photobooth: Papiereinzug gestört', $alerts[0]['subject']);
    }

    /** FR-8c.2: a stall → the Appendix B stall text, no hint or raw line. */
    public function testWaitingAlert(): void
    {
        $alerts = (new MailAlerts())->observe(self::state('AWAIT_OPERATOR', null, null, 100.0, 'stall'), 1000.0);
        $this->assertSame(MailAlerts::KIND_WAITING, $alerts[0]['kind']);
        $this->assertSame('Photobooth: Drucker reagiert nicht – bitte Personal rufen', $alerts[0]['subject']);
        $this->assertStringNotContainsString('Was tun', $alerts[0]['body']);
        $this->assertStringNotContainsString('Druckermeldung', $alerts[0]['body']);
    }

    /** T-8c-i, FR-8c.7: the same waiting copy and the same queue stop polled 20 times → one alert each. */
    public function testLastingStateAlertsOnce(): void
    {
        $a = new MailAlerts();
        $n = 0;
        for ($i = 0; $i < 20; $i++) {
            $n += count($a->observe(self::state('ERROR', 'No Ink (07)'), 1000.0 + $i));
        }
        $this->assertSame(1, $n);
        // The copy is sent again and fails again: a new error, a new alert.
        $this->assertCount(1, $a->observe(self::state('ERROR', 'No Ink (07)', null, 200.0), 1100.0));

        $stop = ['request' => null, 'supplies' => [], 'cups' => ['queue_stopped' => true, 'printer_message' => 'Printer error: No Paper (03)']];
        $b = new MailAlerts();
        $kinds = [];
        for ($i = 0; $i < 20; $i++) {
            foreach ($b->observe($stop, 1000.0 + $i) as $alert) {
                $kinds[] = $alert['kind'];
            }
        }
        $this->assertSame([MailAlerts::KIND_QUEUE], $kinds);
        // Released, then a new stop: a new alert.
        $this->assertSame([], $b->observe(['cups' => ['queue_stopped' => false, 'printer_message' => '']], 1030.0));
        $this->assertCount(1, $b->observe($stop, 1040.0));
    }

    /** FR-8c.3: the queue alert names the error and the release. */
    public function testQueueAlertText(): void
    {
        $alerts = (new MailAlerts())->observe(['request' => null, 'supplies' => ['paper' => 3], 'cups' => ['queue_stopped' => true, 'printer_message' => 'Printer error: No Ink (07)']], 1000.0);
        $this->assertSame('Photobooth: Druckwarteschlange angehalten – Farbkassette fehlt', $alerts[0]['subject']);
        $this->assertStringContainsString('Warteschlange freigeben', $alerts[0]['body']);
        // A queue the booth stopped without a printer error alerts nothing.
        $this->assertSame([], (new MailAlerts())->observe(['request' => null, 'cups' => ['queue_stopped' => true, 'printer_message' => '']], 1000.0));
    }

    /** T-8c-f, FR-8c.4, FR-8c.5: crossing into low or empty alerts once; within a level nothing. */
    public function testCounterCrossings(): void
    {
        $this->assertNull(MailAlerts::lowered('paper', 3, 2, ['paper' => 2], 1000.0), 'already low');
        $this->assertNull(MailAlerts::lowered('paper', 10, 9, ['paper' => 9], 1000.0));
        $this->assertNull(MailAlerts::lowered('paper', null, null, [], 1000.0), 'unknown count');
        $low = MailAlerts::lowered('paper', 4, 3, ['paper' => 3, 'prints' => 10], 1000.0);
        $this->assertSame([MailAlerts::KIND_LOW, 'Photobooth: Papier fast leer – noch 3 Blatt'], [$low['kind'] ?? null, $low['subject'] ?? null]);
        $empty = MailAlerts::lowered('paper', 1, 0, ['paper' => 0, 'prints' => 10], 1000.0);
        $this->assertSame([MailAlerts::KIND_EMPTY, 'Photobooth: Papier laut Zähler leer – bitte nachfüllen'], [$empty['kind'] ?? null, $empty['subject'] ?? null]);
        $this->assertNull(MailAlerts::lowered('prints', 3, 2, ['paper' => 5, 'prints' => 2], 1000.0), 'ink already low');
        $ink = MailAlerts::lowered('prints', 4, 3, ['paper' => 5, 'prints' => 3], 1000.0);
        $this->assertSame('Photobooth: Farbkassette fast leer – noch 3 Drucke', $ink['subject'] ?? null);
        $this->assertNotNull($ink);
        $this->assertStringContainsString('Nach dem Nachfüllen die Anzahl auf der Druckerseite eingeben.', $ink['body']);
    }

    /** T-8c-ac, FR-8c.4: threshold 3, paper 3 → 2 → 1: no low alert at 2 (already low) or at 1 (the last level). */
    public function testNoLowAlertAtOne(): void
    {
        $this->assertNull(MailAlerts::lowered('paper', 3, 2, ['paper' => 2, 'low_threshold' => 3], 1000.0));
        $one = MailAlerts::lowered('paper', 2, 1, ['paper' => 1, 'low_threshold' => 3], 1000.0);
        $this->assertNotSame(MailAlerts::KIND_LOW, $one['kind'] ?? null);
        $this->assertStringNotContainsString('fast leer', (string) ($one['subject'] ?? ''));
    }

    /**
     * T-8c-ae, FR-8c.24, FR-8c.20: paper 2 → 1 → 0 and prints 2 → 1: one last
     * alert per count at 1, the empty alert at 0, a waiting last alert no longer
     * current at 0; no last alert at 2 or 0, none for a count that stays at 1.
     */
    public function testLastAlert(): void
    {
        $paper = MailAlerts::lowered('paper', 2, 1, ['paper' => 1, 'prints' => 10], 1000.0);
        $this->assertNotNull($paper);
        $this->assertSame([MailAlerts::KIND_LAST, 'Photobooth: Papier – nur noch 1 Blatt'], [$paper['kind'], $paper['subject']]);
        $this->assertSame('supply:paper:last', $paper['ref']);
        $this->assertSame(
            "Papier – nur noch 1 Blatt\nZeit: " . date('d.m.Y H:i:s', 1000) . "\nPapier: 1 Blatt\nFarbkassette: 10 Drucke\nNach dem Nachfüllen die Anzahl auf der Druckerseite eingeben.\n",
            $paper['body'],
        );
        $ink = MailAlerts::lowered('prints', 2, 1, ['paper' => 1, 'prints' => 1], 1000.0);
        $this->assertSame([MailAlerts::KIND_LAST, 'Photobooth: Farbkassette – nur noch 1 Druck'], [$ink['kind'] ?? null, $ink['subject'] ?? null]);
        $this->assertNull(MailAlerts::lowered('paper', 1, 1, ['paper' => 1], 1000.0), 'stays at 1');
        $this->assertSame(MailAlerts::KIND_LOW, MailAlerts::lowered('paper', 4, 3, ['paper' => 3], 1000.0)['kind'] ?? null);
        $this->assertSame(MailAlerts::KIND_EMPTY, MailAlerts::lowered('paper', 1, 0, ['paper' => 0], 1000.0)['kind'] ?? null);
        $a = new MailAlerts();
        $this->assertTrue($a->current($paper['ref'], ['supplies' => ['paper' => 1]]));
        $this->assertFalse($a->current($paper['ref'], ['supplies' => ['paper' => 0]]), 'now empty: dropped as resolved');
        $this->assertFalse($a->current($paper['ref'], ['supplies' => ['paper' => 18]]), 'refilled');
    }

    /** T-8c-w, FR-8c.20: an alert stays current only while its problem lasts. */
    public function testCurrent(): void
    {
        $a = new MailAlerts();
        $error = $a->observe(self::state('ERROR', 'No Ink (07)'), 1000.0)[0]['ref'];
        $this->assertTrue($a->current($error, self::state('ERROR', 'No Ink (07)')));
        $this->assertFalse($a->current($error, self::state('DONE')), 'decided');
        $this->assertFalse($a->current($error, self::state('ERROR', 'No Ink (07)', null, 200.0)), 'a new error is a new problem');
        $this->assertFalse($a->current($error, ['request' => null]), 'request gone');

        $stop = ['request' => null, 'supplies' => [], 'cups' => ['queue_stopped' => true, 'printer_message' => 'Printer error: No Paper (03)']];
        $queue = $a->observe($stop, 1000.0)[0]['ref'];
        $this->assertTrue($a->current($queue, $stop));
        $a->observe(['request' => null, 'cups' => ['queue_stopped' => false, 'printer_message' => '']], 1001.0);
        $this->assertFalse($a->current($queue, $stop), 'released');

        $low = MailAlerts::lowered('paper', 4, 3, ['paper' => 3], 1000.0);
        $this->assertNotNull($low);
        $this->assertTrue($a->current($low['ref'], ['supplies' => ['paper' => 2]]), 'still low');
        $this->assertFalse($a->current($low['ref'], ['supplies' => ['paper' => 18]]), 'refilled');
        $this->assertFalse($a->current($low['ref'], ['supplies' => ['paper' => 0]]), 'now empty: the empty alert says it');
        $this->assertFalse($a->current($low['ref'], ['supplies' => ['paper' => null]]), 'count unknown');
        $this->assertTrue($a->current('', []), 'saved before refs existed');

        $o = new Outbox();
        [$busy] = $o->add(['kind' => 'x', 'subject' => 'busy', 'body' => '', 't' => 1.0, 'ref' => 'gone'], 1.0);
        $o->add(['kind' => 'x', 'subject' => 'over', 'body' => '', 't' => 1.0, 'ref' => 'gone'], 1.0);
        $o->add(['kind' => 'x', 'subject' => 'lasts', 'body' => '', 't' => 1.0, 'ref' => 'here'], 1.0);
        $dropped = $o->resolve(fn (string $ref): bool => $ref === 'here', $busy['id']);
        $this->assertSame(['over'], array_column($dropped, 'subject'));
        $this->assertSame(2, $o->count());
        $o = Outbox::fromArray(json_decode((string) json_encode($o->toArray()), true));
        $this->assertSame(['busy'], array_column($o->resolve(fn (string $ref): bool => $ref === 'here'), 'subject'), 'ref kept across a restart');
    }

    /** T-8c-x, FR-8c.21: the late line only after more than 60 s. */
    public function testLateLine(): void
    {
        $this->assertNull(MailAlerts::lateLine(1000.0, 1060.0));
        $this->assertSame('Gesendet verspätet um ' . date('H:i:s', 1061), MailAlerts::lateLine(1000.0, 1061.0));
    }

    /** FR-8c.18: empty, invalid or upstream's example host / sender → not set up. */
    public function testSettingsCheck(): void
    {
        $ok = ['host' => 'smtp.mail.test', 'fromAddress' => 'booth@mail.test'];
        $this->assertSame(['configured' => true, 'to' => 'booth@mail.test'], MailSettings::check($ok));
        $this->assertFalse(MailSettings::check(['host' => 'smtp.example.com'] + $ok)['configured']);
        $this->assertFalse(MailSettings::check(['fromAddress' => 'photobooth@example.com'] + $ok)['configured']);
        $this->assertFalse(MailSettings::check(['host' => ''] + $ok)['configured']);
        $this->assertFalse(MailSettings::check(['host' => 'smtp host; rm'] + $ok)['configured']);
        $this->assertFalse(MailSettings::check(['fromAddress' => 'not an address'] + $ok)['configured']);
    }

    /** @return array{kind: string, subject: string, body: string, t: float} */
    private static function alert(string $subject): array
    {
        return ['kind' => 'low', 'subject' => $subject, 'body' => 'b', 't' => 0.0];
    }

    /** T-8c-n, FR-8c.12: an alert older than T_mail_keep is dropped, not sent later; the one being sent stays. */
    public function testExpiry(): void
    {
        $o = new Outbox();
        [$old] = $o->add(self::alert('old'), 1000.0);
        [$busy] = $o->add(self::alert('busy'), 1000.0);
        [$new] = $o->add(self::alert('new'), 5000.0);
        $o->failed($old['id'], 'refused', 1001.0, 60.0);
        $dropped = $o->expire(8201.0, 7200.0, $busy['id']);
        $this->assertSame(['old'], array_column($dropped, 'subject'));
        $this->assertSame(2, $o->count());
        $this->assertFalse($o->has($old['id']));
        $this->assertSame('busy', $o->due(8201.0)['subject'] ?? null);
        $this->assertTrue($o->has($new['id']));
    }

    /** T-8c-o, FR-8c.13: MAIL_OUTBOX_MAX waiting, one more → the oldest is dropped. */
    public function testOutboxLimit(): void
    {
        $o = new Outbox();
        for ($i = 1; $i <= Outbox::MAX; $i++) {
            [, $dropped] = $o->add(self::alert('a' . $i), 1000.0 + $i);
            $this->assertSame([], $dropped);
        }
        [, $dropped] = $o->add(self::alert('a21'), 1100.0);
        $this->assertSame(['a1'], array_column($dropped, 'subject'));
        $this->assertSame(Outbox::MAX, $o->count());
        $this->assertSame('a2', $o->due(2000.0)['subject'] ?? null);
    }

    /** FR-8c.11: a failed alert waits T_mail_retry and keeps the queue order; FR-8c.14: it survives a round trip. */
    public function testRetryOrderAndPersistence(): void
    {
        $o = new Outbox();
        [$first] = $o->add(self::alert('first'), 1000.0);
        $o->add(self::alert('second'), 1001.0);
        $o->failed($first['id'], 'refused', 1002.0, 60.0);
        $this->assertNull($o->due(1061.9), 'nothing before the retry is due, not even the second alert');
        $o = Outbox::fromArray(json_decode((string) json_encode($o->toArray()), true));
        $this->assertSame('first', $o->due(1062.0)['subject'] ?? null);
        $this->assertSame(1, $o->due(1062.0)['attempts'] ?? null);
        $o->sent($first['id'], 1063.0);
        $this->assertSame('second', $o->due(1063.0)['subject'] ?? null);
        $this->assertSame(1063.0, $o->lastSent);
    }
}

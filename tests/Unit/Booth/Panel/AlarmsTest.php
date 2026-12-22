<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Booth\Panel;

use Photobooth\Booth\Panel\Alarms;
use Photobooth\Booth\Panel\InternetProbe;
use Photobooth\Booth\Panel\PanelAnswer;
use Photobooth\Booth\Panel\PanelStore;
use Photobooth\Booth\Panel\PanelWatch;
use Photobooth\Booth\Panel\PushSender;
use PHPUnit\Framework\TestCase;

/**
 * Alarm sound and push, once per problem (FSD FR-12c.26, FR-12c.27).
 *
 * @phpstan-import-type Laptop from PanelAnswer
 */
final class AlarmsTest extends TestCase
{
    private const KIOSK = ['gone' => false, 'since' => 1.0];

    /**
     * @param array<string, bool|int|float|null> $change
     * @return Laptop
     */
    private static function laptop(array $change = []): array
    {
        /** @var Laptop */
        return $change + ['printer' => true, 'camera' => true, 'internet' => true, 'mains' => true, 'charge' => 90, 'disk' => 50.0, 'uptime' => 4000];
    }

    /** @return array<string, mixed> */
    private static function error(float $since = 5.0): array
    {
        return ['request' => ['id' => 'r1', 'photo' => 'secret-photo.jpg', 'n' => 1, 'phase' => 'printing', 'created_at' => 1.0,
            'copies' => [['k' => 1, 'stage' => 'ERROR', 'stage_since' => $since, 'error' => 'Paper Feed (02)', 'media_mismatch' => false]]],
            'supplies' => ['paper' => 0, 'prints' => 20], 'cups' => ['queue_stopped' => true, 'release' => false]];
    }

    public function testNothingWrongNothingTold(): void
    {
        self::assertSame([], Alarms::problems(null, self::laptop(), self::KIOSK, 'event'));
        self::assertSame([], Alarms::problems(['request' => null, 'supplies' => ['paper' => 12, 'prints' => null]], self::laptop(), self::KIOSK, 'event'));
    }

    public function testEveryProblemOfTheList(): void
    {
        $p = Alarms::problems(['supplies' => ['paper' => 2, 'prints' => 1]] + self::error(), self::laptop(['mains' => false, 'camera' => false]), ['gone' => true, 'since' => 9.0], 'event');
        self::assertSame(['copy:r1/1@5', 'supply:paper:low', 'supply:prints:low', 'power', 'kiosk', 'camera'], array_keys($p));
        self::assertSame('Papier fast leer – noch 2 Blatt', $p['supply:paper:low']['text']);
        self::assertSame('Farbkassette fast leer – noch 1 Druck', $p['supply:prints:low']['text']);
        self::assertSame('Papier laut Zähler leer', Alarms::problems(self::error(), self::laptop(), self::KIOSK, 'dev')['supply:paper:empty']['text']);
        self::assertStringNotContainsString('secret-photo', (string) json_encode($p));
        self::assertSame(['queue'], array_keys(Alarms::problems(['request' => null, 'cups' => ['queue_stopped' => true, 'release' => true]], self::laptop(), self::KIOSK, 'none')));
    }

    public function testPowerOnlyInEventMode(): void
    {
        foreach (['dev', 'none'] as $mode) {
            self::assertSame([], Alarms::problems(null, self::laptop(['mains' => false]), self::KIOSK, $mode));
        }
    }

    public function testNotWhileTheLaptopStarts(): void
    {
        $gone = ['gone' => true, 'since' => 9.0];
        self::assertSame([], Alarms::problems(null, self::laptop(['camera' => false, 'uptime' => 60]), $gone, 'event'));
        self::assertSame([], Alarms::problems(null, self::laptop(), ['gone' => true, 'since' => null], 'event'), 'a kiosk never opened');
    }

    public function testOncePerProblem(): void
    {
        $there = ['a' => ['text' => 'A', 'after' => 0.0]];
        $memory = [];
        $told = [];
        for ($t = 0.0; $t <= 300.0; $t += 3.0) {
            [$texts, $memory] = Alarms::news($there, $memory, $t);
            $told = [...$told, ...$texts];
        }
        self::assertSame(['A'], $told, 'five minutes, one alarm');
        // Away for a moment: the same problem.
        [, $memory] = Alarms::news([], $memory, 303.0);
        [$texts, $memory] = Alarms::news($there, $memory, 306.0);
        self::assertSame([], $texts);
        // Over, and again: a new one.
        [, $memory] = Alarms::news([], $memory, 340.0);
        self::assertSame([], $memory);
        self::assertSame(['A'], Alarms::news($there, $memory, 341.0)[0]);
    }

    public function testShortDipIsNoProblem(): void
    {
        $there = ['power' => ['text' => 'Stromausfall', 'after' => Alarms::PERSIST]];
        [$texts, $memory] = Alarms::news($there, [], 0.0);
        self::assertSame([], $texts);
        [, $memory] = Alarms::news([], $memory, 6.0);
        self::assertSame([], $memory);
        [, $memory] = Alarms::news($there, $memory, 9.0);
        self::assertSame([], Alarms::news($there, $memory, 15.0)[0]);
        self::assertSame(['Stromausfall'], Alarms::news($there, $memory, 19.0)[0]);
    }

    public function testNextErrorOfTheSameCopyIsNew(): void
    {
        $first = Alarms::problems(self::error(5.0), self::laptop(), self::KIOSK, 'event');
        [, $memory] = Alarms::news($first, [], 5.0);
        $second = Alarms::problems(self::error(60.0), self::laptop(), self::KIOSK, 'event');
        self::assertCount(1, Alarms::news($second, $memory, 60.0)[0]);
    }

    public function testWatchCountsLogsAndRemembersAcrossARestart(): void
    {
        $dir = sys_get_temp_dir() . '/alarms-' . bin2hex(random_bytes(5));
        $store = new PanelStore($dir);
        $watch = static fn (): PanelWatch => new PanelWatch($store, new InternetProbe('127.0.0.1:9'), '/nowhere', new PushSender('/nowhere'));
        $state = static fn (): array => self::error();
        $first = $watch();
        $first->step(100.0, $state);
        $first->step(104.0, $state);
        $watch()->step(108.0, $state);
        self::assertSame(1, $store->read('alarm')['n'], 'error and empty paper at the same time: one sound');
        $entries = $store->entries(0);
        self::assertSame(['alarm'], array_column($entries, 'what'));
        self::assertFalse($entries[0]['push'], 'no notification server set up');
        self::assertFalse($store->read('laptop')['push']);
        exec('rm -rf ' . escapeshellarg($dir));
    }

    public function testPushAddress(): void
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'push');
        foreach (['http://192.168.8.2:2586/fotobox-x7' => true, 'fotobox' => false, 'http://192.168.8.2:2586/' => false, '' => false] as $text => $ok) {
            file_put_contents($file, $text . "\n");
            self::assertSame($ok ? $text : null, (new PushSender($file))->url());
        }
        unlink($file);
        self::assertFalse((new PushSender($file))->send('x'));
    }
}

<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Booth\Panel;

use Photobooth\Booth\Panel\Panel;
use Photobooth\Booth\Panel\PanelStore;
use Photobooth\Booth\Panel\StaffAccess;
use PHPUnit\Framework\TestCase;

/** Standalone mode's PIN, lock and key (FSD §12d). */
final class StaffAccessTest extends TestCase
{
    private const PIN = '482915';
    private PanelStore $store;
    /** @var array<string, mixed> */
    private array $config;

    protected function setUp(): void
    {
        $this->store = new PanelStore(sys_get_temp_dir() . '/staff-' . bin2hex(random_bytes(5)));
        $this->config = ['login' => ['staff_pin' => password_hash(self::PIN, PASSWORD_BCRYPT, ['cost' => 4])]];
    }

    protected function tearDown(): void
    {
        foreach (glob($this->store->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        @rmdir($this->store->dir);
    }

    private function staff(): StaffAccess
    {
        return new StaffAccess($this->store, $this->config);
    }

    private function panel(): Panel
    {
        return new Panel($this->store, $this->config, static function (): void {
        });
    }

    public function testCannotBeSwitchedOnWithoutAPin(): void
    {
        $this->config = ['login' => ['staff_pin' => null]];
        self::assertSame('no-pin', $this->panel()->change(['booth.standalone' => true], true, 'b', 1.0));
        self::assertFalse($this->staff()->on());
        // A plain value is no PIN: only a hash counts.
        $this->config = ['login' => ['staff_pin' => self::PIN]];
        self::assertSame('no-pin', $this->panel()->change(['booth.standalone' => true], true, 'b', 1.0));
    }

    public function testSwitchedOnAtOnceAndLogged(): void
    {
        self::assertFalse($this->staff()->on(), 'off by default');
        self::assertNull($this->panel()->change(['booth.standalone' => true], false, 'b-1', 5.0));
        self::assertTrue($this->staff()->on());
        self::assertFalse($this->panel()->forKiosk()['held'], 'nothing waits for a safe moment');
        self::assertSame(['t' => 5, 'what' => 'setting', 'key' => 'booth.standalone', 'old' => false, 'new' => true, 'browser' => 'b-1'], $this->store->entries(0)[0]);
    }

    public function testRestoreWithThePinGoneLeavesItOff(): void
    {
        $this->panel()->change(['booth.standalone' => true], false, 'b', 1.0);
        $this->panel()->storeEventStart(2.0);
        $this->panel()->change(['booth.standalone' => false, 'print.allowed' => false], false, 'b', 3.0);
        $this->config['login']['staff_pin'] = null;
        self::assertTrue($this->panel()->backToEventStart('b', 4.0));
        self::assertFalse($this->staff()->on());
        self::assertTrue($this->panel()->printAllowed(), 'the rest goes back');
    }

    public function testRightPinGivesAKeyForThisProblemOnly(): void
    {
        $r = $this->staff()->enter(self::PIN, 100.0);
        $key = $r['key'] ?? '';
        self::assertTrue($this->staff()->open($key, false, 101.0));
        self::assertFalse($this->staff()->open('', false, 101.0));
        self::assertFalse($this->staff()->open(str_repeat('0', 32), false, 101.0));
        self::assertStringNotContainsString($key, (string) file_get_contents($this->store->dir . '/staff.json'), 'only its hash is stored');
        $this->staff()->close();
        self::assertFalse($this->staff()->open($key, false, 101.0));
    }

    public function testKeyEndsAfterTheIdleTime(): void
    {
        $key = $this->staff()->enter(self::PIN, 100.0)['key'] ?? '';
        self::assertTrue($this->staff()->open($key, true, 150.0), 'input');
        self::assertTrue($this->staff()->open($key, false, 209.0), '59 s after the input');
        self::assertFalse($this->staff()->open($key, true, 211.0), '61 s after the input');
        self::assertFalse($this->staff()->open($key, true, 150.0), 'closed for good');
    }

    public function testFiveWrongPinsLock(): void
    {
        for ($i = 1; $i <= 4; $i++) {
            self::assertSame(['ok' => false, 'error' => 'wrong'], $this->staff()->enter('00000' . $i, 10.0 + $i));
        }
        self::assertSame(['ok' => false, 'error' => 'locked', 'wait' => 300], $this->staff()->enter('12345', 20.0));
        self::assertSame(['ok' => false, 'error' => 'locked', 'wait' => 290], $this->staff()->enter(self::PIN, 30.0), 'also the right PIN');
        self::assertTrue($this->staff()->enter(self::PIN, 320.5)['ok']);
    }

    public function testARightPinForgetsTheWrongOnes(): void
    {
        foreach ([1, 2] as $round) {
            for ($i = 0; $i < 4; $i++) {
                self::assertSame('wrong', $this->staff()->enter('111111', (float) $i)['error'] ?? null, 'round ' . $round);
            }
            self::assertTrue($this->staff()->enter(self::PIN, 9.0)['ok']);
        }
    }

    public function testEntriesLoggedWithoutDigits(): void
    {
        $this->staff()->enter('135790', 1.0);
        $this->staff()->enter(self::PIN, 2.0);
        $log = (string) file_get_contents($this->store->dir . '/log.jsonl');
        self::assertSame(['staff-pin-ok', 'staff-pin-wrong'], array_column($this->store->entries(0), 'what'));
        self::assertSame(['Booth-Bildschirm', 'Booth-Bildschirm'], array_column($this->store->entries(0), 'browser'));
        self::assertStringNotContainsString('135790', $log);
        self::assertStringNotContainsString(self::PIN, $log);
    }

    public function testProblemAtHand(): void
    {
        $copy = ['k' => 2, 'stage' => 'ERROR', 'media_mismatch' => false];
        $state = ['request' => ['id' => 'r1', 'n' => 3, 'phase' => 'printing', 'copies' => [['k' => 1, 'stage' => 'DONE'], $copy]],
            'query' => ['prompt' => 'wait'], 'cups' => ['queue_stopped' => true, 'release' => false]];
        self::assertSame(['kind' => 'copy', 'request' => 'r1', 'k' => 2, 'n' => 3, 'mismatch' => false, 'prompt' => 'wait'], StaffAccess::problem($state));
        $state['request']['copies'][1]['stage'] = 'LAYER_1';
        self::assertNull(StaffAccess::problem($state), 'printing is no problem');
        self::assertNull(StaffAccess::problem(null));
        self::assertSame('queue', StaffAccess::problem(['request' => null, 'cups' => ['queue_stopped' => true, 'release' => true]])['kind'] ?? null);

        self::assertNull($this->staff()->offer($state), 'standalone off');
        $state['request']['copies'][1]['stage'] = 'AWAIT_OPERATOR';
        $this->panel()->change(['booth.standalone' => true], false, 'b', 1.0);
        self::assertSame('copy', $this->staff()->offer($state));
    }
}

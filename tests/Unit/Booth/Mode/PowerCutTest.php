<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Booth\Mode;

use Photobooth\Booth\Mode\PowerCut;
use PHPUnit\Framework\TestCase;

/**
 * When the kiosk shows the red power cut message (FSD FR-16b.17), from booth-power's state (FR-16b.19).
 */
final class PowerCutTest extends TestCase
{
    private const NOW = 1800000000;

    /** @return array<string, mixed> */
    private static function cut(int $ago, int $charge = 80, int $age = 0): array
    {
        $since = self::NOW - $ago;
        return ['mains' => false, 'since' => $since, 'charge' => $charge, 'shutdown_at' => $since + 900, 'mode' => 'event', 'updated' => self::NOW - $age];
    }

    public function testShortCutShowsNothing(): void
    {
        $this->assertFalse(PowerCut::forScreen(self::cut(119), 'event', self::NOW)['show']);
    }

    public function testCutOfTwoMinutesShowsTheMessage(): void
    {
        $s = PowerCut::forScreen(self::cut(120), 'event', self::NOW);
        $this->assertSame(['show' => true, 'low' => false, 'shutdown_in' => 780, 'charge' => 80], $s);
    }

    public function testLowBatteryShowsAtOnce(): void
    {
        $s = PowerCut::forScreen(self::cut(10, 19), 'event', self::NOW);
        $this->assertTrue($s['show']);
        $this->assertTrue($s['low']);
        $this->assertFalse(PowerCut::forScreen(self::cut(10, 20), 'event', self::NOW)['show']);
    }

    public function testOnlyInEventMode(): void
    {
        foreach (['dev', 'none'] as $mode) {
            $this->assertFalse(PowerCut::forScreen(self::cut(600, 5), $mode, self::NOW)['show'], $mode);
        }
    }

    public function testMainsNoStateOrStaleStateShowsNothing(): void
    {
        $mains = ['mains' => true, 'since' => null, 'charge' => 80, 'shutdown_at' => null, 'updated' => self::NOW];
        $this->assertFalse(PowerCut::forScreen($mains, 'event', self::NOW)['show']);
        $this->assertFalse(PowerCut::forScreen(null, 'event', self::NOW)['show']);
        $this->assertTrue(PowerCut::forScreen(self::cut(600, 80, 90), 'event', self::NOW)['show']);
        $this->assertFalse(PowerCut::forScreen(self::cut(600, 80, 91), 'event', self::NOW)['show']);
    }

    public function testCountdownNeverBelowZero(): void
    {
        $this->assertSame(0, PowerCut::forScreen(self::cut(1000), 'event', self::NOW)['shutdown_in']);
    }

    public function testReadsTheFile(): void
    {
        $f = (string) tempnam(sys_get_temp_dir(), 'power');
        file_put_contents($f, json_encode(self::cut(200)));
        $this->assertSame(self::cut(200), PowerCut::read($f));
        file_put_contents($f, 'not json');
        $this->assertNull(PowerCut::read($f));
        unlink($f);
        $this->assertNull(PowerCut::read($f));
    }
}

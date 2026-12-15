<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Booth\Print;

use Photobooth\Booth\Print\Supply\Supplies;
use PHPUnit\Framework\TestCase;

/** Supply counters (FSD §8): FR-8.1, FR-8.7, FR-8.14, FR-8.15 unit rows. */
final class SuppliesTest extends TestCase
{
    /** T-8-j, FR-8.14: paper 1, 2 copies printed → 0 after copy 1, stays 0 after copy 2. */
    public function testCountsStopAtZero(): void
    {
        $s = new Supplies(1, 1);
        $s->copyDone();
        $this->assertSame(['paper' => 0, 'prints' => 0], $s->toArray());
        $s->copyDone();
        $this->assertSame(['paper' => 0, 'prints' => 0], $s->toArray());
        $s->sheetUsed(true);
        $this->assertSame(['paper' => 0, 'prints' => 0], $s->toArray());
    }

    /** FR-8.15: "Ja" with no layer reported lowers paper only; with LAYER_1 both. */
    public function testSheetUsedLowersInkOnlyAfterLayer1(): void
    {
        $s = new Supplies(10, 10);
        $s->sheetUsed(false);
        $this->assertSame(['paper' => 9, 'prints' => 10], $s->toArray());
        $s->sheetUsed(true);
        $this->assertSame(['paper' => 8, 'prints' => 9], $s->toArray());
    }

    /** FR-8.7: unknown counts stay unknown, are never lowered and warn of nothing. */
    public function testUnknownStaysUnknown(): void
    {
        $s = new Supplies();
        $s->copyDone();
        $s->sheetUsed(true);
        $this->assertSame(['paper' => null, 'prints' => null], $s->toArray());
        $this->assertSame(Supplies::LEVEL_UNKNOWN, Supplies::level($s->paper));
        $s->set(Supplies::PAPER, 18);
        $this->assertSame(['paper' => 18, 'prints' => null], $s->toArray());
    }

    /** FR-8.2, FR-8.4: low at LOW_THRESHOLD (3) and below, empty at 0. */
    public function testLevels(): void
    {
        $this->assertSame(Supplies::LEVEL_OK, Supplies::level(4));
        $this->assertSame(Supplies::LEVEL_LOW, Supplies::level(3));
        $this->assertSame(Supplies::LEVEL_LOW, Supplies::level(1));
        $this->assertSame(Supplies::LEVEL_EMPTY, Supplies::level(0));
    }

    public function testFromArrayIgnoresJunk(): void
    {
        $this->assertSame(['paper' => 7, 'prints' => null], Supplies::fromArray(['paper' => 7, 'prints' => 'x'])->toArray());
        $this->assertSame(['paper' => null, 'prints' => null], Supplies::fromArray(null)->toArray());
    }

    /** T-8-v, FR-8.18: the threshold is 3 until set; a set value of 5, 2 or 60 decides the levels. */
    public function testThreshold(): void
    {
        $this->assertSame(3, Supplies::thresholdOf(null));
        $this->assertSame(3, Supplies::thresholdOf(['low_threshold' => 1]), 'not valid: 3');
        $this->assertSame(5, Supplies::thresholdOf(['low_threshold' => 5]));
        $this->assertSame(Supplies::LEVEL_LOW, Supplies::level(5, 5));
        $this->assertSame(Supplies::LEVEL_OK, Supplies::level(6, 5));
        $this->assertSame(Supplies::LEVEL_LOW, Supplies::level(2, 2));
        $this->assertSame(Supplies::LEVEL_OK, Supplies::level(3, 2));
        $this->assertSame(Supplies::LEVEL_LOW, Supplies::level(60, 60));
        $this->assertSame(Supplies::LEVEL_LOW, Supplies::level(1, 5), 'the page warns at 1 too (FR-8.2)');
        $this->assertSame(Supplies::LEVEL_LAST, Supplies::alertLevel(1, 5));
        $this->assertSame(Supplies::LEVEL_LOW, Supplies::alertLevel(2, 5));
        foreach ([2, 3, 60] as $ok) {
            $this->assertTrue(Supplies::validThreshold($ok));
        }
        foreach ([1, 0, 61, 100, 2.5, 'x', '5', -3, null] as $bad) {
            $this->assertFalse(Supplies::validThreshold($bad), var_export($bad, true));
        }
    }
}

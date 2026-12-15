<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Booth\Mode;

use Photobooth\Booth\Mode\LaptopMode;
use PHPUnit\Framework\TestCase;

/**
 * Laptop mode as the app sees it, FSD §16b (FR-16b.3, FR-16b.12).
 */
final class LaptopModeTest extends TestCase
{
    public function testCurrent(): void
    {
        $f = tempnam(sys_get_temp_dir(), 'mode');
        $this->assertIsString($f);
        file_put_contents($f, "event\n");
        $this->assertSame('event', LaptopMode::current($f));
        file_put_contents($f, 'dev');
        $this->assertSame('dev', LaptopMode::current($f));
        file_put_contents($f, 'party');
        $this->assertSame('none', LaptopMode::current($f));
        unlink($f);
        $this->assertSame('none', LaptopMode::current($f));
    }

    /** T-16b-f (unit part): masked as first character + ***@ + domain (FR-16b.12). */
    public function testMaskAddresses(): void
    {
        $this->assertSame('g***@gmail.com', LaptopMode::maskAddresses('guest.name@gmail.com'));
        $this->assertSame(
            'Failed to send email to a***@mail-sink.test. Error: b***@x.co.uk refused',
            LaptopMode::maskAddresses('Failed to send email to anna@mail-sink.test. Error: bob+tag@x.co.uk refused'),
        );
        $this->assertSame('no address here', LaptopMode::maskAddresses('no address here'));
    }

    public function testForLogOnlyInEventMode(): void
    {
        $data = ['error' => 'Failed to send email to anna@example.org', 'n' => 3, 'nested' => ['to' => 'x@y.de']];
        $this->assertSame($data, LaptopMode::forLog($data, 'dev'));
        $this->assertSame($data, LaptopMode::forLog($data, 'none'));
        $this->assertSame(
            ['error' => 'Failed to send email to a***@example.org', 'n' => 3, 'nested' => ['to' => 'x***@y.de']],
            LaptopMode::forLog($data, 'event'),
        );
    }
}

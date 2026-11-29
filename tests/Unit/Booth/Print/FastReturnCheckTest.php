<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Booth\Print;

use Photobooth\Booth\Print\Cups\FastReturnCheck;
use Photobooth\Booth\Print\Service\PrintService;
use Photobooth\Booth\Print\Service\StateStore;
use Photobooth\Booth\Print\Timing;
use PHPUnit\Framework\TestCase;

/** NFR-13.4 / FR-12b.19: the startup check of cups-files.conf. */
final class FastReturnCheckTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/booth-fast-return-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $f) {
            @chmod($f, 0644);
            unlink($f);
        }
        rmdir($this->dir);
    }

    public function testValue(): void
    {
        $this->assertSame('0', FastReturnCheck::value("# cups-files.conf\nSetEnv FAST_RETURN 0\n"));
        $this->assertSame('0', FastReturnCheck::value("setenv FAST_RETURN 0\r\n"), 'directive names are case-insensitive');
        $this->assertNull(FastReturnCheck::value("#SetEnv FAST_RETURN 0\nLogLevel warn\n"), 'commented out');
        $this->assertNull(FastReturnCheck::value("SetEnv FAST_RETURNX 0\n"));
        $this->assertSame('1', FastReturnCheck::value("SetEnv FAST_RETURN 0\nSetEnv FAST_RETURN 1\n"), 'the last line wins');
    }

    public function testFile(): void
    {
        $f = $this->dir . '/cups-files.conf';
        file_put_contents($f, "SystemGroup lpadmin\nSetEnv FAST_RETURN 0\n");
        $this->assertSame(FastReturnCheck::OK, (new FastReturnCheck($f))->run()['result']);
        file_put_contents($f, "SystemGroup lpadmin\n");
        $r = (new FastReturnCheck($f))->run();
        $this->assertSame(FastReturnCheck::MISSING, $r['result']);
        $this->assertSame($f, $r['source']);
        $r = (new FastReturnCheck($this->dir . '/missing.conf'))->run();
        $this->assertSame(FastReturnCheck::UNREADABLE, $r['result']);
        $this->assertNotNull($r['error']);
    }

    /** Without a file: one fixed command line (on the laptop behind `sudo -n`, NFR-15.4). */
    public function testCommandFailing(): void
    {
        $r = (new FastReturnCheck(null, ['false']))->run();
        $this->assertSame(FastReturnCheck::UNREADABLE, $r['result']);
        $this->assertSame('false /usr/bin/cat /etc/cups/cups-files.conf', $r['source']);
    }

    /** booth-printd logs the result at its start, as a warning unless ok, and shows it in the state. */
    public function testBootLogsAndPublishes(): void
    {
        $f = $this->dir . '/cups-files.conf';
        file_put_contents($f, "SystemGroup lpadmin\n");
        $cups = new FakeCups();
        $s = new PrintService($cups, new StateStore($this->dir), new Timing(), ['true'], null, new FastReturnCheck($f));
        $s->boot(microtime(true));
        $this->assertSame('missing', $s->state(microtime(true))['service']['fast_return']);
        $log = array_values(array_filter(
            array_map(fn ($l) => json_decode($l, true), file($this->dir . '/print.log') ?: []),
            fn ($e) => ($e['event'] ?? '') === 'fast-return-check',
        ));
        $this->assertCount(1, $log);
        $this->assertSame(['missing', 'warning', $f], [$log[0]['result'], $log[0]['level'], $log[0]['source']]);

        file_put_contents($f, "SetEnv FAST_RETURN 0\n");
        $s = new PrintService($cups, new StateStore($this->dir), new Timing(), ['true'], null, new FastReturnCheck($f));
        $s->boot(microtime(true));
        $this->assertSame('ok', $s->state(microtime(true))['service']['fast_return']);
    }
}

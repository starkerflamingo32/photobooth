<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Booth\Panel;

use Photobooth\Booth\Panel\Actions;
use Photobooth\Booth\Panel\KioskScreen;
use Photobooth\Booth\Panel\LaptopStatus;
use Photobooth\Booth\Panel\Panel;
use Photobooth\Booth\Panel\PanelSettings;
use Photobooth\Booth\Panel\PanelStatus;
use Photobooth\Booth\Panel\PanelStore;
use Photobooth\Booth\Panel\PanelWatch;
use Photobooth\Booth\Panel\InternetProbe;
use Photobooth\Booth\Panel\Today;
use PHPUnit\Framework\TestCase;

/** @phpstan-import-type Seen from PanelStatus */
final class PanelTest extends TestCase
{
    private string $dir;
    private PanelStore $store;
    /** @var array<string, mixed> */
    private array $config;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/booth-panel-' . bin2hex(random_bytes(6));
        mkdir($this->dir);
        $this->store = new PanelStore($this->dir . '/panel');
        $this->config = [
            'print' => ['from_result' => true, 'from_gallery' => true, 'max_multi' => 1],
            'picture' => ['enabled' => true, 'take_frame' => false, 'cntdwn_time' => 5, 'time_to_live' => 90],
            'collage' => ['enabled' => true],
            'button' => ['force_buzzer' => false],
            'screensaver' => ['enabled' => false],
            'qr' => ['enabled' => true],
            'mail' => ['enabled' => true, 'attach_original' => false],
            'ftp' => ['enabled' => false],
            'webdav' => ['enabled' => false],
            'synctodrive' => ['enabled' => false],
        ];
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    /** As each request makes it: on the configuration as it is now. */
    private function panel(): Panel
    {
        return new Panel($this->store, $this->config, function (array $values): void {
            foreach ($values as $key => $value) {
                $this->config = PanelSettings::intoConfig((string) $key, $value, $this->config);
            }
        });
    }

    public function testChangeIsHeldUntilTheSafeMoment(): void
    {
        self::assertNull($this->panel()->change(['picture.cntdwn_time' => 8], false, 'b', 100.0));
        self::assertSame(5, $this->config['picture']['cntdwn_time']);
        self::assertTrue($this->panel()->forKiosk()['held']);
        $s = $this->panel()->forOperator()['settings']['picture.cntdwn_time'];
        self::assertSame(['value' => 5, 'held' => 8, 'active_since' => null], $s);

        self::assertTrue($this->panel()->applyHeld(200.0));
        self::assertSame(8, $this->config['picture']['cntdwn_time']);
        self::assertFalse($this->panel()->forKiosk()['held']);
        $s = $this->panel()->forOperator()['settings']['picture.cntdwn_time'];
        self::assertSame(8, $s['value']);
        self::assertNull($s['held']);
        self::assertEquals(200.0, $s['active_since']);
        // Nothing held: the next safe moment changes nothing.
        self::assertFalse($this->panel()->applyHeld(300.0));
    }

    public function testChangingBackBeforeTheSafeMomentLeavesNothingHeld(): void
    {
        $this->panel()->change(['picture.take_frame' => true], false, 'b', 1.0);
        $this->panel()->change(['picture.take_frame' => false], false, 'b', 2.0);
        self::assertFalse($this->panel()->forKiosk()['held']);
        self::assertCount(2, $this->store->entries(0.0));
    }

    public function testPrintingAndMailOffActAtOnce(): void
    {
        $this->panel()->change(['print.allowed' => false], false, 'b', 1.0);
        self::assertFalse($this->panel()->printAllowed());
        self::assertFalse($this->panel()->forKiosk()['held']);
        $this->panel()->change(['print.allowed' => true], false, 'b', 2.0);
        self::assertTrue($this->panel()->printAllowed());

        $this->panel()->change(['mail.enabled' => false], false, 'b', 3.0);
        self::assertFalse($this->panel()->mailAllowed());
        self::assertTrue($this->config['mail']['enabled'], 'the configuration follows at the safe moment');
        $s = $this->panel()->forOperator()['settings']['mail.enabled'];
        self::assertFalse($s['value']);
        self::assertNull($s['held']);
        self::assertEquals(3.0, $s['active_since']);
        $this->panel()->applyHeld(4.0);
        self::assertFalse($this->config['mail']['enabled']);
        self::assertFalse($this->panel()->mailAllowed());
        // Later switched on in the admin panel: the panel's old "off" must not stay in the way.
        $this->config['mail']['enabled'] = true;
        self::assertTrue($this->panel()->mailAllowed());
    }

    public function testMailOnAgainBeforeTheSafeMoment(): void
    {
        $this->panel()->change(['mail.enabled' => false], false, 'b', 1.0);
        $this->panel()->change(['mail.enabled' => true], false, 'b', 2.0);
        self::assertTrue($this->panel()->mailAllowed());
        self::assertFalse($this->panel()->forKiosk()['held']);
    }

    public function testInvalidValuesChangeNothing(): void
    {
        foreach ([['picture.cntdwn_time' => 11], ['picture.cntdwn_time' => '8'], ['picture.enabled' => 1], ['login.enabled' => false], []] as $changes) {
            self::assertSame('invalid', $this->panel()->change($changes, true, 'b', 1.0));
        }
        // One bad value: none of the changes.
        self::assertSame('invalid', $this->panel()->change(['qr.enabled' => false, 'x.y' => true], true, 'b', 1.0));
        self::assertFalse($this->panel()->forKiosk()['held']);
    }

    public function testNoWayToStartAPhotoNeedsAConfirmation(): void
    {
        $this->panel()->change(['collage.enabled' => false], false, 'b', 1.0);
        self::assertSame('no-photo', $this->panel()->change(['picture.enabled' => false], false, 'b', 2.0));
        self::assertNull($this->panel()->forOperator()['settings']['picture.enabled']['held']);
        self::assertNull($this->panel()->change(['picture.enabled' => false], true, 'b', 3.0));
        self::assertFalse($this->panel()->forOperator()['settings']['picture.enabled']['held']);
        self::assertSame('no-buttons', $this->panel()->change(['button.force_buzzer' => true], false, 'b', 4.0));
        // A change that makes it no worse asks nothing.
        self::assertNull($this->panel()->change(['picture.cntdwn_time' => 3], false, 'b', 5.0));
    }

    public function testPauseStartsAtTheSafeMomentAndEndsAtOnce(): void
    {
        $this->panel()->pause(true, 'b', 1.0);
        self::assertFalse($this->panel()->paused());
        self::assertTrue($this->panel()->forKiosk()['held']);
        self::assertFalse($this->panel()->applyHeld(2.0), 'a pause alone needs no page load');
        self::assertTrue($this->panel()->paused());
        $this->panel()->pause(false, 'b', 3.0);
        self::assertFalse($this->panel()->paused());
        $this->panel()->pause(true, 'b', 4.0);
        $this->panel()->pause(false, 'b', 5.0);
        self::assertFalse($this->panel()->forKiosk()['held']);
    }

    public function testBackToEventStart(): void
    {
        self::assertFalse($this->panel()->backToEventStart('b', 1.0));
        $this->panel()->storeEventStart(10.0);
        $this->config['login'] = ['enabled' => true];
        $this->panel()->change(['picture.cntdwn_time' => 8, 'qr.enabled' => false, 'print.allowed' => false], false, 'b', 11.0);
        $this->panel()->applyHeld(12.0);
        self::assertTrue($this->panel()->backToEventStart('b', 13.0));
        self::assertTrue($this->panel()->printAllowed());
        self::assertSame(8, $this->config['picture']['cntdwn_time'], 'held until the safe moment');
        $this->panel()->applyHeld(14.0);
        self::assertSame(5, $this->config['picture']['cntdwn_time']);
        self::assertTrue($this->config['qr']['enabled']);
        self::assertSame(['enabled' => true], $this->config['login']);
    }

    public function testLogKeepsOldAndNewSinceEventStart(): void
    {
        $this->panel()->change(['qr.enabled' => false], false, 'before', 5.0);
        $this->panel()->storeEventStart(10.0);
        $this->panel()->change(['picture.cntdwn_time' => 7], false, 'phone 192.0.2.1', 11.0);
        $log = $this->panel()->forOperator()['log'];
        self::assertSame(['setting', 'event-start'], array_column($log, 'what'));
        self::assertSame([5, 7, 'phone 192.0.2.1'], [$log[0]['old'], $log[0]['new'], $log[0]['browser']]);
    }

    public function testKioskScreen(): void
    {
        $k = new KioskScreen($this->store);
        self::assertTrue($k->current(100.0)['gone']);
        self::assertTrue($k->report('result', 100.0));
        self::assertTrue($k->report('result', 104.0));
        self::assertFalse($k->report('<b>', 105.0));
        $c = $k->current(110.0);
        self::assertSame([false, 'Ergebnisseite'], [$c['gone'], $c['text']]);
        self::assertEquals(100.0, $c['since']);
        self::assertSame('Booth-Bildschirm antwortet nicht', $k->current(104.0 + KioskScreen::T_KIOSK_GONE + 0.1)['text']);
    }

    public function testOnlyTheBoothItselfIsTheKiosk(): void
    {
        putenv('BOOTH_KIOSK_ADDR');
        self::assertTrue(KioskScreen::isKiosk(['REMOTE_ADDR' => '127.0.0.1']));
        self::assertTrue(KioskScreen::isKiosk(['REMOTE_ADDR' => '::1']));
        self::assertTrue(KioskScreen::isKiosk(['REMOTE_ADDR' => '192.0.2.5', 'SERVER_ADDR' => '192.0.2.5']));
        self::assertFalse(KioskScreen::isKiosk(['REMOTE_ADDR' => '192.0.2.9', 'SERVER_ADDR' => '192.0.2.5']));
        self::assertFalse(KioskScreen::isKiosk([]));
    }

    private function usbDevice(string $port, string $vendor, string $class): void
    {
        mkdir($this->dir . '/usb/' . $port, 0775, true);
        mkdir($this->dir . '/usb/' . $port . ':1.0');
        file_put_contents($this->dir . '/usb/' . $port . '/idVendor', $vendor . "\n");
        file_put_contents($this->dir . '/usb/' . $port . ':1.0/bInterfaceClass', $class . "\n");
    }

    public function testUsbTellsPrinterAndCameraApart(): void
    {
        self::assertSame(['printer' => null, 'camera' => null], LaptopStatus::usb($this->dir . '/usb'));
        $this->usbDevice('1-1', '8087', 'e0');
        self::assertSame(['printer' => false, 'camera' => false], LaptopStatus::usb($this->dir . '/usb'));
        // Both are Canon: only the camera has the still image interface.
        $this->usbDevice('1-2', '04a9', '06');
        self::assertSame(['printer' => false, 'camera' => true], LaptopStatus::usb($this->dir . '/usb'));
        $this->usbDevice('1-3', '04a9', '07');
        self::assertSame(['printer' => true, 'camera' => true], LaptopStatus::usb($this->dir . '/usb'));
    }

    public function testPowerFromTheWatchElseFromTheKernel(): void
    {
        $file = $this->dir . '/power.json';
        file_put_contents($file, '{"mains": false, "charge": 71, "updated": 1000}');
        self::assertSame(['mains' => false, 'charge' => 71], LaptopStatus::power(1010, $file, $this->dir . '/none'));
        self::assertSame(['mains' => null, 'charge' => null], LaptopStatus::power(2000, $file, $this->dir . '/none'));
        mkdir($this->dir . '/ps/AC', 0775, true);
        mkdir($this->dir . '/ps/BAT0');
        file_put_contents($this->dir . '/ps/AC/type', "Mains\n");
        file_put_contents($this->dir . '/ps/AC/online', "1\n");
        file_put_contents($this->dir . '/ps/BAT0/type', "Battery\n");
        file_put_contents($this->dir . '/ps/BAT0/capacity', "88\n");
        self::assertSame(['mains' => true, 'charge' => 88], LaptopStatus::power(2000, $file, $this->dir . '/ps'));
    }

    public function testInternetProbe(): void
    {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        self::assertNotFalse($server);
        $name = (string) stream_socket_get_name($server, false);
        $probe = new InternetProbe($name);
        $watch = new PanelWatch($this->store, $probe, $this->dir . '/usb');
        for ($i = 0; $i < 50 && $probe->reachable === null; $i++) {
            $watch->step(100.0 + $i / 10);
            usleep(10_000);
        }
        self::assertTrue($probe->reachable);
        $watch->step(120.0);
        self::assertTrue($this->store->read('laptop')['internet']);
        fclose($server);
        $probe->targets($name);
        $probe->reachable = null;
        for ($i = 0; $i < 50 && $probe->reachable === null; $i++) {
            $probe->step(200.0 + $i / 10);
            usleep(10_000);
        }
        self::assertFalse($probe->reachable);
    }

    /** @return Seen */
    private static function fine(): array
    {
        return [
            'kiosk' => ['gone' => false], 'screen' => null, 'busy' => false, 'waiting' => false, 'service' => true,
            'printer' => true, 'camera' => true, 'internet' => true, 'mains' => true, 'charge' => 100, 'disk' => 30.0,
            'supplies' => [], 'paused' => false, 'stuck' => [],
        ];
    }

    public function testProblemsMostUrgentFirst(): void
    {
        self::assertSame([], PanelStatus::problems(self::fine()));
        // What cannot be read is no problem.
        self::assertSame([], PanelStatus::problems(['printer' => null, 'camera' => null, 'internet' => null, 'mains' => null, 'charge' => null, 'disk' => null] + self::fine()));
        $p = PanelStatus::problems(['internet' => false, 'disk' => 9.9, 'waiting' => true, 'screen' => ['text' => 'Papier leer'], 'busy' => true, 'printer' => false, 'supplies' => ['Papier fast leer – noch 2 Blatt']] + self::fine());
        self::assertSame(['Papier leer', 'Papier fast leer – noch 2 Blatt', 'Kein Internet', 'Wenig Speicherplatz: 9,9 GB frei'], array_column($p, 'text'));
        self::assertSame(['error', 'warn', 'warn', 'warn'], array_column($p, 'level'));
        $p = PanelStatus::problems(['supplies' => ['Papier laut Zähler leer – bitte nachfüllen'], 'printer' => false, 'mains' => false] + self::fine());
        self::assertSame(['Drucker aus oder nicht verbunden', 'Akkubetrieb – 100 %', 'Papier laut Zähler leer – bitte nachfüllen'], array_column($p, 'text'));
        self::assertSame(['error'], array_values(array_unique(array_column($p, 'level'))));
    }

    public function testActionsWaitForACopyOnItsWayToPaper(): void
    {
        self::assertFalse(Actions::printing(null));
        self::assertFalse(Actions::printing(['request' => null]));
        $with = static fn (string $phase, ?string $stage): array => ['request' => ['phase' => $phase, 'copies' => $stage === null ? [] : [['stage' => $stage]]]];
        self::assertTrue(Actions::printing($with('printing', null)));
        self::assertTrue(Actions::printing($with('printing', 'LAYER_2')));
        self::assertFalse(Actions::printing($with('printing', 'ERROR')));
        self::assertFalse(Actions::printing($with('printing', 'AWAIT_OPERATOR')));
        self::assertFalse(Actions::printing($with('finished', 'DONE')));
    }

    public function testTodayCountsSinceTheEventStart(): void
    {
        mkdir($this->dir . '/images');
        mkdir($this->dir . '/booth-print');
        foreach (['old' => 900, 'a' => 1100, 'b' => 1200] as $name => $t) {
            touch($this->dir . '/images/' . $name . '.jpg', $t);
        }
        file_put_contents($this->dir . '/booth-print/print.log', '{"t":950,"to":"DONE"}' . "\n" . '{"t":1150.5,"to":"DONE"}' . "\n" . '{"t":1160,"to":"ERROR"}' . "\n");
        file_put_contents($this->dir . '/booth-print/mail-outbox.json', '{"items": [{"queued": 1300}]}');
        mkdir($this->dir . '/booth-upload/jobs/000000000001-a.jpg', 0775, true);
        touch($this->dir . '/booth-upload/jobs/000000000001-a.jpg', 1290);
        $today = new Today($this->dir, $this->store);
        $c = $today->get(1000.0, 1901.0);
        self::assertSame([2, 1, 1200, 1, 1], [$c['photos'], $c['prints'], $c['last_photo'], $c['uploads'], $c['mails']]);
        self::assertSame(['Upload wartet seit 10 min', 'E-Mail wartet seit 10 min'], $c['stuck']);
        self::assertSame(3, $today->get(800.0, 1902.0)['photos'], 'another start is counted again at once');
    }
}

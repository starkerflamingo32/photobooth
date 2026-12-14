<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Service;

use Photobooth\Service\RemoteStorageService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * WebDAV photo upload, FSD §8e: paths, QR source and URL, time limits.
 */
final class RemoteStorageServiceTest extends TestCase
{
    private static function section(array $values = []): array
    {
        return $values + [
            'enabled' => false,
            'useForQr' => false,
            'website' => '',
            'folder' => '',
            'title' => '',
            'urlTemplate' => '%website%/%folder%/%title%',
        ];
    }

    private static function config(bool $ftp, bool $webdav, bool $append = true): array
    {
        return [
            'qr' => ['url' => 'http://booth.local/view.php?image=', 'append_filename' => $append],
            'ftp' => self::section([
                'enabled' => $ftp,
                'useForQr' => $ftp,
                'website' => 'http://ftp.example',
                'folder' => 'booth',
                'title' => 'Event',
            ]),
            'webdav' => self::section([
                'enabled' => $webdav,
                'useForQr' => $webdav,
                'website' => 'https://dav.example/share',
                'folder' => 'photos',
                'title' => 'Hochzeit Anna & Ben',
            ]),
        ];
    }

    public static function providerBaseUri(): array
    {
        return [
            'no path' => ['https://dav.example', 'https://dav.example/'],
            'path without slash' => ['https://cloud.example/remote.php/dav/files/booth', 'https://cloud.example/remote.php/dav/files/booth/'],
            'path with slash' => ['https://cloud.example/remote.php/dav/files/booth/', 'https://cloud.example/remote.php/dav/files/booth/'],
            'several slashes, spaces' => [' http://nas.local:8080/webdav// ', 'http://nas.local:8080/webdav/'],
        ];
    }

    /** T-8e-c: base URI keeps the path and ends in exactly one slash (FR-8e.2). */
    #[DataProvider('providerBaseUri')]
    public function testWebdavBaseUri(string $url, string $expected): void
    {
        $this->assertSame($expected, RemoteStorageService::webdavBaseUri($url));
    }

    /** T-8e-c: storage folder <folder>/<title> as slugs (FR-8e.2). */
    public function testStorageFolder(): void
    {
        $this->assertSame(
            'event-photos/hochzeit-anna-ben-2026',
            RemoteStorageService::buildStorageFolder(self::section(['folder' => 'Event Photos', 'title' => 'Hochzeit Anna & Ben, 2026!']))
        );
    }

    /** T-8e-g: connect 5 s, stall 15 s at 1 byte/s, no total time limit (FR-8e.5). */
    public function testWebdavTimeLimits(): void
    {
        $settings = RemoteStorageService::webdavCurlSettings();
        $this->assertSame(5, $settings[CURLOPT_CONNECTTIMEOUT]);
        $this->assertSame(1, $settings[CURLOPT_LOW_SPEED_LIMIT]);
        $this->assertSame(15, $settings[CURLOPT_LOW_SPEED_TIME]);
        $this->assertArrayNotHasKey(CURLOPT_TIMEOUT, $settings);
        $this->assertArrayNotHasKey(CURLOPT_TIMEOUT_MS, $settings);
    }

    public static function providerQrUrl(): array
    {
        $file = '20260101_120000.jpg';
        $ftp = 'http://ftp.example/booth/event/images/' . $file;
        $webdav = 'https://dav.example/share/photos/hochzeit-anna-ben/images/' . $file;

        return [
            'neither' => [false, false, true, 'http://booth.local/view.php?image=' . $file],
            'FTP only' => [true, false, true, $ftp],
            'WebDAV only' => [false, true, true, $webdav],
            'both: WebDAV' => [true, true, true, $webdav],
            'WebDAV, no file name' => [false, true, false, 'https://dav.example/share/photos/hochzeit-anna-ben'],
            'neither, no file name' => [false, false, false, 'http://booth.local/view.php?image='],
        ];
    }

    /** T-8e-k: QR URL from FTP, WebDAV or qr.url, with and without the file name (FR-8e.7). */
    #[DataProvider('providerQrUrl')]
    public function testQrUrl(bool $ftp, bool $webdav, bool $append, string $expected): void
    {
        $this->assertSame($expected, RemoteStorageService::getQrUrl(self::config($ftp, $webdav, $append), '20260101_120000.jpg'));
    }

    /** T-8e-k: a section that is switched off is no QR source, even with useForQr on (FR-8e.7). */
    public function testQrSourceNeedsEnabled(): void
    {
        $config = self::config(false, false);
        $config['webdav']['useForQr'] = true;
        $config['ftp']['useForQr'] = true;
        $this->assertNull(RemoteStorageService::getQrSection($config));
        $config['ftp']['enabled'] = true;
        $this->assertSame('ftp', RemoteStorageService::getQrSection($config));
        $config['webdav']['enabled'] = true;
        $this->assertSame('webdav', RemoteStorageService::getQrSection($config));
    }

    private static function qr(bool $ftp, bool $webdav): array
    {
        return ['ftp' => ['useForQr' => $ftp], 'webdav' => ['useForQr' => $webdav]];
    }

    public static function providerExclusive(): array
    {
        return [
            'FTP before, WebDAV switched on' => [self::qr(true, false), self::qr(false, true)],
            'WebDAV before, FTP switched on' => [self::qr(false, true), self::qr(true, false)],
            'both before' => [self::qr(true, true), self::qr(false, true)],
            'neither before' => [self::qr(false, false), self::qr(false, true)],
        ];
    }

    /** T-8e-m: a save with both QR switches on keeps the one switched on last, WebDAV if both were on (FR-8e.8). */
    #[DataProvider('providerExclusive')]
    public function testExclusiveQrSourceOnSave(array $old, array $expected): void
    {
        $saved = RemoteStorageService::exclusiveQrSource(self::qr(true, true) + ['other' => ['kept' => 1]], $old);
        $this->assertSame($expected['ftp']['useForQr'], $saved['ftp']['useForQr']);
        $this->assertSame($expected['webdav']['useForQr'], $saved['webdav']['useForQr']);
        $this->assertSame(['kept' => 1], $saved['other']);
    }

    /** T-8e-m: one switch on is saved as it is (FR-8e.8). */
    public function testExclusiveQrSourceOneOn(): void
    {
        $this->assertSame(self::qr(true, false), RemoteStorageService::exclusiveQrSource(self::qr(true, false), self::qr(false, true)));
        $this->assertSame(self::qr(false, true), RemoteStorageService::exclusiveQrSource(self::qr(false, true), self::qr(true, false)));
    }

    /** T-8e-m: with both QR switches on, the QR source is WebDAV (FR-8e.8). */
    public function testQrSourceBothOn(): void
    {
        $this->assertSame('webdav', RemoteStorageService::getQrSection(self::config(true, true)));
    }
}

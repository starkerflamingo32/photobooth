<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Service;

use Photobooth\Service\RemoteStorageService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * WebDAV and FTP photo upload, FSD §8f: paths, QR source and URL, time limits.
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

    private static function config(bool $ftp, bool $webdav, bool $append = true, bool $webpage = true): array
    {
        return [
            'qr' => ['url' => 'http://booth.local/view.php?image=', 'append_filename' => $append],
            'ftp' => self::section([
                'enabled' => $ftp,
                'useForQr' => $ftp,
                'website' => 'http://ftp.example',
                'folder' => 'booth',
                'title' => 'Event',
                'create_webpage' => $webpage,
            ]),
            'webdav' => [
                'enabled' => $webdav,
                'useForQr' => $webdav,
                'website' => 'https://dav.example/photo.php?f=',
                'path' => '2026/Hochzeit Anna & Ben',
                // An older configuration may still hold it; the WebDAV QR ignores it (FR-8f.10).
                'create_webpage' => $webpage,
            ],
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

    /** T-8f-c: base URI keeps the path and ends in exactly one slash (FR-8f.2). */
    #[DataProvider('providerBaseUri')]
    public function testWebdavBaseUri(string $url, string $expected): void
    {
        $this->assertSame($expected, RemoteStorageService::webdavBaseUri($url));
    }

    public static function providerWebdavFolder(): array
    {
        return [
            'empty' => ['', ''],
            'spaces only' => [' ', ''],
            'one level' => ['Hochzeit', 'hochzeit'],
            'two levels, spaces, umlauts' => ['2026/Hochzeit Anna & Jürgen', '2026/hochzeit-anna-jurgen'],
            'leading, trailing, double slashes' => ['/2026//party/', '2026/party'],
            'a level of only punctuation' => ['2026/!!/party', '2026/party'],
            'spaces around levels' => [' 2026 / Party ', '2026/party'],
        ];
    }

    /** T-8f-c: the WebDAV folder: levels as slugs, empty and punctuation-only levels left out (FR-8f.2, FR-8f.14). */
    #[DataProvider('providerWebdavFolder')]
    public function testWebdavFolder(string $path, string $expected): void
    {
        $this->assertSame($expected, RemoteStorageService::buildWebdavFolder($path));
    }

    /** T-8f-c: storage folder <folder>/<title> as slugs, an empty part left out, never n-a (FR-8f.2, FR-8f.14). */
    public function testStorageFolder(): void
    {
        $this->assertSame(
            'event-photos/hochzeit-anna-ben-2026',
            RemoteStorageService::buildStorageFolder(self::section(['folder' => 'Event Photos', 'title' => 'Hochzeit Anna & Ben, 2026!']))
        );
        $this->assertSame('event-photos', RemoteStorageService::buildStorageFolder(self::section(['folder' => 'Event Photos'])));
        $this->assertSame('hochzeit', RemoteStorageService::buildStorageFolder(self::section(['title' => 'Hochzeit'])));
        $this->assertSame('', RemoteStorageService::buildStorageFolder(self::section(['folder' => ' ', 'title' => ''])));
    }

    /** T-8f-g: connect 5 s, stall 15 s at 1 byte/s, no total time limit (FR-8f.5). */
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
        $webdav = 'https://dav.example/photo.php?f=2026/hochzeit-anna-ben/' . $file;

        return [
            'neither' => [false, false, true, 'http://booth.local/view.php?image=' . $file],
            'FTP only' => [true, false, true, $ftp],
            'WebDAV only' => [false, true, true, $webdav],
            'both: WebDAV' => [true, true, true, $webdav],
            'WebDAV, no file name' => [false, true, false, 'https://dav.example/photo.php?f='],
            'neither, no file name' => [false, false, false, 'http://booth.local/view.php?image='],
        ];
    }

    /** T-8f-k: QR source FTP, WebDAV or qr.url, with and without the file name; FTP with its gallery page (FR-8f.7, FR-8f.13). */
    #[DataProvider('providerQrUrl')]
    public function testQrUrl(bool $ftp, bool $webdav, bool $append, string $expected): void
    {
        $this->assertSame($expected, RemoteStorageService::getQrUrl(self::config($ftp, $webdav, $append), '20260101_120000.jpg'));
    }

    public static function providerWebdavQr(): array
    {
        $f = '20260101_120000.jpg';

        return [
            'ends in =' => ['https://example.de/photo.php?f=', '2026/Hochzeit Anna', true, 'https://example.de/photo.php?f=2026/hochzeit-anna/' . $f],
            'ends in /' => ['https://example.de/fotos/', 'Party', true, 'https://example.de/fotos/party/' . $f],
            'ends in neither: one / added' => ['https://example.de/fotos', 'Party', true, 'https://example.de/fotos/party/' . $f],
            'empty path, ends in =' => ['https://example.de/photo.php?f=', '', true, 'https://example.de/photo.php?f=' . $f],
            'empty path, ends in neither' => ['https://example.de/fotos', '', true, 'https://example.de/fotos/' . $f],
            'spaces trimmed' => [' https://example.de/photo.php?f= ', ' 2026 ', true, 'https://example.de/photo.php?f=2026/' . $f],
            'no file name: the Webseite alone' => ['https://example.de/photo.php?f=', '2026/Party', false, 'https://example.de/photo.php?f='],
        ];
    }

    /** T-8f-k: WebDAV QR = Webseite + folder + file name, the slash rule; create_webpage of an older config ignored (FR-8f.7). */
    #[DataProvider('providerWebdavQr')]
    public function testWebdavQrUrl(string $website, string $path, bool $append, string $expected): void
    {
        foreach ([false, true] as $webpage) {
            $config = self::config(false, true, $append, $webpage);
            $config['webdav']['website'] = $website;
            $config['webdav']['path'] = $path;
            $this->assertSame($expected, RemoteStorageService::getQrUrl($config, '20260101_120000.jpg'), $webpage ? 'old create_webpage on' : 'off');
            $this->assertSame($expected, RemoteStorageService::getQrAddress($config, '20260101_120000.jpg'));
        }
    }

    public static function providerFtpQrNoPage(): array
    {
        $file = '20260101_120000.jpg';

        return [
            '?f=' => ['https://example.de/photo.php?f=', true, 'https://example.de/photo.php?f=' . $file],
            'trailing slash' => ['https://example.de/fotos/', true, 'https://example.de/fotos/' . $file],
            'no slash: none added' => ['https://example.de/fotos', true, 'https://example.de/fotos' . $file],
            'spaces trimmed' => [' https://example.de/photo.php?f= ', true, 'https://example.de/photo.php?f=' . $file],
            'no file name' => ['https://example.de/photo.php?f=', false, 'https://example.de/photo.php?f='],
        ];
    }

    /** T-8f-k: FTP, gallery page off: the Webseite exactly as written + the file name (FR-8f.13). */
    #[DataProvider('providerFtpQrNoPage')]
    public function testFtpQrUrlWithoutGalleryPage(string $website, bool $append, string $expected): void
    {
        $config = self::config(true, false, $append, false);
        $config['ftp']['website'] = $website;
        $this->assertSame($expected, RemoteStorageService::getQrUrl($config, '20260101_120000.jpg'));
        $this->assertSame($expected, RemoteStorageService::getQrAddress($config, '20260101_120000.jpg'));
    }

    /** T-8f-aa: a Webseite without https:// is used as written, no host in front (FR-8f.15). */
    public function testQrAddressNeverOnTheBooth(): void
    {
        $file = '20260101_120000.jpg';
        $config = self::config(false, true);
        $config['webdav']['website'] = 'example.de/photo.php?f=';
        $this->assertSame('example.de/photo.php?f=2026/hochzeit-anna-ben/' . $file, RemoteStorageService::getQrAddress($config, $file), 'WebDAV');
        foreach ([false, true] as $webpage) {
            $config = self::config(true, false, true, $webpage);
            $config['ftp']['website'] = 'example.de/photo.php?f=';
            $config['ftp']['folder'] = '';
            $config['ftp']['title'] = '';
            $expected = $webpage ? 'example.de/photo.php?f=/images/' . $file : 'example.de/photo.php?f=' . $file;
            $this->assertSame($expected, RemoteStorageService::getQrAddress($config, $file), $webpage ? 'FTP page on' : 'FTP page off');
            $this->assertStringNotContainsString('localhost', RemoteStorageService::getQrAddress($config, $file));
        }
    }

    public static function providerWebpageUri(): array
    {
        return [
            'both set' => ['booth', 'Event', 'https://x.example/booth/event'],
            'no title' => ['booth', '', 'https://x.example/booth'],
            'no folder' => ['', 'Event', 'https://x.example/event'],
            'neither' => ['', '', 'https://x.example'],
            'folder as slug, as the storage folder' => ['Event Photos', 'Party', 'https://x.example/event-photos/party'],
        ];
    }

    /** T-8f-c: webpage URI without n-a or a double slash for empty parts (FR-8f.14). */
    #[DataProvider('providerWebpageUri')]
    public function testWebpageUriLeavesEmptyPartsOut(string $folder, string $title, string $expected): void
    {
        $this->assertSame($expected, RemoteStorageService::buildWebpageUri(self::section(['website' => 'https://x.example', 'folder' => $folder, 'title' => $title])));
    }

    /** T-8f-c: WebDAV photo paths: the photo only, below the WebDAV folder; never a thumbnail or page (FR-8f.2, FR-8f.10, FR-8f.14). */
    public function testWebdavUploadLayout(): void
    {
        [$image, $thumb] = self::photoFiles();
        $cases = [
            'two levels' => [['path' => '2026/Hochzeit Anna'], ['2026/hochzeit-anna/a.jpg' => 'IMAGE']],
            'nothing set' => [[], ['a.jpg' => 'IMAGE']],
            'old create_webpage on' => [['path' => 'party', 'create_webpage' => true, 'template_location' => __FILE__], ['party/a.jpg' => 'IMAGE']],
        ];
        foreach ($cases as $name => [$values, $expected]) {
            $server = new FakeRemoteStorage($values + ['path' => ''], RemoteStorageService::SECTION_WEBDAV);
            $server->uploadPhoto('a.jpg', $image, $thumb);
            $this->assertSame($expected, $server->files, $name);
        }
        unlink($image);
        unlink($thumb);
    }

    /** T-8f-c: FTP photo paths with the gallery page off and on, with and without a storage folder (FR-8f.13, FR-8f.14). */
    public function testFtpUploadLayout(): void
    {
        [$image, $thumb] = self::photoFiles();
        $cases = [
            'page off' => [['folder' => 'booth', 'title' => 'Event'], ['booth/event/a.jpg' => 'IMAGE']],
            'page off, nothing set' => [[], ['a.jpg' => 'IMAGE']],
            'page on' => [['folder' => 'booth', 'title' => 'Event', 'create_webpage' => true], ['booth/event/images/a.jpg' => 'IMAGE', 'booth/event/thumbs/a.jpg' => 'THUMB']],
            'page on, nothing set' => [['create_webpage' => true], ['images/a.jpg' => 'IMAGE', 'thumbs/a.jpg' => 'THUMB']],
        ];
        foreach ($cases as $name => [$values, $expected]) {
            $server = new FakeRemoteStorage(self::section($values + ['create_webpage' => false, 'template_location' => '/nonexistent']), RemoteStorageService::SECTION_FTP);
            $server->uploadPhoto('a.jpg', $image, $thumb);
            $this->assertSame($expected, $server->files, $name);
        }
        unlink($image);
        unlink($thumb);
    }

    /** @return array{string, string} an image and a thumbnail file with the contents IMAGE and THUMB */
    private static function photoFiles(): array
    {
        $image = (string) tempnam(sys_get_temp_dir(), 'img');
        $thumb = (string) tempnam(sys_get_temp_dir(), 'thumb');
        file_put_contents($image, 'IMAGE');
        file_put_contents($thumb, 'THUMB');

        return [$image, $thumb];
    }

    /** T-8f-o: WebDAV delete removes <WebDAV folder>/<f> only (FR-8f.9). */
    public function testWebdavDelete(): void
    {
        $server = new FakeRemoteStorage(['path' => '2026/Party'], RemoteStorageService::SECTION_WEBDAV);
        $server->files = ['2026/party/a.jpg' => 'x', '2026/party/b.jpg' => 'x'];
        $server->deletePhoto('a.jpg');
        $this->assertSame(['2026/party/b.jpg' => 'x'], $server->files);
    }

    /** T-8f-o: FTP delete finds the photo in either layout (FR-8f.13). */
    public function testFtpDeleteBothLayouts(): void
    {
        $server = new FakeRemoteStorage(self::section(['folder' => 'booth', 'title' => 'Event']), RemoteStorageService::SECTION_FTP);
        $server->files = ['booth/event/a.jpg' => 'x', 'booth/event/images/b.jpg' => 'x', 'booth/event/thumbs/b.jpg' => 'x', 'booth/event/c.jpg' => 'x'];
        $server->deletePhoto('a.jpg');
        $server->deletePhoto('b.jpg');
        $this->assertSame(['booth/event/c.jpg' => 'x'], $server->files);
    }

    /** T-8f-k: a section that is switched off is no QR source, even with useForQr on (FR-8f.7). */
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

    /** T-8f-m: a save with both QR switches on keeps the one switched on last, WebDAV if both were on (FR-8f.8). */
    #[DataProvider('providerExclusive')]
    public function testExclusiveQrSourceOnSave(array $old, array $expected): void
    {
        $saved = RemoteStorageService::exclusiveQrSource(self::qr(true, true) + ['other' => ['kept' => 1]], $old);
        $this->assertSame($expected['ftp']['useForQr'], $saved['ftp']['useForQr']);
        $this->assertSame($expected['webdav']['useForQr'], $saved['webdav']['useForQr']);
        $this->assertSame(['kept' => 1], $saved['other']);
    }

    /** T-8f-m: one switch on is saved as it is (FR-8f.8). */
    public function testExclusiveQrSourceOneOn(): void
    {
        $this->assertSame(self::qr(true, false), RemoteStorageService::exclusiveQrSource(self::qr(true, false), self::qr(false, true)));
        $this->assertSame(self::qr(false, true), RemoteStorageService::exclusiveQrSource(self::qr(false, true), self::qr(true, false)));
    }

    /** T-8f-m: with both QR switches on, the QR source is WebDAV (FR-8f.8). */
    public function testQrSourceBothOn(): void
    {
        $this->assertSame('webdav', RemoteStorageService::getQrSection(self::config(true, true)));
    }
}

/** A server in memory: records what the upload writes and deletes (no FTP or WebDAV connection). */
final class FakeRemoteStorage extends RemoteStorageService
{
    /** @var array<string, string> */
    public array $files = [];

    public function __construct(array $sectionConfig, string $section)
    {
        $this->section = $section;
        $this->config = $sectionConfig;
    }

    public function fileExists(string $location): bool
    {
        return isset($this->files[$location]);
    }

    public function write(string $location, string $contents): void
    {
        $this->files[$location] = $contents;
    }

    public function delete(string $location): void
    {
        unset($this->files[$location]);
    }
}

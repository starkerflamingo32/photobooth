<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Booth\Upload;

use Photobooth\Booth\Upload\HttpsOnlyDavClient;
use Photobooth\Booth\Upload\InsecureWebdav;
use PHPUnit\Framework\TestCase;
use Sabre\HTTP\Request;

/** FSD NFR-15.14: every WebDAV request, a redirected one too, is HTTPS only. */
final class HttpsOnlyDavClientTest extends TestCase
{
    /** @return array<int, mixed> */
    private function settings(string $url): array
    {
        $client = new HttpsOnlyDavClient(['baseUri' => 'https://dav.example/']);
        $m = new \ReflectionMethod($client, 'createCurlSettingsArray');

        /** @var array<int, mixed> */
        return $m->invoke($client, new Request('PUT', $url, [], 'x'));
    }

    public function testHttpsRequestOnlyAllowsHttps(): void
    {
        $s = $this->settings('https://dav.example/dav/a.jpg');
        $this->assertSame(CURLPROTO_HTTPS, $s[CURLOPT_PROTOCOLS]);
        $this->assertSame(CURLPROTO_HTTPS, $s[CURLOPT_REDIR_PROTOCOLS]);
        $this->assertFalse($s[CURLOPT_FOLLOWLOCATION]);
    }

    public function testHttpRequestIsRefusedBeforeCurl(): void
    {
        $this->expectException(InsecureWebdav::class);
        $this->expectExceptionMessageMatches('/^redirect to http:\/\/ refused/');
        $this->settings('http://dav.example/dav/a.jpg');
    }
}

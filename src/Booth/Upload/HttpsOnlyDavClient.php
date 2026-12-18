<?php

declare(strict_types=1);

namespace Photobooth\Booth\Upload;

use Photobooth\Service\RemoteStorageService;
use Sabre\DAV\Client;
use Sabre\HTTP\RequestInterface;

/**
 * Sabre's WebDAV client, HTTPS only (FSD NFR-15.14). Sabre follows redirects itself and sets curl's
 * protocol options to HTTP and HTTPS on every request, after the client's own settings; so every
 * request, a redirected one included, is checked here before curl runs, and both protocol options
 * are set back to HTTPS only.
 */
final class HttpsOnlyDavClient extends Client
{
    /**
     * @return array<int, mixed>
     */
    protected function createCurlSettingsArray(RequestInterface $request): array
    {
        if (!RemoteStorageService::isHttpsUrl($request->getUrl())) {
            throw new InsecureWebdav('redirect to http:// refused, nothing sent (FSD NFR-15.14)');
        }
        $settings = parent::createCurlSettingsArray($request);
        $settings[CURLOPT_PROTOCOLS] = CURLPROTO_HTTPS;
        $settings[CURLOPT_REDIR_PROTOCOLS] = CURLPROTO_HTTPS;
        $settings[CURLOPT_FOLLOWLOCATION] = false;

        return $settings;
    }
}

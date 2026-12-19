<?php

namespace Photobooth\Service;

use League\Flysystem\Filesystem;
use League\Flysystem\FilesystemAdapter;
use League\Flysystem\FilesystemException;
use League\Flysystem\Ftp\FtpAdapter;
use League\Flysystem\Ftp\FtpConnectionOptions;
use League\Flysystem\PhpseclibV3\SftpAdapter;
use League\Flysystem\PhpseclibV3\SftpConnectionProvider;
use League\Flysystem\UnableToListContents;
use League\Flysystem\UnableToReadFile;
use League\Flysystem\UnixVisibility\PortableVisibilityConverter;
use League\Flysystem\WebDAV\WebDAVAdapter;
use Photobooth\Booth\Upload\HttpsOnlyDavClient;
use Photobooth\Booth\Upload\InsecureWebdav;
use Photobooth\Enum\RemoteStorageTypeEnum;
use Photobooth\Logger\NamedLogger;
use Photobooth\Utility\ArrayUtility;
use Photobooth\Utility\PathUtility;
use Photobooth\Utility\SlugUtility;

/**
 * Upload of new photos to a remote server: upstream's FTP/SFTP upload
 * (config section `ftp`) and the booth's WebDAV upload (section `webdav`,
 * booth FSD §8f). One instance per section, see getInstance().
 */
class RemoteStorageService
{
    public const SECTION_FTP = 'ftp';
    public const SECTION_WEBDAV = 'webdav';

    /** WebDAV: give up connecting after this many seconds (FSD §8f, T_webdav_connect). */
    public const WEBDAV_CONNECT_TIMEOUT = 5;
    /** WebDAV: give up a request that moved no data for this many seconds (FSD §8f, T_webdav_stall). */
    public const WEBDAV_STALL_TIMEOUT = 15;

    protected array $config;
    protected NamedLogger $logger;
    protected Filesystem $filesystem;
    protected string $section;

    public function __construct(string $section = self::SECTION_FTP, ?array $sectionConfig = null)
    {
        $this->section = $section;
        $this->config = $sectionConfig ?? ConfigurationService::getInstance()->getConfiguration()[$section];
        $this->logger = LoggerService::getInstance()->getLogger('remotestorage');
        $this->filesystem = new Filesystem($this->getAdapter($this->config));
    }

    public function getSection(): string
    {
        return $this->section;
    }

    /**
     * Which upload the QR codes point to (FSD FR-8f.7, FR-8f.8): `webdav` while
     * WebDAV is on and used for the QR, else `ftp` while FTP is on and used for
     * the QR, else null (the plain `qr.url`). WebDAV wins when both are set.
     */
    public static function getQrSection(array $config): ?string
    {
        if (($config['webdav']['enabled'] ?? false) && ($config['webdav']['useForQr'] ?? false)) {
            return self::SECTION_WEBDAV;
        }
        if (($config['ftp']['enabled'] ?? false) && ($config['ftp']['useForQr'] ?? false)) {
            return self::SECTION_FTP;
        }

        return null;
    }

    /**
     * The URL a QR code for photo $filename encodes (result screen, gallery,
     * print): from the upload of getQrSection(), else `qr.url`; with
     * `qr.append_filename` the file name is appended.
     */
    public static function getQrUrl(array $config, string $filename): string
    {
        $url = (string) $config['qr']['url'];
        $section = self::getQrSection($config);
        if ($section === self::SECTION_WEBDAV) {
            return self::webdavQrUrl($config['webdav'], $filename, (bool) $config['qr']['append_filename']);
        }
        if ($section !== null && !($config[$section]['create_webpage'] ?? false)) {
            // Booth (FSD FR-8f.13, FR-8f.15): FTP without the gallery page, the Webseite exactly as written followed
            // by the file name (e.g. https://example.de/photo.php?f=<f>): no slash, folder or images/ added.
            $url = trim((string) $config[$section]['website']);
        } elseif ($section !== null) {
            $url = self::buildWebpageUri($config[$section]);
            if ($config['qr']['append_filename']) {
                $url .= '/images/';
            }
        }
        if ($config['qr']['append_filename']) {
            $url .= $filename;
        }

        return $url;
    }

    /**
     * WebDAV QR (FSD FR-8f.7): the Webseite as written, then the WebDAV folder and `/` (when set), then the file
     * name; one `/` after the Webseite only when it ends in neither `/` nor `=` (e.g. photo.php?f=). Without
     * $appendFilename the Webseite alone.
     */
    public static function webdavQrUrl(array $webdavConfig, string $filename, bool $appendFilename): string
    {
        $website = trim((string) $webdavConfig['website']);
        if (!$appendFilename) {
            return $website;
        }
        $rest = self::joinPath(self::buildWebdavFolder((string) ($webdavConfig['path'] ?? '')), $filename);
        $separator = $website === '' || str_ends_with($website, '/') || str_ends_with($website, '=') ? '' : '/';

        return $website . $separator . $rest;
    }

    /**
     * The WebDAV folder below `webdav.url` (FSD §8f terms, FR-8f.14): the levels of `webdav.path` split at `/`,
     * each as a slug; empty levels (and levels of only punctuation) left out; '' for none.
     */
    public static function buildWebdavFolder(string $path): string
    {
        $levels = [];
        foreach (explode('/', $path) as $level) {
            $slug = self::slugOrEmpty($level);
            if ($slug !== '' && $slug !== 'n-a') {
                $levels[] = $slug;
            }
        }

        return implode('/', $levels);
    }

    /**
     * The address a QR code of photo $filename encodes, absolute (result screen, gallery, print). From an
     * upload it is getQrUrl() exactly as built (FSD FR-8f.15: never the booth's host in front, also for a
     * Webseite without https://); upstream's own `qr.url` is made absolute on the booth as before.
     */
    public static function getQrAddress(array $config, string $filename): string
    {
        $url = self::getQrUrl($config, $filename);

        return self::getQrSection($config) !== null ? $url : PathUtility::getPublicPath($url, true);
    }

    /**
     * Admin panel save (FR-8f.8): at most one of `ftp.useForQr` and
     * `webdav.useForQr` stays on. With both on in $new, the one that was off
     * in $old (switched on now) stays on; if both were on before, WebDAV's.
     */
    public static function exclusiveQrSource(array $new, array $old): array
    {
        if (!empty($new['ftp']['useForQr']) && !empty($new['webdav']['useForQr'])) {
            $ftpIsNew = empty($old['ftp']['useForQr']) && !empty($old['webdav']['useForQr']);
            $new[$ftpIsNew ? self::SECTION_WEBDAV : self::SECTION_FTP]['useForQr'] = false;
        }

        return $new;
    }

    /**
     * Upload photo $filename to this section's server (FSD FR-8f.2, FR-8f.13): straight into the storage
     * folder; only with the gallery page on, upstream's images/ + thumbs/ layout with the thumbnail, and
     * the page itself.
     */
    public function uploadPhoto(string $filename, string $imageFile, string $thumbFile): void
    {
        // WebDAV (FSD FR-8f.2, FR-8f.10): the photo only, never a thumbnail or page.
        if ($this->section === self::SECTION_WEBDAV || !$this->config['create_webpage']) {
            $this->write($this->remotePath($filename), (string) file_get_contents($imageFile));
            return;
        }
        $this->write($this->remotePath('images/' . $filename), (string) file_get_contents($imageFile));
        $this->write($this->remotePath('thumbs/' . $filename), (string) file_get_contents($thumbFile));
        $this->createWebpage();
    }

    /** Delete photo $filename from this section's server (WebDAV: FSD FR-8f.9; FTP: either layout, FR-8f.13). */
    public function deletePhoto(string $filename): void
    {
        // delete() skips a path that does not exist.
        $paths = $this->section === self::SECTION_WEBDAV
            ? [$this->remotePath($filename)]
            : self::photoPaths($this->getStorageFolder(), $filename);
        foreach ($paths as $path) {
            $this->delete($path);
        }
    }

    /** Every place an FTP photo $filename can be in below $storage: straight in, images/, thumbs/ (FSD FR-8f.13). */
    public static function photoPaths(string $storage, string $filename): array
    {
        return array_map(fn (string $p): string => self::joinPath($storage, $p), [$filename, 'images/' . $filename, 'thumbs/' . $filename]);
    }

    /** $path below this section's storage folder. */
    public function remotePath(string $path): string
    {
        return self::joinPath($this->getStorageFolder(), $path);
    }

    /** $storage/$path, or $path alone when there is no storage folder (FSD FR-8f.14). */
    public static function joinPath(string $storage, string $path): string
    {
        return $storage === '' ? $path : $storage . '/' . $path;
    }

    public function createWebpage(): void
    {
        // The page is written once (FSD FR-8f.10). Upstream checked for config.php,
        // which is never written, and so uploaded the page again with every photo.
        if ($this->fileExists($this->remotePath('index.php')) && $this->fileExists($this->remotePath('config.inc.php'))) {
            return;
        }

        $templateLocation = PathUtility::getAbsolutePath($this->config['template_location']);
        if (!file_exists($templateLocation)) {
            return;
        }

        $config = ConfigurationService::getInstance()->getConfiguration();
        $languageService = LanguageService::getInstance();

        $parameters = [
            'meta' => [
                'sitename' => 'Photobooth',
                'lang' => $config['ui']['language'],
                'title' => htmlentities($this->config['title']),
                'max-age' => 60,
            ],
            'paths' => [
                'images' => 'images',
                'thumbs' => 'thumbs',
            ],
            'files' => [
                'download_prefix' => SlugUtility::create($this->config['title']),
            ],
            'labels' => [
                'close' => $languageService->translate('close'),
                'share' => $languageService->translate('shareMessage'),
                'download' => $languageService->translate('download'),
                'download_confirmation_images' => $languageService->translate('download_confirmation_images'),
            ],
            'theme' => [
                '--primary-color' => $config['colors']['primary'],
                '--secondary-color' => $config['colors']['secondary'],
                // Booth: upstream read colors.button_font, a key that moved to fonts.button_font_color; the PHP
                // warning broke the upload's JSON answer. Was patched by photobooth-setup's install (a local
                // change on the laptop); fixed here, the install's sed now finds nothing to change.
                '--button-font-color' => $config['fonts']['button_font_color'] ?? '#ffffff',
                '--font-color' => $config['colors']['font'],
            ]
        ];

        $this->write($this->remotePath('config.inc.php'), "<?php\n\nreturn " . ArrayUtility::export($parameters) . ";\n");
        $this->write($this->remotePath('index.php'), (string) file_get_contents($templateLocation));
    }

    public function getWebpageUri(): string
    {
        return self::buildWebpageUri($this->config);
    }

    /**
     * `urlTemplate` with %website%, %folder% and %title% (as slug) of a section's config. An empty folder
     * or title is left out with its slash (FSD FR-8f.14: no n-a, no double slash).
     */
    public static function buildWebpageUri(array $sectionConfig): string
    {
        $template = (string) $sectionConfig['urlTemplate'];
        $template = str_replace('%website%', trim((string) $sectionConfig['website']), $template);
        $template = str_replace('%folder%', self::slugOrEmpty((string) $sectionConfig['folder']), $template);
        $template = str_replace('%title%', self::slugOrEmpty((string) $sectionConfig['title']), $template);
        // Slashes left by an empty part (not the two after a scheme), and one at the end.
        $template = (string) preg_replace('#(?<!:)/{2,}#', '/', $template);

        return rtrim($template, '/');
    }

    /** The slug of $part, or '' when it is empty (upstream's slug would be n-a). */
    private static function slugOrEmpty(string $part, bool $slug = true): string
    {
        $part = trim($part);
        if ($part === '') {
            return '';
        }
        return $slug ? SlugUtility::create($part) : $part;
    }

    /** WebDAV: the WebDAV folder (FSD §8f terms); FTP: the storage folder below its base folder. */
    public function getStorageFolder(): string
    {
        return $this->section === self::SECTION_WEBDAV
            ? self::buildWebdavFolder((string) ($this->config['path'] ?? ''))
            : self::buildStorageFolder($this->config);
    }

    /**
     * `<folder>/<title>` (both as slugs) of a section's config, below the base folder; an empty part is left
     * out, none set gives '' (FSD FR-8f.14; upstream made each empty part n-a).
     */
    public static function buildStorageFolder(array $sectionConfig): string
    {
        $parts = array_filter([self::slugOrEmpty((string) ($sectionConfig['folder'] ?? '')), self::slugOrEmpty((string) ($sectionConfig['title'] ?? ''))], fn (string $p): bool => $p !== '');

        return implode('/', $parts);
    }

    public function fileExists(string $location): bool
    {
        return $this->filesystem->fileExists($location);
    }

    public function write(string $location, string $contents): void
    {
        $this->logger->debug('Uploading...', [$location]);
        $this->filesystem->write($location, $contents);
    }

    public function delete(string $location): void
    {
        $this->logger->debug('Deleting...', [$location]);
        if ($this->fileExists($location)) {
            $this->filesystem->delete($location);
        }
    }

    public function testConnection(): bool
    {
        $this->logger->debug('Testing upload connection.', ['section' => $this->section]);
        try {
            $files = [];
            // WebDAV: the server URL itself (URL and login); the folder below it is created by the first
            // upload (FSD FR-8f.6). The adapter has no prefix, so this lists the URL.
            $filesystem = $this->filesystem;
            $contents = $filesystem->listContents('/', false);
            foreach ($contents as $object) {
                $files[] = $object->path();
            }
            $this->logger->debug('Connection established.', [$files]);
            return true;
        } catch (FilesystemException | UnableToListContents | UnableToReadFile | InsecureWebdav $exception) {
            $this->logger->error('Connection failed.', ['exception' => $exception->getMessage()]);
        }

        return false;
    }

    protected function getAdapter(array $config): FilesystemAdapter
    {
        if ($this->section === self::SECTION_WEBDAV) {
            return $this->getAdapterForWebdav($config);
        }

        /** @var RemoteStorageTypeEnum $type */
        $type = $config['type'];

        return match ($type) {
            RemoteStorageTypeEnum::FTP => $this->getAdapterForFtp($config),
            RemoteStorageTypeEnum::SFTP => $this->getAdapterForSftp($config),
        };
    }

    protected function getAdapterForFtp(array $config): FtpAdapter
    {
        return new FtpAdapter(
            FtpConnectionOptions::fromArray([
                'host' => $config['baseURL'],
                'root' => '/' . $config['baseFolder'],
                'username' => $config['username'],
                'password' => $config['password'],
                'port' => $config['port'],
            ])
        );
    }

    protected function getAdapterForSftp(array $config): SftpAdapter
    {
        return new SftpAdapter(
            SftpConnectionProvider::fromArray([
                'host' => $config['baseURL'],
                'username' => $config['username'],
                'password' => $config['password'],
                'port' => $config['port']
            ]),
            '/' . $config['baseFolder'],
            PortableVisibilityConverter::fromArray([
                'file' => [
                    'public' => 0664,
                    'private' => 0664,
                ],
                'dir' => [
                    'public' => 0775,
                    'private' => 0775,
                ],
            ])
        );
    }

    /**
     * WebDAV server from one URL (scheme, host, port, path), e.g.
     * https://cloud.example.com/remote.php/dav/files/booth/; paths (the WebDAV folder, FSD §8f) are relative
     * to it. Basic or Digest login when a username is set.
     */
    protected function getAdapterForWebdav(array $config): WebDAVAdapter
    {
        // Booth (FSD NFR-15.14): HTTPS only; nothing is sent to another address, not even the login.
        if (!self::isHttpsUrl((string) $config['url'])) {
            throw new InsecureWebdav('WebDAV address is not https://, nothing sent (FSD NFR-15.14)');
        }
        $settings = ['baseUri' => self::webdavBaseUri((string) $config['url'])];
        if ((string) $config['username'] !== '') {
            $settings['userName'] = (string) $config['username'];
            $settings['password'] = (string) $config['password'];
        }
        $client = new HttpsOnlyDavClient($settings);
        foreach (self::webdavCurlSettings() as $option => $value) {
            $client->addCurlSetting($option, $value);
        }

        return new WebDAVAdapter($client);
    }

    /**
     * Time limits of every WebDAV request (FR-8f.5): connecting at most
     * WEBDAV_CONNECT_TIMEOUT; a request that moved no data for
     * WEBDAV_STALL_TIMEOUT ends. No total limit: a slow but moving upload
     * (event LTE) is not cut off.
     *
     * Booth (FSD NFR-15.14, NFR-15.15): curl speaks only HTTPS (HttpsOnlyDavClient also refuses a
     * redirect to http://, which sabre follows itself), and always checks the certificate against the system's
     * authorities and the host name. No setting turns this off.
     *
     * @return array<int, int|string|bool>
     */
    public static function webdavCurlSettings(): array
    {
        return [
            CURLOPT_CONNECTTIMEOUT => self::WEBDAV_CONNECT_TIMEOUT,
            CURLOPT_LOW_SPEED_LIMIT => 1,
            CURLOPT_LOW_SPEED_TIME => self::WEBDAV_STALL_TIMEOUT,
            CURLOPT_PROTOCOLS_STR => 'https',
            CURLOPT_REDIR_PROTOCOLS_STR => 'https',
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ];
    }

    /** An address that starts with https:// and names a host (FSD NFR-15.14, NFR-15.16). */
    public static function isHttpsUrl(string $url): bool
    {
        return (bool) preg_match('#^https://[^/\s]+#i', trim($url));
    }

    /**
     * Why a WebDAV failure was a refusal of an insecure connection (FSD NFR-15.14, NFR-15.15): the
     * address, a redirect to another protocol, or the server's certificate or TLS. Null for every
     * other failure (FR-8f.4: an ERROR).
     */
    public static function webdavRefusal(\Throwable $e): ?string
    {
        for ($x = $e; $x !== null; $x = $x->getPrevious()) {
            if ($x instanceof InsecureWebdav) {
                return str_starts_with($x->getMessage(), 'redirect') ? 'redirect to http:// refused' : 'address not https://';
            }
            $m = $x->getMessage();
            if (preg_match('/protocol "?http"? not supported|unsupported protocol/i', $m)) {
                return 'redirect to http:// refused';
            }
            // curl's words for a certificate it does not accept (self-signed, expired, unknown authority,
            // other host); a TLS timeout is not a refusal (FR-8f.5: an ERROR).
            if (preg_match('/certificate|subject name|issuer/i', $m)) {
                return 'certificate refused: ' . $m;
            }
        }
        return null;
    }

    /**
     * The WebDAV base URI with exactly one trailing slash: relative paths
     * resolve below it (without it, the URL's last folder would be replaced).
     */
    public static function webdavBaseUri(string $url): string
    {
        return rtrim(trim($url), '/') . '/';
    }

    /**
     * The service of a config section: `ftp` (upstream's FTP/SFTP upload,
     * also kept under its upstream key) or `webdav`.
     */
    public static function getInstance(string $section = self::SECTION_FTP): self
    {
        $key = $section === self::SECTION_FTP ? self::class : self::class . ':' . $section;
        if (!isset($GLOBALS[$key])) {
            $GLOBALS[$key] = new self($section);
        }

        return $GLOBALS[$key];
    }
}

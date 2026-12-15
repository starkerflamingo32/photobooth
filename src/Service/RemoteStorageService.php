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
use Photobooth\Enum\RemoteStorageTypeEnum;
use Photobooth\Logger\NamedLogger;
use Photobooth\Utility\ArrayUtility;
use Photobooth\Utility\PathUtility;
use Photobooth\Utility\SlugUtility;
use Sabre\DAV\Client as WebDavClient;

/**
 * Upload of new photos to a remote server: upstream's FTP/SFTP upload
 * (config section `ftp`) and the booth's WebDAV upload (section `webdav`,
 * booth FSD §8e). One instance per section, see getInstance().
 */
class RemoteStorageService
{
    public const SECTION_FTP = 'ftp';
    public const SECTION_WEBDAV = 'webdav';

    /** WebDAV: give up connecting after this many seconds (FSD §8e, T_webdav_connect). */
    public const WEBDAV_CONNECT_TIMEOUT = 5;
    /** WebDAV: give up a request that moved no data for this many seconds (FSD §8e, T_webdav_stall). */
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
     * Which upload the QR codes point to (FSD FR-8e.7, FR-8e.8): `webdav` while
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
     * print): the remote webpage of getQrSection(), else `qr.url`; with
     * `qr.append_filename` the file name is appended (remote: under images/).
     */
    public static function getQrUrl(array $config, string $filename): string
    {
        $url = (string) $config['qr']['url'];
        $section = self::getQrSection($config);
        if ($section !== null) {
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
     * Admin panel save (FR-8e.8): at most one of `ftp.useForQr` and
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

    /** Upload photo $filename and its thumbnail (and the webpage, if set) to this section's server. */
    public function uploadPhoto(string $filename, string $imageFile, string $thumbFile): void
    {
        $this->write($this->getStorageFolder() . '/images/' . $filename, (string) file_get_contents($imageFile));
        $this->write($this->getStorageFolder() . '/thumbs/' . $filename, (string) file_get_contents($thumbFile));
        if ($this->config['create_webpage']) {
            $this->createWebpage();
        }
    }

    /** Delete photo $filename and its thumbnail from this section's server. */
    public function deletePhoto(string $filename): void
    {
        $this->delete($this->getStorageFolder() . '/images/' . $filename);
        $this->delete($this->getStorageFolder() . '/thumbs/' . $filename);
    }

    public function createWebpage(): void
    {
        // The page is written once (FSD FR-8e.10). Upstream checked for config.php,
        // which is never written, and so uploaded the page again with every photo.
        if ($this->fileExists($this->getStorageFolder() . '/index.php') && $this->fileExists($this->getStorageFolder() . '/config.inc.php')) {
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
                '--button-font-color' => $config['colors']['button_font'],
                '--font-color' => $config['colors']['font'],
            ]
        ];

        $this->write($this->getStorageFolder() . '/config.inc.php', "<?php\n\nreturn " . ArrayUtility::export($parameters) . ";\n");
        $this->write($this->getStorageFolder() . '/index.php', (string) file_get_contents($templateLocation));
    }

    public function getWebpageUri(): string
    {
        return self::buildWebpageUri($this->config);
    }

    /** `urlTemplate` with %website%, %folder% and %title% (as slug) of a section's config. */
    public static function buildWebpageUri(array $sectionConfig): string
    {
        $template = (string) $sectionConfig['urlTemplate'];
        $template = str_replace('%website%', $sectionConfig['website'], $template);
        $template = str_replace('%folder%', $sectionConfig['folder'], $template);
        $template = str_replace('%title%', SlugUtility::create($sectionConfig['title']), $template);

        return $template;
    }

    public function getStorageFolder(): string
    {
        return self::buildStorageFolder($this->config);
    }

    /** `<folder>/<title>` (both as slugs) of a section's config, below the base folder. */
    public static function buildStorageFolder(array $sectionConfig): string
    {
        return SlugUtility::create($sectionConfig['folder']) . '/' . SlugUtility::create($sectionConfig['title']);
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
            // WebDAV: the server URL itself (URL and login); the base folder and
            // everything below it are created by the first upload (FSD FR-8e.6).
            $filesystem = $this->section === self::SECTION_WEBDAV
                ? new Filesystem($this->getAdapterForWebdav(['baseFolder' => ''] + $this->config))
                : $this->filesystem;
            $contents = $filesystem->listContents('/', false);
            foreach ($contents as $object) {
                $files[] = $object->path();
            }
            $this->logger->debug('Connection established.', [$files]);
            return true;
        } catch (FilesystemException | UnableToListContents | UnableToReadFile $exception) {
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
     * https://cloud.example.com/remote.php/dav/files/booth/; `baseFolder` is a
     * folder below it. Basic or Digest login when a username is set.
     */
    protected function getAdapterForWebdav(array $config): WebDAVAdapter
    {
        $settings = ['baseUri' => self::webdavBaseUri((string) $config['url'])];
        if ((string) $config['username'] !== '') {
            $settings['userName'] = (string) $config['username'];
            $settings['password'] = (string) $config['password'];
        }
        $client = new WebDavClient($settings);
        foreach (self::webdavCurlSettings() as $option => $value) {
            $client->addCurlSetting($option, $value);
        }

        return new WebDAVAdapter($client, trim((string) $config['baseFolder'], '/'));
    }

    /**
     * Time limits of every WebDAV request (FR-8e.5): connecting at most
     * WEBDAV_CONNECT_TIMEOUT; a request that moved no data for
     * WEBDAV_STALL_TIMEOUT ends. No total limit: a slow but moving upload
     * (event LTE) is not cut off.
     *
     * @return array<int, int>
     */
    public static function webdavCurlSettings(): array
    {
        return [
            CURLOPT_CONNECTTIMEOUT => self::WEBDAV_CONNECT_TIMEOUT,
            CURLOPT_LOW_SPEED_LIMIT => 1,
            CURLOPT_LOW_SPEED_TIME => self::WEBDAV_STALL_TIMEOUT,
        ];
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

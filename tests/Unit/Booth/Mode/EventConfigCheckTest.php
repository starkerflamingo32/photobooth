<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Booth\Mode;

use Photobooth\Booth\Mode\EventConfigCheck;
use PHPUnit\Framework\TestCase;

/**
 * The settings an event needs (FSD FR-8h.10, FR-8h.11, NFR-15.13, NFR-15.14), as bin/booth-config-check reports them.
 */
final class EventConfigCheckTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function good(): array
    {
        return [
            'picture' => ['naming' => 'random'],
            'keying' => ['enabled' => false],
            'video' => ['enabled' => false],
            'filters' => ['enabled' => false],
            'ftp' => ['enabled' => true, 'type' => 'sftp'],
            'webdav' => ['enabled' => true, 'url' => 'https://dav.example/remote.php'],
        ];
    }

    /** @param array<string, mixed> $config */
    private static function missing(array $config): array
    {
        return array_values(array_map(fn (array $l): string => $l['text'], array_filter(EventConfigCheck::run($config), fn (array $l): bool => !$l['ok'])));
    }

    public function testEventConfigPasses(): void
    {
        $this->assertSame([], self::missing(self::good()));
        // As the effective configuration holds it: an enum.
        $config = self::good();
        $config['ftp']['type'] = \Photobooth\Enum\RemoteStorageTypeEnum::SFTP;
        $this->assertSame([], self::missing($config));
        $config['ftp']['type'] = \Photobooth\Enum\RemoteStorageTypeEnum::FTP;
        $this->assertCount(1, self::missing($config));
        $this->assertCount(6, EventConfigCheck::run(self::good()));
    }

    public function testEachRuleReported(): void
    {
        $cases = [
            'photo names' => ['picture', 'naming', 'dateformatted'],
            'chroma keying' => ['keying', 'enabled', true],
            'video' => ['video', 'enabled', true],
            'filters' => ['filters', 'enabled', true],
            'FTP upload' => ['ftp', 'type', 'ftp'],
            'WebDAV upload' => ['webdav', 'url', 'http://dav.example/'],
        ];
        foreach ($cases as $what => [$section, $key, $value]) {
            $config = self::good();
            $config[$section][$key] = $value;
            $missing = self::missing($config);
            $this->assertCount(1, $missing, $what);
            $this->assertStringStartsWith($what . ':', $missing[0]);
        }
    }

    public function testUploadsOffNeedNoType(): void
    {
        $config = self::good();
        $config['ftp'] = ['enabled' => false, 'type' => 'ftp'];
        $config['webdav'] = ['enabled' => false, 'url' => 'http://x/'];
        $this->assertSame([], self::missing($config));
        $this->assertCount(4, EventConfigCheck::run($config));
    }
}

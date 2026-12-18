<?php

declare(strict_types=1);

namespace Photobooth\Booth\Naming;

use Photobooth\Booth\Print\Service\StateStore;

/**
 * Random photo file names (FSD §8h): 16 bytes of the operating system's
 * secure random source as 32 lowercase hex characters (FR-8h.1, FR-8h.2).
 * Nothing time-based (FR-8h.3); no weaker source if random_bytes() fails:
 * its exception goes to the caller, which saves no photo (FR-8h.4). A name
 * whose file already exists is replaced, at most TRIES times (FR-8h.5).
 */
final class SecureName
{
    public const TRIES = 5;

    /** Test stack only: while this file exists in data/booth-print/, the random source fails (FR-8h.4, api/booth/test.php). */
    public const FAIL_FLAG = 'test-random-fail';

    /** @var null|\Closure(int): string Unit tests: replaces random_bytes() (FR-8h.5). */
    public static ?\Closure $source = null;

    /**
     * @param string $dir folder the name must be free in (the images folder for photos)
     * @param string $prefix put in front of the random part (upstream's `<database>_`), part of the free-name check
     * @throws \Random\RandomException when the random source fails
     * @throws \RuntimeException when no free name was found in TRIES tries
     */
    public static function make(string $ext, string $dir, string $prefix = ''): string
    {
        for ($try = 0; $try < self::TRIES; $try++) {
            $name = $prefix . bin2hex(self::bytes(16)) . $ext;
            if (!file_exists($dir . DIRECTORY_SEPARATOR . $name)) {
                return $name;
            }
        }
        throw new \RuntimeException('No free random file name in ' . $dir . ' after ' . self::TRIES . ' tries');
    }

    public static function failFlagPath(): string
    {
        return StateStore::defaultDir() . DIRECTORY_SEPARATOR . self::FAIL_FLAG;
    }

    /** @param int<1, max> $length */
    private static function bytes(int $length): string
    {
        if (self::$source !== null) {
            return (self::$source)($length);
        }
        if (is_file(self::failFlagPath())) {
            throw new \Random\RandomException('Secure random source failed (test hook)');
        }
        return random_bytes($length);
    }
}

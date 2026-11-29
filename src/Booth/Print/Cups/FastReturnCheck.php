<?php

declare(strict_types=1);

namespace Photobooth\Booth\Print\Cups;

use Photobooth\Booth\Print\Service\Process;

/**
 * The startup check of NFR-13.4: does `cups-files.conf` set `FAST_RETURN 0`
 * (NFR-13.2)? On the laptop the file is root:lp 0640 and read through one
 * fixed admin command line (NFR-15.4); in Docker CUPS runs in its own
 * container, which leaves a copy on a shared volume (`$file`).
 */
final class FastReturnCheck
{
    public const OK = 'ok';
    public const MISSING = 'missing';
    public const UNREADABLE = 'unreadable';
    public const SYSTEM_FILE = '/etc/cups/cups-files.conf';

    /** @param list<string> $adminPrefix */
    public function __construct(
        private readonly ?string $file = null,
        private readonly array $adminPrefix = [],
    ) {
    }

    /**
     * The effective FAST_RETURN of a cups-files.conf text: the last
     * `SetEnv FAST_RETURN <value>` line (directive names are case-insensitive
     * in CUPS), or null without one.
     */
    public static function value(string $conf): ?string
    {
        $value = null;
        foreach (preg_split('/\r?\n/', $conf) ?: [] as $line) {
            if (preg_match('/^\s*SetEnv\s+FAST_RETURN\s+(\S+)\s*$/i', $line, $m)) {
                $value = $m[1];
            }
        }
        return $value;
    }

    /** @return array{result: string, source: string, value: ?string, error: ?string} */
    public function run(): array
    {
        if ($this->file !== null && $this->file !== '') {
            $source = $this->file;
            $text = is_readable($this->file) ? file_get_contents($this->file) : false;
            $error = $text === false ? 'cannot read ' . $this->file : null;
        } else {
            $command = array_merge($this->adminPrefix, ['/usr/bin/cat', self::SYSTEM_FILE]);
            $source = implode(' ', $command);
            $r = Process::run($command, 5.0);
            $text = $r['exit'] === 0 ? $r['stdout'] : false;
            $error = $text === false ? trim($r['stderr']) . ' (exit ' . $r['exit'] . ')' : null;
        }
        if ($text === false) {
            return ['result' => self::UNREADABLE, 'source' => $source, 'value' => null, 'error' => $error];
        }
        $value = self::value($text);
        return ['result' => $value === '0' ? self::OK : self::MISSING, 'source' => $source, 'value' => $value, 'error' => null];
    }
}

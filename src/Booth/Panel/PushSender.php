<?php

declare(strict_types=1);

namespace Photobooth\Booth\Panel;

/**
 * Push messages through the notification server on the laptop (FSD FR-12c.25, FR-12c.27). FILE holds the
 * address of its topic, with a name nobody can guess; photobooth-setup writes it. The server passes only a
 * message ID and the hashed topic to the outside. Sent by a child process, so booth-printd's loop goes on.
 */
final class PushSender
{
    public const FILE = '/etc/photobooth-push';
    private const TIMEOUT = 10;

    /** @var list<resource> */
    private array $running = [];

    public function __construct(private readonly string $file)
    {
    }

    public static function fromEnvironment(): self
    {
        return new self(getenv('BOOTH_PUSH_FILE') ?: self::FILE);
    }

    /** The topic's address; null when no notification server is set up. */
    public function url(): ?string
    {
        $url = trim((string) @file_get_contents($this->file));
        return preg_match('#^https?://[^\s/]+/\S+$#', $url) === 1 ? $url : null;
    }

    public function send(string $text): bool
    {
        $url = $this->url();
        if ($url === null) {
            return false;
        }
        // The address goes in through stdin: a command line can be read by every user of the laptop.
        $p = @proc_open(
            ['curl', '--silent', '--max-time', (string) self::TIMEOUT, '--retry', '2', '--output', '/dev/null', '--config', '-'],
            [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
        );
        if (!is_resource($p)) {
            return false;
        }
        $quote = static fn (string $s): string => '"' . addcslashes($s, "\\\"\n\r\t") . '"';
        fwrite($pipes[0], 'url = ' . $quote($url) . "\nheader = \"Title: Fotobox\"\nheader = \"Priority: high\"\ndata-raw = " . $quote($text) . "\n");
        fclose($pipes[0]);
        $this->running[] = $p;
        return true;
    }

    /** Called from the loop: takes the finished ones off the process list. */
    public function step(): void
    {
        $running = [];
        foreach ($this->running as $p) {
            if (proc_get_status($p)['running']) {
                $running[] = $p;
            } else {
                proc_close($p);
            }
        }
        $this->running = $running;
    }
}

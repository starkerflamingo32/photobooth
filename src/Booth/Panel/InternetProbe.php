<?php

declare(strict_types=1);

namespace Photobooth\Booth\Panel;

/**
 * Is the internet reachable (FSD FR-12c.21)? Opens a TCP connection to one of the targets and closes
 * it again; nothing is sent. Never blocks: step() is called from booth-printd's loop.
 */
final class InternetProbe
{
    public const EVERY = 30.0;
    public const TIMEOUT = 5.0;
    /** Public DNS resolvers, by address: a broken name lookup must not stop booth-printd. */
    public const TARGETS = '1.1.1.1:443,9.9.9.9:443';

    /** @var array<int, resource> */
    private array $open = [];
    private float $started = -INF;
    public ?bool $reachable = null;

    public function __construct(private string $targets = self::TARGETS)
    {
    }

    public static function fromEnvironment(): self
    {
        return new self(getenv('BOOTH_NET_PROBE') ?: self::TARGETS);
    }

    public function targets(string $targets): void
    {
        $this->close();
        $this->targets = $targets;
        $this->started = -INF;
    }

    public function step(float $now): void
    {
        if ($this->open !== []) {
            $this->look($now);
            return;
        }
        if ($now - $this->started < self::EVERY) {
            return;
        }
        $this->started = $now;
        foreach (explode(',', $this->targets) as $target) {
            $s = @stream_socket_client('tcp://' . trim($target), $errno, $errstr, self::TIMEOUT, STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT);
            if ($s !== false) {
                stream_set_blocking($s, false);
                $this->open[] = $s;
            }
        }
        if ($this->open === []) {
            $this->reachable = false;
        }
    }

    private function look(float $now): void
    {
        $read = null;
        $write = $this->open;
        $except = null;
        if (@stream_select($read, $write, $except, 0, 0) > 0) {
            foreach ($write as $s) {
                // Writable means connected or refused; only a connected socket has a peer.
                if (stream_socket_get_name($s, true) !== false) {
                    $this->reachable = true;
                    $this->close();
                    return;
                }
                $i = array_search($s, $this->open, true);
                fclose($s);
                if ($i !== false) {
                    unset($this->open[$i]);
                }
            }
        }
        if ($this->open === [] || $now - $this->started > self::TIMEOUT) {
            $this->reachable = false;
            $this->close();
        }
    }

    private function close(): void
    {
        foreach ($this->open as $s) {
            fclose($s);
        }
        $this->open = [];
    }
}

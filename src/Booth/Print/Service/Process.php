<?php

declare(strict_types=1);

namespace Photobooth\Booth\Print\Service;

/**
 * A child process without a shell (argument list, no quoting), started
 * asynchronously so the daemon loop never blocks on it.
 */
final class Process
{
    /** @var resource|null */
    private $proc = null;
    /** @var array<int, resource> */
    private array $pipes = [];
    private string $stdout = '';
    private string $stderr = '';
    private ?int $exit = null;
    private float $startedAt;

    /**
     * @param list<string> $command
     * @param array<string, string>|null $env
     */
    public function __construct(
        public readonly array $command,
        ?array $env = null,
    ) {
        $this->startedAt = microtime(true);
        $proc = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
        if (!is_resource($proc)) {
            $this->exit = 127;
            $this->stderr = 'cannot start ' . ($command[0] ?? '');
            return;
        }
        $this->proc = $proc;
        $this->pipes = $pipes;
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
    }

    /**
     * Run to the end (for short commands like lp or cancel).
     *
     * @param list<string> $command
     * @param array<string, string>|null $env
     * @return array{exit: int, stdout: string, stderr: string}
     */
    public static function run(array $command, float $timeout = 10.0, ?array $env = null): array
    {
        $p = new self($command, $env);
        $end = microtime(true) + $timeout;
        while (!$p->poll()) {
            if (microtime(true) > $end) {
                $p->kill();
                return ['exit' => -1, 'stdout' => $p->stdout(), 'stderr' => $p->stderr() . "\ntimeout"];
            }
            usleep(20000);
        }
        return ['exit' => (int) $p->exit(), 'stdout' => $p->stdout(), 'stderr' => $p->stderr()];
    }

    /** Read what is there; true once the process has ended. */
    public function poll(): bool
    {
        $proc = $this->proc;
        if ($proc === null) {
            return true;
        }
        $this->drain();
        $status = proc_get_status($proc);
        if ($status['running']) {
            return false;
        }
        $this->drain();
        foreach ([1, 2] as $i) {
            fclose($this->pipes[$i]);
        }
        $code = proc_close($proc);
        $this->exit = $status['exitcode'] >= 0 ? $status['exitcode'] : $code;
        $this->proc = null;
        return true;
    }

    public function kill(): void
    {
        if ($this->proc !== null) {
            proc_terminate($this->proc, 9);
            for ($i = 0; $i < 50 && !$this->poll(); $i++) {
                usleep(10000);
            }
            $this->exit ??= -9;
        }
    }

    public function runningFor(): float
    {
        return microtime(true) - $this->startedAt;
    }

    public function exit(): ?int
    {
        return $this->exit;
    }

    public function stdout(): string
    {
        return $this->stdout;
    }

    public function stderr(): string
    {
        return $this->stderr;
    }

    private function drain(): void
    {
        foreach ([1 => 'stdout', 2 => 'stderr'] as $i => $buf) {
            if (isset($this->pipes[$i]) && is_resource($this->pipes[$i])) {
                $chunk = stream_get_contents($this->pipes[$i]);
                if ($chunk !== false) {
                    $this->$buf .= $chunk;
                }
            }
        }
    }
}

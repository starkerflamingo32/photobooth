<?php

declare(strict_types=1);

namespace Photobooth\Booth\Print\Image;

use Photobooth\Booth\Print\Service\Process;

/**
 * The prepared print image of one request (FSD §8b): runs bin/booth-print-image
 * on upstream's print image without blocking the daemon loop, stops it after
 * T_prepare, and says how each copy is sent: the prepared PNG at ppi=300
 * (FR-8b.1), or upstream's print image with fit-to-page (FR-8b.4) and the cause.
 * All copies and resends of the request share one preparation.
 */
final class PrintImage
{
    /** Job options for a prepared image: placed 1:1 (FR-8b.1). */
    public const PREPARED_OPTIONS = ['-o', 'ppi=300'];
    /** Fallback job options, as upstream prints (FR-8b.4). */
    public const UPSTREAM_OPTIONS = ['-o', 'landscape', '-o', 'fit-to-page'];

    public const CAUSE_UNREADABLE = 'unreadable';
    public const CAUSE_TIMEOUT = 'timeout';
    public const CAUSE_FAILED = 'failed';

    private ?Process $process = null;
    private float $startedAt = 0.0;
    private float $doneAt = 0.0;
    private ?bool $ok = null;
    private string $cause = '';
    private string $detail = '';
    /** @var array<string, mixed> the script's report */
    private array $report = [];

    /**
     * @param list<string> $command the script and any leading arguments; the input and output are appended
     */
    public function __construct(
        public readonly string $source,
        public readonly string $target,
        private readonly array $command,
        private readonly float $limit,
        private readonly float $testDelay = 0.0,
        private readonly ?string $testInput = null,
    ) {
    }

    public function start(float $now): void
    {
        if ($this->process !== null || $this->ok !== null) {
            return;
        }
        @unlink($this->target);
        // Test stack only: $testInput makes the preparation read another (unreadable) file (T-8b-c).
        $cmd = array_merge($this->command, [$this->testInput ?? $this->source, $this->target]);
        if ($this->testDelay > 0) {
            $cmd = array_merge($cmd, ['--test-delay', (string) $this->testDelay]);
        }
        $this->startedAt = $now;
        $this->process = new Process($cmd);
        $this->poll($now);
    }

    public function started(): bool
    {
        return $this->process !== null || $this->ok !== null;
    }

    /** True once the result is known (prepared, or fallback with a cause). */
    public function poll(float $now): bool
    {
        if ($this->ok !== null) {
            return true;
        }
        if ($this->process === null) {
            return false;
        }
        if (!$this->process->poll()) {
            if ($now - $this->startedAt <= $this->limit) {
                return false;
            }
            $this->process->kill();
            $this->doneAt = $now;
            $this->fail(self::CAUSE_TIMEOUT, sprintf('no result after %.1f s', $this->limit));
            return true;
        }
        $this->doneAt = $now;
        $exit = $this->process->exit();
        $err = trim($this->process->stderr());
        if ($exit === 0 && is_file($this->target)) {
            $this->ok = true;
            $report = json_decode(trim($this->process->stdout()), true);
            $this->report = is_array($report) ? $report : [];
        } elseif ($exit === 1 && str_starts_with($err, 'unreadable')) {
            $this->fail(self::CAUSE_UNREADABLE, (string) preg_replace('/^unreadable:\s*/', '', $err));
        } else {
            $this->fail(self::CAUSE_FAILED, 'exit ' . $exit . ($err !== '' ? ': ' . self::lastLine($err) : ''));
        }
        $this->process = null;
        return true;
    }

    public function ok(): bool
    {
        return $this->ok === true;
    }

    /** @return array{file: string, options: list<string>} what to send for a copy, once poll() is true */
    public function job(): array
    {
        return $this->ok === true
            ? ['file' => $this->target, 'options' => self::PREPARED_OPTIONS]
            : ['file' => $this->source, 'options' => self::UPSTREAM_OPTIONS];
    }

    public function cause(): string
    {
        return $this->cause;
    }

    public function detail(): string
    {
        return $this->detail;
    }

    /** @return array<string, mixed> */
    public function report(): array
    {
        return $this->report + ['s' => round($this->elapsed(), 2)];
    }

    public function elapsed(): float
    {
        return $this->doneAt - $this->startedAt;
    }

    /** Stop a running preparation (request ended, service stop). */
    public function abandon(): void
    {
        $this->process?->kill();
        $this->process = null;
    }

    private function fail(string $cause, string $detail): void
    {
        $this->ok = false;
        $this->cause = $cause;
        $this->detail = $detail;
        $this->process = null;
    }

    private static function lastLine(string $s): string
    {
        $lines = preg_split('/\R/', $s) ?: [$s];
        return (string) end($lines);
    }
}

<?php

declare(strict_types=1);

namespace Photobooth\Booth\Print\Cups;

use Photobooth\Booth\Print\Service\Process;

/**
 * CUPS status interface (FSD §9): reads queue, printer and job state over
 * IPP, submits jobs with `lp`, and runs the only state-changing commands the
 * print stack uses (`cancel` of its own job, `cupsenable` / `cupsdisable`
 * through the fixed admin prefix, NFR-15.4).
 */
final class CupsClient implements CupsPort
{
    public const JOB_PENDING = 3;
    public const JOB_HELD = 4;
    public const JOB_PROCESSING = 5;
    public const JOB_STOPPED = 6;
    public const JOB_CANCELED = 7;
    public const JOB_ABORTED = 8;
    public const JOB_COMPLETED = 9;

    public const PRINTER_IDLE = 3;
    public const PRINTER_PROCESSING = 4;
    public const PRINTER_STOPPED = 5;

    private readonly string $server;

    /**
     * @param list<string> $adminPrefix e.g. ['sudo', '-n'] on the laptop, [] in Docker
     */
    public function __construct(
        public readonly string $queue = 'selphy',
        ?string $server = null,
        private readonly array $adminPrefix = [],
    ) {
        $this->server = $server ?? self::defaultServer();
    }

    /** CUPS_SERVER, else ServerName from client.conf, else localhost (as the CUPS tools do). */
    public static function defaultServer(): string
    {
        $env = getenv('CUPS_SERVER');
        if (is_string($env) && $env !== '') {
            return $env;
        }
        $conf = @file_get_contents('/etc/cups/client.conf');
        if (is_string($conf) && preg_match('/^\s*ServerName\s+(\S+)/mi', $conf, $m)) {
            return $m[1];
        }
        return 'localhost';
    }

    private function printerUri(): string
    {
        return 'ipp://localhost/printers/' . $this->queue;
    }

    /**
     * @return array{state: int, message: string, reasons: list<string>, accepting: bool}
     */
    public function printer(): array
    {
        $res = $this->ipp(Ipp::GET_PRINTER_ATTRIBUTES, '/printers/' . $this->queue, [
            [Ipp::V_URI, 'printer-uri', [$this->printerUri()]],
            [Ipp::V_KEYWORD, 'requested-attributes', ['printer-state', 'printer-state-message', 'printer-state-reasons', 'printer-is-accepting-jobs']],
        ]);
        $a = self::firstGroup($res, Ipp::TAG_PRINTER);
        return [
            'state' => (int) ($a['printer-state'][0] ?? 0),
            'message' => (string) ($a['printer-state-message'][0] ?? ''),
            'reasons' => array_values(array_map('strval', $a['printer-state-reasons'] ?? [])),
            'accepting' => (bool) ($a['printer-is-accepting-jobs'][0] ?? false),
        ];
    }

    /**
     * @return array{id: int, state: int, message: string, reasons: list<string>}|null
     */
    public function job(int $id): ?array
    {
        $res = $this->ipp(Ipp::GET_JOB_ATTRIBUTES, '/jobs/', [
            [Ipp::V_URI, 'printer-uri', [$this->printerUri()]],
            [Ipp::V_INTEGER, 'job-id', [$id]],
            [Ipp::V_KEYWORD, 'requested-attributes', ['job-id', 'job-state', 'job-printer-state-message', 'job-state-reasons']],
        ]);
        if ($res['status'] >= 0x0400) {
            return null;
        }
        return self::jobFrom(self::firstGroup($res, Ipp::TAG_JOB));
    }

    /**
     * Jobs of the queue CUPS has not finished (pending, held, processing, stopped; FR-9.6).
     *
     * @return list<array{id: int, state: int, message: string, reasons: list<string>}>
     */
    public function unfinishedJobs(): array
    {
        $res = $this->ipp(Ipp::GET_JOBS, '/printers/' . $this->queue, [
            [Ipp::V_URI, 'printer-uri', [$this->printerUri()]],
            [Ipp::V_KEYWORD, 'which-jobs', ['not-completed']],
            [Ipp::V_KEYWORD, 'requested-attributes', ['job-id', 'job-state', 'job-printer-state-message', 'job-state-reasons']],
        ]);
        $jobs = [];
        foreach ($res['groups'] as $g) {
            if ($g['tag'] === Ipp::TAG_JOB) {
                $jobs[] = self::jobFrom($g['attrs']);
            }
        }
        return $jobs;
    }

    /**
     * Submit one copy as its own job (FR-5.11). The options are a fixed list;
     * the file path is one argument, never passed through a shell.
     *
     * @param list<string> $options e.g. ['-o', 'landscape', '-o', 'fit-to-page']
     * @return array{ok: bool, job: ?int, error: string}
     */
    public function submit(string $file, array $options): array
    {
        $r = Process::run(array_merge(['lp', '-d', $this->queue], $options, ['--', $file]), 30.0);
        if ($r['exit'] === 0 && preg_match('/request id is \S+-(\d+)/', $r['stdout'], $m)) {
            return ['ok' => true, 'job' => (int) $m[1], 'error' => ''];
        }
        $error = trim($r['stderr'] !== '' ? $r['stderr'] : $r['stdout']);
        return ['ok' => false, 'job' => null, 'error' => preg_replace('/^lp:\s*/', '', $error) ?? $error];
    }

    /** Cancel our own job (job owner may; FR-6.4 "Foto ist da"). */
    public function cancel(int $job): bool
    {
        return Process::run(['cancel', $this->queue . '-' . $job])['exit'] === 0;
    }

    /**
     * `cancel -a <queue>` (IPP Cancel-Jobs, an admin operation): also jobs
     * other users left, e.g. one sent with lp from a terminal (FR-6.18).
     */
    public function cancelAll(): bool
    {
        return Process::run(array_merge($this->adminPrefix, ['/usr/bin/cancel', '-a', $this->queue]))['exit'] === 0;
    }

    public function enable(): bool
    {
        return Process::run(array_merge($this->adminPrefix, ['/usr/sbin/cupsenable', $this->queue]))['exit'] === 0;
    }

    public function disable(): bool
    {
        return Process::run(array_merge($this->adminPrefix, ['/usr/sbin/cupsdisable', $this->queue]))['exit'] === 0;
    }

    /**
     * @param list<array{0: int, 1: string, 2: list<int|string|bool>}> $attrs
     * @return array{status: int, groups: list<array{tag: int, attrs: array<string, list<mixed>>}>}
     */
    private function ipp(int $op, string $path, array $attrs): array
    {
        $user = function_exists('posix_getpwuid') ? (posix_getpwuid(posix_geteuid())['name'] ?? 'booth') : 'booth';
        $attrs[] = [Ipp::V_NAME, 'requesting-user-name', [(string) $user]];
        return Ipp::decodeResponse(Ipp::post($this->server, $path, Ipp::encodeRequest($op, $attrs)));
    }

    /**
     * @param array{status: int, groups: list<array{tag: int, attrs: array<string, list<mixed>>}>} $res
     * @return array<string, list<mixed>>
     */
    private static function firstGroup(array $res, int $tag): array
    {
        foreach ($res['groups'] as $g) {
            if ($g['tag'] === $tag) {
                return $g['attrs'];
            }
        }
        return [];
    }

    /**
     * @param array<string, list<mixed>> $a
     * @return array{id: int, state: int, message: string, reasons: list<string>}
     */
    private static function jobFrom(array $a): array
    {
        return [
            'id' => (int) ($a['job-id'][0] ?? 0),
            'state' => (int) ($a['job-state'][0] ?? 0),
            'message' => (string) ($a['job-printer-state-message'][0] ?? ''),
            'reasons' => array_values(array_map('strval', $a['job-state-reasons'] ?? [])),
        ];
    }
}

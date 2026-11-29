<?php

declare(strict_types=1);

namespace Photobooth\Booth\Print\Cups;

/**
 * What the print service needs from CUPS (FSD §9). CupsClient is the real
 * one; tests use fakes.
 */
interface CupsPort
{
    /** @return array{state: int, message: string, reasons: list<string>, accepting: bool} */
    public function printer(): array;

    /** @return array{id: int, state: int, message: string, reasons: list<string>}|null */
    public function job(int $id): ?array;

    /** @return list<array{id: int, state: int, message: string, reasons: list<string>}> */
    public function unfinishedJobs(): array;

    /**
     * @param list<string> $options
     * @return array{ok: bool, job: ?int, error: string}
     */
    public function submit(string $file, array $options): array;

    public function cancel(int $job): bool;

    /** Cancel every job in the queue: one fixed admin command line (FR-6.18, NFR-15.4). */
    public function cancelAll(): bool;

    public function enable(): bool;

    public function disable(): bool;
}

<?php

declare(strict_types=1);

namespace Photobooth\Booth\Upload;

/**
 * Background upload of new photos to the FTP and the WebDAV server (FSD §8g.4).
 *
 * The photo request puts a job into the queue (enqueue) and starts the worker
 * bin/booth-upload; it does not wait for the upload (FR-8g.9). The worker
 * uploads the jobs one after another, in the order they were queued
 * (FR-8g.10), and records per photo how each upload ended. The guest pages
 * read that state (qrState) to show the QR placeholder (FR-8g.11–8g.15).
 *
 * Layout below $dir (data/booth-upload, not served by the web server):
 *   jobs/<seq>-<photo>/      job.json, image, thumb (copies: the photo may be
 *                            deleted before its upload, chroma without show_all)
 *   state/<photo>.json       {"qr": section|null, "sections": {section: state}}
 *   seq, worker.lock         sequence counter; one worker at a time
 */
final class UploadQueue
{
    public const PENDING = 'pending';
    public const DONE = 'done';
    public const FAILED = 'failed';
    /** No upload feeds this photo's QR (or nothing is known): show the real QR. */
    public const NONE = 'none';

    /** State files older than this are removed by the worker (seconds). */
    public const KEEP_STATE = 7 * 24 * 3600;

    public function __construct(private readonly string $dir)
    {
    }

    public static function create(string $root): self
    {
        return new self($root . '/data/booth-upload');
    }

    public function dir(): string
    {
        return $this->dir;
    }

    public static function validName(string $photo): bool
    {
        return $photo !== '' && $photo === basename($photo) && preg_match('/^[A-Za-z0-9._-]+$/', $photo) === 1 && $photo[0] !== '.';
    }

    /**
     * Queues the upload of $photo to $sections (in this order; the QR's section
     * should come first). Returns false when the job cannot be written.
     *
     * @param list<string> $sections
     */
    public function enqueue(string $photo, string $imageFile, string $thumbFile, array $sections, ?string $qrSection): bool
    {
        if (!self::validName($photo) || $sections === []) {
            return false;
        }
        foreach (['jobs', 'state'] as $sub) {
            if (!is_dir($this->dir . '/' . $sub) && !@mkdir($this->dir . '/' . $sub, 0775, true) && !is_dir($this->dir . '/' . $sub)) {
                return false;
            }
        }
        // The state first: a page asking right after the photo sees "pending".
        $this->writeState($photo, [
            'qr' => in_array($qrSection, $sections, true) ? $qrSection : null,
            'sections' => array_fill_keys($sections, self::PENDING),
        ]);

        $tmp = $this->dir . '/jobs/.new-' . bin2hex(random_bytes(6));
        if (!@mkdir($tmp, 0775)) {
            return false;
        }
        $ok = self::copyFile($imageFile, $tmp . '/image')
            && self::copyFile($thumbFile, $tmp . '/thumb')
            && file_put_contents($tmp . '/job.json', json_encode(['photo' => $photo, 'sections' => array_values($sections)])) !== false;
        // A job becomes visible to the worker only complete (rename is atomic).
        if (!$ok || !@rename($tmp, $this->dir . '/jobs/' . sprintf('%012d', $this->nextSeq()) . '-' . $photo)) {
            self::removeDir($tmp);
            foreach ($sections as $section) {
                $this->setResult($photo, $section, false);
            }
            return false;
        }

        return true;
    }

    /**
     * Starts bin/booth-upload in the background, below normal priority (the
     * booth's own work goes first). The request does not wait for it.
     */
    public static function startWorker(string $root): void
    {
        $cmd = implode(' ', array_map('escapeshellarg', ['nice', '-n', '10', 'php', $root . '/bin/booth-upload']));
        exec('setsid sh -c ' . escapeshellarg($cmd) . ' > /dev/null 2>&1 < /dev/null &');
    }

    /**
     * The queued jobs, oldest first.
     *
     * @return list<string> absolute job folders
     */
    public function jobs(): array
    {
        $jobs = glob($this->dir . '/jobs/[0-9]*', GLOB_ONLYDIR) ?: [];
        sort($jobs, SORT_STRING);

        return array_values($jobs);
    }

    /**
     * A job folder's content; null when it is not readable.
     *
     * @return array{photo: string, sections: list<string>, image: string, thumb: string}|null
     */
    public function readJob(string $job): ?array
    {
        $data = json_decode((string) @file_get_contents($job . '/job.json'), true);
        if (!is_array($data) || !self::validName((string) ($data['photo'] ?? '')) || !is_array($data['sections'] ?? null)) {
            return null;
        }

        return [
            'photo' => (string) $data['photo'],
            'sections' => array_values(array_map('strval', $data['sections'])),
            'image' => $job . '/image',
            'thumb' => $job . '/thumb',
        ];
    }

    public function removeJob(string $job): void
    {
        self::removeDir($job);
    }

    /** Records how the upload of $photo to $section ended. */
    public function setResult(string $photo, string $section, bool $ok): void
    {
        $handle = $this->lockState($photo);
        $state = $this->readState($photo) ?? ['qr' => null, 'sections' => []];
        $state['sections'][$section] = $ok ? self::DONE : self::FAILED;
        $this->writeState($photo, $state);
        if ($handle !== null) {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /** State of the upload $photo's QR points to: pending, done, failed or none. */
    public function qrState(string $photo): string
    {
        if (!self::validName($photo)) {
            return self::NONE;
        }
        $state = $this->readState($photo);
        $section = $state['qr'] ?? null;
        if (!is_string($section)) {
            return self::NONE;
        }
        $value = $state['sections'][$section] ?? null;

        return in_array($value, [self::PENDING, self::DONE, self::FAILED], true) ? $value : self::NONE;
    }

    /**
     * How each upload of $photo stands (section => pending/done/failed);
     * empty when nothing is known.
     *
     * @return array<string, string>
     */
    public function sections(string $photo): array
    {
        if (!self::validName($photo)) {
            return [];
        }

        return array_map('strval', $this->readState($photo)['sections'] ?? []);
    }

    /** Removes state files older than KEEP_STATE. */
    public function sweep(?int $now = null): int
    {
        $now ??= time();
        $removed = 0;
        foreach (glob($this->dir . '/state/*.json') ?: [] as $file) {
            $mtime = @filemtime($file);
            if ($mtime !== false && $now - $mtime > self::KEEP_STATE && @unlink($file)) {
                $removed++;
            }
        }

        return $removed;
    }

    /** @return array{qr: ?string, sections: array<string, string>}|null */
    private function readState(string $photo): ?array
    {
        $data = json_decode((string) @file_get_contents($this->statePath($photo)), true);
        if (!is_array($data) || !is_array($data['sections'] ?? null)) {
            return null;
        }

        return ['qr' => is_string($data['qr'] ?? null) ? $data['qr'] : null, 'sections' => $data['sections']];
    }

    private function writeState(string $photo, array $state): void
    {
        $file = $this->statePath($photo);
        $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($tmp, (string) json_encode($state)) !== false) {
            @rename($tmp, $file);
        }
    }

    private function statePath(string $photo): string
    {
        return $this->dir . '/state/' . $photo . '.json';
    }

    /** @return resource|null */
    private function lockState(string $photo)
    {
        $handle = @fopen($this->dir . '/state/.' . $photo . '.lock', 'c');
        if ($handle === false) {
            return null;
        }
        flock($handle, LOCK_EX);

        return $handle;
    }

    private function nextSeq(): int
    {
        $handle = @fopen($this->dir . '/seq', 'c+');
        if ($handle === false) {
            return (int) (microtime(true) * 1000);
        }
        flock($handle, LOCK_EX);
        $seq = (int) stream_get_contents($handle) + 1;
        ftruncate($handle, 0);
        rewind($handle);
        fwrite($handle, (string) $seq);
        fflush($handle);
        flock($handle, LOCK_UN);
        fclose($handle);

        return $seq;
    }

    private static function copyFile(string $from, string $to): bool
    {
        // A copy, not a link: the photo file may be rewritten in place later.
        return is_file($from) && @copy($from, $to);
    }

    private static function removeDir(string $dir): void
    {
        foreach (glob($dir . '/{,.}[!.]*', GLOB_BRACE) ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($dir);
    }
}

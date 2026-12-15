<?php

declare(strict_types=1);

namespace Photobooth\Booth\Mail;

/**
 * Mail copies of the guest photo mail's pictures, FSD §8d (FR-8d.5–8d.8).
 *
 * Every picture is attached as a JPEG copy made by bin/booth-mail-copy (quality
 * 85, long side at most MAX_SIDE px, never enlarged); the stored file only when
 * the copy would not be smaller (an `.asis` mark) or cannot be made.
 * Copies are made in advance from the mail dialog's opening (bin/booth-mail-copies,
 * started by api/booth/mail-copy.php) and by the send itself when none was
 * started; a send waits for a run of the same photo instead of starting a second
 * one (per-photo lock), and only one photo is worked on at a time (run lock).
 * The work runs at the lowest CPU and I/O priority (FR-8d.8). Copies live in
 * data/booth-print/mail-copy/, which the web server does not serve, and are
 * deleted KEEP seconds after they were made and with their photo (FR-8d.7).
 */
final class MailCopies
{
    public const MAX_SIDE = 3000;
    public const KEEP = 900;

    /** The lowest CPU (nice 19) and I/O (idle class) priority, FR-8d.8. */
    public const LOW_PRIORITY = ['nice', '-n', '19', 'ionice', '-c', '3'];

    /** @var list<string> */
    private array $warnings = [];

    /**
     * @param string $dir  absolute data/booth-print/mail-copy folder
     * @param list<string> $copyCommand  the copy program without its two file arguments
     */
    public function __construct(
        private readonly string $dir,
        private readonly array $copyCommand,
    ) {
    }

    public static function create(string $root): self
    {
        return new self(
            $root . '/data/booth-print/mail-copy',
            [...self::LOW_PRIORITY, 'python3', $root . '/bin/booth-mail-copy'],
        );
    }

    public function dir(): string
    {
        return $this->dir;
    }

    /**
     * Size of the mail copy for a picture of $width x $height: at most MAX_SIDE
     * on the long side, never enlarged (FR-8d.5); null for an empty size.
     *
     * @return array{0: int, 1: int}|null
     */
    public static function scaledSize(int $width, int $height): ?array
    {
        if ($width < 1 || $height < 1) {
            return null;
        }
        if (max($width, $height) <= self::MAX_SIDE) {
            return [$width, $height];
        }
        if ($width >= $height) {
            return [self::MAX_SIDE, max(1, (int) round($height * self::MAX_SIDE / $width))];
        }
        return [max(1, (int) round($width * self::MAX_SIDE / $height)), self::MAX_SIDE];
    }

    /** The copy's path for an attachment named $name (names are unique per photo, FR-8d.1). */
    public function copyPath(string $name): string
    {
        return $this->dir . DIRECTORY_SEPARATOR . basename($name);
    }

    /** Mark: the copy of $name would not be smaller, the stored file is attached (FR-8d.5). */
    private function asIsPath(string $name): string
    {
        return $this->copyPath($name) . '.asis';
    }

    /** True when $file is a picture whose size can be read; else the stored file goes (FR-8d.6). */
    public static function readable(string $file): bool
    {
        $size = @getimagesize($file);
        return $size !== false && $size[0] > 0 && $size[1] > 0;
    }

    /**
     * Makes the missing copies of one photo's attachments. With $wait false
     * (the dialog's run) it gives up at once when a run of the same photo is
     * going; with $wait true (the send) it waits for that run to end and then
     * makes only what is still missing. Returns false when it gave up.
     *
     * @param list<array{0: string, 1: string}> $attachments  [stored path, attachment name]
     */
    public function prepare(string $image, array $attachments, bool $wait): bool
    {
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0775, true) && !is_dir($this->dir)) {
            $this->warnings[] = 'mail copy folder cannot be created';
            return true;
        }
        $photoLock = @fopen($this->dir . '/.' . basename($image) . '.lock', 'c');
        $runLock = @fopen($this->dir . '/.run.lock', 'c');
        if ($photoLock === false || $runLock === false) {
            $this->warnings[] = 'mail copy lock cannot be opened';
            return true;
        }
        try {
            if (!flock($photoLock, $wait ? LOCK_EX : LOCK_EX | LOCK_NB)) {
                return false;
            }
            // Fresh lock time, so sweep() never removes a lock in use.
            @touch($this->dir . '/.' . basename($image) . '.lock');
            // One photo at a time (FR-8d.8); always taken after the photo's lock, so no deadlock.
            flock($runLock, LOCK_EX);
            foreach ($attachments as [$file, $name]) {
                $copy = $this->copyPath($name);
                clearstatcache(true, $copy);
                if (is_file($copy) || is_file($this->asIsPath($name)) || !self::readable($file)) {
                    continue;
                }
                if ($this->run([...$this->copyCommand, $file, $copy]) === 3) {
                    @touch($this->asIsPath($name));
                }
            }
            return true;
        } finally {
            flock($runLock, LOCK_UN);
            flock($photoLock, LOCK_UN);
            fclose($runLock);
            fclose($photoLock);
        }
    }

    /**
     * The file to attach for [stored path, name]: the ready copy; the stored
     * file when the copy would not be smaller; the stored file with a warning
     * when the copy is missing or the picture cannot be read (FR-8d.6).
     *
     * @param array{0: string, 1: string} $attachment
     * @return array{0: string, 1: string}
     */
    public function forMail(array $attachment): array
    {
        [$file, $name] = $attachment;
        $copy = $this->copyPath($name);
        clearstatcache();
        if (is_file($copy) && filesize($copy) > 0) {
            return [$copy, $name];
        }
        if (is_file($this->asIsPath($name))) {
            return $attachment;
        }
        $this->warnings[] = !self::readable($file)
            ? 'size of ' . $name . ' cannot be read, stored file attached'
            : 'mail copy of ' . $name . ' could not be made, stored file attached';
        return $attachment;
    }

    /** @return list<string> */
    public function warnings(): array
    {
        return $this->warnings;
    }

    /** Deletes copies made more than KEEP seconds before $now (FR-8d.7). Returns the number deleted. */
    public function sweep(?int $now = null): int
    {
        $now ??= time();
        $deleted = 0;
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            $mtime = @filemtime($file);
            if (is_file($file) && $mtime !== false && $now - $mtime >= self::KEEP && @unlink($file)) {
                $deleted++;
            }
        }
        foreach (glob($this->dir . '/.*.lock') ?: [] as $lock) {
            $mtime = @filemtime($lock);
            if (basename($lock) !== '.run.lock' && $mtime !== false && $now - $mtime >= self::KEEP) {
                @unlink($lock);
            }
        }
        return $deleted;
    }

    /** Deletes the copies of a deleted photo (FR-8d.7). */
    public function delete(string $image): void
    {
        $image = basename($image);
        foreach ([$image, PhotoAttachments::originalName($image)] as $name) {
            @unlink($this->copyPath($name));
            @unlink($this->asIsPath($name));
        }
        @unlink($this->dir . '/.' . $image . '.lock');
    }

    /**
     * Starts bin/booth-mail-copies in the background at the lowest priority:
     * `prepare <image>` (the dialog's run) or `sweep` after KEEP seconds. The
     * request does not wait for it.
     */
    public static function startBackground(string $root, string ...$args): void
    {
        $cmd = implode(' ', array_map('escapeshellarg', [...self::LOW_PRIORITY, 'php', $root . '/bin/booth-mail-copies', ...$args]));
        if (($args[0] ?? '') === 'sweep') {
            // A sleeping shell costs almost nothing; PHP starts only when it is time to sweep.
            $cmd = 'sleep ' . (self::KEEP + 5) . '; exec ' . $cmd;
        }
        exec('setsid sh -c ' . escapeshellarg($cmd) . ' > /dev/null 2>&1 < /dev/null &');
    }

    /**
     * Runs the copy program; returns its exit code (-1 when it cannot start).
     *
     * @param list<string> $command
     */
    private function run(array $command): int
    {
        $proc = @proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($proc)) {
            $this->warnings[] = 'mail copy program cannot be started';
            return -1;
        }
        $err = trim((string) stream_get_contents($pipes[2]));
        fclose($pipes[2]);
        $code = proc_close($proc);
        if ($code !== 0 && $code !== 3) {
            $this->warnings[] = 'mail copy failed (' . $code . ($err !== '' ? ': ' . $err : '') . ')';
        }
        return $code;
    }
}

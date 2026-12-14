<?php

declare(strict_types=1);

namespace Photobooth\Booth\Mail;

/**
 * Attachments of the guest photo mail, FSD §8d: the framed photo and, while
 * `mail.attach_original` is on and it can be read, the original kept in
 * data/tmp/ (FR-8d.1, FR-8d.2, FR-8d.3).
 */
final class PhotoAttachments
{
    /**
     * @param string $image   photo name as validated by api/sendPic.php (no path)
     * @param string $images  absolute data/images folder
     * @param string $tmp     absolute data/tmp folder
     */
    public function __construct(
        public readonly string $image,
        private readonly string $images,
        private readonly string $tmp,
        private readonly bool $attachOriginal,
    ) {
    }

    /** `<name>-original.<ext>` for `<name>.<ext>`; `<name>-original` without an extension (FR-8d.1). */
    public static function originalName(string $image): string
    {
        $image = basename($image);
        $dot = strrpos($image, '.');
        if ($dot === false || $dot === 0) {
            return $image . '-original';
        }
        return substr($image, 0, $dot) . '-original' . substr($image, $dot);
    }

    public function framedPath(): string
    {
        return $this->images . DIRECTORY_SEPARATOR . $this->image;
    }

    public function originalPath(): string
    {
        return $this->tmp . DIRECTORY_SEPARATOR . $this->image;
    }

    /** The switch is on but the original cannot be read: framed only, with a warning (FR-8d.2). */
    public function originalMissing(): bool
    {
        return $this->attachOriginal && !is_readable($this->originalPath());
    }

    /**
     * Attachments in mail order: [path, name] pairs. The framed photo first,
     * named as stored; then the original, when switched on and readable.
     *
     * @return list<array{0: string, 1: string}>
     */
    public function list(): array
    {
        $list = [[$this->framedPath(), $this->image]];
        if ($this->attachOriginal && is_readable($this->originalPath())) {
            $list[] = [$this->originalPath(), self::originalName($this->image)];
        }
        return $list;
    }
}

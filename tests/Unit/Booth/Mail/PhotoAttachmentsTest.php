<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Booth\Mail;

use Photobooth\Booth\Mail\PhotoAttachments;
use PHPUnit\Framework\TestCase;

/**
 * Photo mail attachments, FSD §8d (FR-8d.1–8d.3).
 */
final class PhotoAttachmentsTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/photo-attachments-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/images', 0777, true);
        mkdir($this->dir . '/tmp', 0777, true);
        file_put_contents($this->dir . '/images/p.jpg', 'framed');
    }

    protected function tearDown(): void
    {
        foreach (['images/p.jpg', 'tmp/p.jpg'] as $f) {
            @unlink($this->dir . '/' . $f);
        }
        @rmdir($this->dir . '/images');
        @rmdir($this->dir . '/tmp');
        @rmdir($this->dir);
    }

    private function attachments(bool $on): PhotoAttachments
    {
        return new PhotoAttachments('p.jpg', $this->dir . '/images', $this->dir . '/tmp', $on);
    }

    /** T-8d-b: original names (FR-8d.1). */
    public function testOriginalName(): void
    {
        $this->assertSame('20260101_120000-original.jpg', PhotoAttachments::originalName('20260101_120000.jpg'));
        $this->assertSame('a.b-original.jpeg', PhotoAttachments::originalName('a.b.jpeg'));
        $this->assertSame('noext-original', PhotoAttachments::originalName('noext'));
        $this->assertSame('x-original.jpg', PhotoAttachments::originalName('../../etc/x.jpg'));
    }

    public function testFramedThenOriginal(): void
    {
        file_put_contents($this->dir . '/tmp/p.jpg', 'original');
        $a = $this->attachments(true);
        $this->assertSame([
            [$this->dir . '/images/p.jpg', 'p.jpg'],
            [$this->dir . '/tmp/p.jpg', 'p-original.jpg'],
        ], $a->list());
        $this->assertFalse($a->originalMissing());
    }

    public function testOriginalMissing(): void
    {
        $a = $this->attachments(true);
        $this->assertSame([[$this->dir . '/images/p.jpg', 'p.jpg']], $a->list());
        $this->assertTrue($a->originalMissing());
    }

    public function testSwitchOff(): void
    {
        file_put_contents($this->dir . '/tmp/p.jpg', 'original');
        $a = $this->attachments(false);
        $this->assertSame([[$this->dir . '/images/p.jpg', 'p.jpg']], $a->list());
        $this->assertFalse($a->originalMissing());
        unlink($this->dir . '/tmp/p.jpg');
        $this->assertFalse($this->attachments(false)->originalMissing());
    }
}

<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Booth\Mail;

use Photobooth\Booth\Mail\MailCopies;
use PHPUnit\Framework\TestCase;

/**
 * Mail copies of the photo mail, FSD §8d (FR-8d.5–8d.7).
 */
final class MailCopiesTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/mail-copies-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/copies', 0777, true);
    }

    protected function tearDown(): void
    {
        foreach (array_merge(glob($this->dir . '/copies/{,.}*', GLOB_BRACE) ?: [], glob($this->dir . '/*') ?: []) as $f) {
            if (is_file($f)) {
                @unlink($f);
            }
        }
        @rmdir($this->dir . '/copies');
        @rmdir($this->dir);
    }

    /** `cp` stands in for bin/booth-mail-copy: the copy is the stored file. */
    private function copies(): MailCopies
    {
        return new MailCopies($this->dir . '/copies', ['cp']);
    }

    /**
     * @param int<1, max> $w
     * @param int<1, max> $h
     */
    private function png(string $name, int $w, int $h): string
    {
        $img = imagecreatetruecolor($w, $h);
        $this->assertNotFalse($img);
        $f = $this->dir . '/' . $name;
        imagepng($img, $f);
        return $f;
    }

    /** T-8d-g: copy sizes (FR-8d.5). */
    public function testScaledSize(): void
    {
        $this->assertSame([3000, 2032], MailCopies::scaledSize(4650, 3149));
        $this->assertSame([2032, 3000], MailCopies::scaledSize(3149, 4650));
        $this->assertSame([3000, 2000], MailCopies::scaledSize(3000, 2000));
        $this->assertSame([2976, 1984], MailCopies::scaledSize(2976, 1984));
        $this->assertSame([3000, 1], MailCopies::scaledSize(3001, 1));
        $this->assertSame([1, 3000], MailCopies::scaledSize(1, 6000));
        $this->assertNull(MailCopies::scaledSize(0, 0));
    }

    /** T-8d-g: every picture goes as its copy, small ones too (FR-8d.5). */
    public function testForMail(): void
    {
        $small = $this->png('small.png', 3000, 2);
        $large = $this->png('large.png', 3001, 2);
        $copies = $this->copies();

        $this->assertTrue($copies->prepare('p.jpg', [[$small, 'small.jpg'], [$large, 'large.jpg']], false));
        $this->assertSame([$copies->copyPath('small.jpg'), 'small.jpg'], $copies->forMail([$small, 'small.jpg']));
        $this->assertSame([$copies->copyPath('large.jpg'), 'large.jpg'], $copies->forMail([$large, 'large.jpg']));
        $this->assertSame([], $copies->warnings());
    }

    /** T-8d-g: a copy that would not be smaller → the stored file, no warning (FR-8d.5). */
    public function testNotSmallerGoesAsStored(): void
    {
        $small = $this->png('small.png', 20, 2);
        $copies = new MailCopies($this->dir . '/copies', ['sh', '-c', 'exit 3', 'booth-mail-copy']);
        $this->assertTrue($copies->prepare('p.jpg', [[$small, 'small.jpg']], false));
        $this->assertSame([$small, 'small.jpg'], $copies->forMail([$small, 'small.jpg']));
        $this->assertSame([], $copies->warnings());
        $copies->delete('small.jpg');
        $this->assertSame([], glob($this->dir . '/copies/small*') ?: []);
    }

    /** T-8d-g: a needed copy missing or an unreadable size → the stored file and a warning (FR-8d.6). */
    public function testFallbackToStoredFile(): void
    {
        $large = $this->png('large.png', 3001, 2);
        $broken = $this->dir . '/broken.jpg';
        file_put_contents($broken, 'not a picture');
        $copies = new MailCopies($this->dir . '/copies', ['false']);

        $this->assertTrue($copies->prepare('p.jpg', [[$large, 'large.jpg'], [$broken, 'broken.jpg']], false));
        $this->assertSame([$large, 'large.jpg'], $copies->forMail([$large, 'large.jpg']));
        $this->assertSame([$broken, 'broken.jpg'], $copies->forMail([$broken, 'broken.jpg']));
        $this->assertCount(3, $copies->warnings(), implode("\n", $copies->warnings()));
    }

    /** T-8d-g: the dialog's run gives up while a run of the same photo is going; the send waits (FR-8d.7). */
    public function testOneRunPerPhoto(): void
    {
        $large = $this->png('large.png', 3001, 2);
        $copies = $this->copies();
        $lock = fopen($this->dir . '/copies/.p.jpg.lock', 'c');
        $this->assertNotFalse($lock);
        $this->assertTrue(flock($lock, LOCK_EX));
        $this->assertFalse($copies->prepare('p.jpg', [[$large, 'large.jpg']], false));
        $this->assertFileDoesNotExist($copies->copyPath('large.jpg'));
        flock($lock, LOCK_UN);
        fclose($lock);
        $this->assertTrue($copies->prepare('p.jpg', [[$large, 'large.jpg']], true));
        $this->assertFileExists($copies->copyPath('large.jpg'));
    }

    /** T-8d-g: copies are deleted after KEEP and with their photo (FR-8d.7). */
    public function testSweepAndDelete(): void
    {
        $copies = $this->copies();
        $old = $copies->copyPath('old.jpg');
        $new = $copies->copyPath('new.jpg');
        file_put_contents($old, 'x');
        file_put_contents($new, 'x');
        touch($old, time() - MailCopies::KEEP);
        touch($new, time() - MailCopies::KEEP + 60);
        $this->assertSame(1, $copies->sweep());
        $this->assertFileDoesNotExist($old);
        $this->assertFileExists($new);

        file_put_contents($copies->copyPath('p.jpg'), 'x');
        file_put_contents($copies->copyPath('p-original.jpg'), 'x');
        $copies->delete('p.jpg');
        $this->assertFileDoesNotExist($copies->copyPath('p.jpg'));
        $this->assertFileDoesNotExist($copies->copyPath('p-original.jpg'));
        $this->assertFileExists($new);
    }
}

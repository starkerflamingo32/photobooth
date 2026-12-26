<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Booth\Upload;

use Photobooth\Booth\Upload\UploadQueue;
use PHPUnit\Framework\TestCase;

/**
 * Background upload queue, FSD §8g.4 (FR-8g.9–8g.11, FR-8g.14).
 */
final class UploadQueueTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/upload-queue-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/src', 0777, true);
        file_put_contents($this->dir . '/src/a.jpg', 'image-a');
        file_put_contents($this->dir . '/src/a-thumb.jpg', 'thumb-a');
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    private function queue(): UploadQueue
    {
        return new UploadQueue($this->dir . '/q');
    }

    /** @param list<string> $sections */
    private function enqueue(UploadQueue $queue, string $photo, array $sections = ['webdav', 'ftp'], ?string $qr = 'webdav'): bool
    {
        return $queue->enqueue($photo, $this->dir . '/src/a.jpg', $this->dir . '/src/a-thumb.jpg', $sections, $qr);
    }

    public function testEnqueueCopiesFilesAndMarksPending(): void
    {
        $queue = $this->queue();
        $this->assertTrue($this->enqueue($queue, '20261216_1.jpg'));
        $jobs = $queue->jobs();
        $this->assertCount(1, $jobs);
        $job = $queue->readJob($jobs[0]);
        $this->assertNotNull($job);
        $this->assertSame('20261216_1.jpg', $job['photo']);
        $this->assertSame(['webdav', 'ftp'], $job['sections']);
        $this->assertSame('image-a', file_get_contents($job['image']));
        $this->assertSame('thumb-a', file_get_contents($job['thumb']));
        $this->assertSame(UploadQueue::PENDING, $queue->qrState('20261216_1.jpg'));

        // The copies survive the photo's deletion (chroma without show_all).
        unlink($this->dir . '/src/a.jpg');
        $this->assertSame('image-a', file_get_contents($job['image']));
    }

    public function testJobsInQueueOrder(): void
    {
        $queue = $this->queue();
        foreach (['c.jpg', 'a.jpg', 'b.jpg'] as $photo) {
            $this->assertTrue($this->enqueue($queue, $photo));
        }
        $photos = array_map(fn (string $j): string => (string) ($queue->readJob($j)['photo'] ?? ''), $queue->jobs());
        $this->assertSame(['c.jpg', 'a.jpg', 'b.jpg'], $photos);

        $queue->removeJob($queue->jobs()[0]);
        $this->assertSame('a.jpg', $queue->readJob($queue->jobs()[0])['photo'] ?? null);
    }

    public function testQrStateFollowsOnlyTheQrSection(): void
    {
        $queue = $this->queue();
        $this->enqueue($queue, 'p.jpg');
        $queue->setResult('p.jpg', 'ftp', false);
        $this->assertSame(UploadQueue::PENDING, $queue->qrState('p.jpg'));
        $queue->setResult('p.jpg', 'webdav', true);
        $this->assertSame(UploadQueue::DONE, $queue->qrState('p.jpg'));
        $this->assertSame(['webdav' => 'done', 'ftp' => 'failed'], $queue->sections('p.jpg'));
        $this->assertSame([], $queue->sections('never.jpg'));

        $this->enqueue($queue, 'q.jpg');
        $queue->setResult('q.jpg', 'webdav', false);
        $this->assertSame(UploadQueue::FAILED, $queue->qrState('q.jpg'));
    }

    public function testNoQrSectionIsNone(): void
    {
        $queue = $this->queue();
        $this->enqueue($queue, 'p.jpg', ['ftp'], null);
        $this->assertSame(UploadQueue::NONE, $queue->qrState('p.jpg'));
        // A QR section that is not uploaded to cannot hold the QR back.
        $this->enqueue($queue, 'q.jpg', ['ftp'], 'webdav');
        $this->assertSame(UploadQueue::NONE, $queue->qrState('q.jpg'));
    }

    public function testUnknownAndBadNames(): void
    {
        $queue = $this->queue();
        $this->assertSame(UploadQueue::NONE, $queue->qrState('never.jpg'));
        $this->assertSame(UploadQueue::NONE, $queue->qrState('../x.jpg'));
        $this->assertSame(UploadQueue::NONE, $queue->qrState('.hidden'));
        $this->assertFalse($this->enqueue($queue, '../x.jpg'));
        $this->assertFalse($this->enqueue($queue, 'x.jpg', []));
        $this->assertSame([], $queue->jobs());
    }

    public function testMissingSourceFailsTheJob(): void
    {
        $queue = $this->queue();
        $ok = $queue->enqueue('m.jpg', $this->dir . '/src/missing.jpg', $this->dir . '/src/a-thumb.jpg', ['webdav'], 'webdav');
        $this->assertFalse($ok);
        $this->assertSame([], $queue->jobs());
        $this->assertSame(UploadQueue::FAILED, $queue->qrState('m.jpg'));
    }

    public function testSweepRemovesOldStates(): void
    {
        $queue = $this->queue();
        $this->enqueue($queue, 'old.jpg');
        $this->enqueue($queue, 'new.jpg');
        touch($this->dir . '/q/state/old.jpg.json', time() - UploadQueue::KEEP_STATE - 10);
        $this->assertSame(1, $queue->sweep());
        $this->assertSame(UploadQueue::NONE, $queue->qrState('old.jpg'));
        $this->assertSame(UploadQueue::PENDING, $queue->qrState('new.jpg'));
    }
}

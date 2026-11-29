<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Booth\Print;

use Photobooth\Booth\Print\Cups\BackendMessage;
use Photobooth\Booth\Print\Tracker\Stage;
use PHPUnit\Framework\TestCase;

/**
 * Backend message classification, FSD §9.1, FR-9.10, FR-9.14. Texts as
 * recorded in P-1 / B-1 (Gutenprint 5.3.4).
 */
final class BackendMessageTest extends TestCase
{
    public function testStages(): void
    {
        $this->assertSame(Stage::FEEDING, BackendMessage::parse('INFO: Printer state: Feeding Paper')->stage);
        $this->assertSame(Stage::LAYER_1, BackendMessage::parse('Printer state: Printing YELLOW')->stage);
        $this->assertSame(Stage::LAYER_4, BackendMessage::parse('INFO: Printer state: Printing LAMINATE')->stage);
    }

    public function testComplete(): void
    {
        $this->assertSame(BackendMessage::KIND_COMPLETE, BackendMessage::parse('INFO: Print complete (0 copies remaining)')->kind);
    }

    public function testError(): void
    {
        $m = BackendMessage::parse('ERROR: Printer error: Paper Feed (02)');
        $this->assertSame(BackendMessage::KIND_ERROR, $m->kind);
        $this->assertSame('Paper Feed (02)', $m->error);
        $this->assertFalse($m->isMediaMismatch());
        $this->assertTrue(BackendMessage::parse('Printer error: Incorrect media for job (0a)')->isMediaMismatch());
    }

    public function testInfo(): void
    {
        $this->assertSame(BackendMessage::KIND_INFO, BackendMessage::parse('INFO: Waiting for printer idle')->kind);
        $this->assertSame(BackendMessage::KIND_INFO, BackendMessage::parse('Waiting for printer acknowledgement')->kind);
    }

    /** T-9-h, FR-9.14: a message not in the list is unknown, never a stage. */
    public function testUnknown(): void
    {
        $m = BackendMessage::parse('INFO: Printer state: Printing BLACK');
        $this->assertSame(BackendMessage::KIND_UNKNOWN, $m->kind);
        $this->assertNull($m->stage);
        $this->assertSame('Printer state: Printing BLACK', $m->text);
    }
}

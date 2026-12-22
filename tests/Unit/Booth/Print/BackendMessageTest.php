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

    /**
     * T-9-s, FR-9.16: the USB device gone mid-print (libusb error -4, acceptance A-3
     * print 18) is a printer error, kept with the whole line; the query's hang
     * (libusb error -7, FR-9.9) is not.
     */
    public function testNotConnected(): void
    {
        $line = 'Failure to receive data from printer (libusb error -4: (12/12 from 0x82))';
        foreach ([$line, 'ERROR: ' . $line] as $raw) {
            $m = BackendMessage::parse($raw);
            $this->assertSame(BackendMessage::KIND_ERROR, $m->kind, $raw);
            $this->assertSame($line, $m->error);
            $this->assertTrue(BackendMessage::isNotConnected($m->error));
            $this->assertFalse($m->isMediaMismatch());
        }
        $hang = BackendMessage::parse('ERROR: Failure to receive data from printer (libusb error -7: (0/12 from 0x82))');
        $this->assertNotSame(BackendMessage::KIND_ERROR, $hang->kind);
        $this->assertFalse(BackendMessage::isNotConnected($hang->text));
        $this->assertFalse(BackendMessage::isNotConnected('Paper Feed (02)'));
        $this->assertFalse(BackendMessage::isNotConnected(null));
    }

    /** FR-6.15 (b), R21: only a paper jam and a torn ink sheet keep the resend for the operator. */
    public function testJam(): void
    {
        $this->assertTrue(BackendMessage::isJam('Paper jam (0b)'));
        $this->assertTrue(BackendMessage::isJam('Unknown Error (0c)'));
        foreach (['Paper Feed (02)', 'No Ink (07)', 'Incorrect media (0a)', 'Unknown Error', null] as $other) {
            $this->assertFalse(BackendMessage::isJam($other), (string) $other);
        }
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

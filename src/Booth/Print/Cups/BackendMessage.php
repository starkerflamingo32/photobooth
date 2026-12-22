<?php

declare(strict_types=1);

namespace Photobooth\Booth\Print\Cups;

use Photobooth\Booth\Print\Tracker\Stage;

/**
 * One printer-state message of the Gutenprint backend, as CUPS reports it in
 * printer-state-message / job-printer-state-message (FSD §9.1, FR-9.10,
 * FR-9.14). Texts as recorded in P-1/B-1 with Gutenprint 5.3.4.
 */
final class BackendMessage
{
    public const KIND_STAGE = 'stage';
    public const KIND_COMPLETE = 'complete';
    public const KIND_ERROR = 'error';
    /** Known texts that carry no stage (waiting, fast return notice). */
    public const KIND_INFO = 'info';
    public const KIND_UNKNOWN = 'unknown';

    private const STAGES = [
        'Feeding Paper' => Stage::FEEDING,
        'Printing YELLOW' => Stage::LAYER_1,
        'Printing MAGENTA' => Stage::LAYER_2,
        'Printing CYAN' => Stage::LAYER_3,
        'Printing LAMINATE' => Stage::LAYER_4,
    ];

    private const INFO = [
        'Waiting for printer idle',
        'Waiting for printer acknowledgement',
        'Fast return mode enabled.',
        'Idle',
    ];

    private function __construct(
        public readonly string $text,
        public readonly string $kind,
        public readonly ?Stage $stage = null,
        public readonly ?string $error = null,
    ) {
    }

    public static function parse(string $raw): self
    {
        $text = trim(preg_replace('/^(INFO|ERROR|DEBUG|WARNING):\s*/', '', trim($raw)) ?? '');
        if (preg_match('/^Printer state:\s*(.+)$/', $text, $m)) {
            $state = trim($m[1]);
            if (isset(self::STAGES[$state])) {
                return new self($text, self::KIND_STAGE, self::STAGES[$state]);
            }
            if (in_array($state, self::INFO, true)) {
                return new self($text, self::KIND_INFO);
            }
            return new self($text, self::KIND_UNKNOWN);
        }
        if (preg_match('/^Print complete\b/', $text)) {
            return new self($text, self::KIND_COMPLETE);
        }
        if (self::isNotConnected($text)) {
            // The whole line is the error text, so the log keeps what CUPS said (FR-14.1).
            return new self($text, self::KIND_ERROR, null, $text);
        }
        if (preg_match('/^Printer error:\s*(.+)$/', $text, $m)) {
            return new self($text, self::KIND_ERROR, null, trim($m[1]));
        }
        if (in_array($text, self::INFO, true)) {
            return new self($text, self::KIND_INFO);
        }
        return new self($text, self::KIND_UNKNOWN);
    }

    /**
     * FR-9.16: an error text (Copy::$error) saying the USB device is gone while
     * the backend talks to it (cable pulled, printer switched off):
     * `Failure to receive data from printer (libusb error -4: …)`,
     * LIBUSB_ERROR_NO_DEVICE (acceptance A-3 print 18). Not the query's hang,
     * libusb error -7 (FR-9.9).
     */
    public static function isNotConnected(?string $error): bool
    {
        return $error !== null && (bool) preg_match('/libusb error -4\b/', $error);
    }

    /**
     * FR-6.15 (b), R21: a paper jam (0b) or a torn ink sheet (0c). The printer
     * must be switched on with the jammed cassette still in, so nothing may be
     * sent to it before the operator has cleared it (acceptance A-7, F-A7-2).
     */
    public static function isJam(?string $error): bool
    {
        return $error !== null && (bool) preg_match('/\((0b|0c)\)\s*$/i', $error);
    }

    /** Backend cancel because job and loaded media do not match (R9, FR-5.18). */
    public function isMediaMismatch(): bool
    {
        return $this->kind === self::KIND_ERROR && (bool) preg_match('/\(0a\)\s*$/i', (string) $this->error);
    }
}

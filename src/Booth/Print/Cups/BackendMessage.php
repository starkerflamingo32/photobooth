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
        if (preg_match('/^Printer error:\s*(.+)$/', $text, $m)) {
            return new self($text, self::KIND_ERROR, null, trim($m[1]));
        }
        if (in_array($text, self::INFO, true)) {
            return new self($text, self::KIND_INFO);
        }
        return new self($text, self::KIND_UNKNOWN);
    }

    /** Backend cancel because job and loaded media do not match (R9, FR-5.18). */
    public function isMediaMismatch(): bool
    {
        return $this->kind === self::KIND_ERROR && (bool) preg_match('/\(0a\)\s*$/i', (string) $this->error);
    }
}

<?php

declare(strict_types=1);

namespace Photobooth\Booth\Print\Tracker;

/**
 * States of the copy being printed (FSD §5.2). The order of the printing
 * stages is the order of the cases from SENT to LAYER_4.
 */
enum Stage: string
{
    case SENT = 'SENT';
    case FEEDING = 'FEEDING';
    case LAYER_1 = 'LAYER_1';
    case LAYER_2 = 'LAYER_2';
    case LAYER_3 = 'LAYER_3';
    case LAYER_4 = 'LAYER_4';
    case DONE = 'DONE';
    case ERROR = 'ERROR';
    case AWAIT_OPERATOR = 'AWAIT_OPERATOR';
    case CANCELLED = 'CANCELLED';

    /** Position in the printing order, or null for states outside it. */
    public function rank(): ?int
    {
        return match ($this) {
            self::SENT => 0,
            self::FEEDING => 1,
            self::LAYER_1 => 2,
            self::LAYER_2 => 3,
            self::LAYER_3 => 4,
            self::LAYER_4 => 5,
            default => null,
        };
    }

    public function isPrinting(): bool
    {
        return $this->rank() !== null;
    }

    /** ERROR and AWAIT_OPERATOR: the copy waits for a decision. */
    public function isWaiting(): bool
    {
        return $this === self::ERROR || $this === self::AWAIT_OPERATOR;
    }

    public function isFinal(): bool
    {
        return $this === self::DONE || $this === self::CANCELLED;
    }
}

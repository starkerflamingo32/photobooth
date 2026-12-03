<?php

declare(strict_types=1);

namespace Photobooth\Booth\Print;

/**
 * Timing parameters of FSD Appendix A, in seconds. TIME_SCALE (environment
 * BOOTH_PRINT_TIME_SCALE) shortens them for the simulated printer only.
 */
final class Timing
{
    public function __construct(
        public readonly float $sentToLayer1 = 40.0,
        public readonly float $layer = 20.0,
        public readonly float $layer4ToComplete = 20.0,
        public readonly float $takeHint = 3.0,
        public readonly float $cupsPoll = 1.0,
        public readonly float $printerPoll = 1.0,
        public readonly float $queryHang = 25.0,
        public readonly float $prepare = 10.0,
        public readonly float $busyNotice = 3.0,
        public readonly float $backendGone = 35.0,
        public readonly float $mailSend = 30.0,
        public readonly float $mailRetry = 60.0,
        public readonly float $mailKeep = 7200.0,
    ) {
    }

    /**
     * Printer-side limits scaled with the simulated clock; UI times and CUPS'
     * own kill delay (backendGone) unchanged. The mail alert times (§8c) are
     * scaled too, with floors that leave a real SMTP exchange time to finish.
     */
    public static function scaled(float $scale): self
    {
        return new self(
            sentToLayer1: 40.0 * $scale,
            layer: 20.0 * $scale,
            layer4ToComplete: 20.0 * $scale,
            takeHint: 3.0,
            cupsPoll: min(1.0, max(0.1, 1.0 * $scale)),
            printerPoll: 1.0 * $scale,
            queryHang: 25.0 * $scale,
            mailSend: max(5.0, 30.0 * $scale),
            mailRetry: max(2.0, 60.0 * $scale),
            mailKeep: max(60.0, 7200.0 * $scale),
        );
    }
}

<?php

declare(strict_types=1);

namespace Photobooth\Booth\Print\Web;

/**
 * The booth's hook in upstream's api/print.php: the Busy Gate before any
 * image work (FR-6.8, FR-6.10), then the prepared print image handed to
 * booth-printd instead of running the print command.
 */
final class PrintEntry
{
    /** Appendix B, busy notice (FR-6.17). */
    public const BUSY_TEXT = 'Drucker beschäftigt – bitte warten, bis der aktuelle Druck fertig ist';
    public const UNAVAILABLE_TEXT = 'Druckerdienst nicht erreichbar – bitte Personal rufen';

    public function __construct(
        private readonly ServiceClient $client,
    ) {
    }

    public static function create(): self
    {
        return new self(ServiceClient::create());
    }

    /**
     * null when printing may go on, else the JSON answer for the browser.
     *
     * @return array<string, mixed>|null
     */
    public function gate(): ?array
    {
        try {
            $r = $this->client->call(['op' => 'gate']);
        } catch (ServiceUnavailable) {
            return self::unavailable();
        }
        if ($r['busy'] ?? false) {
            return self::busy();
        }
        // Test stack only: a slow image preparation (FR-7.21 test, BOOTH_PRINT_TEST_HOOKS).
        $delay = (float) ($r['test_prepare_delay'] ?? 0);
        if ($delay > 0) {
            usleep((int) ($delay * 1_000_000));
        }
        return null;
    }

    /** @return array<string, mixed> the JSON answer for the browser */
    public function print(string $printFile, string $photo, int $copies): array
    {
        try {
            $r = $this->client->call(['op' => 'print', 'file' => $printFile, 'photo' => $photo, 'copies' => $copies]);
        } catch (ServiceUnavailable) {
            return self::unavailable();
        }
        if ($r['ok'] ?? false) {
            return ['status' => 'ok', 'booth_print' => true, 'request' => $r['request']];
        }
        if ($r['busy'] ?? false) {
            return self::busy();
        }
        return ['status' => 'error', 'booth_print' => true, 'error' => (string) ($r['error'] ?? 'print failed')];
    }

    /** @return array<string, mixed> */
    private static function busy(): array
    {
        return ['status' => 'error', 'booth_print' => true, 'busy' => true, 'error' => self::BUSY_TEXT];
    }

    /** @return array<string, mixed> */
    private static function unavailable(): array
    {
        return ['status' => 'error', 'booth_print' => true, 'error' => self::UNAVAILABLE_TEXT];
    }
}

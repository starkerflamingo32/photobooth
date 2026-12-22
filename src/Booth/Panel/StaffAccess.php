<?php

declare(strict_types=1);

namespace Photobooth\Booth\Panel;

use Photobooth\Booth\Print\Tracker\Stage;

/**
 * Standalone mode (FSD §12d): a 6-digit PIN on the booth screen opens the printer problem at hand, and
 * nothing else. The right PIN gives the booth page a random key for that problem; it is no login
 * (FR-12d.4), ends with the problem and after T_STAFF_IDLE without input (FR-12d.7). staff.json holds
 * the wrong tries, the lock (FR-12d.6) and the hash of the open key.
 */
final class StaffAccess
{
    public const DIGITS = 6;
    public const MAX_WRONG = 5;
    /** Appendix A. */
    public const T_PIN_LOCK = 300;
    public const T_STAFF_IDLE = 60;
    /** The source of its log entries (FR-12d.9). */
    public const SOURCE = 'Booth-Bildschirm';

    /** @param array<string, mixed> $config */
    public function __construct(
        private readonly PanelStore $store,
        private readonly array $config,
    ) {
    }

    /** @param array<string, mixed> $config */
    public static function create(array $config): self
    {
        return new self(PanelStore::create(), $config);
    }

    /** FR-12d.3: only a hash counts as set. */
    public function pinSet(): bool
    {
        return self::hash($this->config) !== null;
    }

    /** @param array<string, mixed> $config */
    private static function hash(array $config): ?string
    {
        $hash = $config['login']['staff_pin'] ?? null;
        return is_string($hash) && (password_get_info($hash)['algo'] ?? null) !== null ? $hash : null;
    }

    /** FR-12d.1, FR-12d.3 */
    public function on(): bool
    {
        return (bool) ($this->store->read('panel')['standalone'] ?? false) && $this->pinSet();
    }

    /**
     * The problem staff can resolve: a copy waiting for a decision, or the stopped queue no copy waits
     * on (the same condition as "Warteschlange freigeben", FR-12b.43). Null: none.
     *
     * @param array<string, mixed>|null $state booth-printd's state
     * @return array{kind: 'copy'|'queue', request: ?string, k: ?int, n: ?int, mismatch: bool, prompt: ?string}|null
     */
    public static function problem(?array $state): ?array
    {
        $request = is_array($state['request'] ?? null) ? $state['request'] : null;
        $copies = is_array($request['copies'] ?? null) ? $request['copies'] : [];
        $copy = end($copies);
        if ($request !== null && is_array($copy) && ($request['phase'] ?? '') !== 'finished'
            && in_array($copy['stage'] ?? '', [Stage::ERROR->value, Stage::AWAIT_OPERATOR->value], true)) {
            return [
                'kind' => 'copy',
                'request' => (string) ($request['id'] ?? ''),
                'k' => (int) ($copy['k'] ?? 0),
                'n' => (int) ($request['n'] ?? 0),
                'mismatch' => (bool) ($copy['media_mismatch'] ?? false),
                'prompt' => isset($state['query']['prompt']) ? (string) $state['query']['prompt'] : null,
            ];
        }
        if ($state !== null && ($state['cups']['queue_stopped'] ?? false) && ($state['cups']['release'] ?? false)) {
            return ['kind' => 'queue', 'request' => null, 'k' => null, 'n' => null, 'mismatch' => false, 'prompt' => null];
        }
        return null;
    }

    /**
     * What the booth page offers now: "Personal" for a copy or the queue, or nothing (FR-12d.2).
     *
     * @param array<string, mixed>|null $state
     */
    public function offer(?array $state): ?string
    {
        return $this->on() ? (self::problem($state)['kind'] ?? null) : null;
    }

    /**
     * One PIN entry (FR-12d.4, FR-12d.6). The digits are never kept or logged (FR-12d.9).
     *
     * @return array{ok: bool, key?: string, error?: string, wait?: int} error: `wrong` or `locked`
     */
    public function enter(string $pin, float $now): array
    {
        return $this->store->update(function (array &$s) use ($pin, $now): array {
            $until = (float) ($s['locked_until'] ?? 0);
            if ($until > $now) {
                return ['ok' => false, 'error' => 'locked', 'wait' => (int) ceil($until - $now)];
            }
            $hash = self::hash($this->config);
            $right = $hash !== null && preg_match('/^\d{' . self::DIGITS . '}$/D', $pin) === 1 && password_verify($pin, $hash);
            $this->log($right ? 'staff-pin-ok' : 'staff-pin-wrong', $now);
            if (!$right) {
                $wrong = (int) ($s['wrong'] ?? 0) + 1;
                $s = ['wrong' => $wrong];
                if ($wrong >= self::MAX_WRONG) {
                    $s = ['wrong' => 0, 'locked_until' => $now + self::T_PIN_LOCK];
                    $this->log('staff-pin-locked', $now);
                    return ['ok' => false, 'error' => 'locked', 'wait' => self::T_PIN_LOCK];
                }
                return ['ok' => false, 'error' => 'wrong'];
            }
            $key = bin2hex(random_bytes(16));
            $s = ['wrong' => 0, 'key' => hash('sha256', $key), 'input' => $now];
            return ['ok' => true, 'key' => $key];
        }, 'staff');
    }

    /** True while $key is the open one; $input: staff touched the screen since the last call (FR-12d.7). */
    public function open(string $key, bool $input, float $now): bool
    {
        if ($key === '') {
            return false;
        }
        return $this->store->update(static function (array &$s) use ($key, $input, $now): bool {
            if (!isset($s['key']) || !hash_equals((string) $s['key'], hash('sha256', $key))) {
                return false;
            }
            if ($now - (float) ($s['input'] ?? 0) > self::T_STAFF_IDLE) {
                unset($s['key'], $s['input']);
                return false;
            }
            if ($input) {
                $s['input'] = $now;
            }
            return true;
        }, 'staff');
    }

    public function close(): void
    {
        $this->store->update(static function (array &$s): void {
            unset($s['key'], $s['input']);
        }, 'staff');
    }

    /** @param array<string, mixed> $more */
    public function log(string $what, float $now, array $more = []): void
    {
        $this->store->log(['t' => $now, 'what' => $what, 'browser' => self::SOURCE] + $more);
    }
}

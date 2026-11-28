<?php

declare(strict_types=1);

namespace Photobooth\Booth\Print\Web;

/**
 * Shared checks of the operator endpoints (api/booth/decide.php,
 * auto-resume.php, supplies.php, sheet.php): POST, operator access
 * (FR-12b.2) and CSRF.
 * A refused call is logged by booth-printd.
 */
final class OperatorEndpoint
{
    /**
     * @param array<string, mixed> $config
     * @param array<string, mixed> $session
     * @param array<string, mixed> $input
     * @return array{0: int, 1: array<string, mixed>}|null null when the call may go on, else [HTTP status, answer]
     */
    public static function refuse(string $what, array $config, array $session, array $input, string $method, ServiceClient $client): ?array
    {
        $reason = null;
        $status = 403;
        if ($method !== 'POST') {
            [$reason, $status] = ['method', 405];
        } elseif (!OperatorAccess::allowed($config, $session)) {
            $reason = 'not logged in';
        } elseif (!hash_equals((string) ($session['csrf'] ?? ''), (string) ($input['csrf'] ?? ''))) {
            $reason = 'csrf';
        }
        if ($reason === null) {
            return null;
        }
        try {
            $client->call(['op' => 'refused', 'what' => $what, 'reason' => $reason, 'browser' => self::browser($input)]);
        } catch (ServiceUnavailable) {
            // Nothing to log to; the call is refused anyway.
        }
        return [$status, ['ok' => false, 'error' => $reason === 'not logged in' ? 'login' : $reason]];
    }

    /**
     * Which browser sent it (FR-12b.38): the page's own id plus the user agent.
     *
     * @param array<string, mixed> $input
     */
    public static function browser(array $input): string
    {
        $id = preg_replace('/[^A-Za-z0-9-]/', '', (string) ($input['browser'] ?? '')) ?? '';
        $ua = substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 120);
        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        return trim(substr($id, 0, 40) . ' ' . $ip . ' ' . $ua);
    }

    /** @return array<string, mixed> the request body (JSON or form) */
    public static function input(): array
    {
        $raw = (string) file_get_contents('php://input');
        $json = json_decode($raw, true);
        return is_array($json) ? $json : $_POST;
    }
}

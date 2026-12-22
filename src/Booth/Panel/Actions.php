<?php

declare(strict_types=1);

namespace Photobooth\Booth\Panel;

/**
 * The panel's four actions (FSD FR-12c.18): load the booth page again, restart the print service,
 * restart or shut down the laptop. Refused while a copy is being sent or printed (FR-12c.19).
 */
final class Actions
{
    public const ALL = ['reload', 'printd', 'reboot', 'shutdown'];

    /**
     * A copy is on its way to paper; one that waits for a decision is not.
     *
     * @param array<string, mixed>|null $state booth-printd's state
     */
    public static function printing(?array $state): bool
    {
        $request = $state['request'] ?? null;
        if (!is_array($request) || ($request['phase'] ?? '') === 'finished') {
            return false;
        }
        $copies = is_array($request['copies'] ?? null) ? $request['copies'] : [];
        $copy = end($copies);
        return !is_array($copy) || !in_array($copy['stage'] ?? '', ['ERROR', 'AWAIT_OPERATOR'], true);
    }

    /**
     * The command line of `reboot` and `shutdown`: Photobooth's own command, run as upstream's
     * api/shellCommand.php does. BOOTH_PANEL_SUDO=0 (test stack): without sudo.
     *
     * @param array<string, mixed> $config
     */
    public static function command(string $action, array $config): ?string
    {
        $cmd = trim((string) ($config['commands'][$action] ?? ''));
        if ($cmd === '') {
            return null;
        }
        return (getenv('BOOTH_PANEL_SUDO') === '0' ? '' : 'sudo -n ') . $cmd;
    }
}

<?php

declare(strict_types=1);

namespace Photobooth\Booth\Print\Web;

/**
 * Who may see the full print state and decide (FSD FR-12b.2): the same rule
 * as upstream's admin panel (`admin/admin_boot.php`). With upstream's login
 * enabled, only an admin session; with it disabled, upstream has no login at
 * all and the admin panel is open too, so the photobooth-setup configuration
 * must enable the login on the booth.
 */
final class OperatorAccess
{
    /**
     * @param array<string, mixed> $config
     * @param array<string, mixed> $session
     */
    public static function allowed(array $config, array $session): bool
    {
        if (!($config['login']['enabled'] ?? false)) {
            return true;
        }
        return ($session['auth'] ?? false) === true;
    }
}

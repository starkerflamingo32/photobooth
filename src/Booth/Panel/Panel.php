<?php

declare(strict_types=1);

namespace Photobooth\Booth\Panel;

use Photobooth\Helper;
use Photobooth\Service\ConfigurationService;
use Photobooth\Service\ProcessService;
use Photobooth\Utility\PathUtility;

/**
 * The operator panel's changes (FSD §12c). A changed setting is held in panel.json; the kiosk
 * reports a safe moment (FR-12c.9) and only then the change goes into Photobooth's configuration,
 * so server and kiosk both use the old value until then. "Drucken erlauben" and "E-Mail
 * aktivieren" off act at once (FR-12c.13).
 */
final class Panel
{
    /** @var callable(array<string, bool|int>): void writes values into Photobooth's configuration */
    private $save;

    /**
     * @param array<string, mixed> $config the effective configuration (defaults merged)
     * @param callable(array<string, bool|int>): void $save
     */
    public function __construct(
        private readonly PanelStore $store,
        private readonly array $config,
        callable $save,
    ) {
        $this->save = $save;
    }

    /** @param array<string, mixed> $config the effective configuration (defaults merged) */
    public static function create(array $config): self
    {
        return new self(PanelStore::create(), $config, static function (array $values): void {
            // As the admin panel saves: the user's own values, read again now, with the changes in them.
            $file = PathUtility::getAbsolutePath('config/my.config.inc.php');
            Helper::clearCache($file);
            $user = is_file($file) ? (include $file) : [];
            $user = is_array($user) ? $user : [];
            foreach ($values as $key => $value) {
                $user = PanelSettings::intoConfig((string) $key, $value, $user);
            }
            (new ConfigurationService())->update($user);
            // USB sync and the buzzer server read the settings once, at their start; the page load starts them.
            ProcessService::getInstance()->shutdown();
        });
    }

    // --- for the guest pages ---------------------------------------------------------------

    /**
     * What every booth page polls: held changes waiting, the pause, and which requests are refused now.
     *
     * @return array{held: bool, paused: bool, print: bool, mail: bool, reload: ?float}
     */
    public function forKiosk(): array
    {
        $p = $this->store->read('panel');
        return [
            'held' => ($p['held'] ?? []) !== [] || (bool) ($p['pause_held'] ?? false),
            'paused' => (bool) ($p['paused'] ?? false),
            'print' => self::printOn($p),
            'mail' => $this->mailOn($p),
            'reload' => $p['reload'] ?? null,
        ];
    }

    public function printAllowed(): bool
    {
        return self::printOn($this->store->read('panel'));
    }

    public function mailAllowed(): bool
    {
        return $this->mailOn($this->store->read('panel'));
    }

    public function paused(): bool
    {
        return (bool) ($this->store->read('panel')['paused'] ?? false);
    }

    // --- changes ---------------------------------------------------------------------------

    /**
     * Changes settings (FR-12c.8). Returns the reason when nothing was changed: `invalid`, `no-pin`
     * (standalone mode without a PIN, FR-12d.3), or, without $confirmed, `no-photo` / `no-buttons` (FR-12c.15).
     *
     * @param array<mixed> $changes setting => value
     */
    public function change(array $changes, bool $confirmed, string $browser, float $now, string $what = 'setting'): ?string
    {
        $values = [];
        foreach ($changes as $key => $value) {
            $v = PanelSettings::valid((string) $key, $value);
            if ($v === null) {
                return 'invalid';
            }
            $values[(string) $key] = $v;
        }
        if ($values === []) {
            return 'invalid';
        }
        if (($values[PanelSettings::STANDALONE] ?? false) && !(new StaffAccess($this->store, $this->config))->pinSet()) {
            return 'no-pin';
        }
        return $this->store->update(function (array &$p) use ($values, $confirmed, $browser, $now, $what): ?string {
            $wanted = $this->wanted($p);
            $reason = PanelSettings::noPhotoReason($wanted, $values);
            if ($reason !== null && !$confirmed) {
                return $reason;
            }
            foreach ($values as $key => $value) {
                if ($wanted[$key] === $value) {
                    continue;
                }
                $this->store->log(['t' => $now, 'what' => $what, 'key' => $key, 'old' => $wanted[$key], 'new' => $value, 'browser' => $browser]);
                if (in_array($key, PanelSettings::OWN, true)) {
                    $key === PanelSettings::PRINT_ALLOWED ? $p['print_off'] = !$value : $p[explode('.', $key)[1]] = $value;
                    $p['applied'][$key] = $now;
                    continue;
                }
                if ($key === PanelSettings::MAIL) {
                    // Off refuses mails at once; the configuration follows at the safe moment.
                    $p['mail_off'] = !$value;
                }
                unset($p['held'][$key], $p['applied'][$key]);
                if ($key === PanelSettings::MAIL && !$value) {
                    $p['applied'][$key] = $now;
                }
                if (PanelSettings::fromConfig($key, $this->config) !== $value) {
                    $p['held'][$key] = $value;
                }
            }
            return null;
        });
    }

    /**
     * A safe moment (FR-12c.9), or the operator's "Trotzdem anwenden" (FR-12c.14): the held changes
     * take effect. True when the kiosk must load its page again.
     */
    public function applyHeld(float $now): bool
    {
        $p = $this->store->read('panel');
        if (($p['held'] ?? []) === [] && !($p['pause_held'] ?? false)) {
            return false;
        }
        return $this->store->update(function (array &$p) use ($now): bool {
            $held = $p['held'] ?? [];
            if (is_array($held) && $held !== []) {
                ($this->save)($held);
                foreach (array_keys($held) as $key) {
                    $p['applied'][$key] = $p['applied'][$key] ?? $now;
                }
            }
            $p['held'] = [];
            // The configuration says it now; a later "on" in the admin panel must count.
            $p['mail_off'] = false;
            if ($p['pause_held'] ?? false) {
                $p['pause_held'] = false;
                $p['paused'] = true;
            }
            return $held !== [];
        });
    }

    /** FR-12c.16: the pause begins at the next safe moment; "Weiter" ends it at once. */
    public function pause(bool $on, string $browser, float $now): void
    {
        $this->store->update(function (array &$p) use ($on, $browser, $now): void {
            $was = ($p['paused'] ?? false) || ($p['pause_held'] ?? false);
            if ($was === $on) {
                return;
            }
            $p['pause_held'] = $on;
            if (!$on) {
                $p['paused'] = false;
            }
            $this->store->log(['t' => $now, 'what' => 'pause', 'old' => $was, 'new' => $on, 'browser' => $browser]);
        });
    }

    /** FR-12c.18: the kiosk loads its page again at its next poll. */
    public function reloadKiosk(float $now): void
    {
        $this->store->update(static function (array &$p) use ($now): void {
            $p['reload'] = $now;
        });
    }

    /** One of the panel's actions, for the log (FR-12c.24). */
    public function note(string $what, string $browser, float $now): void
    {
        $this->store->log(['t' => $now, 'what' => $what, 'browser' => $browser]);
    }

    /** FR-12c.17: the settings now wanted become the event start. */
    public function storeEventStart(float $now): void
    {
        $this->store->update(function (array &$p) use ($now): void {
            $p['event_start'] = ['t' => $now, 'values' => $this->wanted($p)];
        });
        $this->store->log(['t' => $now, 'what' => 'event-start', 'browser' => 'booth-mode']);
    }

    /** FR-12c.17: every setting back to the event start, under FR-12c.9. False when none is stored. */
    public function backToEventStart(string $browser, float $now): bool
    {
        $values = $this->store->read('panel')['event_start']['values'] ?? null;
        if (!is_array($values)) {
            return false;
        }
        $known = array_filter($values, static fn (mixed $v, string|int $k): bool => PanelSettings::valid((string) $k, $v) !== null, ARRAY_FILTER_USE_BOTH);
        if (!(new StaffAccess($this->store, $this->config))->pinSet()) {
            // The PIN was removed since: standalone mode stays off, everything else goes back.
            unset($known[PanelSettings::STANDALONE]);
        }
        return $this->change($known, true, $browser, $now, 'event-start-restore') === null;
    }

    // --- for the panel ---------------------------------------------------------------------

    /**
     * Every setting with the value in effect, the held value and "Aktiv seit" (FR-12c.8, FR-12c.12),
     * the pause and the log since the event start (FR-12c.24).
     *
     * @return array<string, mixed>
     */
    public function forOperator(): array
    {
        $p = $this->store->read('panel');
        $settings = [];
        foreach (PanelSettings::ALL as $key => $def) {
            $held = $p['held'][$key] ?? null;
            $value = self::own($p, $key) ?? PanelSettings::fromConfig($key, $this->config);
            if ($key === PanelSettings::MAIL && ($p['mail_off'] ?? false)) {
                // Mails are refused already; that the configuration follows later is nothing to wait for.
                [$value, $held] = [false, null];
            }
            $settings[$key] = [
                'value' => $value,
                'held' => $held,
                'active_since' => $held === null ? ($p['applied'][$key] ?? null) : null,
            ];
        }
        $start = $p['event_start']['t'] ?? null;
        return [
            'settings' => $settings,
            'paused' => (bool) ($p['paused'] ?? false),
            'pause_held' => (bool) ($p['pause_held'] ?? false),
            'event_start' => $start,
            'log' => $this->store->entries((float) ($start ?? 0), 50),
        ];
    }

    /**
     * The values the operator wants: in effect, or held on top.
     *
     * @param array<string, mixed> $p
     * @return array<string, bool|int|null>
     */
    private function wanted(array $p): array
    {
        $out = [];
        foreach (array_keys(PanelSettings::ALL) as $key) {
            $out[$key] = self::own($p, $key) ?? $p['held'][$key] ?? PanelSettings::fromConfig($key, $this->config);
        }
        return $out;
    }

    /**
     * One of the booth's own switches; null for a setting of the configuration.
     *
     * @param array<string, mixed> $p
     */
    private static function own(array $p, string $key): ?bool
    {
        return match ($key) {
            PanelSettings::PRINT_ALLOWED => self::printOn($p),
            PanelSettings::STANDALONE => (bool) ($p['standalone'] ?? false),
            PanelSettings::ALARM_SOUND => (bool) ($p['alarm_sound'] ?? true),
            PanelSettings::PUSH => (bool) ($p['push'] ?? true),
            default => null,
        };
    }

    /** @param array<string, mixed> $p */
    private static function printOn(array $p): bool
    {
        return !($p['print_off'] ?? false);
    }

    /**
     * Mail off on the panel, or off in the configuration (an old page may still show its button).
     *
     * @param array<string, mixed> $p
     */
    private function mailOn(array $p): bool
    {
        return !($p['mail_off'] ?? false) && (bool) PanelSettings::fromConfig(PanelSettings::MAIL, $this->config);
    }
}

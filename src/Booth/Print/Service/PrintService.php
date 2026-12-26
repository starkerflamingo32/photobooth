<?php

declare(strict_types=1);

namespace Photobooth\Booth\Print\Service;

use Photobooth\Booth\Print\Cups\BackendMessage;
use Photobooth\Booth\Print\Cups\CupsClient;
use Photobooth\Booth\Print\Cups\CupsPort;
use Photobooth\Booth\Print\Cups\FastReturnCheck;
use Photobooth\Booth\Print\Image\PrintImage;
use Photobooth\Booth\Mail\GuestAccountPause;
use Photobooth\Booth\Mail\SmtpFailure;
use Photobooth\Booth\Panel\Actions;
use Photobooth\Booth\Panel\PanelWatch;
use Photobooth\Booth\Print\Notify\MailAlerts;
use Photobooth\Booth\Print\Notify\MailSettings;
use Photobooth\Booth\Print\Notify\MailTransport;
use Photobooth\Booth\Print\Notify\Outbox;
use Photobooth\Booth\Print\Notify\ProcessMailTransport;
use Photobooth\Booth\Print\Query\HeldCopyEvidence;
use Photobooth\Booth\Print\Query\QueryResult;
use Photobooth\Booth\Print\Supply\Supplies;
use Photobooth\Booth\Print\Timing;
use Photobooth\Booth\Print\Tracker\Request;
use Photobooth\Booth\Print\Tracker\Stage;
use Photobooth\Booth\Print\Tracker\Tracker;

/**
 * booth-printd: the one writer of print state (FSD §2.3, Method → Source
 * layout). Polls CUPS (§9), drives the tracker (§5), keeps the Busy Gate (§6),
 * runs the printer status query while the queue is stopped (FR-9.7) and
 * answers the web side over a Unix socket.
 */
final class PrintService
{
    /** Fallback job options, as upstream prints (FR-8b.4). */
    public const UPSTREAM_OPTIONS = PrintImage::UPSTREAM_OPTIONS;

    private Tracker $tracker;
    private bool $queueStopped = false;
    /** The booth itself stopped the queue (restart hold, FR-5.13): not a printer error. */
    private bool $heldByBooth = false;
    /** FR-9.15: no printer status query before this time (a stopped backend may still be attached). */
    private float $queryNotBefore = 0.0;
    /** NFR-13.4: result of the startup check (FastReturnCheck::OK / MISSING / UNREADABLE), null when not checked. */
    private ?string $fastReturn = null;
    private bool $accepting = true;
    private int $printerState = 0;
    private string $printerMessage = '';
    private bool $cupsReachable = false;
    private ?float $lastPoll = null;
    /** @var array<int, string> last job-printer-state-message per job */
    private array $jobMessage = [];
    private ?string $printFile = null;
    /** The current request's prepared print image (§8b); null without an image command. */
    private ?PrintImage $image = null;
    /** A 'submit' waits for the image preparation to end. */
    private bool $submitWaiting = false;
    /** Test stack only: seconds the image preparation sleeps first (T-8b-c timeout). */
    private float $testImageDelay = 0.0;
    /** Test stack only: the image preparation reads a file that does not exist (T-8b-c unreadable). */
    private bool $testImageUnreadable = false;
    private bool $autoResume = true;
    private Supplies $supplies;
    private HeldCopyEvidence $evidence;
    private ?string $evidenceFor = null;
    private ?Process $query = null;
    private float $queryEndedAt = 0.0;
    private float $queryStartedAt = 0.0;
    private ?QueryResult $lastQuery = null;
    /** @var list<array<string, mixed>> requests since the service started (FR-12b.10) */
    private array $history = [];
    private float $startedAt;
    private bool $dirty = true;
    private bool $running = true;
    /** Test stack only: seconds the web side waits before preparing the image (FR-7.21 test). */
    private float $testPrepareDelay = 0.0;
    /** The timing from the environment; test-set may replace $timing until the next test-reset. */
    private Timing $baseTiming;
    /** @var list<array<string, mixed>> */
    private array $serviceLog = [];
    /** §8c: the "E-Mail bei Druckerproblemen" switch (FR-8c.16), alert rules, waiting alerts. */
    private bool $mailOn = true;
    private MailAlerts $alerts;
    private Outbox $outbox;
    /** The alert being sent now, and when its attempt started (FR-8c.10). */
    private ?string $mailSending = null;
    private float $mailStartedAt = 0.0;
    /** @var array{configured: bool, guest: bool, admin: bool, admin_on: bool, admin_incomplete: bool, guest_from: ?string, admin_from: ?string, backup: bool, backup_from: ?string, to: ?string}|null last mail settings seen (FR-8c.18, FR-8c.28–8c.35) */
    private ?array $mailSettings = null;
    /** FR-8.18: {{LOW_THRESHOLD}} as the operator set it, one value for paper and ink. */
    private int $lowThreshold = Supplies::LOW_THRESHOLD;
    /** FR-8c.25, FR-8c.26: the switches for the low and the last alert (mail only). */
    private bool $mailLow = true;
    private bool $mailLast = true;
    /** The recipient of the attempt running now (logged with mail-sent). */
    private ?string $mailSendingTo = null;
    /** FR-8c.29, FR-8c.31: the account of the attempt running now. */
    private ?string $mailSendingAccount = null;
    /** @var array<string, list<array{account: string, kind: string, t: float}>> failed attempts of the waiting alerts, by id (FR-8c.31, FR-8c.36) */
    private array $mailTried = [];
    /** FR-8e.14: the guest account pauses (last seen). */
    private bool $guestPaused = false;
    /** Test stack only: {{T_mail_keep}} for the next alerts (T-8c-n runs it at unit level; integration uses it for speed). */
    private ?float $testMailKeep = null;
    /** Test stack only: {{T_mail_send}} for the next attempts (T-8c-k holds an attempt through a whole print). */
    private ?float $testMailSend = null;

    /**
     * @param list<string> $queryCommand the fixed printer status query command line (NFR-15.4)
     * @param list<string>|null $imageCommand the print image preparation (§8b); null sends
     *                                        upstream's print image unprepared (unit tests only)
     */
    public function __construct(
        private readonly CupsPort $cups,
        private readonly StateStore $store,
        private Timing $timing,
        private readonly array $queryCommand,
        private readonly ?array $imageCommand = null,
        private readonly ?FastReturnCheck $fastReturnCheck = null,
        private readonly ?MailTransport $mail = null,
        private readonly ?GuestAccountPause $guestPause = null,
        private readonly ?PanelWatch $watch = null,
    ) {
        $this->baseTiming = $timing;
        $this->tracker = new Tracker($timing);
        $this->evidence = new HeldCopyEvidence();
        $this->startedAt = microtime(true);
        $settings = $store->readSettings();
        // On by default (FR-12b.21), kept across restarts (FR-12b.36).
        $this->autoResume = (bool) ($settings['auto_resume'] ?? true);
        // Kept across restarts (FR-8.5); unknown until first set (FR-8.7).
        $this->supplies = Supplies::fromArray(is_array($settings['supplies'] ?? null) ? $settings['supplies'] : null);
        // On by default (FR-8c.16), kept across restarts (FR-8c.17); waiting alerts too (FR-8c.14).
        $this->mailOn = (bool) ($settings['mail_alerts'] ?? true);
        // FR-8.20, FR-8c.27: kept across restarts; 3 and on until set.
        $this->lowThreshold = Supplies::thresholdOf($settings);
        $this->mailLow = (bool) ($settings['mail_low'] ?? true);
        $this->mailLast = (bool) ($settings['mail_last'] ?? true);
        $saved = $store->readOutbox();
        $this->alerts = MailAlerts::fromArray(is_array($saved['alerted'] ?? null) ? $saved['alerted'] : null);
        $this->outbox = Outbox::fromArray($saved);
    }

    /** @return list<string> */
    public static function defaultQueryCommand(): array
    {
        $prefix = self::adminPrefix();
        return array_merge($prefix, ['/usr/bin/env', 'BACKEND=canonselphyneo', '/usr/lib/cups/backend/gutenprint53+usb', '-s']);
    }

    /**
     * `sudo -n` on the laptop (BOOTH_PRINT_SUDO=1), nothing in Docker.
     *
     * @return list<string>
     */
    public static function adminPrefix(): array
    {
        return getenv('BOOTH_PRINT_SUDO') === '1' ? ['sudo', '-n'] : [];
    }

    public static function fromEnvironment(): self
    {
        $scale = getenv('BOOTH_PRINT_TIME_SCALE');
        $timing = is_string($scale) && $scale !== '' ? Timing::scaled((float) $scale) : new Timing();
        return new self(
            new CupsClient('selphy', null, self::adminPrefix()),
            new StateStore(StateStore::defaultDir()),
            $timing,
            self::defaultQueryCommand(),
            self::defaultImageCommand(),
            new FastReturnCheck(getenv('BOOTH_PRINT_CUPS_FILES_CONF') ?: null, self::adminPrefix()),
            ProcessMailTransport::forBooth(StateStore::defaultDir()),
            GuestAccountPause::forBooth(),
            PanelWatch::fromEnvironment(),
        );
    }

    /** @return list<string> */
    public static function defaultImageCommand(): array
    {
        return ['python3', dirname(__DIR__, 4) . '/bin/booth-print-image'];
    }

    /** Startup: restore the request and hold anything unfinished (FR-5.13). */
    public function boot(float $now): void
    {
        $saved = $this->store->readState();
        if (is_array($saved['request'] ?? null)) {
            $this->tracker->request = Request::fromArray($saved['request']);
            $this->printFile = $saved['print_file'] ?? null;
        }
        $unfinished = [];
        $processing = [];
        try {
            foreach ($this->cups->unfinishedJobs() as $j) {
                $unfinished[] = $j['id'];
                if ($j['state'] === CupsClient::JOB_PROCESSING) {
                    $processing[] = $j['id'];
                }
            }
        } catch (\Throwable $e) {
            $this->note($now, 'cups-unreachable', ['error' => $e->getMessage()]);
        }
        $this->apply($this->tracker->restart($unfinished, $now), $now);
        $copy = $this->tracker->currentCopy();
        if ($unfinished !== [] || ($copy !== null && ($copy->stage?->isWaiting() ?? false))) {
            // Nothing may reach the printer before the operator decides.
            $ok = $this->cups->disable();
            $this->heldByBooth = $ok;
            $this->note($now, 'queue-disabled', ['reason' => 'restart', 'ok' => $ok, 'jobs' => $unfinished]);
            if ($processing !== []) {
                $this->backendMayRun($now, 'restart', $processing);
            }
        }
        if ($this->fastReturnCheck !== null) {
            // NFR-13.4, FR-12b.19: checked once per start.
            $check = $this->fastReturnCheck->run();
            $this->fastReturn = $check['result'];
            $this->note($now, 'fast-return-check', $check + ($check['result'] !== FastReturnCheck::OK ? ['level' => 'warning'] : []));
        }
        $this->note($now, 'service-start', ['auto_resume' => $this->autoResume, 'mail_alerts' => $this->mailOn, 'mail_waiting' => $this->outbox->count(), 'low_threshold' => $this->lowThreshold, 'mail_low' => $this->mailLow, 'mail_last' => $this->mailLast]);
        $this->flush($now);
    }

    public function run(): void
    {
        $path = $this->store->socketPath();
        @unlink($path);
        $server = @stream_socket_server('unix://' . $path, $errno, $errstr);
        if ($server === false) {
            throw new \RuntimeException('cannot listen on ' . $path . ': ' . $errstr);
        }
        @chmod($path, 0660);
        $this->boot(microtime(true));
        if (function_exists('pcntl_async_signals')) {
            pcntl_async_signals(true);
            foreach ([SIGTERM, SIGINT] as $sig) {
                pcntl_signal($sig, function () {
                    $this->running = false;
                });
            }
        }
        while ($this->running) {
            $read = [$server];
            $write = null;
            $except = null;
            if (@stream_select($read, $write, $except, 0, 100000) > 0) {
                $conn = @stream_socket_accept($server, 0.5);
                if ($conn !== false) {
                    $this->serve($conn);
                }
            }
            $this->step(microtime(true));
        }
        $this->stopQuery(microtime(true), 'service stop');
        $this->image?->abandon();
        // An attempt cut off here is tried again after the restart (FR-8c.14).
        $this->mail?->stop();
        $this->note(microtime(true), 'service-stop');
        $this->flush(microtime(true));
        fclose($server);
        @unlink($path);
    }

    /** @param resource $conn */
    private function serve($conn): void
    {
        stream_set_timeout($conn, 2);
        $line = fgets($conn, 65536);
        $req = is_string($line) ? json_decode($line, true) : null;
        $resp = is_array($req) ? $this->handle($req, microtime(true)) : ['ok' => false, 'error' => 'bad request'];
        fwrite($conn, json_encode($resp, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
        fclose($conn);
    }

    /**
     * One request from the web side.
     *
     * @param array<string, mixed> $req
     * @return array<string, mixed>
     */
    public function handle(array $req, float $now): array
    {
        $resp = match ($req['op'] ?? '') {
            'gate' => ['ok' => true, 'busy' => $this->busy()] + ($this->testPrepareDelay > 0 ? ['test_prepare_delay' => $this->testPrepareDelay] : []),
            'print' => $this->opPrint($req, $now),
            'decide' => $this->opDecide($req, $now),
            'set-auto-resume' => $this->opAutoResume($req, $now),
            'set-mail-alerts' => $this->opMailAlerts($req, $now),
            'set-low-threshold' => $this->opLowThreshold($req, $now),
            'set-mail-low' => $this->opSupplyMail('low', $req, $now),
            'set-mail-last' => $this->opSupplyMail('last', $req, $now),
            'release-queue' => $this->opReleaseQueue($req, $now),
            'set-supply' => $this->opSetSupply($req, $now),
            'sheet' => $this->opSheet($req, $now),
            'state' => ['ok' => true, 'state' => $this->state($now)],
            'refused' => $this->opRefused($req, $now),
            'restart' => $this->opRestart($req, $now),
            'test-reset' => $this->opTestReset($now),
            'test-set' => $this->opTestSet($req),
            'test-restart' => $this->opTestRestart(),
            'test-print-image' => getenv('BOOTH_PRINT_TEST_HOOKS') === '1'
                ? ['ok' => $this->image?->ok() ?? false, 'file' => $this->image?->target, 'source' => $this->image?->source]
                : ['ok' => false, 'error' => 'test hooks off'],
            'test-prepare' => $this->opTestPrepare($req, $now),
            // Test stack only: a CUPS job as booth-printd's CUPS interface reports it (T-9-c, T-9-f).
            'test-cups-job' => getenv('BOOTH_PRINT_TEST_HOOKS') === '1'
                ? ['ok' => true, 'job' => $this->cups->job((int) ($req['job'] ?? 0))]
                : ['ok' => false, 'error' => 'test hooks off'],
            'test-log' => getenv('BOOTH_PRINT_TEST_HOOKS') === '1' ? ['ok' => true, 'log' => $this->store->tailLog(2000)] : ['ok' => false, 'error' => 'test hooks off'],
            default => ['ok' => false, 'error' => 'unknown op'],
        };
        $this->flush($now);
        return $resp;
    }

    /** Busy Gate (FR-6.1, FR-6.12): a request unfinished, or a printer error / stopped queue. */
    public function busy(): bool
    {
        $r = $this->tracker->request;
        return ($r !== null && $r->isUnfinished()) || $this->queueStopped;
    }

    /** @param array<string, mixed> $req */
    private function opPrint(array $req, float $now): array
    {
        $file = (string) ($req['file'] ?? '');
        if ($this->busy()) {
            $this->note($now, 'print-rejected', ['photo' => $req['photo'] ?? null, 'reason' => 'busy']);
            return ['ok' => false, 'busy' => true];
        }
        if ($file === '' || !is_file($file)) {
            return ['ok' => false, 'error' => 'print file missing'];
        }
        $this->printFile = $file;
        $id = date('His', (int) $now) . '-' . substr(bin2hex(random_bytes(3)), 0, 6);
        $this->newImage($id);
        $copies = max(1, min(99, (int) ($req['copies'] ?? 1)));
        $this->freezeHistory();
        $this->apply($this->tracker->start($id, (string) ($req['photo'] ?? basename($file)), $copies, $now), $now);
        $this->history[] = ['id' => $id];
        return ['ok' => true, 'request' => $id];
    }

    /**
     * What a "Foto fehlt" from the operator must come through (FR-12b.22,
     * FR-12b.40): a power-cycle confirmation covers every case, the wait
     * prompt's "Trotzdem senden" covers itself and the normal confirmation.
     */
    private const VIA_STRENGTH = [
        HeldCopyEvidence::PROMPT_CONFIRM => 0,
        HeldCopyEvidence::PROMPT_WAIT => 1,
        HeldCopyEvidence::PROMPT_POWER_CYCLE => 2,
    ];

    /** @param array<string, mixed> $req */
    private function opDecide(array $req, float $now): array
    {
        $decision = (string) ($req['decision'] ?? '');
        $via = (string) ($req['via'] ?? HeldCopyEvidence::PROMPT_CONFIRM);
        if (!isset(self::VIA_STRENGTH[$via])) {
            $via = HeldCopyEvidence::PROMPT_CONFIRM;
        }
        $extra = array_filter([
            'browser' => $req['browser'] ?? null,
            'via' => $decision === Tracker::FOTO_FEHLT ? $via : null,
            // FR-12b.24: the operator confirmed the power cycle.
            'power_cycle_confirmed' => $via === HeldCopyEvidence::PROMPT_POWER_CYCLE ? true : null,
            // FR-12b.42: sent through the wait prompt ("Trotzdem senden").
            'wait_prompt' => $via === HeldCopyEvidence::PROMPT_WAIT ? true : null,
        ], fn ($v) => $v !== null);
        $copy = $this->tracker->currentCopy();
        $k = (int) ($req['copy'] ?? 0);
        $requestId = (string) ($req['request'] ?? '');
        $sameRequest = $requestId === '' || $requestId === $this->tracker->request?->id;
        if ($copy === null || !$sameRequest || ($k !== 0 && $copy->k !== $k) || !($copy->stage?->isWaiting() ?? false)) {
            if ($copy !== null && $sameRequest && $copy->decision !== null) {
                $this->tracker->lateDecision($decision, Tracker::SRC_OPERATOR, $now, $extra);
                $this->flushTrackerLog();
                return ['ok' => false, 'decided' => $copy->decision, 'decided_by' => $copy->decisionSource];
            }
            // FR-12b.17: nothing waits for this decision (another request or copy, or printing): logged only.
            $this->note($now, 'decision-ignored', ['decision' => $decision, 'request' => $requestId, 'copy' => $k, 'reason' => 'no copy waiting'] + $extra);
            return ['ok' => false, 'error' => 'no copy waiting'];
        }
        if ($decision === Tracker::FOTO_FEHLT) {
            $required = $this->evidence->fotoFehltPrompt();
            if (self::VIA_STRENGTH[$via] < self::VIA_STRENGTH[$required]) {
                // The evidence changed since the page asked: it shows the right prompt again.
                $this->note($now, 'decision-needs-prompt', ['decision' => $decision, 'via' => $via, 'prompt' => $required, 'browser' => $req['browser'] ?? null]);
                return ['ok' => false, 'prompt' => $required];
            }
        }
        $effects = $this->tracker->decide($decision, Tracker::SRC_OPERATOR, $now, $extra);
        $applied = $copy->decision === $decision;
        $this->apply($effects, $now);
        return ['ok' => $applied];
    }

    /**
     * FR-12b.2: a decision or switch change without operator access, logged.
     *
     * @param array<string, mixed> $req
     */
    private function opRefused(array $req, float $now): array
    {
        $this->note($now, 'operator-refused', [
            'what' => (string) ($req['what'] ?? ''),
            'reason' => (string) ($req['reason'] ?? ''),
            'browser' => $req['browser'] ?? null,
        ]);
        return ['ok' => true];
    }

    /** FR-6.18: the queue is stopped and no copy waits for a decision (no request unfinished). */
    private function canReleaseQueue(): bool
    {
        $r = $this->tracker->request;
        return $this->queueStopped && ($r === null || !$r->isUnfinished());
    }

    /**
     * FR-6.18: the operator releases a queue nothing else would re-enable:
     * stop the query, cancel every job left in it (none belongs to a request,
     * so none may print later, R3), re-enable, log.
     *
     * @param array<string, mixed> $req
     * @return array<string, mixed>
     */
    private function opReleaseQueue(array $req, float $now): array
    {
        $browser = $req['browser'] ?? null;
        if (!$this->canReleaseQueue()) {
            $reason = $this->queueStopped ? 'a copy waits for a decision' : 'queue not stopped';
            $this->note($now, 'queue-release-refused', ['reason' => $reason, 'browser' => $browser]);
            return ['ok' => false, 'error' => $reason];
        }
        $this->stopQuery($now, 'queue release');
        try {
            $before = array_map(fn (array $j): int => $j['id'], $this->cups->unfinishedJobs());
            $ok = $before === [] || $this->cups->cancelAll();
            $failed = array_map(fn (array $j): int => $j['id'], $this->cups->unfinishedJobs());
        } catch (\Throwable $e) {
            $this->note($now, 'queue-release-refused', ['reason' => 'CUPS: ' . $e->getMessage(), 'browser' => $browser]);
            return ['ok' => false, 'error' => 'cups'];
        }
        $cancelled = array_values(array_diff($before, $failed));
        if (!$ok || $failed !== []) {
            // A job that could still print must not be released (R3).
            $this->note($now, 'queue-release-refused', ['reason' => 'cancel failed', 'jobs' => $failed, 'cancelled' => $cancelled, 'browser' => $browser]);
            return ['ok' => false, 'error' => 'cancel failed'];
        }
        $enabled = $this->cups->enable();
        if ($enabled) {
            $this->heldByBooth = false;
        }
        $this->note($now, 'queue-release', ['source' => Tracker::SRC_OPERATOR, 'cancelled' => $cancelled, 'enabled' => $enabled, 'browser' => $browser]);
        $this->lastPoll = null;
        $this->poll($now);
        return ['ok' => $enabled, 'cancelled' => $cancelled];
    }

    /** @param array<string, mixed> $req */
    private function opAutoResume(array $req, float $now): array
    {
        $this->autoResume = (bool) ($req['on'] ?? true);
        $this->store->writeSettings(['auto_resume' => $this->autoResume] + $this->store->readSettings());
        $this->note($now, 'auto-resume', ['on' => $this->autoResume, 'browser' => $req['browser'] ?? null]);
        if ($this->autoResume) {
            // FR-12b.37: a copy already waiting is evaluated again.
            $this->autoDecide($now);
        }
        return ['ok' => true, 'auto_resume' => $this->autoResume];
    }

    /** FR-8c.16, FR-8c.17: the "E-Mail bei Druckerproblemen" switch. @param array<string, mixed> $req */
    private function opMailAlerts(array $req, float $now): array
    {
        $this->mailOn = (bool) ($req['on'] ?? true);
        $this->store->writeSettings(['mail_alerts' => $this->mailOn] + $this->store->readSettings());
        $this->note($now, 'mail-alerts', ['on' => $this->mailOn, 'browser' => $req['browser'] ?? null]);
        return ['ok' => true, 'mail_alerts' => $this->mailOn];
    }

    /**
     * FR-8.18–8.20, FR-8.22: the operator sets {{LOW_THRESHOLD}}, one value
     * for paper and ink, a whole number from 2 to 60; anything else is
     * refused and logged. Kept across a restart, logged with the old and new
     * value; queues no alert (a waiting one no longer current is dropped by
     * FR-8c.20 in runMail()).
     *
     * @param array<string, mixed> $req
     * @return array<string, mixed>
     */
    private function opLowThreshold(array $req, float $now): array
    {
        $value = $req['value'] ?? null;
        if (!Supplies::validThreshold($value)) {
            $this->note($now, 'low-threshold-refused', ['value' => is_scalar($value) ? mb_substr((string) $value, 0, 20) : null, 'browser' => $req['browser'] ?? null]);
            return ['ok' => false, 'error' => 'invalid'];
        }
        $old = $this->lowThreshold;
        $this->lowThreshold = (int) $value;
        $this->store->writeSettings(['low_threshold' => $this->lowThreshold] + $this->store->readSettings());
        $this->note($now, 'low-threshold', ['value' => $this->lowThreshold, 'old' => $old, 'browser' => $req['browser'] ?? null]);
        $this->dirty = true;
        return ['ok' => true, 'low_threshold' => $this->lowThreshold];
    }

    /**
     * FR-8c.25–8c.27: the switches "E-Mail bei fast leer" (low) and "E-Mail
     * bei letztem Blatt / Druck" (last); kept across a restart, logged.
     *
     * @param array<string, mixed> $req
     * @return array<string, mixed>
     */
    private function opSupplyMail(string $which, array $req, float $now): array
    {
        $on = (bool) ($req['on'] ?? true);
        if ($which === 'low') {
            $this->mailLow = $on;
        } else {
            $this->mailLast = $on;
        }
        $this->store->writeSettings(['mail_' . $which => $on] + $this->store->readSettings());
        $this->note($now, 'mail-' . $which, ['on' => $on, 'browser' => $req['browser'] ?? null]);
        $this->dirty = true;
        return ['ok' => true, 'mail_' . $which => $on];
    }

    /**
     * FR-8c.35: where admin mails go: the admin panel's recipient, else the
     * sender address of the account the attempt goes through.
     */
    private function mailRecipient(?string $account): ?string
    {
        $settings = $this->mailSettings();
        return $settings['to'] ?? $settings[in_array($account, ['admin', 'backup'], true) ? $account . '_from' : 'guest_from'];
    }

    /**
     * FR-8.3, FR-8.11: the operator enters a count, at any time (also during a
     * print); logged with the old and new value (FR-8.12).
     *
     * @param array<string, mixed> $req
     * @return array<string, mixed>
     */
    private function opSetSupply(array $req, float $now): array
    {
        $kind = (string) ($req['kind'] ?? '');
        $value = $req['value'] ?? null;
        if (!in_array($kind, [Supplies::PAPER, Supplies::PRINTS], true) || !is_int($value) || $value < 0 || $value > Supplies::MAX) {
            $this->note($now, 'supply-set-refused', ['kind' => $kind, 'value' => $value, 'browser' => $req['browser'] ?? null]);
            return ['ok' => false, 'error' => 'invalid'];
        }
        $before = $this->supplies->get($kind);
        $this->supplies->set($kind, $value);
        $this->saveSupplies();
        $this->serviceLog[] = [
            't' => $now, 'source' => Tracker::SRC_OPERATOR, 'event' => 'supply-set',
            'kind' => $kind, 'value' => $value, 'before' => $before, 'browser' => $req['browser'] ?? null,
        ];
        $this->dirty = true;
        return ['ok' => true, 'supplies' => $this->supplies->toArray()];
    }

    /**
     * "Blatt verbraucht?" answered (FR-8.15, FR-8.16).
     *
     * @param array<string, mixed> $req
     * @return array<string, mixed>
     */
    private function opSheet(array $req, float $now): array
    {
        $effects = $this->tracker->answerSheet(
            (string) ($req['request'] ?? ''),
            (int) ($req['copy'] ?? 0),
            (bool) ($req['used'] ?? false),
            $now,
            array_filter(['browser' => $req['browser'] ?? null], fn ($v) => $v !== null),
        );
        $this->apply($effects ?? [], $now);
        return ['ok' => $effects !== null, 'supplies' => $this->supplies->toArray()];
    }

    private function saveSupplies(): void
    {
        $this->store->writeSettings(['supplies' => $this->supplies->toArray()] + $this->store->readSettings());
    }

    /** A count changed by the booth itself (FR-8.1, FR-8.15), logged (FR-14.1). */
    private function suppliesUsed(string $why, float $now, array $detail = []): void
    {
        $this->saveSupplies();
        $this->note($now, 'supplies', ['reason' => $why] + $this->supplies->toArray() + $detail);
    }

    /**
     * FR-8c.4, FR-8c.24, FR-8c.5: a count the booth lowered entered the low,
     * the last or the empty level.
     *
     * @param array{paper: ?int, prints: ?int} $before
     */
    private function suppliesAlerts(array $before, float $now): void
    {
        $after = $this->supplies->toArray() + ['low_threshold' => $this->lowThreshold];
        foreach ([Supplies::PAPER, Supplies::PRINTS] as $kind) {
            $alert = MailAlerts::lowered($kind, $before[$kind], $after[$kind], $after, $now);
            if ($alert !== null) {
                $this->queueAlert($alert, $now);
            }
        }
    }

    /**
     * Queue a mail alert, or log why not (FR-8c.15, FR-8c.16, FR-8c.18).
     *
     * @param array{kind: string, subject: string, body: string, t: float} $alert
     */
    private function queueAlert(array $alert, float $now): void
    {
        if ($this->mail === null) {
            return;
        }
        $why = match (true) {
            !$this->mailOn => 'off',
            !$this->mailSettings()['configured'] => 'not-set-up',
            // FR-8c.25, FR-8c.26: the mail only; the page warnings stay.
            $alert['kind'] === MailAlerts::KIND_LOW && !$this->mailLow => 'low-off',
            $alert['kind'] === MailAlerts::KIND_LAST && !$this->mailLast => 'last-off',
            default => null,
        };
        if ($why !== null) {
            $this->note($now, 'mail-skipped', ['kind' => $alert['kind'], 'subject' => $alert['subject'], 'reason' => $why]);
            return;
        }
        [$item, $dropped] = $this->outbox->add($alert, $now);
        $this->note($now, 'mail-queued', ['id' => $item['id'], 'kind' => $item['kind'], 'subject' => $item['subject']]);
        foreach ($dropped as $d) {
            $this->note($now, 'mail-dropped', ['level' => 'warning', 'id' => $d['id'], 'kind' => $d['kind'], 'subject' => $d['subject'], 'reason' => 'outbox-full', 'attempts' => $d['attempts']]);
        }
        $this->saveOutbox();
    }

    /** @return array{configured: bool, guest: bool, admin: bool, admin_on: bool, admin_incomplete: bool, guest_from: ?string, admin_from: ?string, backup: bool, backup_from: ?string, to: ?string} */
    private function mailSettings(): array
    {
        $settings = $this->mail?->settings() ?? MailSettings::NONE;
        if ($settings !== $this->mailSettings) {
            $this->mailSettings = $settings;
            $this->dirty = true;
        }
        return $settings;
    }

    /**
     * FR-8c.29–8c.32, FR-8c.36: the accounts an alert can go through now.
     *
     * @return list<string>
     */
    private function mailAccounts(float $now): array
    {
        $paused = $this->guestPause?->active($now) ?? false;
        if ($paused !== $this->guestPaused) {
            $this->guestPaused = $paused;
            $this->dirty = true;
        }
        return MailSettings::usable($this->mailSettings(), $paused);
    }

    private function saveOutbox(): void
    {
        $this->store->writeOutbox($this->outbox->toArray() + ['alerted' => $this->alerts->toArray()]);
        $this->dirty = true;
    }

    /** §8c: queue the alerts the state calls for, then expire, send and retry. */
    private function runMail(float $now): void
    {
        if ($this->mail === null) {
            return;
        }
        $this->mailAccounts($now);
        $remembered = $this->alerts->toArray();
        $state = $this->state($now);
        foreach ($this->alerts->observe($state, $now) as $alert) {
            $this->queueAlert($alert, $now);
        }
        // FR-8c.20: an alert whose problem is over is not sent any more.
        $resolved = $this->outbox->resolve(fn (string $ref): bool => $this->alerts->current($ref, $state), $this->mailSending);
        foreach ($resolved as $d) {
            $this->note($now, 'mail-dropped', ['id' => $d['id'], 'kind' => $d['kind'], 'subject' => $d['subject'], 'reason' => 'resolved', 'attempts' => $d['attempts']]);
        }
        if ($this->alerts->toArray() !== $remembered || $resolved !== []) {
            $this->saveOutbox();
        }
        $keep = $this->testMailKeep ?? $this->timing->mailKeep;
        $expired = $this->outbox->expire($now, $keep, $this->mailSending);
        foreach ($expired as $d) {
            $this->note($now, 'mail-dropped', ['level' => 'warning', 'id' => $d['id'], 'kind' => $d['kind'], 'subject' => $d['subject'], 'reason' => 'expired', 'attempts' => $d['attempts'], 'error' => $d['error']]);
        }
        if ($expired !== []) {
            $this->saveOutbox();
        }
        if ($this->mailSending !== null) {
            $id = $this->mailSending;
            $result = $this->mail->poll();
            $limit = $this->testMailSend ?? $this->timing->mailSend;
            if ($result === null) {
                if ($now - $this->mailStartedAt <= $limit) {
                    return;
                }
                // FR-8c.10: stopped after T_mail_send, a failed attempt.
                $this->mail->stop();
                $result = ['ok' => false, 'error' => sprintf('no answer after %.0f s', $limit), 'kind' => SmtpFailure::UNREACHABLE];
            }
            $this->mailSending = null;
            if ($result['ok']) {
                $item = $this->outbox->sent($id, $now);
                $this->note($now, 'mail-sent', ['id' => $id, 'kind' => $item['kind'] ?? null, 'subject' => $item['subject'] ?? null, 'attempts' => $item['attempts'] ?? null, 'to' => $this->mailSendingTo, 'account' => $this->mailSendingAccount, 's' => round($now - $this->mailStartedAt, 2)]);
                $this->pauseGuestAccount($id, $now);
            } else {
                // FR-8c.31, FR-8c.36: each account that can send once, at once; later
                // attempts T_mail_retry apart, going round.
                $this->mailTried[$id][] = ['account' => (string) $this->mailSendingAccount, 'kind' => $result['kind'] ?? '', 't' => $now];
                $next = MailSettings::next($this->mailAccounts($now), $this->mailSendingAccount);
                $atOnce = $next !== null && !in_array($next, array_column($this->mailTried[$id], 'account'), true);
                $item = $this->outbox->failed($id, $result['error'], $now, $atOnce ? 0.0 : $this->timing->mailRetry);
                $this->note($now, 'mail-failed', ['level' => 'warning', 'id' => $id, 'kind' => $item['kind'] ?? null, 'attempts' => $item['attempts'] ?? null, 'account' => $this->mailSendingAccount, 'error' => $result['error'], 'next' => $item !== null ? round($item['next'], 3) : null]);
            }
            $this->mailSendingAccount = null;
            $this->mailTried = array_filter($this->mailTried, fn (string $i): bool => $this->outbox->has($i), ARRAY_FILTER_USE_KEY);
            $this->saveOutbox();
        }
        $due = $this->outbox->due($now);
        if ($due !== null) {
            $this->mailSending = (string) $due['id'];
            $this->mailStartedAt = $now;
            // FR-8c.21: a late alert says when it was sent.
            $late = MailAlerts::lateLine((float) $due['queued'], $now);
            $body = ($late !== null ? $late . "\n" : '') . (string) $due['body'];
            // FR-8c.29, FR-8c.31, FR-8c.36: admin account first, then the guest account, then the backup account.
            $tried = array_column($this->mailTried[$this->mailSending] ?? [], 'account');
            $this->mailSendingAccount = MailSettings::next($this->mailAccounts($now), $tried === [] ? null : end($tried)) ?? 'guest';
            $this->mailSendingTo = (string) $this->mailRecipient($this->mailSendingAccount);
            $this->mail->start(['subject' => (string) $due['subject'], 'body' => $body, 'to' => $this->mailSendingTo, 'account' => $this->mailSendingAccount]);
            $this->dirty = true;
        }
    }

    /**
     * FR-8e.14, FR-8c.36: the backup account sent an alert the guest account could
     * not: the guest account pauses, for the photo mails too.
     */
    private function pauseGuestAccount(string $id, float $now): void
    {
        if ($this->mailSendingAccount !== 'backup' || $this->guestPause === null) {
            return;
        }
        foreach (array_reverse($this->mailTried[$id] ?? []) as $try) {
            if ($try['account'] === 'guest') {
                if ($try['kind'] !== SmtpFailure::RECIPIENT) {
                    $this->guestPause->start($try['t']);
                    $this->note($now, 'mail-guest-paused', ['s' => GuestAccountPause::PAUSE_S, 'cause' => $try['kind']]);
                }
                return;
            }
        }
    }

    /**
     * Test stack only (BOOTH_PRINT_TEST_HOOKS=1): forget the request and the
     * settings, as after a fresh install. The simulator reset clears CUPS.
     */
    private function opTestReset(float $now): array
    {
        if (getenv('BOOTH_PRINT_TEST_HOOKS') !== '1') {
            return ['ok' => false, 'error' => 'test hooks off'];
        }
        $this->stopQuery($now, 'test reset');
        $this->tracker->drainLog();
        $this->timing = $this->baseTiming;
        $this->tracker = new Tracker($this->timing);
        $this->printFile = null;
        $this->image?->abandon();
        $this->image = null;
        $this->submitWaiting = false;
        $this->testImageDelay = 0.0;
        $this->testImageUnreadable = false;
        $this->history = [];
        $this->heldByBooth = false;
        $this->evidence = new HeldCopyEvidence();
        $this->evidenceFor = null;
        $this->lastQuery = null;
        $this->jobMessage = [];
        $this->autoResume = true;
        $this->supplies = new Supplies();
        $this->testPrepareDelay = 0.0;
        $this->mail?->stop();
        $this->guestPause?->clear();
        $this->mailTried = [];
        $this->mailSending = null;
        $this->mailSendingAccount = null;
        $this->mailOn = true;
        $this->lowThreshold = Supplies::LOW_THRESHOLD;
        $this->mailLow = true;
        $this->mailLast = true;
        $this->alerts = new MailAlerts();
        $this->outbox = new Outbox();
        $this->testMailKeep = null;
        $this->testMailSend = null;
        $this->saveOutbox();
        $this->store->writeSettings([]);
        $this->lastPoll = null;
        $this->watch?->reset();
        $this->note($now, 'test-reset');
        $this->poll($now);
        // What lasts from before the reset (a queue the last test left
        // stopped) is known, not new: no alert for it (FR-8c.7).
        $this->alerts->observe($this->state($now), $now);
        $this->saveOutbox();
        return ['ok' => true];
    }

    /**
     * Test stack only: prepare $req['file'] as a print image would be, outside
     * any request (T-8b-a with a camera-sized photo); blocks until done.
     *
     * @param array<string, mixed> $req
     * @return array<string, mixed>
     */
    private function opTestPrepare(array $req, float $now): array
    {
        if (getenv('BOOTH_PRINT_TEST_HOOKS') !== '1' || $this->imageCommand === null) {
            return ['ok' => false, 'error' => 'test hooks off'];
        }
        $file = (string) ($req['file'] ?? '');
        if (!is_file($file)) {
            return ['ok' => false, 'error' => 'no file'];
        }
        $image = new PrintImage($file, $this->store->dir . '/print-image-test.png', $this->imageCommand, $this->timing->prepare);
        $image->start($now);
        while (!$image->poll(microtime(true))) {
            usleep(20_000);
        }
        return ['ok' => $image->ok(), 'cause' => $image->cause(), 'detail' => $image->detail()] + $image->job() + ['report' => $image->report()];
    }

    /** Test stack only: leave the run loop; supervisor starts booth-printd again (FR-8.5, FR-5.13 tests). */
    private function opRestart(array $req, float $now): array
    {
        if (Actions::printing($this->state($now))) {
            return ['ok' => false, 'error' => 'printing'];
        }
        $this->note($now, 'restart-asked', ['browser' => (string) ($req['browser'] ?? '')]);
        $this->running = false;
        return ['ok' => true];
    }

    private function opTestRestart(): array
    {
        if (getenv('BOOTH_PRINT_TEST_HOOKS') !== '1') {
            return ['ok' => false, 'error' => 'test hooks off'];
        }
        $this->running = false;
        return ['ok' => true];
    }

    /**
     * Test stack only: test settings that live until the next test-reset.
     *
     * @param array<string, mixed> $req
     * @return array<string, mixed>
     */
    private function opTestSet(array $req): array
    {
        if (getenv('BOOTH_PRINT_TEST_HOOKS') !== '1') {
            return ['ok' => false, 'error' => 'test hooks off'];
        }
        if (isset($req['prepare_delay'])) {
            $this->testPrepareDelay = max(0.0, min(30.0, (float) $req['prepare_delay']));
        }
        if (isset($req['net_probe'])) {
            $this->watch?->probe->targets((string) $req['net_probe']);
        }
        if (isset($req['image_delay'])) {
            $this->testImageDelay = max(0.0, min(30.0, (float) $req['image_delay']));
        }
        if (isset($req['mail_keep'])) {
            $this->testMailKeep = max(1.0, min(7200.0, (float) $req['mail_keep']));
        }
        if (isset($req['mail_send'])) {
            $this->testMailSend = max(1.0, min(300.0, (float) $req['mail_send']));
        }
        if (isset($req['image_unreadable'])) {
            $this->testImageUnreadable = (bool) $req['image_unreadable'];
        }
        if (isset($req['time_scale'])) {
            // Tracker limits for a simulator clock other than SIM_TIME_SCALE; only between requests.
            if ($this->tracker->request?->isUnfinished()) {
                return ['ok' => false, 'error' => 'a request is unfinished'];
            }
            $this->timing = Timing::scaled(max(0.01, min(1.0, (float) $req['time_scale'])));
            $this->tracker = new Tracker($this->timing);
        }
        return ['ok' => true];
    }

    /** One loop iteration: poll CUPS, run timers and the printer query. */
    public function step(float $now): void
    {
        if ($this->lastPoll === null || $now - $this->lastPoll >= $this->timing->cupsPoll) {
            $this->lastPoll = $now;
            $this->poll($now);
        }
        $this->apply($this->tracker->tick($now), $now);
        if ($this->submitWaiting && $this->image !== null && $this->image->poll($now)) {
            $this->submitWaiting = false;
            $this->send($now);
        }
        $this->runQuery($now);
        $this->runMail($now);
        $this->watch?->step($now, fn (): array => $this->state($now));
        $this->flush($now);
    }

    private function poll(float $now): void
    {
        try {
            $p = $this->cups->printer();
        } catch (\Throwable $e) {
            // FR-9.4: a failed status read is not a printer error.
            if ($this->cupsReachable) {
                $this->note($now, 'cups-read-failed', ['error' => $e->getMessage()]);
            }
            $this->cupsReachable = false;
            return;
        }
        $this->cupsReachable = true;
        $stopped = $p['state'] === CupsClient::PRINTER_STOPPED;
        $printerError = BackendMessage::parse($p['message'])->kind === BackendMessage::KIND_ERROR;
        // A stop counts as a printer error unless the booth stopped the queue itself.
        $errorStop = $stopped && (!$this->heldByBooth || $printerError);
        $changed = $stopped !== $this->queueStopped || $p['message'] !== $this->printerMessage;
        if ($stopped && !$this->queueStopped && $this->printerState === CupsClient::PRINTER_PROCESSING && !$printerError) {
            // Stopped from outside while a backend ran: CUPS ends it with SIGTERM (FR-9.15).
            $this->backendMayRun($now, 'stopped while processing', []);
        }
        if ($changed) {
            $this->dirty = true;
        }
        $this->queueStopped = $stopped;
        $this->accepting = $p['accepting'];
        $this->printerState = $p['state'];
        $this->printerMessage = $p['message'];

        $copy = $this->tracker->currentCopy();
        $job = $copy?->job;
        if ($copy === null || $job === null || $copy->stage === null || $copy->stage->isFinal()) {
            if ($errorStop && $changed) {
                $this->apply($this->tracker->printerError(self::errorText($p['message']), $now, ['paper' => $this->supplies->paper]), $now);
            }
            return;
        }
        try {
            $j = $this->cups->job($job);
        } catch (\Throwable $e) {
            $this->note($now, 'cups-read-failed', ['error' => $e->getMessage(), 'job' => $job]);
            return;
        }
        if ($j === null) {
            return;
        }
        $newMessage = $j['message'] !== '' && ($this->jobMessage[$job] ?? null) !== $j['message'];
        if ($newMessage) {
            $this->jobMessage[$job] = $j['message'];
            $msg = BackendMessage::parse($j['message']);
            if ($msg->kind !== BackendMessage::KIND_ERROR) {
                $this->apply($this->tracker->message($job, $msg, $now), $now);
            }
        }
        switch ($j['state']) {
            case CupsClient::JOB_COMPLETED:
                $this->apply($this->tracker->completed($job, $now), $now);
                return;
            case CupsClient::JOB_CANCELED:
            case CupsClient::JOB_ABORTED:
                $this->apply($this->tracker->cancelled($job, $j['message'], $now), $now);
                return;
        }
        $jobError = BackendMessage::parse($j['message']);
        // A stale error message stays on the job after a re-enable; only a new one counts.
        if ($copy->stage !== Stage::ERROR && ($errorStop || ($newMessage && $jobError->kind === BackendMessage::KIND_ERROR))) {
            $text = $jobError->kind === BackendMessage::KIND_ERROR ? (string) $jobError->error : self::errorText($p['message']);
            $this->apply($this->tracker->printerError($text, $now, ['paper' => $this->supplies->paper]), $now);
            if (!$stopped && BackendMessage::isNotConnected($text)) {
                // FR-9.16: CUPS does not stop the queue for a lost USB device, and its
                // retry-job policy would resend the job once the cable is back — while
                // the SELPHY may have finished the photo by itself. Nothing may reach
                // the printer before the operator decides (as after a restart).
                $ok = $this->cups->disable();
                $this->heldByBooth = $ok;
                if ($ok) {
                    $this->queueStopped = true;
                }
                $this->note($now, 'queue-disabled', ['reason' => 'not-connected', 'ok' => $ok, 'jobs' => [$job]]);
            }
        }
    }

    /** @param list<int> $jobs */
    private function backendMayRun(float $now, string $why, array $jobs): void
    {
        $this->queryNotBefore = $now + $this->timing->backendGone;
        $this->note($now, 'query-wait-backend', ['why' => $why, 'jobs' => $jobs, 'until' => round($this->queryNotBefore, 3)]);
    }

    private static function errorText(string $printerMessage): string
    {
        $m = BackendMessage::parse($printerMessage);
        if ($m->kind === BackendMessage::KIND_ERROR) {
            return (string) $m->error;
        }
        return $printerMessage !== '' ? $printerMessage : 'Druckwarteschlange angehalten';
    }

    /** FR-9.7, FR-9.11, FR-9.13: the printer status query while the queue is stopped. */
    private function runQuery(float $now): void
    {
        $copy = $this->tracker->currentCopy();
        $waiting = $copy !== null && ($copy->stage?->isWaiting() ?? false);
        $key = $waiting ? ($this->tracker->request?->id . '/' . $copy->k . '@' . $copy->stageSince) : null;
        if ($key !== $this->evidenceFor) {
            $this->evidenceFor = $key;
            $this->evidence = new HeldCopyEvidence();
        }
        $allowed = $waiting && $this->queueStopped && $this->printerState !== CupsClient::PRINTER_PROCESSING && $now >= $this->queryNotBefore;
        if ($this->query !== null) {
            if (!$allowed) {
                $this->stopQuery($now, 'not allowed');
                return;
            }
            $stopped = false;
            if (!$this->query->poll()) {
                if ($this->query->runningFor() <= $this->timing->queryHang) {
                    return;
                }
                $this->query->kill();
                $stopped = true;
            }
            $lines = preg_split('/\r?\n/', trim($this->query->stderr() . "\n" . $this->query->stdout())) ?: [];
            $exit = (int) $this->query->exit();
            $result = QueryResult::classify($lines, $exit, $stopped);
            $this->query = null;
            $this->queryEndedAt = $now;
            $this->lastQuery = $result;
            $this->evidence->add($result);
            // FR-14.1: the query's own lines (without the DEBUG/PPD preamble) and exit code.
            $output = array_values(array_filter($lines, fn (string $l): bool => trim($l) !== '' && !preg_match('/^(DEBUG|PPD):/', trim($l))));
            $this->apply($this->tracker->query($result->kind, $now, $result->text, ['started' => round($this->queryStartedAt, 3), 'ended' => round($now, 3), 'exit' => $stopped ? null : $exit, 'output' => $output]), $now);
            $this->dirty = true;
            $this->autoDecide($now);
            return;
        }
        if ($allowed && $now - $this->queryEndedAt >= $this->timing->printerPoll) {
            $this->query = new Process($this->queryCommand);
            $this->queryStartedAt = $now;
        }
    }

    private function stopQuery(float $now, string $why): void
    {
        if ($this->query !== null) {
            $this->query->kill();
            $this->query = null;
            $this->queryEndedAt = $now;
            $this->note($now, 'query-stopped', ['why' => $why]);
        }
    }

    /** FR-6.15: decide by itself on clean evidence, only from ERROR after a CUPS printer error. */
    private function autoDecide(float $now): void
    {
        $copy = $this->tracker->currentCopy();
        if (!$this->autoResume || $copy === null || $copy->stage !== Stage::ERROR || $copy->mediaMismatch || $copy->job === null) {
            return;
        }
        // FR-6.15 (c), FR-9.16: not connected — the SELPHY can finish the photo
        // without the cable, so "unreachable, then Idle" does not mean it is lost.
        if (BackendMessage::isNotConnected($copy->error)) {
            return;
        }
        $decision = $this->evidence->autoDecision();
        if ($decision === null) {
            return;
        }
        // FR-6.15 (b), R21: after a jam the operator says when the printer is
        // clear; a resend right after power-on would start it again.
        if ($decision === Tracker::FOTO_FEHLT && BackendMessage::isJam($copy->error)) {
            return;
        }
        $reason = $decision === Tracker::FOTO_DA ? 'Drucker hat gedruckt' : 'Drucker meldet keinen Druck';
        $this->apply($this->tracker->decide($decision, Tracker::SRC_QUERY, $now, ['reason' => $reason]), $now);
    }

    /** @param list<array<int, mixed>> $effects */
    private function apply(array $effects, float $now): void
    {
        foreach ($effects as $effect) {
            switch ($effect[0]) {
                case 'submit':
                    $this->submit($now);
                    break;
                case 'reconcile':
                    $this->reconcile((string) $effect[1], $effect[2] === null ? null : (int) $effect[2], $now);
                    break;
                case 'done':
                    $before = $this->supplies->toArray();
                    $this->supplies->copyDone();
                    $this->suppliesUsed('done', $now, ['copy' => $effect[1]]);
                    $this->suppliesAlerts($before, $now);
                    break;
                case 'sheet-used':
                    $before = $this->supplies->toArray();
                    $this->supplies->sheetUsed((bool) $effect[1]);
                    $this->suppliesUsed('sheet-used', $now, ['layer1' => (bool) $effect[1]]);
                    $this->suppliesAlerts($before, $now);
                    break;
                case 'finished':
                    break;
            }
        }
        $this->flushTrackerLog();
        $this->dirty = true;
    }

    /** The tracker asks for the current copy: prepare the image first (§8b), then send. */
    private function submit(float $now): void
    {
        if ($this->imageCommand !== null) {
            if ($this->image === null || $this->image->source !== $this->printFile) {
                // After a restart: the preparation is made again.
                $this->newImage((string) $this->tracker->request?->id);
            }
            $image = $this->image;
            if ($image !== null && !$image->started()) {
                $this->note($now, 'print-image-start', ['file' => $image->source]);
                $image->start($now);
            }
            if ($image !== null && !$image->poll($now)) {
                $this->submitWaiting = true;
                return;
            }
        }
        $this->send($now);
    }

    /** A new request's preparation, in data/booth-print/print-image/ (the previous request's file is removed). */
    private function newImage(string $id): void
    {
        $this->image?->abandon();
        $this->image = null;
        $this->submitWaiting = false;
        if ($this->imageCommand === null || $this->printFile === null) {
            return;
        }
        $dir = $this->store->dir . '/print-image';
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        foreach (glob($dir . '/*') ?: [] as $old) {
            @unlink($old);
        }
        $safe = preg_replace('/[^A-Za-z0-9-]/', '', $id) ?: 'request';
        $this->image = new PrintImage(
            $this->printFile,
            $dir . '/' . $safe . '.png',
            $this->imageCommand,
            $this->timing->prepare,
            $this->testImageDelay,
            $this->testImageUnreadable ? $dir . '/missing-for-test.jpg' : null,
        );
    }

    /** Submit the current copy: the prepared image (FR-8b.1), or upstream's path with a warning (FR-8b.4, FR-8b.5). */
    private function send(float $now): void
    {
        $file = (string) $this->printFile;
        $options = self::UPSTREAM_OPTIONS;
        $image = $this->image;
        if ($image !== null) {
            $job = $image->job();
            $file = $job['file'];
            $options = $job['options'];
            $copy = $this->tracker->currentCopy();
            if ($image->ok()) {
                $this->note($now, 'print-image', ['copy' => $copy?->k, 'file' => $file, 'options' => $options] + $image->report());
            } else {
                $this->note($now, 'print-image-fallback', [
                    'level' => 'warning',
                    'copy' => $copy?->k,
                    'cause' => $image->cause(),
                    'detail' => $image->detail(),
                    'file' => $file,
                    'options' => $options,
                ]);
            }
        }
        $r = $this->cups->submit($file, $options);
        if ($r['ok'] && $r['job'] !== null) {
            $this->apply($this->tracker->accepted($r['job'], $now), $now);
        } else {
            $this->apply($this->tracker->refused($r['error'], $now), $now);
        }
    }

    /** FR-6.4: stop the query, make CUPS match the decision, then re-enable the queue. */
    private function reconcile(string $mode, ?int $job, float $now): void
    {
        $this->stopQuery($now, 'decision');
        $cancelled = null;
        if ($mode === 'cancel' && $job !== null) {
            $j = $this->cups->job($job);
            if ($j !== null && in_array($j['state'], [CupsClient::JOB_PENDING, CupsClient::JOB_HELD, CupsClient::JOB_STOPPED, CupsClient::JOB_PROCESSING], true)) {
                $cancelled = $this->cups->cancel($job);
            }
        }
        $enabled = $this->cups->enable();
        $this->queueStopped = !$enabled && $this->queueStopped;
        if ($enabled) {
            $this->heldByBooth = false;
        }
        $this->note($now, 'reconcile', ['mode' => $mode, 'job' => $job, 'cancelled' => $cancelled, 'enabled' => $enabled]);
    }

    private function note(float $t, string $event, array $detail = []): void
    {
        $this->serviceLog[] = ['t' => $t, 'source' => $detail['source'] ?? Tracker::SRC_BOOTH, 'event' => $event] + $detail;
        $this->dirty = true;
    }

    private function flushTrackerLog(): void
    {
        $this->serviceLog = array_merge($this->serviceLog, $this->tracker->drainLog());
    }

    private function flush(float $now): void
    {
        $this->flushTrackerLog();
        $this->store->appendLog($this->serviceLog);
        $this->serviceLog = [];
        if ($this->dirty) {
            $this->dirty = false;
            $this->store->writeState($this->state($now));
        }
    }

    /** The previous request's summary stays as it was when the next one starts. */
    private function freezeHistory(): void
    {
        $r = $this->tracker->request;
        $last = array_key_last($this->history);
        if ($r !== null && $last !== null && ($this->history[$last]['id'] ?? null) === $r->id) {
            $this->history[$last] = self::summary($r);
        }
    }

    /**
     * FR-12b.10: requested, printed and failed copies and each operator decision.
     *
     * @return array<string, mixed>
     */
    public static function summary(Request $r): array
    {
        $printed = 0;
        $failed = 0;
        $decisions = [];
        foreach ($r->copies as $c) {
            if ($c->stage === Stage::DONE) {
                $printed++;
            }
            foreach ($c->decisions as $d) {
                if ($d['decision'] !== Tracker::FOTO_DA) {
                    // "Foto fehlt" or "Behoben": that attempt gave no photo.
                    $failed++;
                }
                $decisions[] = ['k' => $c->k] + $d;
            }
        }
        $cancelled = $r->copies !== [] && $r->current()->stage === Stage::CANCELLED;
        return [
            'id' => $r->id,
            'photo' => $r->photo,
            'created_at' => $r->createdAt,
            'finished_at' => $r->finishedAt,
            'requested' => $r->n,
            'printed' => $printed,
            'failed' => $failed,
            'cancelled' => $cancelled,
            'finished' => !$r->isUnfinished() || $r->phase === Request::PHASE_FINISHING,
            'decisions' => $decisions,
        ];
    }

    /**
     * Counts with their level (FR-8.2, FR-8.4, FR-8.7) and the open
     * "Blatt verbraucht?" question, if any (FR-8.10).
     *
     * @return array<string, mixed>
     */
    private function suppliesState(): array
    {
        $question = null;
        $r = $this->tracker->request;
        if ($r !== null && Tracker::questionOpen($r)) {
            foreach ($r->copies as $c) {
                if (($c->sheetQuestion['state'] ?? null) === 'open') {
                    $question = ['request' => $r->id, 'k' => $c->k, 'n' => $r->n, 't' => $c->sheetQuestion['t']];
                }
            }
        }
        return $this->supplies->toArray() + [
            'paper_level' => Supplies::level($this->supplies->paper, $this->lowThreshold),
            'prints_level' => Supplies::level($this->supplies->prints, $this->lowThreshold),
            // FR-8.18, FR-8.21: shown in the settings section, used for the page warnings.
            'low_threshold' => $this->lowThreshold,
            'threshold_range' => [Supplies::THRESHOLD_MIN, Supplies::THRESHOLD_MAX],
            'defaults' => Supplies::DEFAULTS,
            'sheet_question' => $question,
        ];
    }

    /**
     * §8c on the printer status page (FR-8c.16, FR-8c.18, FR-8c.19).
     *
     * @return array<string, mixed>
     */
    private function mailState(): array
    {
        $settings = $this->mailSettings ?? MailSettings::NONE;
        $account = MailSettings::usable($settings, $this->guestPaused)[0] ?? null;
        $from = $account !== null ? $settings[$account . '_from'] : $settings['guest_from'];
        return [
            'available' => $this->mail !== null,
            'on' => $this->mailOn,
            // FR-8c.25–8c.27: the low and the last alert switches.
            'low' => $this->mailLow,
            'last' => $this->mailLast,
            'configured' => $settings['configured'],
            // FR-8c.19, FR-8c.22, FR-8c.35: where admin mails go (shown only), the sender address of
            // the first account, whether the admin panel names a recipient.
            'to' => $settings['to'] ?? $from,
            'from' => $from,
            'to_set' => $settings['to'] !== null,
            // FR-8c.32, FR-8c.33: the account that sends first; the admin account switched on but not complete.
            'account' => $account,
            'admin_incomplete' => $settings['admin_incomplete'],
            'waiting' => $this->outbox->count(),
            'sending' => $this->mailSending !== null,
            'next' => $this->outbox->nextAttempt(),
            'last_sent' => $this->outbox->lastSent,
            'last_error' => $this->outbox->lastError,
        ];
    }

    /** @return list<array<string, mixed>> */
    private function historyState(): array
    {
        $r = $this->tracker->request;
        return array_map(
            fn (array $h) => ($r !== null && ($h['id'] ?? null) === $r->id && !isset($h['requested'])) ? self::summary($r) : $h,
            $this->history,
        );
    }

    /** @return array<string, mixed> */
    public function state(float $now): array
    {
        $r = $this->tracker->request;
        return [
            'updated_at' => $now,
            'service' => ['started_at' => $this->startedAt, 'pid' => getmypid(), 'fast_return' => $this->fastReturn],
            'cups' => [
                'reachable' => $this->cupsReachable,
                'queue_stopped' => $this->queueStopped,
                'accepting' => $this->accepting,
                'printer_state' => $this->printerState,
                'printer_message' => $this->printerMessage,
                'release' => $this->canReleaseQueue(),
            ],
            'busy' => $this->busy(),
            'auto_resume' => $this->autoResume,
            'mail' => $this->mailState(),
            'supplies' => $this->suppliesState(),
            'request' => $r?->toArray(),
            'print_file' => $this->printFile,
            'query' => [
                'running' => $this->query !== null,
                'last' => $this->lastQuery?->label(),
                'outcome' => $this->evidence->outcome(),
                // FR-7.27: the held copy is printing now (the booth shows "Foto wird gedruckt").
                'printing' => ($this->tracker->currentCopy()?->stage === Stage::ERROR) && $this->evidence->printingNow(),
                // What "Foto fehlt" needs now (FR-12b.22, FR-12b.40); only while a copy waits.
                'prompt' => ($this->tracker->currentCopy()?->stage?->isWaiting() ?? false) ? $this->evidence->fotoFehltPrompt() : null,
            ],
            'history' => $this->historyState(),
        ];
    }
}

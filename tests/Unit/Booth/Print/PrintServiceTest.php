<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Booth\Print;

use Photobooth\Booth\Print\Cups\CupsClient;
use Photobooth\Booth\Print\Cups\CupsPort;
use Photobooth\Booth\Print\Service\PrintService;
use Photobooth\Booth\Print\Service\StateStore;
use Photobooth\Booth\Print\Timing;
use PHPUnit\Framework\TestCase;

/**
 * booth-printd's handling of operator decisions against a fake CUPS and a
 * scripted printer status query: FSD FR-12b.17, FR-12b.22, FR-12b.24,
 * FR-12b.40, FR-12b.42 unit rows; the print image wiring of FR-8b.1, FR-8b.4, FR-8b.5.
 */
final class PrintServiceTest extends TestCase
{
    private string $dir;
    private FakeCups $cups;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/booth-print-test-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
        file_put_contents($this->dir . '/photo.jpg', 'x');
        $this->cups = new FakeCups();
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/{,.}*', GLOB_BRACE) ?: [] as $f) {
            if (is_file($f)) {
                unlink($f);
            }
        }
        foreach (glob($this->dir . '/print-image/*') ?: [] as $f) {
            unlink($f);
        }
        @rmdir($this->dir . '/print-image');
        rmdir($this->dir);
    }

    /** A service whose printer status query prints $state (and $error) like the real one. */
    private function service(string $state, ?string $error = null): PrintService
    {
        $lines = 'INFO: Printer state: ' . $state . ($error !== null ? '\nINFO: Printer error: ' . $error : '');
        $timing = new Timing(cupsPoll: 0.0, printerPoll: 0.0, queryHang: 5.0);
        return new PrintService($this->cups, new StateStore($this->dir), $timing, ['sh', '-c', 'printf "' . $lines . '\n" >&2']);
    }

    /** Print, then the printer stops the queue with Paper Feed (02); run until a query result is in. */
    private function inError(PrintService $s): string
    {
        $r = $s->handle(['op' => 'print', 'file' => $this->dir . '/photo.jpg', 'photo' => 'photo.jpg', 'copies' => 1], microtime(true));
        $this->assertTrue($r['ok'] ?? false);
        $this->cups->stop('Printer error: Paper Feed (02)');
        $end = microtime(true) + 5;
        do {
            $s->step(microtime(true));
            usleep(20_000);
            $state = $s->state(microtime(true));
        } while ($state['query']['last'] === null && microtime(true) < $end);
        $this->assertSame('ERROR', $state['request']['copies'][0]['stage']);
        $this->assertNotNull($state['query']['prompt']);
        return (string) $state['request']['id'];
    }

    /** A service whose query runs $script (sh), with the given poll and hang limits. */
    private function serviceWithQuery(string $script, float $printerPoll = 0.0, float $queryHang = 5.0): PrintService
    {
        $timing = new Timing(cupsPoll: 0.0, printerPoll: $printerPoll, queryHang: $queryHang);
        return new PrintService($this->cups, new StateStore($this->dir), $timing, ['sh', '-c', $script]);
    }

    /** Step the service until $done or $seconds pass. */
    private function runUntil(PrintService $s, callable $done, float $seconds): void
    {
        $end = microtime(true) + $seconds;
        while (!$done() && microtime(true) < $end) {
            $s->step(microtime(true));
            usleep(20_000);
        }
    }

    /** @return list<array<string, mixed>> query results logged as evidence */
    private function queryEvidence(): array
    {
        return array_values(array_filter($this->log(), fn ($e) => ($e['event'] ?? '') === 'evidence' && array_key_exists('started', $e)));
    }

    /** @return list<array<string, mixed>> */
    private function log(): array
    {
        $lines = file($this->dir . '/print.log', FILE_IGNORE_NEW_LINES) ?: [];
        return array_map(fn ($l) => (array) json_decode($l, true), $lines);
    }

    /** T-12b-au, FR-12b.40, FR-12b.42: Idle, nothing printed since the error → wait prompt; logged as sent through it. */
    public function testWaitPromptRequiredAndLogged(): void
    {
        $s = $this->service('Idle');
        $id = $this->inError($s);
        $this->assertSame('wait', $s->state(microtime(true))['query']['prompt']);
        $plain = $s->handle(['op' => 'decide', 'decision' => 'foto-fehlt', 'request' => $id, 'copy' => 1, 'via' => 'confirm', 'browser' => 'A'], microtime(true));
        $this->assertFalse($plain['ok']);
        $this->assertSame('wait', $plain['prompt']);
        $this->assertSame('ERROR', $s->state(microtime(true))['request']['copies'][0]['stage'], 'nothing applied');
        $r = $s->handle(['op' => 'decide', 'decision' => 'foto-fehlt', 'request' => $id, 'copy' => 1, 'via' => 'wait', 'browser' => 'A'], microtime(true));
        $this->assertTrue($r['ok']);
        $decision = array_values(array_filter($this->log(), fn ($e) => ($e['event'] ?? '') === 'decision'));
        $this->assertCount(1, $decision);
        $this->assertTrue($decision[0]['wait_prompt'] ?? false);
        $this->assertSame('A', $decision[0]['browser'] ?? null);
        $this->assertArrayHasKey('t', $decision[0]);
    }

    /** T-12b-af, FR-12b.22, FR-12b.24: error still active → power-cycle prompt; the confirmation is logged. */
    public function testPowerCyclePromptRequiredAndLogged(): void
    {
        $s = $this->service('Feeding Paper', 'Paper Feed');
        $id = $this->inError($s);
        $this->assertSame('power-cycle', $s->state(microtime(true))['query']['prompt']);
        $viaWait = $s->handle(['op' => 'decide', 'decision' => 'foto-fehlt', 'request' => $id, 'copy' => 1, 'via' => 'wait', 'browser' => 'B'], microtime(true));
        $this->assertSame('power-cycle', $viaWait['prompt'] ?? null);
        $r = $s->handle(['op' => 'decide', 'decision' => 'foto-fehlt', 'request' => $id, 'copy' => 1, 'via' => 'power-cycle', 'browser' => 'B'], microtime(true));
        $this->assertTrue($r['ok']);
        $decision = array_values(array_filter($this->log(), fn ($e) => ($e['event'] ?? '') === 'decision'));
        $this->assertTrue($decision[0]['power_cycle_confirmed'] ?? false);
        $this->assertSame('B', $decision[0]['browser'] ?? null);
        $this->assertSame(1, $this->cups->enabled, 'queue re-enabled to resend the held job');
    }

    /** "Foto ist da" needs no prompt; a decision for another request is ignored and logged (FR-12b.17). */
    public function testDecisionForAnotherRequestIgnored(): void
    {
        $s = $this->service('Idle');
        $id = $this->inError($s);
        $other = $s->handle(['op' => 'decide', 'decision' => 'foto-da', 'request' => 'old-request', 'copy' => 1], microtime(true));
        $this->assertFalse($other['ok']);
        $this->assertSame('ERROR', $s->state(microtime(true))['request']['copies'][0]['stage']);
        $ignored = array_filter($this->log(), fn ($e) => ($e['event'] ?? '') === 'decision-ignored');
        $this->assertNotEmpty($ignored);
        $this->assertTrue($s->handle(['op' => 'decide', 'decision' => 'foto-da', 'request' => $id, 'copy' => 1], microtime(true))['ok']);
        $this->assertSame('DONE', $s->state(microtime(true))['request']['copies'][0]['stage']);
    }

    /** FR-12b.10: the request list counts requested, printed and failed copies and the decisions. */
    public function testHistorySummary(): void
    {
        $s = $this->service('Idle');
        $id = $this->inError($s);
        $s->handle(['op' => 'decide', 'decision' => 'foto-fehlt', 'request' => $id, 'copy' => 1, 'via' => 'wait'], microtime(true));
        $h = $s->state(microtime(true))['history'];
        $this->assertCount(1, $h);
        $this->assertSame(['requested' => 1, 'printed' => 0, 'failed' => 1], array_intersect_key($h[0], array_flip(['requested', 'printed', 'failed'])));
        $this->assertSame('foto-fehlt', $h[0]['decisions'][0]['decision']);
    }

    /** FR-8.12, FR-8.5: operator entries are logged with old and new value and survive a restart; junk is refused. */
    public function testSupplyEntryLoggedAndKept(): void
    {
        $s = $this->service('Idle');
        $this->assertTrue($s->handle(['op' => 'set-supply', 'kind' => 'paper', 'value' => 18, 'browser' => 'A'], microtime(true))['ok']);
        $this->assertTrue($s->handle(['op' => 'set-supply', 'kind' => 'prints', 'value' => 30, 'browser' => 'A'], microtime(true))['ok']);
        $this->assertFalse($s->handle(['op' => 'set-supply', 'kind' => 'paper', 'value' => -1], microtime(true))['ok']);
        $this->assertFalse($s->handle(['op' => 'set-supply', 'kind' => 'ink', 'value' => 3], microtime(true))['ok']);
        $set = array_values(array_filter($this->log(), fn ($e) => ($e['event'] ?? '') === 'supply-set'));
        $this->assertCount(2, $set);
        $this->assertSame(['source' => 'operator', 'kind' => 'paper', 'value' => 18, 'before' => null, 'browser' => 'A'], array_intersect_key($set[0], array_flip(['source', 'kind', 'value', 'before', 'browser'])));
        $this->assertArrayHasKey('time', $set[1]);
        $again = $this->service('Idle');
        $sup = $again->state(microtime(true))['supplies'];
        $this->assertSame([18, 30, 'ok'], [$sup['paper'], $sup['prints'], $sup['paper_level']]);
    }

    /** FR-8.10, FR-8.15, FR-8.17: "Foto fehlt" → question shown, the copy already resent; "Ja" lowers paper. */
    public function testSheetQuestionAnswered(): void
    {
        $s = $this->service('Idle');
        $s->handle(['op' => 'set-supply', 'kind' => 'paper', 'value' => 10], microtime(true));
        $s->handle(['op' => 'set-supply', 'kind' => 'prints', 'value' => 10], microtime(true));
        $id = $this->inError($s);
        $this->assertTrue($s->handle(['op' => 'decide', 'decision' => 'foto-fehlt', 'request' => $id, 'copy' => 1, 'via' => 'wait'], microtime(true))['ok']);
        $state = $s->state(microtime(true));
        $this->assertSame(['request' => $id, 'k' => 1, 'n' => 1], array_intersect_key((array) $state['supplies']['sheet_question'], array_flip(['request', 'k', 'n'])));
        $this->assertSame('SENT', $state['request']['copies'][0]['stage'], 'resent without waiting for the answer');
        $r = $s->handle(['op' => 'sheet', 'request' => $id, 'copy' => 1, 'used' => true, 'browser' => 'A'], microtime(true));
        $this->assertTrue($r['ok']);
        $this->assertSame(['paper' => 9, 'prints' => 10], $r['supplies'], 'no layer reported: ink unchanged');
        $this->assertNull($s->state(microtime(true))['supplies']['sheet_question']);
        $this->assertFalse($s->handle(['op' => 'sheet', 'request' => $id, 'copy' => 1, 'used' => true], microtime(true))['ok']);
    }

    /** FR-8.1: "Foto ist da" makes the copy DONE and lowers both counts once. */
    public function testDoneLowersCounts(): void
    {
        $s = $this->service('Idle');
        $s->handle(['op' => 'set-supply', 'kind' => 'paper', 'value' => 4], microtime(true));
        $id = $this->inError($s);
        $s->handle(['op' => 'decide', 'decision' => 'foto-da', 'request' => $id, 'copy' => 1], microtime(true));
        $sup = $s->state(microtime(true))['supplies'];
        $this->assertSame([3, null, 'low', 'unknown'], [$sup['paper'], $sup['prints'], $sup['paper_level'], $sup['prints_level']]);
        $used = array_values(array_filter($this->log(), fn ($e) => ($e['event'] ?? '') === 'supplies'));
        $this->assertSame('done', $used[0]['reason'] ?? null);
    }
    /** FR-6.18: queue stopped, no request, a job left in CUPS → release cancels it, re-enables, logs. */
    public function testQueueReleaseCancelsLeftJobs(): void
    {
        $s = $this->service('Idle');
        $this->cups->jobs[7] = ['id' => 7, 'state' => CupsClient::JOB_PENDING, 'message' => '', 'reasons' => []];
        $this->cups->stop('');
        $s->step(microtime(true));
        $state = $s->state(microtime(true));
        $this->assertTrue($state['cups']['queue_stopped']);
        $this->assertTrue($state['cups']['release']);
        $this->assertTrue($s->busy());
        $r = $s->handle(['op' => 'release-queue', 'browser' => 'A'], microtime(true));
        $this->assertSame(['ok' => true, 'cancelled' => [7]], $r);
        $this->assertSame(CupsClient::JOB_CANCELED, $this->cups->jobs[7]['state']);
        $this->assertSame(1, $this->cups->enabled);
        $this->assertFalse($s->busy());
        $this->assertFalse($s->state(microtime(true))['cups']['release']);
        $entry = array_values(array_filter($this->log(), fn ($e) => ($e['event'] ?? '') === 'queue-release'))[0] ?? [];
        $this->assertSame(['operator', [7], 'A'], [$entry['source'] ?? null, $entry['cancelled'] ?? null, $entry['browser'] ?? null]);
    }

    /** Step $s for $seconds; the time of the first query result, or null. */
    private function firstQueryWithin(PrintService $s, float $seconds): ?float
    {
        $end = microtime(true) + $seconds;
        while (microtime(true) < $end) {
            $s->step(microtime(true));
            if ($s->state(microtime(true))['query']['last'] !== null) {
                return microtime(true);
            }
            usleep(20_000);
        }
        return null;
    }

    private function gapService(float $backendGone): PrintService
    {
        $timing = new Timing(cupsPoll: 0.0, printerPoll: 0.0, queryHang: 5.0, backendGone: $backendGone);
        return new PrintService($this->cups, new StateStore($this->dir), $timing, ['sh', '-c', 'printf "INFO: Printer state: Idle\n" >&2']);
    }

    /** FR-9.15: a restart disables the queue under a processing job: no query until T_backend_gone. */
    /**
     * T-9-s, T-6-u, FR-9.16, FR-6.15 (c): the job's backend message reports the USB
     * device gone while CUPS leaves the queue running → ERROR "not connected", the
     * booth stops the queue itself, and with auto-resume on the evidence "unreachable,
     * then Idle" (rule (b) for a power cycle) does not decide: the SELPHY may have
     * finished the photo without the cable.
     */
    public function testNotConnectedHoldsQueueAndNeverDecides(): void
    {
        $count = $this->dir . '/query-count';
        $s = $this->serviceWithQuery('n=$(cat ' . $count . ' 2>/dev/null || echo 0); echo $((n+1)) > ' . $count . '; '
            . 'if [ "$n" -lt 2 ]; then echo "No matching printers found" >&2; else printf "INFO: Printer state: Idle\n" >&2; fi');
        $r = $s->handle(['op' => 'print', 'file' => $this->dir . '/photo.jpg', 'photo' => 'photo.jpg', 'copies' => 1], microtime(true));
        $this->assertTrue($r['ok'] ?? false);
        $this->runUntil($s, fn () => $this->cups->jobs !== [], 3.0);
        $job = array_key_first($this->cups->jobs);
        $this->assertIsInt($job);
        $this->cups->state = CupsClient::PRINTER_PROCESSING;
        $this->cups->jobs[$job]['state'] = CupsClient::JOB_PROCESSING;
        $this->cups->jobs[$job]['message'] = 'INFO: Printer state: Printing MAGENTA';
        $this->runUntil($s, fn () => ($s->state(microtime(true))['request']['copies'][0]['stage'] ?? '') === 'LAYER_2', 3.0);
        // Cable pulled: the backend fails; CUPS (retry-job) leaves the queue enabled.
        $this->cups->state = CupsClient::PRINTER_IDLE;
        $this->cups->jobs[$job]['state'] = CupsClient::JOB_PENDING;
        $this->cups->jobs[$job]['message'] = 'Failure to receive data from printer (libusb error -4: (12/12 from 0x82))';
        $this->runUntil($s, fn () => count($this->queryEvidence()) >= 4, 5.0);

        $copy = $s->state(microtime(true))['request']['copies'][0];
        $this->assertSame('ERROR', $copy['stage']);
        $this->assertStringContainsString('libusb error -4', (string) $copy['error']);
        $this->assertSame(CupsClient::PRINTER_STOPPED, $this->cups->state, 'queue stopped by the booth');
        $held = array_values(array_filter($this->log(), fn ($e) => ($e['event'] ?? '') === 'queue-disabled'));
        $this->assertSame('not-connected', $held[0]['reason'] ?? null);
        $results = array_column($this->queryEvidence(), 'result');
        $this->assertContains('no-answer', $results);
        $this->assertContains('idle', $results);
        $this->assertNull($copy['decision'], 'no automatic decision');
        $this->assertSame(0, $this->cups->enabled, 'queue not released before the decision');
        $this->assertCount(1, $this->cups->submitted);
    }

    public function testNoQueryUntilBackendGoneAfterRestart(): void
    {
        $this->cups->jobs[5] = ['id' => 5, 'state' => CupsClient::JOB_PROCESSING, 'message' => '', 'reasons' => []];
        $this->cups->state = CupsClient::PRINTER_PROCESSING;
        $s = $this->gapService(0.6);
        $t0 = microtime(true);
        $s->boot($t0);
        $this->assertSame('AWAIT_OPERATOR', $s->state(microtime(true))['request']['copies'][0]['stage']);
        $first = $this->firstQueryWithin($s, 2.0);
        $this->assertNotNull($first, 'no query at all');
        $this->assertGreaterThanOrEqual(0.6, $first - $t0);
        $wait = array_values(array_filter($this->log(), fn ($e) => ($e['event'] ?? '') === 'query-wait-backend'));
        $this->assertCount(1, $wait);
        $this->assertSame([5], $wait[0]['jobs']);
    }

    /** FR-9.15: a queue stopped from outside while processing (no backend error) waits too; an error stop does not. */
    public function testNoQueryUntilBackendGoneAfterOutsideStop(): void
    {
        $s = $this->gapService(0.6);
        $r = $s->handle(['op' => 'print', 'file' => $this->dir . '/photo.jpg', 'photo' => 'photo.jpg', 'copies' => 1], microtime(true));
        $this->assertTrue($r['ok'] ?? false);
        $end = microtime(true) + 5;
        while ($this->cups->jobs === [] && microtime(true) < $end) {
            $s->step(microtime(true));
            usleep(20_000);
        }
        $this->cups->state = CupsClient::PRINTER_PROCESSING;
        $this->cups->jobs[1]['state'] = CupsClient::JOB_PROCESSING;
        $s->step(microtime(true));
        $this->cups->stop('');
        $this->cups->message = 'Paused';
        $t0 = microtime(true);
        $first = $this->firstQueryWithin($s, 2.0);
        $this->assertNotNull($first, 'no query at all');
        $this->assertGreaterThanOrEqual(0.6, $first - $t0);
    }

    public function testErrorStopQueriesAtOnce(): void
    {
        $s = $this->gapService(30.0);
        $this->cups->state = CupsClient::PRINTER_PROCESSING;
        $t0 = microtime(true);
        $this->inError($s);
        $this->assertLessThan(5.0, microtime(true) - $t0);
        $this->assertSame([], array_filter($this->log(), fn ($e) => ($e['event'] ?? '') === 'query-wait-backend'));
    }

    /** FR-6.18: a job that could not be cancelled could still print: no release (R3). */
    public function testQueueReleaseRefusedWhenCancelFails(): void
    {
        $s = $this->service('Idle');
        $this->cups->jobs[7] = ['id' => 7, 'state' => CupsClient::JOB_PENDING, 'message' => '', 'reasons' => []];
        $this->cups->stop('');
        $this->cups->cancelAllFails = true;
        $s->step(microtime(true));
        $r = $s->handle(['op' => 'release-queue', 'browser' => 'A'], microtime(true));
        $this->assertSame(['ok' => false, 'error' => 'cancel failed'], $r);
        $this->assertSame(0, $this->cups->enabled);
        $this->assertTrue($s->busy());
    }

    /** FR-6.18: while a copy waits for a decision the release is refused and logged; FR-6.4 applies. */
    public function testQueueReleaseRefusedWhileCopyWaits(): void
    {
        $s = $this->service('Idle');
        $this->inError($s);
        $this->assertFalse($s->state(microtime(true))['cups']['release']);
        $r = $s->handle(['op' => 'release-queue', 'browser' => 'A'], microtime(true));
        $this->assertFalse($r['ok']);
        $this->assertSame(0, $this->cups->enabled);
        $this->assertSame(CupsClient::JOB_PENDING, $this->cups->jobs[1]['state']);
        $this->assertCount(1, array_filter($this->log(), fn ($e) => ($e['event'] ?? '') === 'queue-release-refused'));
    }

    /** A service whose image preparation is the shell script $script ("$1" in, "$2" out). */
    private function imageService(string $script, float $prepare = 10.0): PrintService
    {
        $timing = new Timing(cupsPoll: 0.0, printerPoll: 0.0, queryHang: 5.0, prepare: $prepare);
        return new PrintService($this->cups, new StateStore($this->dir), $timing, ['true'], ['sh', '-c', $script, 'prepare']);
    }

    /** Print one copy and step until CUPS has a job (or $limit s passed). */
    private function printAndSend(PrintService $s, float $limit = 5.0): void
    {
        $r = $s->handle(['op' => 'print', 'file' => $this->dir . '/photo.jpg', 'photo' => 'photo.jpg', 'copies' => 1], microtime(true));
        $this->assertTrue($r['ok'] ?? false);
        $end = microtime(true) + $limit;
        while ($this->cups->submitted === [] && microtime(true) < $end) {
            usleep(20_000);
            $s->step(microtime(true));
        }
    }

    /** FR-8b.1: the prepared image is sent at ppi=300, without fit-to-page; one preparation per request. */
    public function testPreparedImageSentAtPpi300(): void
    {
        $s = $this->imageService('cp "$1" "$2" && echo \'{"ms": 1}\'');
        $this->printAndSend($s);
        $this->assertCount(1, $this->cups->submitted);
        [$file, $options] = $this->cups->submitted[0];
        $this->assertSame(['-o', 'ppi=300'], $options);
        $this->assertStringStartsWith($this->dir . '/print-image/', $file);
        $this->assertStringEndsWith('.png', $file);
        $this->assertFileExists($file);
        $this->assertSame([], array_filter($this->log(), fn ($e) => ($e['level'] ?? '') === 'warning'));
        $this->assertCount(1, array_filter($this->log(), fn ($e) => ($e['event'] ?? '') === 'print-image'));
    }

    /** FR-8b.4, FR-8b.5: unreadable → upstream path once, one warning naming the cause. */
    public function testUnreadableFallsBackToUpstream(): void
    {
        $s = $this->imageService('echo "unreadable: cannot identify image file" >&2; exit 1');
        $this->printAndSend($s);
        $this->assertSame([[$this->dir . '/photo.jpg', ['-o', 'landscape', '-o', 'fit-to-page']]], $this->cups->submitted);
        $warn = array_values(array_filter($this->log(), fn ($e) => ($e['level'] ?? '') === 'warning'));
        $this->assertCount(1, $warn);
        $this->assertSame(['print-image-fallback', 'unreadable', 1], [$warn[0]['event'], $warn[0]['cause'], $warn[0]['copy']]);
        $this->assertStringContainsString('cannot identify', $warn[0]['detail']);
    }

    /** FR-8b.4, FR-8b.5: no result after T_prepare → stopped, upstream path once, a timeout warning. */
    public function testTimeoutFallsBackToUpstream(): void
    {
        $s = $this->imageService('sleep 5; cp "$1" "$2"', 0.3);
        $t0 = microtime(true);
        $this->printAndSend($s, 3.0);
        $this->assertLessThan(2.0, microtime(true) - $t0, 'waited for the stopped preparation');
        $this->assertSame([[$this->dir . '/photo.jpg', ['-o', 'landscape', '-o', 'fit-to-page']]], $this->cups->submitted);
        $warn = array_values(array_filter($this->log(), fn ($e) => ($e['level'] ?? '') === 'warning'));
        $this->assertCount(1, $warn);
        $this->assertSame('timeout', $warn[0]['cause']);
        for ($i = 0; $i < 10; $i++) {
            $s->step(microtime(true));
        }
        $this->assertCount(1, $this->cups->submitted, 'sent twice');
    }

    /** While the image is prepared, no job is sent and the Busy Gate is closed. */
    public function testNothingSentWhilePreparing(): void
    {
        $s = $this->imageService('sleep 0.5; cp "$1" "$2"');
        $s->handle(['op' => 'print', 'file' => $this->dir . '/photo.jpg', 'photo' => 'photo.jpg', 'copies' => 1], microtime(true));
        $s->step(microtime(true));
        $this->assertSame([], $this->cups->submitted);
        $this->assertTrue($s->busy());
        $this->assertFalse($s->handle(['op' => 'print', 'file' => $this->dir . '/photo.jpg', 'photo' => 'photo.jpg', 'copies' => 1], microtime(true))['ok']);
    }

    /** T-6-n, T-6-o (FR-6.15): printing, then Idle; auto-resume off → evidence shown, operator asked; on → decided by itself. */
    public function testAutoResumeOffAsksOperator(): void
    {
        // First query answers printing, every later one Idle.
        $script = 'if [ -e ' . $this->dir . '/q ]; then printf "INFO: Printer state: Idle\n" >&2; '
            . 'else touch ' . $this->dir . '/q; printf "INFO: Printer state: Printing YELLOW\n" >&2; fi';
        $s = $this->serviceWithQuery($script);
        $this->assertTrue($s->handle(['op' => 'set-auto-resume', 'on' => false], microtime(true))['ok'] ?? false);
        $s->handle(['op' => 'print', 'file' => $this->dir . '/photo.jpg', 'photo' => 'photo.jpg', 'copies' => 1], microtime(true));
        $this->cups->stop('Printer error: Paper Feed (02)');
        $this->runUntil($s, fn () => count($this->queryEvidence()) >= 3, 5);
        $state = $s->state(microtime(true));
        $this->assertSame('ERROR', $state['request']['copies'][0]['stage'], 'auto-resume off: the operator decides');
        $this->assertSame(['printing', 'idle'], array_values(array_unique(array_column($this->queryEvidence(), 'result'))), 'evidence recorded');
        $this->assertNotNull($state['query']['outcome'], 'evidence shown');

        $this->assertTrue($s->handle(['op' => 'set-auto-resume', 'on' => true], microtime(true))['ok'] ?? false);
        $this->runUntil($s, fn () => $s->state(microtime(true))['request']['copies'][0]['stage'] === 'DONE', 5);
        $this->assertSame('DONE', $s->state(microtime(true))['request']['copies'][0]['stage'], 'auto-resume on: "Foto ist da" by itself');
    }

    /** T-9-d (FR-9.4): the CUPS status read fails while the job is processing → no error, the stage stays, logged once. */
    public function testFailedStatusReadIsNoError(): void
    {
        $s = $this->service('Idle');
        $s->handle(['op' => 'print', 'file' => $this->dir . '/photo.jpg', 'photo' => 'photo.jpg', 'copies' => 1], microtime(true));
        $this->cups->state = CupsClient::PRINTER_PROCESSING;
        $this->cups->jobs[1]['state'] = CupsClient::JOB_PROCESSING;
        $s->step(microtime(true));
        $this->assertSame('SENT', $s->state(microtime(true))['request']['copies'][0]['stage']);
        $this->cups->readFails = true;
        for ($i = 0; $i < 5; $i++) {
            $s->step(microtime(true));
        }
        $state = $s->state(microtime(true));
        $this->assertSame('SENT', $state['request']['copies'][0]['stage'], 'no ERROR from a failed read');
        $this->assertNull($state['request']['copies'][0]['error']);
        $this->assertCount(1, array_filter($this->log(), fn ($e) => ($e['event'] ?? '') === 'cups-read-failed'));
    }

    /** T-9-p (FR-9.13): a hanging query is stopped T_query_hang after it started; the next starts T_printer_poll after that. */
    public function testHangingQueryStoppedAndNextOneLater(): void
    {
        $s = $this->serviceWithQuery('sleep 30', printerPoll: 0.6, queryHang: 0.3);
        $s->handle(['op' => 'print', 'file' => $this->dir . '/photo.jpg', 'photo' => 'photo.jpg', 'copies' => 1], microtime(true));
        $this->cups->stop('Printer error: Paper Feed (02)');
        $this->runUntil($s, fn () => count($this->queryEvidence()) >= 2, 5);
        [$first, $second] = $this->queryEvidence();
        $this->assertSame('no-answer', $first['result']);
        $ran = $first['ended'] - $first['started'];
        $this->assertGreaterThanOrEqual(0.299, $ran, 'not stopped before T_query_hang'); // 0.3 s less float rounding
        $this->assertLessThan(0.3 + 0.2, $ran, 'stopped soon after T_query_hang');
        $gap = $second['started'] - $first['ended'];
        $this->assertGreaterThanOrEqual(0.6 - 0.001, $gap, 'next query T_printer_poll later');
        $this->assertLessThan(0.6 + 0.2, $gap);
    }
}

/** CUPS as the service sees it: one printer, jobs accepted and left pending. */
final class FakeCups implements CupsPort
{
    public int $state = CupsClient::PRINTER_IDLE;
    public string $message = '';
    public int $enabled = 0;
    /** @var array<int, array{id: int, state: int, message: string, reasons: list<string>}> */
    public array $jobs = [];
    /** @var list<array{0: string, 1: list<string>}> */
    public array $submitted = [];

    public function stop(string $message): void
    {
        $this->state = CupsClient::PRINTER_STOPPED;
        $this->message = $message;
        foreach ($this->jobs as $id => $j) {
            $this->jobs[$id]['message'] = 'ERROR: ' . $message;
        }
    }

    public bool $readFails = false;

    public function printer(): array
    {
        if ($this->readFails) {
            throw new \RuntimeException('cups unreachable');
        }
        return ['state' => $this->state, 'message' => $this->message, 'reasons' => [], 'accepting' => true];
    }

    public function job(int $id): ?array
    {
        if ($this->readFails) {
            throw new \RuntimeException('cups unreachable');
        }
        return $this->jobs[$id] ?? null;
    }

    public function unfinishedJobs(): array
    {
        return array_values(array_filter($this->jobs, fn (array $j): bool => $j['state'] < CupsClient::JOB_CANCELED));
    }

    public function submit(string $file, array $options): array
    {
        $this->submitted[] = [$file, $options];
        $id = count($this->jobs) + 1;
        $this->jobs[$id] = ['id' => $id, 'state' => CupsClient::JOB_PENDING, 'message' => '', 'reasons' => []];
        return ['ok' => true, 'job' => $id, 'error' => ''];
    }

    public function cancel(int $job): bool
    {
        $this->jobs[$job]['state'] = CupsClient::JOB_CANCELED;
        return true;
    }

    public bool $cancelAllFails = false;

    public function cancelAll(): bool
    {
        if ($this->cancelAllFails) {
            return false;
        }
        foreach ($this->jobs as $id => $j) {
            if ($j['state'] < CupsClient::JOB_CANCELED) {
                $this->jobs[$id]['state'] = CupsClient::JOB_CANCELED;
            }
        }
        return true;
    }

    public function enable(): bool
    {
        $this->enabled++;
        $this->state = CupsClient::PRINTER_IDLE;
        $this->message = '';
        return true;
    }

    public function disable(): bool
    {
        $this->state = CupsClient::PRINTER_STOPPED;
        return true;
    }
}

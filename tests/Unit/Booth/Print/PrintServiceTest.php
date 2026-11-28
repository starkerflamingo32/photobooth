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

    /** @return list<array<string, mixed>> */
    private function log(): array
    {
        $lines = file($this->dir . '/print.log', FILE_IGNORE_NEW_LINES) ?: [];
        return array_map(fn ($l) => (array) json_decode($l, true), $lines);
    }

    /** FR-12b.40, FR-12b.42: Idle, nothing printed since the error → wait prompt; logged as sent through it. */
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

    /** FR-12b.22, FR-12b.24: error still active → power-cycle prompt; the confirmation is logged. */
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

    public function printer(): array
    {
        return ['state' => $this->state, 'message' => $this->message, 'reasons' => [], 'accepting' => true];
    }

    public function job(int $id): ?array
    {
        return $this->jobs[$id] ?? null;
    }

    public function unfinishedJobs(): array
    {
        return array_values($this->jobs);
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

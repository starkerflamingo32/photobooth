<?php

declare(strict_types=1);

namespace Photobooth\Booth\Naming {
    // T-8h-b: the clock held at one microsecond for code in the naming namespaces (unqualified calls resolve
    // here first). SecureName must not need them; if it used them, both names would be the same.
    function microtime(bool $asFloat = false): string|float
    {
        return $asFloat ? 1765000000.123456 : '0.12345600 1765000000';
    }

    function time(): int
    {
        return 1765000000;
    }
}

namespace Photobooth {
    function microtime(bool $asFloat = false): string|float
    {
        return $asFloat ? 1765000000.123456 : '0.12345600 1765000000';
    }

    function time(): int
    {
        return 1765000000;
    }
}

namespace Photobooth\Tests\Unit\Booth\Naming {
    use Photobooth\Booth\Naming\SecureName;
    use Photobooth\Configuration\PhotoboothConfiguration;
    use Photobooth\Image;
    use PHPUnit\Framework\TestCase;
    use Symfony\Component\Config\Definition\Processor;

    /**
     * Photo file names from the secure random source, FSD §8h.
     */
    final class SecureNameTest extends TestCase
    {
        private string $dir;

        protected function setUp(): void
        {
            $this->dir = sys_get_temp_dir() . '/securename-' . bin2hex(random_bytes(4));
            mkdir($this->dir);
            SecureName::$source = null;
        }

        protected function tearDown(): void
        {
            SecureName::$source = null;
            foreach (glob($this->dir . '/*') ?: [] as $f) {
                unlink($f);
            }
            rmdir($this->dir);
        }

        /** T-8h-a: 10,000 names, all 32 lowercase hex + extension, all different (FR-8h.1, FR-8h.2). */
        public function testTenThousandNames(): void
        {
            $names = [];
            for ($i = 0; $i < 10000; $i++) {
                $name = Image::createNewFilename('random', '.jpg', $this->dir);
                $this->assertMatchesRegularExpression('/^[0-9a-f]{32}\.jpg$/', $name);
                $names[$name] = true;
            }
            $this->assertCount(10000, $names);
            $this->assertMatchesRegularExpression('/^[0-9a-f]{32}\.mp4$/', Image::createNewFilename('random', '.mp4', $this->dir));
            $this->assertMatchesRegularExpression('/^event1_[0-9a-f]{32}\.jpg$/', Image::createNewFilename('random', '.jpg', $this->dir, 'event1_'));
        }

        /** T-8h-b: the clock held at the same microsecond, two names still differ (FR-8h.1, FR-8h.3). */
        public function testSameMicrosecond(): void
        {
            $this->assertSame(1765000000, \Photobooth\time());
            $this->assertNotSame(
                Image::createNewFilename('random', '.jpg', $this->dir),
                Image::createNewFilename('random', '.jpg', $this->dir),
            );
        }

        /** T-8h-g: a taken name is replaced; after 5 taken names it fails (FR-8h.5, FR-8h.4). */
        public function testTakenNameIsReplacedFiveTriesAtMost(): void
        {
            $a = str_repeat("\xaa", 16);
            $b = str_repeat("\xbb", 16);
            touch($this->dir . '/' . bin2hex($a) . '.jpg');
            $queue = [$a, $b];
            SecureName::$source = function (int $n) use (&$queue): string {
                return array_shift($queue) ?? throw new \LogicException('no more bytes');
            };
            $this->assertSame(bin2hex($b) . '.jpg', Image::createNewFilename('random', '.jpg', $this->dir));

            $calls = 0;
            SecureName::$source = function (int $n) use ($a, &$calls): string {
                $calls++;
                return $a;
            };
            try {
                Image::createNewFilename('random', '.jpg', $this->dir);
                $this->fail('no failure after 5 taken names');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('5 tries', $e->getMessage());
            }
            $this->assertSame(SecureName::TRIES, $calls);
            $this->assertSame(5, SecureName::TRIES);
        }

        /** FR-8h.4 (unit part): a failing source is not replaced by a weaker one; its exception reaches the caller. */
        public function testFailingSourceIsNotReplaced(): void
        {
            SecureName::$source = fn (int $n): string => throw new \Random\RandomException('broken');
            $this->expectException(\Random\RandomException::class);
            Image::createNewFilename('random', '.jpg', $this->dir);
        }

        /** Date names stay upstream's, with the prefix in front. */
        public function testDateNamesUnchanged(): void
        {
            $this->assertMatchesRegularExpression('/^\d{8}_\d{6}\.jpg$/', Image::createNewFilename('dateformatted', '.jpg', $this->dir));
            $this->assertMatchesRegularExpression('/^event1_\d{8}_\d{6}\.jpg$/', Image::createNewFilename('dateformatted', '.jpg', $this->dir, 'event1_'));
        }

        /** T-8h-j: a fresh install (empty config) names photos `random` (FR-8h.8). */
        public function testDefaultIsRandom(): void
        {
            $config = (new Processor())->processConfiguration(new PhotoboothConfiguration(), [[]]);
            $this->assertSame('random', $config['picture']['naming']);
        }

        /**
         * T-8h-e: no time-based or weak random value builds a photo or print file name (FR-8h.3). Every hit of the
         * search in src/, api/, lib/ is listed here with what it is for; a new hit fails until it is checked.
         */
        public function testNoPredictableNameSource(): void
        {
            $root = dirname(__DIR__, 4);
            $known = [
                // Not names: clocks for timing, logs, rate limits, session windows, ages.
                'src/Booth/Mail/MailCopies.php' => ['time()'],
                'src/Booth/Print/Service/StateStore.php' => ['microtime('],
                'src/Booth/Print/Service/PrintService.php' => ['microtime('],
                'src/Booth/Print/Service/Process.php' => ['microtime('],
                'src/Booth/Upload/UploadQueue.php' => ['time()', 'microtime('], // private queue order (data/booth-upload)
                'api/print.php' => ['time()'],
                'api/printDB.php' => ['time()'],
                'api/booth/state.php' => ['microtime('],
                'api/booth/test.php' => ['time()'],
                // The operator panel's times: "Aktiv seit", kiosk reports, log (§12c).
                'api/booth/action.php' => ['microtime('],
                'api/booth/check.php' => ['microtime('],
                'api/booth/kiosk.php' => ['microtime('],
                'api/booth/panel.php' => ['microtime('],
                'api/booth/staff.php' => ['microtime('],
                'api/booth/power.php' => ['time()'], // the power cut countdown (FR-16b.17)
                'api/sendPic.php' => ['time()', 'microtime('], // the guest's waiting time (FR-8e.13)
                'api/controller.php' => ['time()'],
                'lib/boot.php' => ['time()'],
                // Upstream 2026-12 (#1698, #1713): the unlock PIN's throttle window; AI job deadlines, ages and
                // usage times. AI file names come from random_bytes or the photo's own name.
                'src/Service/PrintManagerService.php' => ['time()'],
                'src/Ai/AiQueueService.php' => ['time()', 'microtime('],
                'src/Ai/AiJobStore.php' => ['time()'],
                // HTML element ids in the admin panel.
                'src/Utility/AdminInput.php' => ['microtime('],
                // Name of a deleted photo inside the private `deleted` folder: out of scope (§8h.1).
                'src/Utility/FileUtility.php' => ['uniqid('],
                // The comment that tells what upstream did.
                'src/Image.php' => ['microtime('],
            ];
            $pattern = '/microtime\(|md5\(time|uniqid\(|mt_rand\(|(?<![\w>:$])rand\(|(?<![\w>:$])time\(\)/';
            $unknown = [];
            foreach (['src', 'api', 'lib'] as $top) {
                $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/' . $top, \FilesystemIterator::SKIP_DOTS));
                foreach ($files as $file) {
                    if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                        continue;
                    }
                    $rel = substr($file->getPathname(), strlen($root) + 1);
                    $lines = file($file->getPathname()) ?: [];
                    foreach ($lines as $no => $line) {
                        if (!preg_match_all($pattern, $line, $m)) {
                            continue;
                        }
                        foreach ($m[0] as $hit) {
                            if (!in_array($hit, $known[$rel] ?? [], true)) {
                                $unknown[] = $rel . ':' . ($no + 1) . ' ' . trim($line);
                            }
                        }
                    }
                }
            }
            $this->assertSame([], $unknown, 'unchecked time/rand use: check it does not build a file name, then list it');
            $image = (string) file_get_contents($root . '/src/Image.php');
            $this->assertStringNotContainsString('md5(microtime())', preg_replace('#^\s*\*.*$#m', '', $image) ?? '');
        }
    }
}

<?php

declare(strict_types=1);

use App\Middlewares\AttemptLedger;
use App\Middlewares\FileBasedRateLimitMiddleware;
use App\Middlewares\RateLimitMiddleware;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

/**
 * Password attempts must be counted while they run: 30 parallel guesses used
 * to all pass the check, and only a few of them were recorded.
 */
final class ParallelAttemptsTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/cimaise_parallel_' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0755, true);
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), glob($this->dir . '/*') ?: []);
        rmdir($this->dir);
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function limiters(): iterable
    {
        yield 'admin login' => ['new App\Middlewares\FileBasedRateLimitMiddleware($dir, 5, 600, "login")', '/admin/login', '(new Slim\Psr7\Response(200))->withHeader("X-Auth-Result", "failed")'];
        yield 'album password' => ['new App\Middlewares\RateLimitMiddleware(5, 600, false, $dir)', '/album/one/unlock', '(new Slim\Psr7\Response(302))->withHeader("Location", "/album/one?error=1")'];
    }

    #[DataProvider('limiters')]
    public function testParallelFailuresAreAllCounted(string $limiter, string $path, string $answer): void
    {
        $statuses = $this->inParallel(30, <<<PHP
            \$handler = new class implements Psr\Http\Server\RequestHandlerInterface {
                public function handle(Psr\Http\Message\ServerRequestInterface \$request): Psr\Http\Message\ResponseInterface {
                    usleep(300000);
                    return {$answer};
                }
            };
            \$request = (new Slim\Psr7\Factory\ServerRequestFactory())->createServerRequest('POST', 'http://x.test{$path}', ['REMOTE_ADDR' => '203.0.113.5']);
            echo ({$limiter})->process(\$request, \$handler)->getStatusCode();
            PHP);

        self::assertCount(5, array_filter($statuses, static fn (string $s): bool => $s !== '429'), implode(',', $statuses));
        $state = json_decode((string) file_get_contents((glob($this->dir . '/*.json') ?: [])[0]), true);
        self::assertCount(5, $state['attempts'], 'every admitted failure is recorded');
        self::assertSame([], $state['pending']);
    }

    public function testConcurrentResetsDoNotLoseLaterAttempts(): void
    {
        // Successes delete the file while other processes wait for its lock.
        $this->inParallel(20, <<<'PHP'
            $ledger = new App\Middlewares\AttemptLedger(1000, 600);
            for ($i = 0; $i < 20; $i++) {
                $slot = $ledger->reserve("$dir/reset.json", time());
                $ledger->settle("$dir/reset.json", $slot, true, time());
                $ledger->hit("$dir/kept.json", time());
            }
            PHP);

        self::assertFileDoesNotExist($this->dir . '/reset.json');
        self::assertCount(400, json_decode((string) file_get_contents($this->dir . '/kept.json'), true)['attempts']);
    }

    public function testSuccessForgivesEarlierFailuresAndIsNeverRecorded(): void
    {
        $limiter = new FileBasedRateLimitMiddleware($this->dir, 3, 600, 'login');
        for ($round = 0; $round < 4; $round++) {
            self::assertSame(200, $limiter->process($this->login(), $this->answer('failed'))->getStatusCode());
            self::assertSame(200, $limiter->process($this->login(), $this->answer('failed'))->getStatusCode());
            $ok = $limiter->process($this->login(), $this->answer('success'));
            self::assertSame(200, $ok->getStatusCode());
            self::assertFalse($ok->hasHeader('X-Auth-Result'));
        }
        self::assertSame([], glob($this->dir . '/*.json'));
    }

    public function testAnAttemptWithoutOutcomeGivesItsSlotBack(): void
    {
        $limiter = new FileBasedRateLimitMiddleware($this->dir, 2, 600, 'login');
        for ($i = 0; $i < 5; $i++) {
            self::assertSame(200, $limiter->process($this->login(), $this->answer(null))->getStatusCode());
            try {
                $limiter->process($this->login(), $this->answer('throw'));
                self::fail('the exception must reach the error handler');
            } catch (RuntimeException) {
            }
        }
    }

    public function testCountersOfEarlierVersionsStillBlock(): void
    {
        $now = time();
        $ledger = new AttemptLedger(2, 600);
        file_put_contents($this->dir . '/list.json', json_encode([$now - 10, $now - 5, $now - 9999]));
        file_put_contents($this->dir . '/object.json', json_encode(['attempts' => [$now - 10, $now - 5], 'last_updated' => $now]));
        file_put_contents($this->dir . '/broken.json', '{"attempts":');

        self::assertSame(590, $ledger->retryAfter($this->dir . '/list.json', $now));
        self::assertSame(590, $ledger->reserve($this->dir . '/object.json', $now));
        self::assertIsString($ledger->reserve($this->dir . '/broken.json', $now));
    }

    public function testARejectedRequestLeavesTheCounterAlone(): void
    {
        $now = time();
        $file = $this->dir . '/full.json';
        $content = json_encode(['attempts' => [$now - 10, $now - 5]]);
        file_put_contents($file, $content);
        touch($file, $now - 60);
        $ledger = new AttemptLedger(2, 600);

        self::assertSame(590, $ledger->hit($file, $now));
        self::assertSame(590, $ledger->reserve($file, $now));
        clearstatcache();
        self::assertSame($now - 60, filemtime($file));
        self::assertSame($content, file_get_contents($file));
    }

    public function testAReadOnlyCounterStillRejects(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('root writes everywhere');
        }
        $now = time();
        $file = $this->dir . '/readonly.json';
        file_put_contents($file, json_encode(['attempts' => [$now - 10, $now - 5]]));
        chmod($file, 0444);

        self::assertSame(590, (new AttemptLedger(2, 600))->hit($file, $now));
        self::assertSame(590, (new AttemptLedger(2, 600))->reserve($file, $now));
        self::assertNull((new AttemptLedger(3, 600))->hit($file, $now), 'there is still room');
        chmod($file, 0000);
        self::assertNull((new AttemptLedger(2, 600))->hit($file, $now), 'nothing readable: the site stays up');
    }

    public function testAPartialWriteKeepsTheCount(): void
    {
        $now = time();
        $ledger = new AttemptLedger(3, 600);
        ShortWriteStream::$data = (string) json_encode(['attempts' => [$now - 10, $now - 5]]);
        $before = ShortWriteStream::$data;
        stream_wrapper_register('shortwrite', ShortWriteStream::class);
        try {
            ShortWriteStream::$limit = strlen($before) + 5;
            $ledger->hit('shortwrite://counter', $now);
            self::assertSame($before, ShortWriteStream::$data);

            ShortWriteStream::$limit = PHP_INT_MAX;
            self::assertNull($ledger->hit('shortwrite://counter', $now));
            self::assertCount(3, json_decode(ShortWriteStream::$data, true)['attempts']);
            self::assertSame(590, $ledger->hit('shortwrite://counter', $now));
        } finally {
            stream_wrapper_unregister('shortwrite');
        }
    }

    public function testARunningAttemptOutlivesTheWindowButNotForEver(): void
    {
        $now = time();
        $file = $this->dir . '/slow.json';
        $ledger = new AttemptLedger(1, 60);
        $slot = $ledger->reserve($file, $now);
        self::assertIsString($slot);

        self::assertSame(AttemptLedger::PENDING_MAX_SEC - 61, $ledger->reserve($file, $now + 61));
        self::assertIsString($ledger->reserve($file, $now + AttemptLedger::PENDING_MAX_SEC), 'its process died');

        // The failure counts from when it is known.
        $late = $this->dir . '/late.json';
        $slot = $ledger->reserve($late, $now);
        $ledger->settle($late, $slot, false, $now + 61);
        self::assertSame(59, $ledger->reserve($late, $now + 62));
    }

    public function testParallelDownloadsAreNotMistakenForFailures(): void
    {
        $limiter = new RateLimitMiddleware(2, 600, false, $this->dir);
        $request = (new ServerRequestFactory())->createServerRequest('GET', 'http://x.test/download/image/4', ['REMOTE_ADDR' => '203.0.113.5']);
        $nested = new class ($limiter, $request) implements RequestHandlerInterface {
            public int $depth = 0;
            public function __construct(private readonly RateLimitMiddleware $limiter, private readonly ServerRequestInterface $again)
            {
            }
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return ++$this->depth < 5 ? $this->limiter->process($this->again, $this) : new Response(200);
            }
        };
        self::assertSame(200, $limiter->process($request, $nested)->getStatusCode());
        self::assertSame(5, $nested->depth);
    }

    /** @return list<string> Output of each process */
    private function inParallel(int $count, string $code): array
    {
        $script = $this->dir . '/worker.php';
        file_put_contents($script, "<?php\nrequire " . var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true) . ";\n\$dir = __DIR__;\n"
            . "while (!is_file(\"\$dir/go\")) { usleep(2000); }\n" . $code);
        $processes = [];
        $outputs = [];
        try {
            for ($i = 0; $i < $count; $i++) {
                // nosemgrep: php.lang.security.exec-use.exec-use -- fixed argv (no shell): the PHP binary running this test and a script this test wrote.
                $process = proc_open([PHP_BINARY, $script], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
                self::assertIsResource($process);
                $processes[] = [$process, $pipes[1]];
            }
            usleep(300000);
            touch($this->dir . '/go');
            foreach ($processes as [, $pipe]) {
                $outputs[] = trim((string) stream_get_contents($pipe));
            }
        } finally {
            foreach ($processes as [$process, $pipe]) {
                // Still waiting for "go" when a later start failed
                proc_terminate($process);
                fclose($pipe);
                proc_close($process);
            }
        }

        return $outputs;
    }

    private function login(): ServerRequestInterface
    {
        return (new ServerRequestFactory())->createServerRequest('POST', 'http://x.test/admin/login', ['REMOTE_ADDR' => '203.0.113.5']);
    }

    private function answer(?string $result): RequestHandlerInterface
    {
        return new class ($result) implements RequestHandlerInterface {
            public function __construct(private readonly ?string $result)
            {
            }
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                if ($this->result === 'throw') {
                    throw new RuntimeException('database down');
                }
                $response = new Response(200);
                return $this->result === null ? $response : $response->withHeader('X-Auth-Result', $this->result);
            }
        };
    }
}

/** A one-file disk that takes at most $limit bytes. */
final class ShortWriteStream
{
    public static string $data = '';
    public static int $limit = PHP_INT_MAX;
    /** @var resource|null */
    public $context;
    private int $position = 0;

    public function stream_open(string $path, string $mode, int $options, ?string &$opened): bool
    {
        return true;
    }

    public function stream_read(int $count): string
    {
        $chunk = substr(self::$data, $this->position, $count);
        $this->position += strlen($chunk);
        return $chunk;
    }

    public function stream_write(string $bytes): int
    {
        $bytes = substr($bytes, 0, max(0, self::$limit - $this->position));
        self::$data = substr_replace(self::$data, $bytes, $this->position, strlen($bytes));
        $this->position += strlen($bytes);
        return strlen($bytes);
    }

    public function stream_eof(): bool
    {
        return $this->position >= strlen(self::$data);
    }

    public function stream_seek(int $offset, int $whence): bool
    {
        $this->position = $offset;
        return $whence === SEEK_SET;
    }

    public function stream_tell(): int
    {
        return $this->position;
    }

    public function stream_truncate(int $size): bool
    {
        self::$data = substr(self::$data, 0, $size);
        return true;
    }

    public function stream_lock(int $operation): bool
    {
        return true;
    }

    public function stream_flush(): bool
    {
        return true;
    }

    /** @return array<string, int> */
    public function stream_stat(): array
    {
        return ['ino' => 1, 'mode' => 0100644, 'size' => strlen(self::$data)];
    }

    /** @return array<string, int> */
    public function url_stat(string $path, int $flags): array
    {
        return $this->stream_stat();
    }
}

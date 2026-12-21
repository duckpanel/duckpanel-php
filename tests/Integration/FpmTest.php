<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . "/../Support/FastCgi.php";

final class FpmTest extends TestCase
{
    public function testRequestShutdown(): void
    {
        if (!shell_exec('command -v php-fpm')) {
            self::markTestSkipped('php-fpm is not installed');
        }
        $this->startPool();
        $start = microtime(true);
        $this->request('slow');
        $elapsed = microtime(true) - $start;
        self::assertLessThan(1, $elapsed);
        $this->finished('slow');
        $slow = microtime(true) - $start;
        self::assertGreaterThanOrEqual(3, $slow);
        self::assertSame(['slow'], $this->events());

        touch("$this->dir/offline");
        $offline = microtime(true);
        $this->request('offline');
        $this->finished('offline');
        $state = json_decode((string)file_get_contents($this->dir . '/duckpanel/' . hash('sha256', 'test') . '.json'), true);
        self::assertIsArray($state);
        self::assertIsArray($state['batches']);
        $batch = $state['batches'][0];
        self::assertIsArray($batch);
        self::assertSame(1, $batch['attempts']);
        $due = $batch['due'];
        self::assertTrue(is_float($due) || is_int($due));
        self::assertGreaterThanOrEqual($offline + 0.8, $due);
        unlink("$this->dir/offline");
        $this->until(fn () => microtime(true) > $due);
        $retry = microtime(true);
        $this->request('retry');
        $this->finished('retry');
        self::assertSame(['offline'], array_column($this->decode(2)['events'], 'event'));
        self::assertSame($this->body(2), $this->body(3));
        self::assertNotEmpty($this->decode(2)['batch_id']);
        self::assertSame($this->decode(2)['batch_id'], $this->decode(3)['batch_id']);
        self::assertSame(['slow', 'offline'], $this->events());

        $parallel = microtime(true);
        $first = $this->begin('first');
        $second = $this->begin('second');
        self::assertNotSame($first->response(), $second->response());
        $this->finished('first');
        $this->finished('second');
        self::assertEqualsCanonicalizing(['slow', 'offline', 'first', 'second'], $this->events());
        printf("\nFpmTest response %.3fs, slow %.3fs, retry after %.3fs, parallel %.3fs\n", $elapsed, $slow, $retry - $offline, microtime(true) - $parallel);
    }

    private string $dir;
    /** @var list<resource> */
    private array $processes = [];
    private string $workers = '';

    private function startPool(): void
    {
        $dir = $this->dir = sys_get_temp_dir() . '/dp-' . bin2hex(random_bytes(6));
        mkdir($dir, 0700);
        copy(__DIR__ . '/../Support/request.php', "$dir/index.php");
        file_put_contents("$dir/autoload", dirname(__DIR__, 2) . '/vendor/autoload.php');
        file_put_contents("$dir/fpm.conf", <<<CONF
        [global]
        error_log = $dir/error.log
        [test]
        listen = $dir/socket
        pm = static
        pm.max_children = 2
        env[TMPDIR] = $dir
        CONF);
        $this->launch([PHP_BINARY, __DIR__ . '/../Support/mock.php']);
        $master = $this->launch(['php-fpm', '-F', '-n', '-y', "$dir/fpm.conf"]);
        $this->until(fn () => is_file("$dir/endpoint") && file_exists("$dir/socket"));
        $this->until(function () use ($master) {
            $this->workers = trim((string)shell_exec("pgrep -P $master"));
            return substr_count($this->workers, "\n") === 1;
        });
    }

    /** @param non-empty-list<string> $command */
    private function launch(array $command): int
    {
        $process = proc_open($command, [], $pipes, $this->dir, ['TMPDIR' => $this->dir] + getenv());
        self::assertIsResource($process);
        $this->processes[] = $process;
        return proc_get_status($process)['pid'];
    }

    protected function tearDown(): void
    {
        if (!isset($this->dir)) {
            return;
        }
        try {
            foreach (array_reverse($this->processes) as $process) {
                proc_terminate($process);
                $deadline = microtime(true) + 5;
                while (proc_get_status($process)['running']) {
                    if (microtime(true) > $deadline) {
                        proc_terminate($process, 9);
                        break;
                    }
                    usleep(10000);
                }
                proc_close($process);
            }
            foreach (explode("\n", $this->workers) as $pid) {
                if ($pid !== '') {
                    $this->until(fn () => !shell_exec('ps -p ' . (int)$pid . ' -o pid='));
                }
            }
        } finally {
            foreach ([$this->dir . '/duckpanel', $this->dir] as $dir) {
                foreach (glob("$dir/*") ?: [] as $path) {
                    unlink($path);
                }
                if (is_dir($dir)) {
                    rmdir($dir);
                }
            }
        }
    }

    private function until(Closure $ready): void
    {
        $limit = microtime(true) + 6;
        while (!$ready()) {
            if (microtime(true) > $limit) {
                self::fail('FPM timeout ' . @file_get_contents($this->dir . '/error.log'));
            }
            usleep(10000);
        }
    }

    private function begin(string $event): FastCgi
    {
        return new FastCgi($this->dir, $event);
    }

    private function request(string $event): void
    {
        self::assertNotEmpty($this->begin($event)->response());
    }

    private function finished(string $event): void
    {
        $this->until(fn () => is_file("$this->dir/done-$event"));
    }

    private function body(int $index): string
    {
        $body = file_get_contents("$this->dir/body-$index");
        self::assertIsString($body);
        return $body;
    }

    /** @return array{batch_id:string,events:list<array{event:string}>} */
    private function decode(int $index): array
    {
        $body = $this->body($index);
        if (str_starts_with($body, "\x1f\x8b")) {
            $body = gzdecode($body);
            self::assertIsString($body);
        }
        /** @var array{batch_id:string,events:list<array{event:string}>} $batch */
        $batch = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        return $batch;
    }

    /** @return list<string> */
    private function events(): array
    {
        $events = [];
        $count = count(glob("$this->dir/body-*") ?: []);
        for ($i = 1; $i <= $count; $i++) {
            if (!is_file("$this->dir/failed-$i")) {
                array_push($events, ...array_column($this->decode($i)['events'], 'event'));
            }
        }
        self::assertSame([], glob("$this->dir/duckpanel/*.json"));
        return $events;
    }
}

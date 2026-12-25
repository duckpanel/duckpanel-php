<?php

declare(strict_types=1);

use Duckpanel\{Events, Batch, Lifetime, ErrorLimiter};
use PHPUnit\Framework\TestCase;

final class NestedThrow
{
    public int $throwLine;
    public int $callLine;

    public function load(): void
    {
        $this->callLine = __LINE__ + 1;
        $this->fail();
    }

    private function fail(): void
    {
        $this->throwLine = __LINE__ + 1;
        throw new Exception();
    }
}

final class WireTest extends TestCase
{
    /** @var list<string> */
    private array $warnings = [];

    private function warn(string $message): void
    {
        $this->warnings[] = $message;
    }

    public function testTrackRefusesReservedNames(): void
    {
        $events = new Events([], 0, $this->warn(...));
        foreach (['$error', '$timing', '$app_start', '$screen_load', '$web_vitals', '$hang', '$frame_stats', '$network_stats', '$group_set'] as $name) {
            $this->warnings = [];
            self::assertNull($events->track('u', $name, 1), $name);
            self::assertSame(['duckpanel: invalid event or properties'], $this->warnings, $name);
        }
    }

    public function testNumericGroupType(): void
    {
        $events = new Events([], 0, $this->warn(...));
        $event = $events->track('u', 'a', 1, options: ['groups' => ['0' => 'a']]);
        self::assertStringContainsString('"$groups":{"0":"a"}', Batch::json($event));
        self::assertSame([], $this->warnings);
    }

    public function testGroup(): void
    {
        $sent = [];
        $client = new Duckpanel\ServerClient(bin2hex(random_bytes(16)), [
            'logger' => $this->warn(...), 'release' => 'v1', 'default_props' => ['default' => true],
            'transport' => function (string $body) use (&$sent): int {
                $sent[] = str_starts_with($body, "\x1f\x8b") ? gzdecode($body) : $body;
                return 200;
            },
        ]);
        $client->group('u', 'org', 'a');
        $client->group('u', 'org', 'a', []);
        $context = $client->context('ctx', ['request' => 1]);
        $context->group('org', 'a', ['paid' => true], ['groups' => ['org' => 'a']]);
        $context->group('org', 'a', ['paid' => false], ['distinct_id' => 'override']);
        self::assertSame([], $this->warnings);
        foreach ([[null, 'org', 'a'], ['', 'org', 'a'], [1, 'org', 'a'], ['u', 'Org', 'a'],
            ['u', 'org', null], ['u', 'org', ''], ['u', 'org', 1], ['u', 'org', "\xff"],
            ['u', 'org', str_repeat('x', 256)], ['u', 'org', 'a', false], ['u', 'org', 'a', ['x' => INF]]] as $args) {
            $this->warnings = [];
            $client->group(...($args + [3 => ['paid' => true]]));
            self::assertCount(1, $this->warnings);
        }
        $client->shutdown();
        self::assertCount(1, $sent);
        /** @var array{events:list<array{distinct_id:string,event:string,props:array<string,mixed>}>} $body */
        $body = json_decode((string)$sent[0], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['ctx', 'override'], array_column($body['events'], 'distinct_id'));
        $event = $body['events'][0];
        self::assertSame('$group_set', $event['event']);
        $props = $event['props'];
        self::assertArrayNotHasKey('$groups', $props);
        self::assertSame('org', $props['$group_type']);
        self::assertSame('a', $props['$group_id']);
        self::assertSame(['paid' => true], $props['$set']);
        self::assertSame(1, $props['request']);
        self::assertTrue($props['default']);
        self::assertSame('v1', $props['$release']);
    }

    public function testPerCallGroups(): void
    {
        $events = new Events([], 0, $this->warn(...));
        $groups = ['company' => 'acme', str_repeat('_', 40) => str_repeat('😀', 255), 'a' => '0', 'b' => 'x', 7 => 'y'];
        $event = $events->track('u', 'a', 1, ['$groups' => ['fake' => 'id']], ['groups' => $groups]);
        self::assertNotNull($event);
        self::assertEquals((object)$groups, ((object)$event['props'])->{'$groups'} ?? null);
        self::assertSame(['duckpanel: reserved property dropped'], $this->warnings);
        $this->warnings = [];
        foreach ([[], ['groups' => []]] as $options) {
            $event = $events->track('u', 'b', 1, options: $options);
            self::assertNotNull($event);
            self::assertArrayNotHasKey('$groups', (array)$event['props']);
        }
        self::assertSame([], $this->warnings);
    }

    public function testInvalidGroups(): void
    {
        $events = new Events([], 0, $this->warn(...));
        foreach ([null, 'x', ['Company' => 'x'], ['' => 'x'], ["a\n" => 'x'], [str_repeat('a', 41) => 'x'],
            ['a' => ''], ['a' => 1], ['a' => "\xff"], ['a' => str_repeat('😀', 256)],
            array_fill_keys(range('a', 'f'), 'x'), ['ok' => 'x', 'bad' => null]] as $groups) {
            $this->warnings = [];
            $event = $events->track('u', 'a', 1, options: ['groups' => $groups]);
            self::assertNotNull($event);
            self::assertArrayNotHasKey('$groups', (array)$event['props']);
            self::assertSame(['duckpanel: invalid groups'], $this->warnings);
        }
    }

    public function testReservedProperties(): void
    {
        $keys = ['$session_start', '$groups', '$referrer_host', '$utm_source', '$utm_medium', '$utm_campaign', '$utm_term', '$utm_content'];
        $props = array_fill_keys($keys, 'ignored') + ['keep' => 1];
        foreach (['caller', 'context', 'defaults'] as $source) {
            $this->warnings = [];
            $events = new Events(['default_props' => $source === 'defaults' ? $props : []], 0, $this->warn(...));
            $event = $events->track('id', 'a', 1, $source === 'caller' ? $props : [], context: $source === 'context' ? $props : []);
            self::assertNotNull($event);
            $sent = (array)$event['props'];
            self::assertSame(1, $sent['keep']);
            foreach ($keys as $key) {
                self::assertArrayNotHasKey($key, $sent, $source);
            }
            self::assertSame(['duckpanel: reserved property dropped'], $this->warnings, $source);
        }
    }

    public function testReservedErrorContext(): void
    {
        $events = new Events([], 0, $this->warn(...));
        $event = $events->capture(new Exception(), 1, 'id', context: ['$groups' => null, 'keep' => 1]);
        self::assertNotNull($event);
        $props = (array)$event['props'];
        self::assertSame(1, $props['keep']);
        self::assertArrayNotHasKey('$groups', $props);
        self::assertSame(['duckpanel: reserved property dropped'], $this->warnings);
    }

    public function testScreenNameDroppedSilently(): void
    {
        $events = new Events([], 0, $this->warn(...));
        $event = $events->track('id', 'a', 1, ['$screen_name' => 'home']);
        self::assertNotNull($event);
        self::assertArrayNotHasKey('$screen_name', (array)$event['props']);
        self::assertSame([], $this->warnings);
    }

    public function testReleaseOnEvents(): void
    {
        $events = new Events([
            'release' => 'r1',
            'environment' => 'staging',
            'update_id' => 'u1',
            'default_props' => ['$release' => 'default'],
        ], 0, $this->warn(...));
        $timing = $events->timing('id', 'load', 1, 10, []);
        foreach (['track' => $events->track('id', 'a', 1), 'timing' => $timing] as $kind => $event) {
            self::assertNotNull($event);
            $props = (array)$event['props'];
            self::assertSame('r1', $props['$release'], $kind . ' should use the release option over default_props');
            self::assertSame('staging', $props['$environment']);
            self::assertSame('u1', $props['$update_id']);
        }
        $event = $events->track('id', 'b', 1, ['$release' => 'caller']);
        self::assertNotNull($event);
        self::assertSame('caller', ((array)$event['props'])['$release']);
    }

    public function testBeforeSendCanRemoveReleaseFromErrors(): void
    {
        $events = new Events([
            'release' => 'r1',
            'update_id' => 'u1',
            'before_send' => static function (array $props): array {
                self::assertSame('r1', $props['$release']);
                unset($props['$release']);
                return $props;
            },
        ], 0, $this->warn(...));
        $event = $events->capture(new Exception(), 0, 'id');
        self::assertNotNull($event);
        $props = (array)$event['props'];
        self::assertArrayNotHasKey('$release', $props);
        self::assertSame('u1', $props['$update_id']);
    }

    public function testReleaseInProduction(): void
    {
        $events = new Events(['environment' => 'production', 'release' => '', 'update_id' => 42], 0, $this->warn(...));
        $event = $events->track('id', 'a', 1);
        self::assertNotNull($event);
        foreach (['$environment', '$release', '$update_id'] as $key) {
            self::assertArrayNotHasKey($key, (array)$event['props']);
        }
    }

    public function testWire(): void
    {
        $events = new Events(['default_props' => ['$platform' => 'bad', 'a' => 1]], 0, $this->warn(...));
        foreach ([['', []], ['$error', []], [str_repeat('é', 256), []], ['x', [INF]], ['x', [[[[[0]]]]]], ['x', [str_repeat('é', 4096)]], ['x', range(1, 252)]] as [$name, $props]) {
            self::assertNull($events->track('id', $name, 1, $props));
        }
        self::assertCount(7, $this->warnings);
        $event = $events->track('id', str_repeat('é', 255), 1, ['b' => 3, 'c' => [[[0]]], 'd' => str_repeat('é', 4095), '$os' => 'bad', '$browser' => 'bad'], [], ['a' => 2, 'b' => 2]);
        self::assertNotNull($event);
        self::assertSame(['$platform' => 'server', 'a' => 2, '$runtime' => 'php', '$runtime_version' => PHP_VERSION, 'b' => 3, 'c' => [[[0]]], 'd' => str_repeat('é', 4095)], (array)$event['props']);
        $batch = new Batch();
        $batch->drop(3);
        $batch->drop(2);
        $body = $batch->build([$event]);
        self::assertStringContainsString('"dropped":5', $body);
        self::assertMatchesRegularExpression('/"batch_id":"[a-f0-9-]{36}"/', $body);
        self::assertStringNotContainsString('dropped', $batch->build([$event]));
    }

    public function testLifetime(): void
    {
        /** @var list<array{time_ms:int,ttl:array<string,int>,days:int}> $cases */
        $cases = json_decode((string)file_get_contents(getenv('DUCKPANEL_CONTRACT') . '/fixtures/ttl-cases.json'), true, flags: JSON_THROW_ON_ERROR);
        foreach ($cases as $case) {
            self::assertSame($case['days'], Lifetime::days($case['ttl'], $case['time_ms']));
        }
        $events = new Events(['ttl' => ['months' => 1]], 0, $this->warn(...));
        self::assertSame(28, $events->track('id', '$set', 1771113600000, [], ['ttl' => ['days' => 1]])['ttl_days'] ?? null);
        self::assertSame(1, $events->track('id', 'x', 0, [], ['ttl' => ['days' => 1]])['ttl_days'] ?? null);
        foreach ([null, [], ['days' => NAN], ['weeks' => -1], ['months' => 120], ['days' => 1.5], ['year' => 1]] as $ttl) {
            self::assertSame(31, $events->track('id', 'x', 0, [], ['ttl' => $ttl])['ttl_days'] ?? null);
        }
        self::assertSame(array_fill(0, 7, 'duckpanel: ttl must be { months, weeks, days } in whole numbers, adding up to 1 to 3650 days; ignored'), $this->warnings);
    }

    public function testNestedFrames(): void
    {
        $nested = new NestedThrow();
        try {
            $line = __LINE__ + 1;
            $nested->load();
            self::fail();
        } catch (Exception $error) {
            $frames = $this->frames($error);
            self::assertSame(['NestedThrow->fail', 'NestedThrow->load', __CLASS__ . '->' . __FUNCTION__], array_column(array_slice($frames, 0, 3), 'function'));
            self::assertSame([$nested->throwLine, $nested->callLine, $line], array_column(array_slice($frames, 0, 3), 'line'));
            $last = array_key_last($frames);
            self::assertNotNull($last);
            self::assertSame('', $frames[$last]['function']);
            self::assertSame([], array_column($frames, 'column'));
        }
    }

    public function testInternalFrame(): void
    {
        try {
            array_map(static fn (int $i) => throw new Exception(), [1]);
        } catch (Exception $error) {
            $frames = $this->frames($error);
            self::assertSame('array_map', $frames[1]['function']);
            self::assertArrayNotHasKey('line', $frames[1]);
        }
    }

    /** @return list<array<string,mixed>> */
    private function frames(Exception $error): array
    {
        $events = new Events([], 0, $this->warn(...));
        $event = $events->capture($error, 0, 'id');
        self::assertNotNull($event);
        /** @var list<array<string,mixed>> $frames */
        $frames = ((array)$event['props'])['$frames'];
        return $frames;
    }

    public function testMechanism(): void
    {
        $seen = null;
        $events = new Events(['before_send' => static function (array $props) use (&$seen): array {
            $seen = $props['$mechanism'] ?? null;
            unset($props['$mechanism']);
            return $props;
        }], 0, $this->warn(...));
        $event = $events->capture(new Exception(), 0, 'id');
        self::assertNotNull($event);
        self::assertSame('exception', $seen);
        self::assertSame('exception', ((array)$event['props'])['$mechanism']);
    }

    public function testReport(): void
    {
        $calls = 0;
        $events = new Events(['default_props' => array_fill(0, 9, str_repeat('x', 8000)), 'before_send' => static function (array $props) use (&$calls): ?array {
            return ++$calls <= 5 ? null : $props;
        }], 0, $this->warn(...));
        $error = new Exception(str_repeat('€', 3000));
        for ($i = 0; $i < 5; $i++) {
            self::assertNull($events->capture($error, 0, 'id'));
        }
        $event = $events->capture($error, 0, 'id', ['context' => ['data' => str_repeat('€', 30000)]]);
        self::assertNotNull($event);
        $props = (array)$event['props'];
        self::assertLessThanOrEqual(65536, strlen(Batch::json($props)));
        self::assertSame([], $props['$trail']);
        self::assertSame('production', $props['$environment']);
        self::assertSame(str_repeat('€', 2730), $props['$error_message']);
        self::assertArrayNotHasKey(0, $props);
    }

    public function testLimiter(): void
    {
        $limit = new ErrorLimiter();
        for ($i = 0; $i < 1000; $i++) {
            self::assertSame(0, $limit->allow((string)$i, 0));
        }
        for ($i = 1; $i < 5; $i++) {
            self::assertSame(0, $limit->allow('0', $i));
        }
        self::assertNull($limit->allow('0', 59999));
        self::assertSame(0, $limit->allow('new', 59999));
        self::assertSame(1000, $limit->size());
        self::assertSame(1, $limit->allow('0', 60000));
        self::assertNull($limit->allow('0', 60000));
    }

    public function testCaptureIdentity(): void
    {
        $events = new Events([], 0, $this->warn(...));
        $error = new Exception('failure');
        self::assertSame('$server', $events->capture($error, 0)['distinct_id'] ?? null);
        self::assertSame('$server', $events->capture($error, 0, null)['distinct_id'] ?? null);
        self::assertSame('id', $events->capture($error, 0, 'id')['distinct_id'] ?? null);
        self::assertSame([], $this->warnings);
        self::assertNull($events->capture($error, 0, ''));
        self::assertNull($events->capture($error, 0, 42));
        self::assertSame(array_fill(0, 2, 'duckpanel: invalid distinct_id'), $this->warnings);
    }

    public function testReportPropertyLimit(): void
    {
        $events = new Events(['default_props' => range(1, 250)], 0, $this->warn(...));
        $event = $events->capture(new Exception('failure'), 0, 'id', ['context' => ['code' => 7]]);
        self::assertNotNull($event);
        $props = (array)$event['props'];
        self::assertLessThanOrEqual(255, count($props));
        self::assertIsObject($props['$context']);
        self::assertSame(['code' => 7], (array)$props['$context']);
    }

    public function testEditedReports(): void
    {
        $events = new Events([
            'default_props' => ['secret' => true],
            'ttl' => ['days' => 3],
            'release' => '1',
            'before_send' => static function (array $props): array {
                unset($props['secret']);
                $props['$error_message'] = 'edited';
                $props['$frames'] = array_fill(0, 101, ['file' => 'code', 'in_app' => true]);
                $props['$frames'][0]['file'] = str_repeat('€', 400);
                return $props;
            },
        ], 0, $this->warn(...));
        for ($i = 0; $i < 5; $i++) {
            $event = $events->capture(new Exception((string)$i), 0, 'id');
            self::assertNotNull($event);
            self::assertSame(3, $event['ttl_days']);
            $props = (array)$event['props'];
            self::assertArrayNotHasKey('secret', $props);
            self::assertSame('1', $props['$release']);
            self::assertSame('edited', $props['$error_message']);
            self::assertIsArray($props['$frames']);
            self::assertCount(100, $props['$frames']);
            self::assertIsArray($props['$frames'][0]);
            self::assertSame(str_repeat('€', 341), $props['$frames'][0]['file']);
        }
        self::assertNull($events->capture(new Exception('six'), 0, 'id'));
        $event = $events->capture(new Exception('seven'), 60000, 'id');
        self::assertNotNull($event);
        self::assertSame(1, ((array)$event['props'])['$repeats']);
    }

    public function testClosedWindowsBeforeEviction(): void
    {
        $limit = new ErrorLimiter();
        for ($i = 0; $i < 1000; $i++) {
            $limit->allow((string)$i, 0);
        }
        $limit->allow('0', 1);
        self::assertSame(0, $limit->allow('new', 60000));
        self::assertSame(2, $limit->size());
    }

    public function testInvalidIdsAndBatchBounds(): void
    {
        $events = new Events([], 0, $this->warn(...));
        foreach (['', null, 1] as $id) {
            self::assertNull($events->track($id, 'event', 0));
        }
        $event = $events->track('id', 'event', 0, ['ttl_days' => 9]);
        self::assertNotNull($event);
        self::assertArrayNotHasKey('ttl_days', (array)$event['props']);
        self::assertArrayNotHasKey('ttl_days', $event);
        $batch = new Batch();
        self::assertNotEmpty($batch->build(array_fill(0, 500, $event)));
        $this->expectException(InvalidArgumentException::class);
        $batch->build(array_fill(0, 501, $event));
    }
}

<?php

declare(strict_types=1);

use Duckpanel\Batch;
use PHPUnit\Framework\TestCase;

final class PackageTest extends TestCase
{
    public function testPackageMetadata(): void
    {
        $json = file_get_contents(__DIR__ . '/../composer.json');
        self::assertIsString($json);
        $package = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($package);
        self::assertSame('duckpanel/duckpanel', $package['name']);
        self::assertArrayNotHasKey('version', $package);
    }

    public function testSdkVersionsMatchFirstChangelogVersion(): void
    {
        $log = file_get_contents(__DIR__ . '/../CHANGELOG.md');
        self::assertIsString($log);
        if (preg_match('/^## (\d+\.\d+\.\d+)\b/m', $log, $match) !== 1) {
            self::fail('Missing changelog version');
        }
        self::assertStringContainsString("Version $match[1] ", (string) file_get_contents(__DIR__ . '/../README.md'));
        $output = shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/../conformance/adapter.php') . ' < /dev/null');
        self::assertIsString($output);
        $reply = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($reply);
        self::assertIsArray($reply['hello']);
        self::assertSame($match[1], $reply['hello']['version']);
        $body = json_decode((new Batch())->build([[]]), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        self::assertIsArray($body['sdk']);
        self::assertSame($match[1], $body['sdk']['version']);
    }
}

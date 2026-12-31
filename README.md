# Duckpanel PHP SDK

The official PHP SDK for [duckpanel](https://duckpanel.io), simple and affordable product analytics.

Version 0.2.0 is a server-only SDK for PHP 8.2 and later.

## Quick start

```sh
composer require duckpanel/duckpanel
```

Set `DUCKPANEL_PROJECT_KEY` in your application environment. For hosted
Duckpanel, pass only the project key.

```php
<?php
use Duckpanel\ServerClient;

require __DIR__ . '/vendor/autoload.php';

$projectKey = (string) getenv('DUCKPANEL_PROJECT_KEY');
$client = new ServerClient($projectKey);
$client->track('user-1', 'Checkout opened');
```

Omitting `endpoint` or passing null, an empty string or whitespace uses
`ServerClient::DEFAULT_ENDPOINT` (`https://ingest.duckpanel.io`).

## Self-hosting

Set `DUCKPANEL_ENDPOINT` to an HTTP or HTTPS base URL without a query or
fragment and pass it explicitly when creating the client.

```php
$client = new ServerClient($projectKey, [
    'endpoint' => getenv('DUCKPANEL_ENDPOINT'),
]);
```

The SDK keeps path
prefixes, removes trailing slashes and appends `/v1/batch?key=…`. An invalid
endpoint warns and leaves the client uninitialised. The client sends
nothing and never falls back to hosted ingest.

## Configuration

The `Duckpanel` namespace requires ext-json and has no runtime Composer
dependencies. Install ext-zlib for gzip and ext-curl for nonblocking CLI
delivery. Without them the SDK sends plain JSON and uses synchronous PHP
streams, respectively.

## Init and plain PHP example

Set the project key in the application environment. Under FPM,
leave delivery to the automatic shutdown function.

```php
<?php
use Duckpanel\ServerClient;

require __DIR__ . '/vendor/autoload.php';

$projectKey = (string) getenv('DUCKPANEL_PROJECT_KEY');
$client = new ServerClient($projectKey, [
    'default_props' => ['service' => 'checkout'],
    'ttl' => ['months' => 3],
]);

$client->track('user-1', 'Checkout opened');
$request = $client->context('user-1', ['plan' => 'pro']);
try {
    $order = json_decode(file_get_contents('php://input'), true, 512, JSON_THROW_ON_ERROR);
    $request->track('Order parsed');
} catch (JsonException $e) {
    $request->captureError($e, ['context' => ['step' => 'parse']]);
    http_response_code(400);
}
```

| Integer option | Default | Range |
| --- | ---: | ---: |
| `flush_at` (events per batch) | 50 | 1–500 |
| `flush_interval_ms` (age of oldest queued event) | 10000 | 1000–600000 |
| `max_queued_events` | 10000 | 100–100000 |
| `shutdown_timeout_ms` | 5000 | 0–60000 |
| `request_timeout_ms` | 30000 | 1–PHP_INT_MAX |

Out-of-range integers are clamped with a warning. Missing or null options
use defaults. Other non-integer values warn and use defaults.

| Option | Default | Purpose |
| --- | --- | --- |
| `default_props` | `[]` | Properties shared by events |
| `ttl` | unset | Default event lifetime |
| `finish_request` | `true` | Finish the FastCGI response before sending |
| `capture_errors` | `false` | Install automatic error hooks |
| `environment` | `production` | Sent on every event outside production and always on errors |
| `release`, `debug_id`, `update_id` | unset | `release` and `update_id` go on every event; `debug_id` only on errors |
| `before_send` | unset | Edit or discard an error report |
| `logger` | unset | Callable accepting a warning string |

## Track

Call `track(string $distinctId, string $event, array $props = [], array $options = [])`.
The SDK uses the server clock unless you supply an integer Unix timestamp
in milliseconds for an import.

```php
<?php
$client->track('user-1', 'Order paid', ['total' => 42], [
    'time' => 1767225600000,
    'ttl' => ['weeks' => 2, 'days' => 1],
]);

$client->setUserProperties('user-1', ['plan' => 'pro']);
$client->setOnce('user-1', ['source' => 'referral']);
$client->increment('user-1', 'orders');
$client->increment('user-1', 'credits', 5);
```

The helpers nest the property map under `$set`, `$set_once` or `$add` in
the corresponding event. The increment defaults to 1.

Use 1–255 Unicode characters for event names. Only the SDK can create
`$error`, `$timing`, `$app_start`, `$screen_load`, `$web_vitals`, `$hang`,
`$frame_stats`, `$network_stats` and `$group_set`. `track()` rejects these names.
Allow at most 255 merged properties, 8192 JSON bytes
per value and three levels of nesting.

Properties merge in order from `default_props` through automatic properties,
context and call properties. Later values win. Automatic values are
`$platform = server`, `$runtime = php` and `$runtime_version = PHP_VERSION`.
The SDK sends no device metadata or `$app_version`.
The SDK silently drops `$screen_name` and warns when dropping any of these
reserved properties from defaults, context or call properties:
`$session_start`, `$groups`, `$referrer_host`, `$utm_source`, `$utm_medium`,
`$utm_campaign`, `$utm_term` or `$utm_content`.

## Groups

Use `group()` to update account properties for a distinct ID. A request
context supplies its own ID unless you pass `distinct_id` in the options.

```php
$client->group('user-1', 'company', 'acme', ['plan' => 'pro']);
$context->group('company', 'acme', ['seats' => 10]);
```

Each update queues a `$group_set` event without `$groups`. The SDK remembers
no account between calls. Omitted, null or empty properties send nothing.
Invalid IDs, types or properties trigger a warning and skip the update.

Pass `groups` in the options to set `$groups` for one event.

```php
$client->track('user-1', 'Order paid', [], ['groups' => ['company' => 'acme']]);
```

Use an associative array of up to five types mapped to IDs. Types contain
1–40 lowercase ASCII letters, digits or underscores. IDs are nonempty UTF-8
strings of up to 255 characters. An empty array silently omits `$groups`.
Invalid input triggers a warning and the SDK sends the event without groups.

The same option works with `setUserProperties()`, `setOnce()` and `increment()`.
It has no effect on `captureError()`.

## Timings

```php
$timer = $client->time('user-1', 'import');
$n = importRows();
$timer->end(['rows' => $n]);
```

`$context->time('import')` uses the bound ID. Pass `['distinct_id' => 'user-2']`
as the second argument to override it. An invalid ID or name triggers a
warning and returns a timer that sends nothing.

The SDK measures elapsed time with PHP's monotonic clock (`hrtime`) and
rounds to whole milliseconds, with halves rounded up. It warns and drops
timings over 24 hours. A second `end()` warns and sends nothing.

A `$timing` event includes only automatic properties, properties passed to
`end()`, `$name` and `$duration_ms`. The SDK excludes `default_props` and
context properties and rejects caller keys starting with `$`.

## Identity and context

Pass a nonempty UTF-8 string ID on each event or user update. Missing,
empty or non-string IDs cause a warning and the SDK drops the call.
The client never generates or remembers a current user. There are no
identify, reset, register, opt-in or opt-out methods. Apply consent rules
in the application before tracking.

Create a handle for each request or job. Concurrent handles keep their IDs
and properties separate. An explicit `distinct_id` overrides the handle
for that tracking call only.

```php
<?php
$request = $client->context('user-1', ['plan' => 'pro']);
$request->track('Invite sent');
$request->track('Invite received', [], ['distinct_id' => 'user-2']);
```

## Errors

Call `captureError(\Throwable $e, array $options = [])` with optional
`distinct_id` and a `context` map for `$context`. A valid explicit `distinct_id`
overrides the handle ID. An invalid explicit ID triggers a warning and drops
the report, even with a handle. If omitted, the SDK uses the handle ID or
**`$server`** when there is no handle. Automatic reports use **`$server`**.
The SDK never generates or stores this as a user identity.

Set `capture_errors` to `true` to capture uncaught exceptions and fatal
errors. The SDK chains the previous `set_exception_handler` handler,
checks `error_get_last()` at shutdown and preserves PHP's crash behavior.
Requested exits (`exit()` or `die()`) and signals keep PHP's behavior.
`capture_errors` sends no report for them.

Every report sets `$mechanism` to `exception`. Frames include `function`,
`file`, `in_app` and a 1-based `line` when PHP provides one. PHP traces
have no column. A fatal error found at shutdown has one frame.

Each `$error` includes automatic properties, `$error_type`, `$error_message`,
`$handled`, `$fatal`, `$frames`, `$environment` and an always-empty `$trail`
array. Configured identifiers appear as `$release`, `$debug_id` and
`$update_id`. `$release` and `$update_id` also go on every other event.
Serialized properties including shared properties fit within
64 KiB. The SDK can omit shared properties to fit. Messages have an 8 KiB
limit and reports allow 100 frames with 1 KiB text fields. Truncation
preserves valid UTF-8.

The `before_send` callable receives report properties before rate limiting.
Return an edited array to send or null to discard. The SDK sends the
error message exactly as PHP gives it, so to scrub it, edit
`$props['$error_message']` in `before_send` before returning the array.
Each client allows five reports per sliding 60 seconds for each combination
of type, message and top in-app frame. It tracks up to 1,000 keys and
includes suppressed repeats in `$repeats` on the next report for that key.

## Lifetime

Set `ttl` at init or in the fourth argument to `track()`, as shown above.
Combine one or more of `months`, `weeks` and `days` as nonnegative integers
totaling 1–3650 days. Validation uses today's UTC date. For each event,
the SDK adds calendar months to its UTC date, clamps to the target month's
last day if needed, then adds weeks and days.

The shorter lifetime wins. Events beginning with `$` use only the init
lifetime. The SDK omits `ttl_days` without a valid lifetime. Otherwise it
sends this field alongside the event, outside `props`. Expiry runs from
event time and can only shorten project retention. Invalid lifetimes leave
the event intact and produce this warning once per invalid setting.

```text
duckpanel: ttl must be { months, weeks, days } in whole numbers, adding up to 1 to 3650 days; ignored
```

## Request-end delivery

Web requests queue events in memory. Neither batch thresholds nor
`flush()` send during the request. At shutdown the SDK calls
`fastcgi_finish_request()` when available unless `finish_request` is false.
This sends the FPM response first. On shared hosting without that function
(such as mod_php or CGI), delivery runs at script end and the response
can wait up to `shutdown_timeout_ms`.

The SDK merges queued work under the spool lock. A second, nonblocking
lock (`LOCK_NB`) lets one sender deliver due batches one at a time within
the shutdown budget. Later requests pick up unsent batches at request end
once their retry times arrive.

A 2xx response completes a batch. The SDK retries 429, 5xx, timeouts and
network failures indefinitely while queued. The delay starts at one second
and doubles with each retry up to 300 seconds before ±20% jitter. Other
statuses drop the batch. Each retry reuses the frozen body byte for byte
and the same `batch_id`. Requests use gzip when available.

Explicit `shutdown()` closes the client, waits up to the shutdown budget,
returns `['undelivered' => n]` and warns if any events remain. Subsequent
tracking calls warn and are ignored. SDK failures never throw into the
application or print directly. Warnings go to `logger` or PHP's
`E_USER_WARNING` mechanism.

### Web spool

Web SAPIs use `sys_get_temp_dir()/duckpanel/<sha256(project key)>.json`,
with the hexadecimal SHA-256 digest of the project key as the filename
stem. The file has mode 0600 and uses `flock`. It holds only unsent batches
(including attempts and due times), queued events and the drop count.
The SDK deletes the file when empty and discards a corrupt or unreadable
spool with one warning without breaking the request.

At the `max_queued_events` cap, the SDK evicts the oldest built batches
first, then the oldest queued events. It includes the drop count in the
next batch it builds.

## CLI workers and queue consumers

CLI and phpdbg keep pending events in memory and never write a spool file. Call `$client->poll()` regularly
in your worker loop, including idle periods, to advance transfers, interval
flushes and retries. With ext-curl and `curl_multi`, `flush()` starts delivery and returns.
Without ext-curl the streams fallback sends synchronously and may block.

Call `$client->shutdown()` before exiting or rely on automatic shutdown at
normal script exit. Delivery waits up to `shutdown_timeout_ms` (default 5000)
and warns with the number of undelivered events. Pending events are lost
when the process exits.

## Laravel example

Bind the client in a service provider and inject it into a controller.
Define the project key and optional endpoint under `services.duckpanel` in your
application configuration. The SDK adds no Laravel dependency.

```php
<?php
namespace App\Providers;

use Duckpanel\ServerClient;
use Illuminate\Support\ServiceProvider;

final class DuckpanelServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(ServerClient::class, static fn () => new ServerClient(
            config('services.duckpanel.project_key'),
            ['endpoint' => config('services.duckpanel.endpoint')]
        ));
    }
}
```

```php
<?php
namespace App\Http\Controllers;

use Duckpanel\ServerClient;
use Illuminate\Http\Request;

final class CheckoutController
{
    public function __invoke(Request $request, ServerClient $client)
    {
        $user = $request->user();
        if ($user !== null) {
            $client->track((string) $user->getAuthIdentifier(), 'Checkout opened');
        }
        return view('checkout');
    }
}
```

## Conformance

Contract 1.3, server profile —
[50 PASS / 0 FAIL / 0 SKIP](docs/conformance/contract-1.3-server.txt).
Capabilities are `server`, `context`, `per_request`, `instances`, `exceptions`, `release_on_events`, `groups`
and `gzip` with ext-zlib. The suite automatically excludes the C-SRV-7
termination scenario because the adapter does not declare `signals`.

The local FPM test checks that the response arrives in under one second
while delivery proceeds, events arrive exactly once in the test and
retries preserve the batch ID.

## Development

With a checkout at `../duckpanel`, add this repository to your application's
`composer.json` and run `composer require duckpanel/duckpanel`.

```json
{
  "repositories": [{"type": "path", "url": "../duckpanel"}]
}
```

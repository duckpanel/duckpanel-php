# Changelog

## 0.2.0 (2026-12-31)

This release moves the server client to contract 1.3. You can time operations, attach accounts to events with groups, and have every event carry its release and environment. Reserved property names are now dropped with a warning. The details follow.

- Added `group()` to the server client and request contexts to update account properties.
- Added a per-call `groups` option for tracked events and reserved the `$group_set` event name.
- The SDK now drops reserved event properties with a warning and silently removes `$screen_name`.
- Added `$release`, `$update_id` and non-production `$environment` to tracked events and timings.
- Added `time()` timer handles to the server client and request contexts.
- Added `$mechanism` to every error report.
- Reserved performance event names are now rejected by `track()`.
- Paired frame function names with their own lines and omitted missing lines instead of reporting line 0.
- Updated the server client to contract 1.3.

## 0.1.0 (2026-12-21)

- Added the server-only Duckpanel SDK for PHP 8.2+ with ext-json and no runtime Composer dependencies. ServerClient supports events, user properties, request contexts and event lifetimes (TTL).
- Added manual and automatic error reporting with size caps and rate limiting.
- Added request-end delivery after `fastcgi_finish_request`, a locked 0600 retry spool and optional gzip compression.
- Added memory-only CLI delivery with nonblocking `curl_multi` and `poll()`, plus a synchronous streams fallback.
- Implements contract 1.2 for servers. Omitting the endpoint selects the hosted default. An invalid explicit endpoint triggers a warning and leaves the client uninitialised.

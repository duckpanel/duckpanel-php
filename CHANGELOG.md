# Changelog

## 0.1.0 (2026-12-21)

- Added the server-only Duckpanel SDK for PHP 8.2+ with ext-json and no runtime Composer dependencies. ServerClient supports events, user properties, request contexts and event lifetimes (TTL).
- Added manual and automatic error reporting with size caps and rate limiting.
- Added request-end delivery after `fastcgi_finish_request`, a locked 0600 retry spool and optional gzip compression.
- Added memory-only CLI delivery with nonblocking `curl_multi` and `poll()`, plus a synchronous streams fallback.
- Implements contract 1.2 for servers. Omitting the endpoint selects the hosted default. An invalid explicit endpoint triggers a warning and leaves the client uninitialised.

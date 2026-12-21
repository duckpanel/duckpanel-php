<?php

declare(strict_types=1);

namespace Duckpanel;

final class Transport
{
    private string $url;

    public function __construct(string $endpoint, string $key, private bool $streams = false)
    {
        $this->url = rtrim($endpoint, '/') . '/v1/batch?key=' . rawurlencode($key);
    }

    public static function retry(int $status): bool
    {
        return $status === 0 || $status === 429 || ($status >= 500 && $status < 600);
    }

    public static function encode(string $json): string
    {
        return function_exists('gzencode') ? (gzencode($json) ?: $json) : $json;
    }

    private ?\CurlMultiHandle $multi = null;
    private ?\CurlHandle $pending = null;

    /** @return list<string> */
    private function headers(string $body): array
    {
        $headers = ['Content-Type: application/json'];
        if (str_starts_with($body, "\x1f\x8b")) {
            $headers[] = 'Content-Encoding: gzip';
        }
        return $headers;
    }

    private function request(string $body, int $timeout): \CurlHandle
    {
        $curl = curl_init($this->url);
        if (!$curl || !curl_setopt_array($curl, [
            CURLOPT_HTTPHEADER => $this->headers($body), CURLOPT_POSTFIELDS => $body,
            CURLOPT_TIMEOUT_MS => $timeout, CURLOPT_RETURNTRANSFER => true,
        ])) {
            throw new \RuntimeException();
        }
        return $curl;
    }

    public function cancel(): void
    {
        if ($this->multi && $this->pending) {
            curl_multi_remove_handle($this->multi, $this->pending);
        }
        $this->pending = null;
    }

    // Null means the same request must be advanced on the next poll.
    public function poll(string $body, int $timeout): ?int
    {
        if (!function_exists('curl_multi_init')) {
            return $this($body, $timeout);
        }
        $multi = $this->multi ??= curl_multi_init();
        if (!$this->pending) {
            $this->pending = $this->request($body, $timeout);
            if (curl_multi_add_handle($multi, $this->pending) !== CURLM_OK) {
                $this->cancel();
                return 0;
            }
        }
        if (curl_multi_exec($multi, $running) !== CURLM_OK) {
            $this->cancel();
            return 0;
        }
        if ($running) {
            return null;
        }
        $info = curl_multi_info_read($multi);
        $status = $info && $info['result'] === CURLE_OK ? (int)curl_getinfo($this->pending, CURLINFO_RESPONSE_CODE) : 0;
        $this->cancel();
        return $status;
    }

    public function __invoke(string $body, int $timeout): int
    {
        if (!$this->streams && function_exists('curl_init')) {
            $curl = $this->request($body, $timeout);
            return curl_exec($curl) === false ? 0 : (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        }
        $headers = $this->headers($body);
        $context = stream_context_create(['http' => [
            'method' => 'POST', 'header' => $headers, 'content' => $body,
            'timeout' => $timeout / 1000, 'follow_location' => 0, 'ignore_errors' => true,
        ]]);
        $stream = @fopen($this->url, 'rb', false, $context);
        if (!$stream) {
            return 0;
        }
        $headers = stream_get_meta_data($stream)['wrapper_data'] ?? [];
        fclose($stream);
        $line = is_array($headers) ? ($headers[0] ?? '') : '';
        return is_string($line) && preg_match('/^HTTP\/\S+ (\d+)/', $line, $matches) ? (int)$matches[1] : 0;
    }
}

<?php

declare(strict_types=1);

namespace MedAsset\Tests\Support;

use RuntimeException;

/**
 * Minimal HTTP client for the tests: one cookie jar per client, so each
 * client behaves like a separate browser session. Redirects are not
 * followed, so tests can inspect them.
 */
final class HttpClient
{
    /** @var array<string, string> */
    private array $cookies = [];

    public function __construct(private readonly string $baseUrl)
    {
    }

    public function get(string $path, array $headers = []): HttpResponse
    {
        return $this->request('GET', $path, null, $headers);
    }

    public function post(string $path, array $fields, array $headers = []): HttpResponse
    {
        return $this->request('POST', $path, http_build_query($fields), $headers);
    }

    /** A POST with a raw body and its content type (for example JSON for the API). */
    public function postRaw(string $path, string $body, string $contentType, array $headers = []): HttpResponse
    {
        return $this->request('POST', $path, $body, $headers, $contentType);
    }

    /** A request without a body and with any method (for example DELETE or PUT). */
    public function send(string $method, string $path, array $headers = []): HttpResponse
    {
        return $this->request($method, $path, null, $headers);
    }

    public function cookie(string $name): ?string
    {
        return $this->cookies[$name] ?? null;
    }

    public function setCookie(string $name, string $value): void
    {
        $this->cookies[$name] = $value;
    }

    private function request(string $method, string $path, ?string $body, array $headers, string $contentType = 'application/x-www-form-urlencoded'): HttpResponse
    {
        $headerLines = $headers;
        if ($this->cookies !== []) {
            $pairs = [];
            foreach ($this->cookies as $name => $value) {
                $pairs[] = "{$name}={$value}";
            }
            $headerLines[] = 'Cookie: ' . implode('; ', $pairs);
        }
        if ($body !== null) {
            $headerLines[] = 'Content-Type: ' . $contentType;
        }

        $context = stream_context_create(['http' => [
            'method' => $method,
            'header' => implode("\r\n", $headerLines),
            'content' => $body ?? '',
            'follow_location' => 0,
            'ignore_errors' => true,
            'timeout' => 10,
        ]]);

        // fopen() + stream_get_meta_data() work the same on every PHP 8
        // version (http_get_last_response_headers() needs PHP 8.4, and
        // $http_response_header is deprecated in PHP 8.5).
        $stream = @fopen($this->baseUrl . '/' . ltrim($path, '/'), 'rb', false, $context);
        if ($stream === false) {
            throw new RuntimeException("HTTP request failed: {$method} {$path}");
        }
        $rawHeaders = stream_get_meta_data($stream)['wrapper_data'] ?? null;
        $content = stream_get_contents($stream);
        fclose($stream);
        if ($content === false || !is_array($rawHeaders) || $rawHeaders === []) {
            throw new RuntimeException("HTTP request failed: {$method} {$path}");
        }

        $response = HttpResponse::fromRaw($rawHeaders, $content);
        foreach ($response->headers('set-cookie') as $setCookie) {
            $this->storeCookie($setCookie);
        }

        return $response;
    }

    private function storeCookie(string $setCookie): void
    {
        $parts = explode(';', $setCookie);
        [$name, $value] = array_map('trim', explode('=', array_shift($parts), 2)) + [1 => ''];

        $expired = false;
        foreach ($parts as $attribute) {
            [$key, $attributeValue] = array_map('trim', explode('=', $attribute, 2)) + [1 => ''];
            if (strcasecmp($key, 'expires') === 0 && strtotime($attributeValue) < time()) {
                $expired = true;
            }
            if (strcasecmp($key, 'Max-Age') === 0 && (int) $attributeValue <= 0) {
                $expired = true;
            }
        }

        if ($expired || $value === '' || $value === 'deleted') {
            unset($this->cookies[$name]);
        } else {
            $this->cookies[$name] = $value;
        }
    }
}

/**
 * An HTTP response: status code, headers (lower-case names) and body.
 */
final readonly class HttpResponse
{
    /** @param array<string, list<string>> $headers */
    private function __construct(
        public int $status,
        private array $headers,
        public string $body,
    ) {
    }

    /** @param list<string> $rawHeaders */
    public static function fromRaw(array $rawHeaders, string $body): self
    {
        preg_match('#^HTTP/\S+\s+(\d{3})#', $rawHeaders[0], $match);
        $headers = [];
        foreach (array_slice($rawHeaders, 1) as $line) {
            if (str_contains($line, ':')) {
                [$name, $value] = explode(':', $line, 2);
                $headers[strtolower(trim($name))][] = trim($value);
            }
        }

        return new self((int) $match[1], $headers, $body);
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)][0] ?? null;
    }

    /** @return list<string> */
    public function headers(string $name): array
    {
        return $this->headers[strtolower($name)] ?? [];
    }

    /** The CSRF token embedded in the page's forms, or null. */
    public function csrfToken(): ?string
    {
        return preg_match('/name="csrf_token" value="([^"]+)"/', $this->body, $match) === 1 ? $match[1] : null;
    }
}

<?php

namespace Charchy\Send\Laravel\Http;

use Charchy\Send\Laravel\Exceptions\CharchySendException;
use Charchy\Send\Laravel\Exceptions\InvalidConfigurationException;
use GuzzleHttp\Exception\TransferException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/**
 * Sends one API call through Laravel's Http client (so `Http::fake()` and
 * `Http::preventStrayRequests()` see it), with retries. Returns the decoded
 * JSON answer, or throws a CharchySendException.
 *
 * Retried, up to `$maxRetries` more attempts (jittered backoff, or the
 * `Retry-After` the API sent):
 *   - `429` (`rate_limit_exceeded`, `daily_limit_reached`) and
 *     `409 idempotency_in_flight`: the API did not process the request;
 *   - network errors, timeouts and `5xx`: only for calls that are safe to
 *     repeat (sends carry an Idempotency-Key; reads, reschedule and cancel
 *     are idempotent). Not image uploads.
 * Never retried: `402 insufficient_balance`, every other `4xx`, a redirect,
 * and a `Retry-After` over a minute (a daily cap that resets in hours is
 * thrown at once, with `$retryAfter` set).
 *
 * Redirects are never followed: a 3xx would send the email, and the key, to
 * wherever it points. The API never redirects.
 */
class ApiClient
{
    /** The longest `Retry-After` the package waits out by itself. */
    public const MAX_RETRY_AFTER_SECONDS = 60;

    public const DEFAULT_BASE_URL = 'https://api.charchy.krd';

    private const BASE_BACKOFF_MS = 500;

    private const MAX_BACKOFF_MS = 8_000;

    private const LOCAL_HOSTS = ['localhost', '127.0.0.1', '[::1]', '::1'];

    private const KEY_PREFIX_PATTERN = '/^chy_(live|test)_[A-Za-z0-9]+$/';

    private readonly string $baseUrl;

    public function __construct(
        private readonly ?string $apiKey,
        ?string $baseUrl = null,
        private readonly int $timeoutSeconds = 30,
        private readonly int $maxRetries = 2,
        private readonly string $userAgent = 'charchy-send-laravel',
    ) {
        $this->baseUrl = self::checkBaseUrl($baseUrl === null || $baseUrl === '' ? self::DEFAULT_BASE_URL : $baseUrl);
        if ($timeoutSeconds < 1 || $timeoutSeconds > 600) {
            throw InvalidConfigurationException::because('charchy-send.timeout (CHARCHY_SEND_TIMEOUT) must be from 1 to 600 seconds.');
        }
        if ($maxRetries < 0 || $maxRetries > 10) {
            throw InvalidConfigurationException::because('charchy-send.retries (CHARCHY_SEND_RETRIES) must be a whole number from 0 to 10.');
        }
    }

    /**
     * One API call.
     *
     * @param  'GET'|'POST'|'PATCH'  $method
     * @param  string  $path  After `/v1`, e.g. `/emails`.
     * @param  array<string, mixed>|null  $json  The JSON body.
     * @param  array<string, scalar|null>  $query
     * @param  array{name: string, contents: string, filename: string}|null  $file  A multipart upload instead of a JSON body.
     * @param  bool  $repeatable  Whether a network error or `5xx` may be retried: the call can't take effect twice.
     * @return array<string, mixed>
     *
     * @throws CharchySendException
     */
    public function request(
        string $method,
        string $path,
        ?array $json = null,
        array $query = [],
        ?string $idempotencyKey = null,
        ?array $file = null,
        bool $repeatable = true,
    ): array {
        $apiKey = $this->resolveKey();
        $url = $this->baseUrl.'/v1'.$path;
        $query = array_filter($query, fn ($value) => $value !== null);

        for ($attempt = 0; ; $attempt++) {
            $response = null;
            try {
                $response = $this->send($this->pendingRequest($apiKey, $idempotencyKey), $method, $url, $json, $query, $file);
                $result = $this->decode($response);
                if (is_array($result)) {
                    return $result;
                }
                $error = $result;
            } catch (ConnectionException|TransferException $exception) {
                $error = new CharchySendException(
                    CharchySendException::NETWORK_ERROR,
                    $this->scrub('The request failed before Charchy Send answered: '.$exception->getMessage(), $apiKey),
                );
            }

            $waitMs = $attempt < $this->maxRetries ? $this->retryDelayMs($response, $error, $repeatable, $attempt) : null;
            if ($waitMs === null) {
                throw $error;
            }
            Sleep::usleep($waitMs * 1000);
        }
    }

    /** `test` for a `chy_test_` key, `live` for `chy_live_`, null while there is no usable key. */
    public function mode(): ?string
    {
        $key = trim((string) $this->apiKey);

        return preg_match(self::KEY_PREFIX_PATTERN, $key, $match) === 1 ? $match[1] : null;
    }

    public function baseUrl(): string
    {
        return $this->baseUrl;
    }

    /**
     * How long to wait before the next attempt, in milliseconds, or null to throw now.
     *
     * @param  (callable(): float)|null  $random  0–1; injectable for tests.
     */
    public function retryDelayMs(?Response $response, CharchySendException $error, bool $repeatable, int $attempt, ?callable $random = null): ?int
    {
        $random ??= fn (): float => mt_rand() / mt_getrandmax();
        $backoff = fn (): int => (int) round(min(self::MAX_BACKOFF_MS, self::BASE_BACKOFF_MS * 2 ** $attempt) * (0.5 + $random() / 2));
        $afterHeader = function () use ($error, $backoff, $random): ?int {
            if ($error->retryAfter === null) {
                return $backoff();
            }
            if ($error->retryAfter > self::MAX_RETRY_AFTER_SECONDS) {
                return null;
            }

            return (int) round($error->retryAfter * 1000 + $random() * 250);
        };

        if ($response === null) {
            return $error->errorCode === CharchySendException::NETWORK_ERROR && $repeatable ? $backoff() : null;
        }
        $status = $response->status();
        if ($status === 429) {
            return $afterHeader();
        }
        if ($status === 409 && $error->errorCode === CharchySendException::IDEMPOTENCY_IN_FLIGHT) {
            return $afterHeader();
        }
        if ($status >= 500 && $repeatable) {
            return $error->retryAfter !== null ? $afterHeader() : $backoff();
        }

        return null;
    }

    private function resolveKey(): string
    {
        $key = trim((string) $this->apiKey);
        if ($key === '') {
            throw new CharchySendException(
                CharchySendException::MISSING_API_KEY,
                'No Charchy Send API key. Set CHARCHY_SEND_KEY in your .env to a key from API keys in the Charchy dashboard '
                .'(chy_test_… never sends; chy_live_… sends real mail). If you cache your config, run `php artisan config:clear` after setting it.',
            );
        }
        if (preg_match(self::KEY_PREFIX_PATTERN, $key) !== 1) {
            throw new CharchySendException(
                CharchySendException::INVALID_API_KEY,
                // Never echo any of it: a wrong secret pasted here is still a secret.
                'CHARCHY_SEND_KEY is not a Charchy Send API key: expected chy_live_… or chy_test_… (letters and digits only), got '
                .strlen($key).' characters. Copy the whole key from API keys in the Charchy dashboard.',
            );
        }

        return $key;
    }

    private function pendingRequest(string $apiKey, ?string $idempotencyKey): PendingRequest
    {
        $request = Http::withToken($apiKey)
            ->acceptJson()
            ->withUserAgent($this->userAgent)
            ->timeout($this->timeoutSeconds)
            ->connectTimeout(min(10, $this->timeoutSeconds))
            ->withoutRedirecting();

        return $idempotencyKey === null ? $request : $request->withHeaders(['Idempotency-Key' => $idempotencyKey]);
    }

    /**
     * @param  array<string, mixed>|null  $json
     * @param  array<string, scalar>  $query
     * @param  array{name: string, contents: string, filename: string}|null  $file
     */
    private function send(PendingRequest $request, string $method, string $url, ?array $json, array $query, ?array $file): Response
    {
        if ($query !== []) {
            $url .= '?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }
        if ($file !== null) {
            return $request->attach($file['name'], $file['contents'], $file['filename'])->post($url);
        }

        return match ($method) {
            'GET' => $request->get($url),
            'PATCH' => $request->patch($url, $json ?? []),
            default => $json === null ? $request->send('POST', $url) : $request->post($url, $json),
        };
    }

    /**
     * The decoded answer, or the error it carries.
     *
     * @return array<string, mixed>|CharchySendException
     */
    private function decode(Response $response): array|CharchySendException
    {
        $status = $response->status();
        $requestId = $response->header('x-request-id') !== '' ? $response->header('x-request-id') : null;
        $body = json_decode($response->body(), true);

        if ($status >= 300 && $status < 400) {
            return new CharchySendException(
                CharchySendException::INVALID_RESPONSE,
                "Charchy Send answered with a redirect ({$status}), which this package never follows. Check charchy-send.base_url.",
                status: $status,
                requestId: $requestId,
            );
        }
        if ($status >= 200 && $status < 300) {
            if (is_array($body) && ($body === [] || ! array_is_list($body))) {
                /** @var array<string, mixed> $body */
                return $body;
            }

            return new CharchySendException(
                CharchySendException::INVALID_RESPONSE,
                "Charchy Send answered {$status} without the JSON body it always sends.",
                status: $status,
                requestId: $requestId,
            );
        }

        $retryAfter = self::readRetryAfter($response->header('Retry-After'));
        $error = is_array($body) && is_array($body['error'] ?? null) ? $body['error'] : null;
        if ($error !== null && is_string($error['code'] ?? null) && is_string($error['message'] ?? null)) {
            return new CharchySendException(
                $error['code'],
                $error['message'],
                status: $status,
                field: is_string($error['field'] ?? null) ? $error['field'] : null,
                docs: is_string($error['docs'] ?? null) ? $error['docs'] : null,
                requestId: $requestId,
                retryAfter: $retryAfter,
                items: self::readItems($error['items'] ?? null),
            );
        }

        // Not the API's error shape: a proxy or load balancer answered.
        $code = match (true) {
            $status === 429 => CharchySendException::RATE_LIMIT_EXCEEDED,
            $status >= 500 => CharchySendException::INTERNAL_ERROR,
            default => CharchySendException::INVALID_RESPONSE,
        };

        return new CharchySendException(
            $code,
            "Charchy Send answered {$status} without an error body.",
            status: $status,
            requestId: $requestId,
            retryAfter: $retryAfter,
        );
    }

    /** @return list<array{index: int, code: string, field?: string, message: string}> */
    private static function readItems(mixed $items): array
    {
        if (! is_array($items)) {
            return [];
        }
        $read = [];
        foreach ($items as $item) {
            if (! is_array($item) || ! is_int($item['index'] ?? null) || ! is_string($item['code'] ?? null) || ! is_string($item['message'] ?? null)) {
                continue;
            }
            $entry = ['index' => $item['index'], 'code' => $item['code'], 'message' => $item['message']];
            if (is_string($item['field'] ?? null)) {
                $entry['field'] = $item['field'];
            }
            $read[] = $entry;
        }

        return $read;
    }

    /** Seconds, from a number of seconds or an HTTP date. */
    public static function readRetryAfter(string $header): ?int
    {
        $header = trim($header);
        if ($header === '') {
            return null;
        }
        if (is_numeric($header) && (float) $header >= 0) {
            return (int) ceil((float) $header);
        }
        $time = strtotime($header);

        return $time === false ? null : max(0, $time - time());
    }

    private function scrub(string $text, string $apiKey): string
    {
        return str_replace($apiKey, self::maskKey($apiKey), $text);
    }

    /** `chy_live_…1a2b`: the prefix and the last four characters, never more. */
    public static function maskKey(string $apiKey): string
    {
        $prefix = preg_match('/^chy_[a-z]+_/', $apiKey, $match) === 1 ? $match[0] : '';

        return $prefix.'…'.substr($apiKey, -4);
    }

    private static function checkBaseUrl(string $baseUrl): string
    {
        $parts = parse_url($baseUrl);
        if ($parts === false || ! isset($parts['scheme'], $parts['host'])) {
            throw InvalidConfigurationException::because('charchy-send.base_url (CHARCHY_SEND_BASE_URL) is not a URL. Leave it unset to use https://api.charchy.krd.');
        }
        $scheme = strtolower($parts['scheme']);
        $host = strtolower($parts['host']);
        if ($scheme !== 'https' && ! ($scheme === 'http' && in_array($host, self::LOCAL_HOSTS, true))) {
            throw InvalidConfigurationException::because('charchy-send.base_url must be https:// (http:// only for localhost): the API key travels with every request.');
        }
        if (isset($parts['query']) || isset($parts['fragment']) || isset($parts['user']) || isset($parts['pass'])) {
            throw InvalidConfigurationException::because("charchy-send.base_url can't have a query, a fragment or credentials.");
        }

        return rtrim($baseUrl, '/');
    }
}

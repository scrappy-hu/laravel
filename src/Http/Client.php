<?php

declare(strict_types=1);

namespace Scrappy\Http;

use Closure;
use GuzzleHttp\Client as Guzzle;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\Utils;
use Scrappy\Exceptions\GatewayException;
use Scrappy\Exceptions\NetworkException;
use Scrappy\Exceptions\ScrappyException;

/**
 * Thin Guzzle wrapper that knows how to:
 *
 *   - Authenticate every request with the api key.
 *   - Decode JSON responses into arrays.
 *   - Translate non-2xx responses into typed ScrappyException
 *     subclasses via ScrappyException::fromResponse().
 *
 *   - Repeat a request that failed on the way (NetworkException, and its
 *     GatewayException), where that is safe: GET and DELETE always, POST
 *     only with an Idempotency-Key header or an action_key in its body.
 *     Without one a repeat could create a second job.
 *
 * Repeats fit in the time one attempt was given: the timeout, or for a
 * request Scrappy holds (?wait=) the wait the caller asked for.
 */
final class Client
{
    /** Pause before the first, second, … repeat, in seconds. */
    private const RETRY_DELAYS = [0.5, 1.5];

    /** What a held request's timeout has on top of its wait, in seconds. */
    private const WAIT_MARGIN = 15;

    private readonly Guzzle $guzzle;

    /** @var Closure(float): void */
    private readonly Closure $sleep;

    /** @var Closure(): float */
    private readonly Closure $clock;

    private bool $repeated = false;

    /**
     * @param  int  $retries  repeats after a transient error (0: none)
     * @param  (Closure(float): void)|null  $sleep  seconds (tests)
     * @param  (Closure(): float)|null  $clock  a clock in seconds (tests)
     */
    public function __construct(
        private readonly string $apiKey,
        private readonly string $baseUrl,
        private readonly int $timeout = 30,
        ?Guzzle $guzzle = null,
        private readonly int $retries = 2,
        ?Closure $sleep = null,
        ?Closure $clock = null,
    ) {
        $this->sleep = $sleep ?? static function (float $seconds): void {
            usleep((int) ($seconds * 1_000_000));
        };
        $this->clock = $clock ?? static fn (): float => hrtime(true) / 1e9;
        if ($apiKey === '') {
            throw new ScrappyException(
                "Scrappy api_key is empty — set SCRAPPY_API_KEY in your .env or pass it to Scrappy's constructor.",
                'config_error',
            );
        }

        $this->guzzle = $guzzle ?? new Guzzle([
            'base_uri' => rtrim($baseUrl, '/').'/',
            'timeout' => $timeout,
            'http_errors' => false, // we surface api errors ourselves with rich types
            'headers' => [
                'Authorization' => 'Bearer '.$apiKey,
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
                'User-Agent' => 'scrappy-hu/laravel '.$this->sdkVersion(),
            ],
        ]);
    }

    /**
     * @param  array<string, mixed>  $query
     * @param  int|null  $timeout  seconds, for a request Scrappy may hold (?wait=)
     * @return array<string, mixed>
     */
    public function get(string $path, array $query = [], ?int $timeout = null): array
    {
        return $this->repeatable('GET', $path, ['query' => $query] + $this->timeout($timeout));
    }

    /**
     * @param  array<string, mixed>  $body
     * @param  array<string, string>  $headers
     * @param  int|null  $timeout  seconds, for a request Scrappy may hold (?wait=)
     * @return array<string, mixed>
     */
    public function post(string $path, array $body, array $headers = [], ?int $timeout = null): array
    {
        $options = [
            'body' => json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'headers' => $headers,
        ] + $this->timeout($timeout);
        $safe = (string) ($body['action_key'] ?? '') !== ''
            || (string) (array_change_key_case($headers)['idempotency-key'] ?? '') !== '';
        if (! $safe) {
            $this->repeated = false;

            return $this->request('POST', $path, $options);
        }

        return $this->repeatable('POST', $path, $options);
    }

    /**
     * PUT raw bytes. Unlike the JSON calls this one is also retried on
     * a 429 and any 5xx: sending the same bytes to the same path
     * again changes nothing.
     *
     * @return array<string, mixed>
     */
    public function putBytes(string $path, string $bytes, int $timeout = 120): array
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                return $this->request('PUT', $path, [
                    'body' => $bytes,
                    'headers' => ['Content-Type' => 'application/octet-stream'],
                    'timeout' => $timeout,
                ]);
            } catch (ScrappyException $e) {
                $status = $e->statusCode();
                $again = $e instanceof NetworkException || $status === 429 || $status >= 500;
                if (! $again || $attempt > $this->retries) {
                    throw $e;
                }
                ($this->sleep)($attempt * 0.5);
            }
        }
    }

    /**
     * GET a file and stream it into `$targetPath`, never into memory. It is
     * written next to the target under a temporary name, checked against
     * the size and sha256 Scrappy sent (Content-Length, X-Scrappy-Sha256),
     * then renamed into place: on any error the target is left as it was
     * and no partial file remains.
     *
     * @throws ScrappyException  the API refused (typed as for JSON calls), a
     *                           network error (NetworkException), or the bytes
     *                           did not match (download_incomplete / checksum_mismatch)
     */
    public function download(string $path, string $targetPath, int $timeout = 120): void
    {
        $this->withRetries(
            fn (?float $left) => $this->downloadOnce($path, $targetPath, $left ?? $timeout),
            $timeout,
        );
    }

    private function downloadOnce(string $path, string $targetPath, int|float $timeout): void
    {
        $dir = dirname($targetPath);
        if (! is_dir($dir) || ! is_writable($dir)) {
            throw new ScrappyException("Cannot write to {$dir}", 'download_failed');
        }
        $tmp = $dir.DIRECTORY_SEPARATOR.'.'.basename($targetPath).'.part-'.bin2hex(random_bytes(6));
        $done = false;
        try {
            try {
                $response = $this->guzzle->request('GET', ltrim($path, '/'), [
                    'sink' => $tmp,
                    'timeout' => $timeout,
                    'headers' => ['Accept' => '*/*'],
                ]);
            } catch (ConnectException | RequestException $e) {
                throw new NetworkException(
                    'Network error talking to '.$this->baseUrl.': '.$e->getMessage(),
                    'network_error',
                    0,
                    [],
                    $e,
                );
            } catch (GuzzleException $e) {
                throw new ScrappyException('Unexpected Guzzle error: '.$e->getMessage(), 'http_error', 0, [], $e);
            }

            $status = $response->getStatusCode();
            if ($status < 200 || $status >= 300) {
                // An error answer is small JSON; it went into the sink.
                $raw = is_file($tmp) ? (string) file_get_contents($tmp, false, null, 0, 65_536) : '';
                $this->throwIfGateway($status, $raw);
                $decoded = $raw === '' ? [] : json_decode($raw, true);
                throw ScrappyException::fromResponse($status, is_array($decoded) ? $decoded : []);
            }

            clearstatcache(true, $tmp);
            $size = is_file($tmp) ? filesize($tmp) : false;
            $expectedSize = $response->getHeaderLine('Content-Length');
            if ($size === false || ($expectedSize !== '' && (int) $expectedSize !== $size)) {
                throw new ScrappyException(
                    "Download incomplete: got {$size} of {$expectedSize} bytes",
                    'download_incomplete',
                    $status,
                );
            }
            $expectedSha = strtolower($response->getHeaderLine('X-Scrappy-Sha256'));
            if ($expectedSha !== '' && ! hash_equals($expectedSha, (string) hash_file('sha256', $tmp))) {
                throw new ScrappyException('Download corrupted: sha256 does not match', 'checksum_mismatch', $status);
            }
            if (! @rename($tmp, $targetPath)) {
                throw new ScrappyException("Cannot move the file to {$targetPath}", 'download_failed', $status);
            }
            $done = true;
        } finally {
            if (! $done && is_file($tmp)) {
                @unlink($tmp);
            }
        }
    }

    /** @return array<string, int> */
    private function timeout(?int $seconds): array
    {
        return $seconds !== null ? ['timeout' => $seconds] : [];
    }

    /**
     * @return array<string, mixed>
     */
    public function delete(string $path): array
    {
        return $this->repeatable('DELETE', $path, []);
    }

    /** Whether the last JSON call took more than one attempt. */
    public function repeated(): bool
    {
        return $this->repeated;
    }

    /**
     * A request that is safe to send again.
     *
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    private function repeatable(string $method, string $path, array $options): array
    {
        // ?wait=, in the query (GET) or the path (POST).
        $inPath = preg_match('/[?&]wait=(\d+)/', $path, $m) === 1;
        $wait = $inPath ? (int) $m[1] : (int) ($options['query']['wait'] ?? 0);

        return $this->withRetries(
            function (?float $left) use ($method, $path, $options, $inPath, $wait): array {
                if ($left === null) {
                    return $this->request($method, $path, $options);
                }
                if ($wait > 0) {
                    // Hold only for what is left of the wait.
                    $rest = max(1, (int) floor($left));
                    if ($inPath) {
                        $path = (string) preg_replace('/([?&]wait=)\d+/', '${1}'.$rest, $path);
                    } else {
                        $options['query']['wait'] = $rest;
                    }
                    $left = $rest + self::WAIT_MARGIN;
                }

                return $this->request($method, $path, ['timeout' => $left] + $options);
            },
            $wait > 0 ? $wait : ($options['timeout'] ?? $this->timeout),
        );
    }

    /**
     * Run it, and again after a transient error while `budget` seconds
     * (0: no limit) leave time for that.
     *
     * @template T
     *
     * @param  Closure(?float): T  $attempt  gets the seconds left, null the first time
     * @return T
     */
    private function withRetries(Closure $attempt, int|float $budget): mixed
    {
        $this->repeated = false;
        $start = ($this->clock)();
        $left = null;
        $transient = null;
        for ($n = 0; ; $n++) {
            try {
                return $attempt($left);
            } catch (ScrappyException $e) {
                if ($e instanceof NetworkException) {
                    $transient = $e;
                } elseif ($transient === null || $e->errorCode() !== 'idempotent_request_in_progress') {
                    throw $e;
                }
                // (In progress: our first attempt still runs there, so the
                // outcome is as open as after the error that made us repeat.)
                if ($n >= $this->retries) {
                    throw $transient;
                }
                $delay = self::RETRY_DELAYS[$n] ?? 1.5;
                if ($budget > 0) {
                    $left = $budget - (($this->clock)() - $start) - $delay;
                    if ($left < 1) {
                        throw $transient;
                    }
                }
                ($this->sleep)($delay);
                $this->repeated = true;
            }
        }
    }

    private function throwIfGateway(int $status, string $rawBody): void
    {
        if (! GatewayException::matches($status)) {
            return;
        }
        $decoded = json_decode($rawBody, true);
        // Starts like every NetworkException: older callers match on that.
        throw new GatewayException(
            'Network error talking to '.$this->baseUrl.": gateway error (status {$status}): ".substr($rawBody, 0, 200),
            'gateway_error',
            $status,
            is_array($decoded) ? $decoded : [],
        );
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    private function request(string $method, string $path, array $options): array
    {
        $path = ltrim($path, '/');
        try {
            $response = $this->guzzle->request($method, $path, $options);
        } catch (ConnectException | RequestException $e) {
            // Saját osztály, hogy a hívó ne az üzenet elejére szűrjön. Az üzenet
            // szövege szándékosan változatlan: régebbi hívók még arra szűrnek.
            throw new NetworkException(
                'Network error talking to '.$this->baseUrl.': '.$e->getMessage(),
                'network_error',
                0,
                [],
                $e,
            );
        } catch (GuzzleException $e) {
            throw new ScrappyException(
                'Unexpected Guzzle error: '.$e->getMessage(),
                'http_error',
                0,
                [],
                $e,
            );
        }

        $status = $response->getStatusCode();
        $rawBody = (string) Utils::copyToString($response->getBody());
        $this->throwIfGateway($status, $rawBody);
        $decoded = $rawBody === '' ? [] : json_decode($rawBody, true);
        if (! is_array($decoded)) {
            // Body wasn't valid JSON — surface a generic error with the
            // raw text so the user can see what came back (rate limiter
            // returns text/plain in some misconfigured setups).
            throw new ScrappyException(
                "Scrappy returned non-JSON body (status {$status}): ".substr($rawBody, 0, 200),
                'malformed_response',
                $status,
            );
        }

        if ($status >= 200 && $status < 300) {
            return $decoded;
        }

        throw ScrappyException::fromResponse($status, $decoded);
    }

    private function sdkVersion(): string
    {
        // Hard-coded — composer doesn't provide a clean way to read the
        // installed version of the running package itself at runtime.
        // Bump on every release.
        return '0.7.0';
    }
}

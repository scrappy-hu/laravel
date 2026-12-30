<?php

declare(strict_types=1);

namespace Scrappy\Http;

use GuzzleHttp\Client as Guzzle;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\Utils;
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
 * Retries are NOT done here — the api's idempotency-key support is
 * the contract for that, and forcing a retry on 5xx without an
 * Idempotency-Key risks duplicate jobs. Callers that want retries
 * should pass an idempotencyKey when creating jobs.
 */
final class Client
{
    private readonly Guzzle $guzzle;

    public function __construct(
        private readonly string $apiKey,
        private readonly string $baseUrl,
        int $timeout = 30,
        ?Guzzle $guzzle = null,
    ) {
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
        return $this->request('GET', $path, ['query' => $query] + $this->timeout($timeout));
    }

    /**
     * @param  array<string, mixed>  $body
     * @param  array<string, string>  $headers
     * @param  int|null  $timeout  seconds, for a request Scrappy may hold (?wait=)
     * @return array<string, mixed>
     */
    public function post(string $path, array $body, array $headers = [], ?int $timeout = null): array
    {
        return $this->request('POST', $path, [
            'body' => json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'headers' => $headers,
        ] + $this->timeout($timeout));
    }

    /**
     * PUT raw bytes. Unlike the JSON calls this one is retried (twice, on a
     * network error, 429 or a 5xx): sending the same bytes to the same path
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
                if (! $again || $attempt >= 3) {
                    throw $e;
                }
                usleep($attempt * 500_000);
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
        return $this->request('DELETE', $path, []);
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
        return '0.5.0';
    }
}

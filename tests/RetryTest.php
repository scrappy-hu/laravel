<?php

declare(strict_types=1);

namespace Scrappy\Tests;

use GuzzleHttp\Client as Guzzle;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Scrappy\Exceptions\GatewayException;
use Scrappy\Exceptions\NetworkException;
use Scrappy\Exceptions\ScrappyException;
use Scrappy\Http\Client;
use Scrappy\Resources\Actions;
use Scrappy\Resources\Jobs;

/** Gateway errors (502 while Scrappy restarts) and which requests are sent again. */
final class RetryTest extends TestCase
{
    private const SPEC = ['version' => 1, 'origin' => 'https://shop.example', 'steps' => []];

    /** @var list<array{request: Request, options: array<string, mixed>}> */
    private array $history = [];

    /** @var list<float> */
    private array $slept = [];

    private float $now = 1000.0;

    /** @param list<mixed> $answers  a Response, an exception, or a callable */
    private function client(array $answers, int $retries = 2, int $timeout = 30): Client
    {
        $stack = HandlerStack::create(new MockHandler($answers));
        $stack->push(Middleware::history($this->history));

        return new Client(
            'sk_live_test',
            'https://api.example.test',
            $timeout,
            new Guzzle(['handler' => $stack, 'base_uri' => 'https://api.example.test/', 'http_errors' => false]),
            $retries,
            function (float $seconds): void {
                $this->slept[] = $seconds;
                $this->now += $seconds;
            },
            fn (): float => $this->now,
        );
    }

    private static function bad(): Response
    {
        return new Response(502, ['Content-Type' => 'text/plain'], 'error code: 502');
    }

    private function offline(): ConnectException
    {
        return new ConnectException('cURL error 7: Failed to connect', new Request('GET', 'x'));
    }

    /** Fails after the server held it for this long. */
    private function slowly(float $seconds): callable
    {
        return function () use ($seconds): Response {
            $this->now += $seconds;

            return self::bad();
        };
    }

    public function test_a_502_with_a_text_body_is_a_network_exception_with_its_status(): void
    {
        try {
            $this->client([self::bad()], retries: 0)->get('/v1/me');
            $this->fail('expected GatewayException');
        } catch (NetworkException $e) {
            $this->assertInstanceOf(GatewayException::class, $e);
            $this->assertSame(502, $e->getCode());
            $this->assertSame(502, $e->statusCode());
            $this->assertSame('gateway_error', $e->errorCode());
            $this->assertStringStartsWith('Network error talking to https://api.example.test: ', $e->getMessage());
            $this->assertStringContainsString('502', $e->getMessage());
            $this->assertStringContainsString('error code: 502', $e->getMessage());
        }
        $this->assertSame([], $this->slept);
    }

    public function test_a_503_with_a_json_body_too_and_the_body_is_cut_at_200(): void
    {
        $json = json_encode(['error' => 'unavailable', 'message' => str_repeat('x', 500)]);
        try {
            $this->client([new Response(503, [], $json)], retries: 0)->get('/v1/me');
            $this->fail('expected GatewayException');
        } catch (GatewayException $e) {
            $this->assertSame(503, $e->getCode());
            $this->assertSame('unavailable', $e->payload()['error']);
            $this->assertStringEndsWith(substr($json, 0, 200), $e->getMessage());
        }
    }

    /** @return array<string, array{int, bool}> */
    public static function statuses(): array
    {
        $out = [];
        foreach ([502, 503, 504, 520, 521, 522, 523, 524] as $s) {
            $out["{$s} gateway"] = [$s, true];
        }
        foreach ([400, 401, 404, 422, 429, 500, 501, 505, 525] as $s) {
            $out["{$s} as before"] = [$s, false];
        }

        return $out;
    }

    #[DataProvider('statuses')]
    public function test_only_gateway_statuses_are_retried(int $status, bool $gateway): void
    {
        $answers = array_fill(0, 3, new Response($status, [], '{"error":"some_error"}'));
        try {
            $this->client($answers)->get('/v1/me');
            $this->fail('expected an exception');
        } catch (ScrappyException $e) {
            $this->assertSame($gateway, $e instanceof GatewayException);
            $this->assertSame($gateway ? 'gateway_error' : 'some_error', $e->errorCode());
            $this->assertSame($status, $e->getCode());
        }
        $this->assertCount($gateway ? 3 : 1, $this->history);
        $this->assertSame($gateway ? [0.5, 1.5] : [], $this->slept);
    }

    public function test_non_json_with_another_status_is_still_malformed_response(): void
    {
        try {
            $this->client([new Response(500, [], 'oops')])->get('/v1/me');
            $this->fail('expected ScrappyException');
        } catch (ScrappyException $e) {
            $this->assertNotInstanceOf(NetworkException::class, $e);
            $this->assertSame('malformed_response', $e->errorCode());
            $this->assertSame('Scrappy returned non-JSON body (status 500): oops', $e->getMessage());
        }
    }

    public function test_get_and_delete_succeed_on_a_later_attempt(): void
    {
        $this->assertSame(['ok' => 1], $this->client([self::bad(), new Response(200, [], '{"ok":1}')])->get('/v1/me'));
        $this->assertSame(['ok' => 2], $this->client([$this->offline(), self::bad(), new Response(200, [], '{"ok":2}')])->delete('/v1/jobs/a'));
        $this->assertSame([0.5, 0.5, 1.5], $this->slept);
    }

    public function test_a_post_is_repeated_only_when_that_cannot_create_a_second_job(): void
    {
        $created = new Response(201, [], '{"jobs":[]}');

        // No key: once.
        foreach ([self::bad(), $this->offline()] as $error) {
            $this->history = [];
            try {
                (new Jobs($this->client([$error, $created])))->createMany([['url' => 'https://a.example']]);
                $this->fail('expected NetworkException');
            } catch (NetworkException) {
                $this->assertCount(1, $this->history);
            }
        }

        // Idempotency-Key: the same key and body again.
        $this->history = [];
        (new Jobs($this->client([self::bad(), $created])))->createMany([['url' => 'https://a.example']], 'feed-1');
        $this->assertCount(2, $this->history);
        $this->assertSame('feed-1:0', $this->history[1]['request']->getHeaderLine('Idempotency-Key'));
        $this->assertSame((string) $this->history[0]['request']->getBody(), (string) $this->history[1]['request']->getBody());

        // action_key in the body.
        $this->history = [];
        $this->client([self::bad(), new Response(202, [], '{}')])->post('/v1/actions', ['action_key' => 'po-1']);
        $this->assertCount(2, $this->history);

        // An empty key is no key.
        $this->history = [];
        try {
            $this->client([self::bad(), $created])->post('/v1/actions', ['action_key' => ''], ['Idempotency-Key' => '']);
            $this->fail('expected GatewayException');
        } catch (GatewayException) {
            $this->assertCount(1, $this->history);
        }
    }

    public function test_a_first_attempt_still_running_there_stays_transient(): void
    {
        $busy = fn (): Response => new Response(409, [], '{"error":"idempotent_request_in_progress","message":"busy"}');
        $create = fn (array $answers) => (new Jobs($this->client($answers)))->createMany([['url' => 'https://a.example']], 'k');

        $this->assertSame([], $create([self::bad(), $busy, new Response(201, [], '{"jobs":[]}')]));
        try {
            $create([self::bad(), $busy, $busy]);
            $this->fail('expected GatewayException');
        } catch (GatewayException $e) {
            $this->assertSame(502, $e->getCode());
        }

        // Someone else's request: an error at once, as before.
        $this->history = [];
        try {
            $create([$busy]);
            $this->fail('expected ScrappyException');
        } catch (ScrappyException $e) {
            $this->assertSame('idempotent_request_in_progress', $e->errorCode());
            $this->assertCount(1, $this->history);
        }
    }

    public function test_a_submit_whose_first_attempt_got_through_returns_its_own_job(): void
    {
        $used = fn (): Response => new Response(409, [], '{"error":"action_key_used","message":"used","action":{"action_id":"a1","status":"queued"}}');
        $clock = fn (): int => (int) $this->now;

        $result = (new Actions($this->client([self::bad(), $used]), $clock))->submit(self::SPEC, actionKey: 'po-1');
        $this->assertSame('a1', $result->id);

        // Without a repeat it is someone else's job: an error, as before.
        $this->expectExceptionMessage('used');
        (new Actions($this->client([$used]), $clock))->submit(self::SPEC, actionKey: 'po-1');
    }

    public function test_a_held_request_waits_only_for_what_is_left(): void
    {
        $done = new Response(200, [], '{"action_id":"a1","status":"queued"}');

        (new Actions($this->client([$this->slowly(10), $done])))->get('a1', 25);
        $this->assertSame('wait=14', $this->history[1]['request']->getUri()->getQuery());
        $this->assertEquals(29, $this->history[1]['options']['timeout']);

        // The same for a POST, whose wait is in the path.
        $this->history = [];
        $this->client([$this->slowly(10), $done])->post('/v1/actions?wait=25', ['action_key' => 'k'], [], 40);
        $this->assertSame('wait=14', $this->history[1]['request']->getUri()->getQuery());

        // Nothing left of it: no repeat.
        $this->history = [];
        try {
            (new Actions($this->client([$this->slowly(24), $done])))->get('a1', 25);
            $this->fail('expected GatewayException');
        } catch (GatewayException) {
            $this->assertCount(1, $this->history);
        }
    }

    public function test_repeats_fit_in_the_timeout(): void
    {
        $this->client([$this->slowly(10), new Response(200, [], '{}')])->get('/v1/me');
        $this->assertEqualsWithDelta(19.5, $this->history[1]['options']['timeout'], 0.001);

        $this->history = [];
        try {
            $this->client([$this->slowly(30), new Response(200, [], '{}')])->get('/v1/me');
            $this->fail('expected GatewayException');
        } catch (GatewayException) {
            $this->assertCount(1, $this->history);
        }
    }

    public function test_a_download_is_retried_and_leaves_no_partial_file(): void
    {
        $dir = sys_get_temp_dir().'/scrappy-retry-'.bin2hex(random_bytes(6));
        mkdir($dir);
        try {
            $this->client([self::bad(), new Response(200, ['Content-Length' => '3'], 'abc')])->download('/v1/f', "{$dir}/f");
            $this->assertSame('abc', file_get_contents("{$dir}/f"));

            try {
                $this->client([self::bad(), self::bad(), self::bad()])->download('/v1/f', "{$dir}/g");
                $this->fail('expected GatewayException');
            } catch (GatewayException $e) {
                $this->assertStringContainsString('error code: 502', $e->getMessage());
            }
            $this->assertSame(['f'], array_values(array_diff(scandir($dir), ['.', '..'])));
        } finally {
            array_map('unlink', glob("{$dir}/{,.}[!.]*", GLOB_BRACE) ?: []);
            rmdir($dir);
        }
    }
}

<?php

declare(strict_types=1);

namespace Scrappy\Tests;

use GuzzleHttp\Client as Guzzle;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Scrappy\Exceptions\NetworkException;
use Scrappy\Exceptions\NotFoundException;
use Scrappy\Exceptions\ScrappyException;
use Scrappy\Scrappy;

/**
 * Hálózati hiba (nincs HTTP-válasz) → NetworkException, hogy a hívó
 * osztályra szűrhessen; HTTP-válasszal jött hiba → a régi típusok.
 */
final class ClientErrorsTest extends TestCase
{
    private function scrappy(MockHandler $mock): Scrappy
    {
        return new Scrappy('sk_live_test', 'https://api.example.test', guzzle: new Guzzle([
            'handler' => HandlerStack::create($mock),
            'base_uri' => 'https://api.example.test/',
            'http_errors' => false,
        ]), retries: 0);
    }

    public function test_timeout_throws_network_exception(): void
    {
        $timeout = new ConnectException(
            'cURL error 28: Operation timed out after 30002 milliseconds with 0 bytes received',
            new Request('GET', 'https://api.example.test/v1/jobs/abc'),
        );

        try {
            $this->scrappy(new MockHandler([$timeout]))->jobs()->get('abc');
            $this->fail('expected NetworkException');
        } catch (NetworkException $e) {
            $this->assertInstanceOf(ScrappyException::class, $e);
            $this->assertStringStartsWith('Network error talking to https://api.example.test: cURL error 28', $e->getMessage());
            $this->assertSame('network_error', $e->errorCode());
            $this->assertSame(0, $e->statusCode());
            $this->assertSame($timeout, $e->getPrevious());
        }
    }

    public function test_http_error_response_is_not_network_exception(): void
    {
        $mock = new MockHandler([new Response(404, [], '{"error":"not_found","message":"Job not found"}')]);

        try {
            $this->scrappy($mock)->jobs()->get('abc');
            $this->fail('expected NotFoundException');
        } catch (ScrappyException $e) {
            $this->assertInstanceOf(NotFoundException::class, $e);
            $this->assertNotInstanceOf(NetworkException::class, $e);
            $this->assertSame(404, $e->statusCode());
        }
    }
}

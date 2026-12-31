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
use PHPUnit\Framework\TestCase;
use Scrappy\Exceptions\NetworkException;
use Scrappy\Exceptions\NotFoundException;
use Scrappy\Exceptions\ScrappyException;
use Scrappy\Http\Client;
use Scrappy\Models\ActionFile;
use Scrappy\Models\ActionResult;
use Scrappy\Models\ActionStatus;
use Scrappy\Resources\Actions;

/**
 * Files of action jobs: ActionResult lists them (whatever the outcome);
 * downloadFile() streams into the target path, checks size and sha256,
 * and on any failure throws and leaves no partial file behind.
 */
final class ActionFilesTest extends TestCase
{
    /** @var list<array{request: \Psr\Http\Message\RequestInterface, options: array<string, mixed>}> */
    private array $history = [];
    private MockHandler $mock;
    private string $dir;

    protected function setUp(): void
    {
        $this->mock = new MockHandler();
        $this->history = [];
        $this->dir = sys_get_temp_dir().'/scrappy-files-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir.'/{,.}*', GLOB_BRACE) ?: [] as $f) {
            if (is_file($f)) {
                unlink($f);
            }
        }
        rmdir($this->dir);
    }

    private function actions(): Actions
    {
        $stack = HandlerStack::create($this->mock);
        $stack->push(Middleware::history($this->history));
        $http = new Client('sk_live_test', 'https://api.example.test', guzzle: new Guzzle(['handler' => $stack, 'base_uri' => 'https://api.example.test/', 'http_errors' => false]), retries: 0);

        return new Actions($http);
    }

    private function fileResponse(string $bytes, ?string $sha = null, ?int $length = null): Response
    {
        return new Response(200, [
            'Content-Type' => 'image/jpeg',
            'Content-Length' => (string) ($length ?? strlen($bytes)),
            'X-Scrappy-Sha256' => $sha ?? hash('sha256', $bytes),
        ], $bytes);
    }

    /** @return list<string> every file in the target dir, hidden ones too */
    private function filesInDir(): array
    {
        return array_values(array_map('basename', array_filter(glob($this->dir.'/{,.}*', GLOB_BRACE) ?: [], 'is_file')));
    }

    public function test_action_result_lists_files_even_when_rejected(): void
    {
        $result = ActionResult::fromArray([
            'action_id' => 'a1',
            'status' => 'rejected',
            'failed_step' => 'p2',
            'files' => [[
                'file_id' => 'f1', 'step_id' => 'p1', 'content_type' => 'image/jpeg',
                'size_bytes' => 4821, 'sha256' => str_repeat('ab', 32), 'expires_at' => '2026-12-30T10:00:00.000Z',
            ]],
        ]);
        $this->assertSame(ActionStatus::Rejected, $result->status);
        $this->assertCount(1, $result->files);
        $this->assertInstanceOf(ActionFile::class, $result->files[0]);
        $this->assertSame('f1', $result->files[0]->fileId);
        $this->assertSame('p1', $result->files[0]->stepId);
        $this->assertSame('image/jpeg', $result->files[0]->contentType);
        $this->assertSame(4821, $result->files[0]->sizeBytes);
        $this->assertSame('2026-12-30T10:00:00.000Z', $result->files[0]->expiresAt);
        $this->assertSame($result->files[0], $result->file('p1'));
        $this->assertNull($result->file('p2'));
        // Kept through asTimeout(); absent in older responses.
        $this->assertCount(1, $result->asTimeout()->files);
        $this->assertSame([], ActionResult::fromArray(['action_id' => 'a2', 'status' => 'succeeded'])->files);
    }

    public function test_download_writes_the_bytes_as_they_came(): void
    {
        $bytes = "\xFF\xD8\xFF\xE0".random_bytes(200_000)."\x00\r\n\xFF\xD9";
        $this->mock->append($this->fileResponse($bytes));
        $target = $this->dir.'/photo.jpg';

        $this->actions()->downloadFile('a1', 'f1', $target);

        $this->assertSame(hash('sha256', $bytes), hash_file('sha256', $target));
        $this->assertSame(['photo.jpg'], $this->filesInDir());
        $request = $this->history[0]['request'];
        $this->assertSame('GET', $request->getMethod());
        $this->assertSame('/v1/actions/a1/files/f1', $request->getUri()->getPath());
        // Streamed to a file, not buffered in memory.
        $this->assertIsString($this->history[0]['options']['sink']);
    }

    public function test_a_checksum_mismatch_throws_and_leaves_nothing(): void
    {
        $this->mock->append($this->fileResponse('abcdef', str_repeat('0', 64)));
        $target = $this->dir.'/photo.jpg';
        try {
            $this->actions()->downloadFile('a1', 'f1', $target);
            $this->fail('no exception');
        } catch (ScrappyException $e) {
            $this->assertSame('checksum_mismatch', $e->errorCode());
        }
        $this->assertSame([], $this->filesInDir());
    }

    public function test_a_short_body_throws_and_keeps_an_existing_file(): void
    {
        $target = $this->dir.'/photo.jpg';
        file_put_contents($target, 'old');
        $this->mock->append($this->fileResponse('abc', hash('sha256', 'abc'), 10));
        try {
            $this->actions()->downloadFile('a1', 'f1', $target);
            $this->fail('no exception');
        } catch (ScrappyException $e) {
            $this->assertSame('download_incomplete', $e->errorCode());
        }
        $this->assertSame('old', file_get_contents($target));
        $this->assertSame(['photo.jpg'], $this->filesInDir());
    }

    public function test_another_key_gets_not_found_and_expired_is_file_expired(): void
    {
        $this->mock->append(
            new Response(404, ['Content-Type' => 'application/json'], '{"error":"not_found","message":"File not found."}'),
            new Response(410, ['Content-Type' => 'application/json'], '{"error":"file_expired","message":"The file was deleted after its retention."}'),
        );
        $target = $this->dir.'/photo.jpg';
        try {
            $this->actions()->downloadFile('a1', 'f1', $target);
            $this->fail('no exception');
        } catch (NotFoundException $e) {
            $this->assertSame(404, $e->statusCode());
        }
        try {
            $this->actions()->downloadFile('a1', 'f1', $target);
            $this->fail('no exception');
        } catch (ScrappyException $e) {
            $this->assertSame('file_expired', $e->errorCode());
            $this->assertSame(410, $e->statusCode());
        }
        $this->assertSame([], $this->filesInDir());
    }

    public function test_a_network_error_throws_and_leaves_nothing(): void
    {
        $this->mock->append(new ConnectException('Connection reset', new Request('GET', 'x')));
        try {
            $this->actions()->downloadFile('a1', 'f1', $this->dir.'/photo.jpg');
            $this->fail('no exception');
        } catch (NetworkException $e) {
            $this->assertSame('network_error', $e->errorCode());
        }
        $this->assertSame([], $this->filesInDir());
    }

    public function test_a_missing_directory_is_refused_before_any_request(): void
    {
        try {
            $this->actions()->downloadFile('a1', 'f1', $this->dir.'/nope/photo.jpg');
            $this->fail('no exception');
        } catch (ScrappyException $e) {
            $this->assertSame('download_failed', $e->errorCode());
        }
        $this->assertCount(0, $this->history);
    }

    public function test_where_the_page_ended(): void
    {
        $data = ['action_id' => 'a1', 'status' => 'uncertain', 'final_url' => 'https://shop.example/form', 'dashboard_url' => 'https://app.example/jobs/a1', 'page_text' => 'This parcel number already exists'];
        foreach ([ActionResult::fromArray($data), ActionResult::fromArray($data)->asTimeout()] as $result) {
            self::assertSame('https://shop.example/form', $result->finalUrl);
            self::assertSame('https://app.example/jobs/a1', $result->dashboardUrl);
            self::assertSame('This parcel number already exists', $result->pageText);
        }
        self::assertNull(ActionResult::fromArray(['action_id' => 'a1', 'status' => 'running'])->finalUrl);
    }

    public function test_download_screenshot(): void
    {
        $this->mock->append($this->fileResponse('png-bytes'), new Response(404, [], '{"error":"not_found","message":"No screenshot of this action."}'));
        $this->actions()->downloadScreenshot('a1', $this->dir.'/a1.png');
        self::assertSame('png-bytes', file_get_contents($this->dir.'/a1.png'));
        self::assertSame('/v1/actions/a1/screenshot', $this->history[0]['request']->getUri()->getPath());

        $this->expectException(NotFoundException::class);
        $this->actions()->downloadScreenshot('a2', $this->dir.'/a2.png');
    }
}

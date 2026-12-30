<?php

declare(strict_types=1);

namespace Scrappy\Tests;

use GuzzleHttp\Client as Guzzle;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Scrappy\Exceptions\ScrappyException;
use Scrappy\Http\Client;
use Scrappy\Models\ActionStatus;
use Scrappy\Models\UploadFile;
use Scrappy\Resources\Actions;

/**
 * run(files: …): each file goes up encrypted, in 8 MB parts, before the
 * job; its key, name and type only in the sealed blob; a part is sent
 * again after a 5xx; after a key rotation only the sealing is redone.
 */
final class ActionUploadsTest extends TestCase
{
    private const PART = 8 * 1024 * 1024;
    private const SPEC = [
        'version' => 1,
        'origin' => 'https://claims.example',
        'steps' => [['id' => 'choose', 'type' => 'upload', 'selector' => 'input[type=file]', 'file' => '{{files.report}}']],
    ];

    private string $pair;
    /** @var list<array{request: \Psr\Http\Message\RequestInterface}> */
    private array $history = [];
    private MockHandler $mock;

    protected function setUp(): void
    {
        $this->pair = sodium_crypto_box_keypair();
        $this->mock = new MockHandler();
        $this->history = [];
    }

    private function actions(): Actions
    {
        $stack = HandlerStack::create($this->mock);
        $stack->push(Middleware::history($this->history));

        return new Actions(new Client('sk_live_test', 'https://api.example.test', guzzle: new Guzzle(['handler' => $stack, 'base_uri' => 'https://api.example.test/', 'http_errors' => false])));
    }

    /** @param array<string, mixed> $body */
    private function reply(int $status, array $body): void
    {
        $this->mock->append(new Response($status, [], (string) json_encode($body)));
    }

    private function key(?string $public = null): void
    {
        $this->reply(200, ['key_id' => 'v1', 'public_key' => base64_encode($public ?? sodium_crypto_box_publickey($this->pair))]);
    }

    private function created(int $parts): void
    {
        $this->reply(201, ['upload_id' => 'u-1', 'part_bytes' => self::PART, 'parts' => $parts, 'expires_at' => '2026-12-30T10:00:00.000Z']);
    }

    /** @return array<string, mixed> */
    private function opened(int $n): array
    {
        $body = json_decode((string) $this->history[$n]['request']->getBody(), true);

        return json_decode((string) sodium_crypto_box_seal_open(base64_decode($body['secrets_sealed']), $this->pair), true);
    }

    /** @return list<string> */
    private function requests(): array
    {
        return array_map(fn (array $h): string => $h['request']->getMethod().' '.$h['request']->getUri()->getPath(), $this->history);
    }

    public function test_the_part_format_is_the_one_the_worker_opens(): void
    {
        // The same vector is in Scrappy's worker tests (action-upload.test.ts).
        $key = implode('', array_map('chr', range(0, 31)));
        $this->assertSame(
            '1a3f0eb8417ac1c7faed5a7aa17a9f599621a5301429e7',
            bin2hex(sodium_crypto_aead_chacha20poly1305_ietf_encrypt('scrappy', 'scrappy action upload v1:1/3', str_repeat("\0", 8).pack('N', 1), $key)),
        );
    }

    public function test_a_file_goes_up_encrypted_in_parts_then_the_job_with_its_key_sealed(): void
    {
        $content = '%PDF Kiss Anna'.random_bytes(self::PART);
        $this->created(2);
        $this->reply(200, ['stored' => true]);
        $this->reply(503, ['error' => 'service_unavailable', 'message' => 'later']);
        $this->reply(200, ['stored' => true]);
        $this->key();
        $this->reply(200, ['action_id' => 'a1', 'status' => 'succeeded']);

        $result = $this->actions()->run(spec: self::SPEC, files: ['report' => new UploadFile('jegyzőkönyv.pdf', 'application/pdf', $content)]);

        $this->assertSame(ActionStatus::Succeeded, $result->status);
        $this->assertSame([
            'POST /v1/actions/uploads',
            'PUT /v1/actions/uploads/u-1/parts/0',
            'PUT /v1/actions/uploads/u-1/parts/1',
            'PUT /v1/actions/uploads/u-1/parts/1',
            'GET /v1/actions/public-key',
            'POST /v1/actions',
        ], $this->requests());
        $this->assertSame(['size_bytes' => strlen($content)], json_decode((string) $this->history[0]['request']->getBody(), true));
        $this->assertSame('application/octet-stream', $this->history[1]['request']->getHeaderLine('Content-Type'));

        $sealed = $this->opened(5);
        $this->assertSame(['https://claims.example'], $sealed['origins']);
        $this->assertArrayNotHasKey('secrets', $sealed);
        $file = $sealed['files']['report'];
        $this->assertSame(['upload_id' => 'u-1', 'name' => 'jegyzőkönyv.pdf', 'mime_type' => 'application/pdf', 'size_bytes' => strlen($content), 'sha256' => hash('sha256', $content)], array_diff_key($file, ['key' => 1]));

        $plain = '';
        foreach ([1, 3] as $i => $request) {
            $part = (string) $this->history[$request]['request']->getBody();
            $this->assertStringNotContainsString('Kiss Anna', $part);
            $plain .= sodium_crypto_aead_chacha20poly1305_ietf_decrypt($part, "scrappy action upload v1:{$i}/2", str_repeat("\0", 8).pack('N', $i), base64_decode($file['key']));
        }
        $this->assertSame(hash('sha256', $content), hash('sha256', $plain));
        $this->assertStringNotContainsString('report.pdf', (string) $this->history[5]['request']->getBody());
    }

    public function test_after_a_key_rotation_the_file_is_not_sent_again(): void
    {
        $this->created(1);
        $this->reply(200, ['stored' => true]);
        $this->key(sodium_crypto_box_publickey(sodium_crypto_box_keypair()));
        $this->reply(400, ['error' => 'invalid_secrets', 'message' => 'secrets_sealed: cannot be opened with any current Scrappy key']);
        $this->key();
        $this->reply(202, ['action_id' => 'a1', 'status' => 'queued']);

        $this->actions()->submit(spec: self::SPEC, secrets: ['password' => 'p'], files: ['report' => new UploadFile('a.pdf', 'application/pdf', 'x')]);

        $sealed = $this->opened(5);
        $this->assertSame('u-1', $sealed['files']['report']['upload_id']);
        $this->assertSame(['password' => 'p'], $sealed['secrets']);
    }

    public function test_a_bad_file_is_refused_before_anything_is_sent(): void
    {
        foreach ([['a.pdf', ''], ['dir/a.pdf', 'x'], ['', 'x'], ['a.pdf', str_repeat('x', UploadFile::MAX_BYTES + 1)]] as [$name, $content]) {
            try {
                new UploadFile($name, 'application/pdf', $content);
                $this->fail('accepted');
            } catch (ScrappyException $e) {
                $this->assertSame('invalid_file', $e->errorCode());
            }
        }
        try {
            $this->actions()->run(spec: self::SPEC, files: ['Bad-Name' => new UploadFile('a.pdf', 'application/pdf', 'x')]);
            $this->fail('accepted');
        } catch (ScrappyException $e) {
            $this->assertSame('invalid_file', $e->errorCode());
        }
        $this->assertSame([], $this->history);
        $this->assertStringNotContainsString('titok', print_r(new UploadFile('a.pdf', 'application/pdf', 'titok'), true));
    }

    public function test_a_used_action_key_with_files_follows_the_earlier_job(): void
    {
        $this->created(1);
        $this->reply(200, ['stored' => true]);
        $this->key();
        $this->reply(409, ['error' => 'action_key_used', 'message' => 'used', 'action' => ['action_id' => 'a0', 'status' => 'succeeded']]);

        $this->assertSame('a0', $this->actions()->run(spec: self::SPEC, actionKey: 'k', files: ['report' => new UploadFile('a.pdf', 'application/pdf', 'x')])->id);
    }
}

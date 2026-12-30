<?php

declare(strict_types=1);

namespace Scrappy\Resources;

use Closure;
use Scrappy\Exceptions\ScrappyException;
use Scrappy\Http\Client;
use Scrappy\Models\ActionResult;
use Scrappy\Models\ActionStatus;
use Scrappy\Models\UploadFile;

/**
 * Action jobs: steps a Scrappy worker runs in a real browser that may
 * change something on a site (log in, add to cart, place an order), at
 * most once.
 *
 *     $result = Scrappy::actions()->run(
 *         spec: $orderSpec,
 *         params: ['product_id' => 123, 'quantity' => 2],
 *         secrets: ['username' => config('services.shop.username'), 'password' => config('services.shop.password')],
 *         session: 'shop-account',
 *         actionKey: "po-{$po->id}",
 *     );
 *
 * Secrets are sealed here, to Scrappy's public key (libsodium sealed
 * box), before anything leaves the process: only Scrappy can open them,
 * they only go to the sealed origins (by default the spec's origin) and
 * Scrappy keeps them only while the job runs. `session` names the
 * browser session to continue (its cookies carry the login over); one
 * job runs per session at a time.
 *
 * `files` are what the spec's `upload` steps put into file fields
 * (`{{files.<name>}}`). Each is encrypted here with a key of its own and
 * uploaded; the key travels sealed, with the secrets. Scrappy deletes
 * them when the job ends.
 */
class Actions
{
    /** Longest ?wait= Scrappy holds a request. */
    public const MAX_WAIT_SECONDS = 25;

    /** A running job is given up by Scrappy this long after its timeout. */
    private const LEASE_GRACE_SECONDS = 30;

    /** Plain bytes per uploaded part (Scrappy's part size). */
    private const PART_BYTES = 8 * 1024 * 1024;

    /** @var array{key_id: string, public_key: string}|null */
    private ?array $publicKey = null;

    /** @var Closure(): int */
    private readonly Closure $clock;

    /**
     * @param  (Closure(): int)|null  $clock  current unix time (tests)
     */
    public function __construct(private readonly Client $http, ?Closure $clock = null)
    {
        $this->clock = $clock ?? static fn (): int => time();
    }

    /**
     * Submit and wait for the outcome. Returns a final ActionResult, or
     * one with status Timeout when the job hasn't ended within
     * `waitSeconds` (default: the deadline plus the spec's own timeout,
     * enough for any job that starts in time).
     *
     * With an `actionKey`, calling run() again for the same key never
     * starts a second job while the first is anything but rejected: it
     * waits for (or returns) that one instead.
     *
     * @param  array<string, mixed>  $spec
     * @param  array<string, mixed>  $params
     * @param  array<string, string>  $secrets  what {{secrets.<name>}} refers to
     * @param  list<string>|null  $origins  where the secrets and files may go (default: the spec's origin)
     * @param  array<string, mixed>  $options  extra body fields: priority, webhook_url, client_reference_id, metadata
     * @param  array<string, UploadFile>  $files  what {{files.<name>}} refers to (at most 5)
     */
    public function run(
        array $spec,
        array $params = [],
        array $secrets = [],
        ?array $origins = null,
        ?string $session = null,
        ?string $actionKey = null,
        int $deadlineSeconds = 120,
        bool $dryRun = false,
        array $options = [],
        ?int $waitSeconds = null,
        array $files = [],
    ): ActionResult {
        $sealed = $this->upload($files);
        $budget = $waitSeconds
            ?? $deadlineSeconds + (int) ($spec['timeout_seconds'] ?? 120) + self::LEASE_GRACE_SECONDS;
        $until = ($this->clock)() + max(0, $budget);

        $body = $this->body($spec, $params, $secrets, $origins, $session, $actionKey, $deadlineSeconds, $dryRun, $options, $sealed);
        try {
            $result = $this->post($body, $secrets, $origins, $spec, $sealed, $this->waitFor($until));
        } catch (ScrappyException $e) {
            // Same key, an earlier job that wasn't rejected: follow that one.
            $earlier = $e->errorCode() === 'action_key_used' ? ($e->payload()['action'] ?? null) : null;
            if (! is_array($earlier)) {
                throw $e;
            }
            $result = ActionResult::fromArray($earlier);
        }

        while (! $result->status->isFinal() && ($this->clock)() < $until) {
            $result = $this->get($result->id, $this->waitFor($until));
        }

        return $result->status->isFinal() ? $result : $result->asTimeout();
    }

    /**
     * Submit without waiting (or waiting up to `wait` seconds, ≤ 25).
     * Same arguments as run().
     *
     * @param  array<string, mixed>  $spec
     * @param  array<string, mixed>  $params
     * @param  array<string, string>  $secrets
     * @param  list<string>|null  $origins
     * @param  array<string, mixed>  $options
     * @param  array<string, UploadFile>  $files
     */
    public function submit(
        array $spec,
        array $params = [],
        array $secrets = [],
        ?array $origins = null,
        ?string $session = null,
        ?string $actionKey = null,
        int $deadlineSeconds = 120,
        bool $dryRun = false,
        array $options = [],
        int $wait = 0,
        array $files = [],
    ): ActionResult {
        $sealed = $this->upload($files);
        $body = $this->body($spec, $params, $secrets, $origins, $session, $actionKey, $deadlineSeconds, $dryRun, $options, $sealed);

        try {
            return $this->post($body, $secrets, $origins, $spec, $sealed, min(max(0, $wait), self::MAX_WAIT_SECONDS));
        } catch (ScrappyException $e) {
            // Sent twice after a gateway error: the first one got through
            // and this is its job, not a failure.
            $own = $this->http->repeated() && $e->errorCode() === 'action_key_used' ? ($e->payload()['action'] ?? null) : null;
            if (! is_array($own)) {
                throw $e;
            }

            return ActionResult::fromArray($own);
        }
    }

    /** The job now; with `wait` (≤ 25 s), as soon as it ends within that. */
    public function get(string $id, int $wait = 0): ActionResult
    {
        $wait = min(max(0, $wait), self::MAX_WAIT_SECONDS);
        $body = $this->http->get("/v1/actions/{$id}", $wait > 0 ? ['wait' => $wait] : [], $this->timeoutFor($wait));

        return ActionResult::fromArray($body);
    }

    /** Wait up to `seconds` for a job to end; Timeout if it didn't. */
    public function wait(string $id, int $seconds): ActionResult
    {
        $until = ($this->clock)() + max(0, $seconds);
        do {
            $result = $this->get($id, $this->waitFor($until));
        } while (! $result->status->isFinal() && ($this->clock)() < $until);

        return $result->status->isFinal() ? $result : $result->asTimeout();
    }

    /** Cancel: a queued job ends as rejected; a running one starts no further mutating step. */
    public function cancel(string $id): ActionResult
    {
        return ActionResult::fromArray($this->http->delete("/v1/actions/{$id}"));
    }

    /**
     * Download a file a fetch step stored (ActionResult::$files) into
     * `$targetPath`, streamed, never held in memory. The size and sha256
     * are checked; on any error it throws and leaves no partial file (an
     * existing file at the path is kept as it was). Scrappy answers 404
     * (NotFoundException) for another API key's job and 410 `file_expired`
     * after the file's retention (at most 7 days).
     */
    public function downloadFile(string $actionId, string $fileId, string $targetPath): void
    {
        $this->http->download('/v1/actions/'.rawurlencode($actionId).'/files/'.rawurlencode($fileId), $targetPath);
    }

    /**
     * Download the page as it was when the job ended (PNG, fields holding
     * a secret covered) into `$targetPath`, checked like downloadFile().
     * Kept when the job did not succeed, ran dry or changed something;
     * NotFoundException when there is none. It arrives just after the job
     * ended: on a NotFoundException right then, try again in a few seconds.
     */
    public function downloadScreenshot(string $actionId, string $targetPath): void
    {
        $this->http->download('/v1/actions/'.rawurlencode($actionId).'/screenshot', $targetPath);
    }

    /** Log a session out: its next job starts with a fresh browser. */
    public function logout(string $session): void
    {
        $this->http->delete('/v1/actions/sessions/'.rawurlencode($session));
    }

    /**
     * Seal secrets for `secrets_sealed`: only Scrappy can open the result.
     *
     * @param  array<string, string>  $secrets
     * @param  list<string>  $origins
     * @param  array<string, array<string, mixed>>  $files  the uploaded files' names, types and keys
     */
    public function seal(array $secrets, array $origins, array $files = []): string
    {
        $this->needsSodium();
        $key = base64_decode($this->publicKey()['public_key'], true);
        if ($key === false || strlen($key) !== SODIUM_CRYPTO_BOX_PUBLICKEYBYTES) {
            throw new ScrappyException('Scrappy returned an unusable public key.', 'malformed_response');
        }
        $content = ['origins' => array_values($origins)]
            + ($secrets !== [] ? ['secrets' => $secrets] : [])
            + ($files !== [] ? ['files' => $files] : []);
        $content = json_encode($content, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        return base64_encode(sodium_crypto_box_seal($content, $key));
    }

    /**
     * The public key secrets are sealed to, fetched once per instance.
     *
     * @return array{key_id: string, public_key: string}
     */
    public function publicKey(bool $refresh = false): array
    {
        if ($this->publicKey === null || $refresh) {
            $body = $this->http->get('/v1/actions/public-key');
            $this->publicKey = ['key_id' => (string) ($body['key_id'] ?? ''), 'public_key' => (string) ($body['public_key'] ?? '')];
        }

        return $this->publicKey;
    }

    /**
     * @param  array<string, mixed>  $spec
     * @param  array<string, mixed>  $params
     * @param  array<string, string>  $secrets
     * @param  list<string>|null  $origins
     * @param  array<string, mixed>  $options
     * @param  array<string, array<string, mixed>>  $files
     * @return array<string, mixed>
     */
    private function body(
        array $spec,
        array $params,
        array $secrets,
        ?array $origins,
        ?string $session,
        ?string $actionKey,
        int $deadlineSeconds,
        bool $dryRun,
        array $options,
        array $files,
    ): array {
        $body = $options + [
            'spec' => $spec,
            'deadline_seconds' => $deadlineSeconds,
            'dry_run' => $dryRun,
        ];
        if ($params !== []) {
            $body['params'] = $params;
        }
        if ($session !== null) {
            $body['session'] = $session;
        }
        if ($actionKey !== null) {
            $body['action_key'] = $actionKey;
        }
        if ($secrets !== [] || $files !== []) {
            $body['secrets_sealed'] = $this->seal($secrets, $origins ?? $this->specOrigins($spec), $files);
        }

        return $body;
    }

    /**
     * POST, sealing again with a fresh key once if Scrappy rotated its key.
     *
     * @param  array<string, mixed>  $body
     * @param  array<string, string>  $secrets
     * @param  list<string>|null  $origins
     * @param  array<string, mixed>  $spec
     * @param  array<string, array<string, mixed>>  $files
     */
    private function post(array $body, array $secrets, ?array $origins, array $spec, array $files, int $wait): ActionResult
    {
        $path = '/v1/actions'.($wait > 0 ? '?wait='.$wait : '');
        try {
            return ActionResult::fromArray($this->http->post($path, $body, [], $this->timeoutFor($wait)));
        } catch (ScrappyException $e) {
            if (! isset($body['secrets_sealed']) || $e->errorCode() !== 'invalid_secrets' || ! str_contains($e->getMessage(), 'cannot be opened')) {
                throw $e;
            }
            $this->publicKey(refresh: true);
            $body['secrets_sealed'] = $this->seal($secrets, $origins ?? $this->specOrigins($spec), $files);

            return ActionResult::fromArray($this->http->post($path, $body, [], $this->timeoutFor($wait)));
        }
    }

    /**
     * Encrypt each file with a fresh key and upload it in parts:
     * ChaCha20-Poly1305 (IETF), nonce = the part's index, the part's place
     * authenticated. Returns what is sealed about them.
     *
     * @param  array<string, UploadFile>  $files
     * @return array<string, array<string, mixed>>
     */
    private function upload(array $files): array
    {
        $sealed = [];
        if ($files === []) {
            return $sealed;
        }
        $this->needsSodium();
        // All checked before the first byte is sent.
        foreach ($files as $name => $file) {
            if (! $file instanceof UploadFile || preg_match('/^[a-z][a-z0-9_]{0,63}$/', (string) $name) !== 1) {
                throw new ScrappyException('files: a map of names (a-z, 0-9, _) to Scrappy\\Models\\UploadFile.', 'invalid_file');
            }
        }
        foreach ($files as $name => $file) {
            $size = strlen($file->content);
            $parts = intdiv($size + self::PART_BYTES - 1, self::PART_BYTES);
            $created = $this->http->post('/v1/actions/uploads', ['size_bytes' => $size]);
            $id = (string) ($created['upload_id'] ?? '');
            if ($id === '' || ($created['parts'] ?? null) !== $parts || ($created['part_bytes'] ?? null) !== self::PART_BYTES) {
                throw new ScrappyException('Scrappy answered an upload in a way this SDK version does not know.', 'malformed_response');
            }
            $key = random_bytes(SODIUM_CRYPTO_AEAD_CHACHA20POLY1305_IETF_KEYBYTES);
            for ($i = 0; $i < $parts; $i++) {
                $this->http->putBytes('/v1/actions/uploads/'.rawurlencode($id)."/parts/{$i}", sodium_crypto_aead_chacha20poly1305_ietf_encrypt(
                    substr($file->content, $i * self::PART_BYTES, self::PART_BYTES),
                    "scrappy action upload v1:{$i}/{$parts}",
                    str_repeat("\0", 8).pack('N', $i),
                    $key,
                ));
            }
            $sealed[$name] = [
                'upload_id' => $id,
                'name' => $file->name,
                'mime_type' => $file->mimeType,
                'size_bytes' => $size,
                'sha256' => hash('sha256', $file->content),
                'key' => base64_encode($key),
            ];
        }

        return $sealed;
    }

    private function needsSodium(): void
    {
        if (! function_exists('sodium_crypto_box_seal')) {
            throw new ScrappyException('Secrets and files need the PHP sodium extension (ext-sodium).', 'config_error');
        }
    }

    /** @param array<string, mixed> $spec  @return list<string> */
    private function specOrigins(array $spec): array
    {
        $parts = parse_url((string) ($spec['origin'] ?? ''));
        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            throw new ScrappyException("The spec's origin is not a URL: pass origins for the secrets.", 'invalid_request');
        }

        return [$parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '')];
    }

    private function waitFor(int $until): int
    {
        return max(0, min(self::MAX_WAIT_SECONDS, $until - ($this->clock)()));
    }

    /** The HTTP timeout for a request Scrappy may hold `wait` seconds. */
    private function timeoutFor(int $wait): ?int
    {
        return $wait > 0 ? $wait + 15 : null;
    }
}

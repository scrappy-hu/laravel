# Scrappy SDK for Laravel

Submit web-scraping jobs and verify webhooks against
[api.scrappy.hu](https://scrappy.hu) from any Laravel 9 / 10 / 11 / 12 app.

Requires PHP 8.1+ (the SDK uses `readonly` properties for typed
response objects, which Laravel 9 + PHP 8.0 doesn't support — bump
PHP to 8.1+ and you're fine on any Laravel 9.x).

```bash
composer require scrappy-hu/laravel
```

## Installation

```bash
composer require scrappy-hu/laravel
php artisan vendor:publish --tag=scrappy-config
```

Then in `.env`:

```
SCRAPPY_API_KEY=sk_live_...
SCRAPPY_WEBHOOK_SECRET=...
```

Both come from <https://scrappy.hu/dashboard/api-keys>: the API key, and
under **Webhook** the key's signing secret (*Create a key-level secret*,
shown once). Every job of the key is signed with that one secret.

The `ScrappyServiceProvider` is auto-registered via package discovery,
and the `Scrappy` facade is wired up.

## Receive results by webhook

Register the receiver once, e.g. in `routes/api.php`:

```php
Route::scrappyWebhook('scrappy/webhook'); // POST, named `scrappy.webhook`
```

It verifies `X-Scrappy-Signature` with `SCRAPPY_WEBHOOK_SECRET` (401 if it
doesn't match), answers 200 at once, and dispatches an event:

| Event | When |
|---|---|
| `Scrappy\Events\JobCompleted` | the page answered; `$e->webhook->result` holds it (check `->httpStatus`, a 404 completes too) |
| `Scrappy\Events\JobFailed` | no usable answer (timeout, crash, a bot wall on every attempt); `$e->webhook->error` says why |
| `Scrappy\Events\WebhookTestReceived` | a test delivery from `Scrappy::webhooks()->test()` |

Listen with a queued listener, so the receiver answers Scrappy quickly:

```php
use Illuminate\Contracts\Queue\ShouldQueue;
use Scrappy\Events\JobCompleted;

final class StoreScrapedProduct implements ShouldQueue
{
    public function handle(JobCompleted $event): void
    {
        $webhook = $event->webhook;
        $product = Product::find($webhook->clientReferenceId); // your id, sent back
        $product?->applyScrape($webhook->result->html, $webhook->result->httpStatus);
    }
}
```

Scrappy retries a delivery that doesn't get a 2xx (after 1 min, 5 min,
30 min, 2 h and 6 h), so a delivery can arrive more than once: keep
listeners idempotent.

The route sits outside the CSRF check (Scrappy signs instead). Put it
behind no auth middleware: the signature is the authentication.

## Submit jobs

```php
use Scrappy\Facades\Scrappy;

// Many at once: POST /v1/jobs/batch, 100 per request, in order.
$created = Scrappy::jobs()->createMany(
    $products->map(fn ($p) => [
        'url' => $p->url,
        'client_reference_id' => (string) $p->id, // comes back in the webhook
        'priority' => 'low',                      // bulk refresh: behind on-demand jobs
        'webhook_url' => route('scrappy.webhook'),
        'options' => [
            'wait_until' => 'domcontentloaded',
            'block_trackers' => true,
        ],
    ])->all(),
    idempotencyKey: 'feed-198-'.today()->toDateString(), // safe to retry the whole call
);

// One job:
$job = Scrappy::jobs()->create(['url' => 'https://example.com', 'webhook_url' => route('scrappy.webhook')]);
```

Set the key's default webhook URL in the dashboard and you can leave out
`webhook_url`.

## Run an action (preview)

An action job runs steps in a real browser on a Scrappy worker (log in, add to cart, place an order), **at most once**. The spec format is in Scrappy's [ACTIONS.md](https://github.com/xupegroup/scrappy/blob/main/docs/ACTIONS.md). Your plan needs action jobs enabled.

```php
use Scrappy\Facades\Scrappy;
use Scrappy\Models\ActionStatus;

$result = Scrappy::actions()->run(
    spec: $orderSpec,                           // array: origin, steps, output …
    params: ['product_id' => 123, 'quantity' => 2, 'max_net_price' => 15000],
    secrets: [                                  // what {{secrets.*}} refers to
        'username' => config('services.shop.username'),
        'password' => config('services.shop.password'),
    ],
    session: 'shop-account',                    // continue this browser session (stays logged in)
    actionKey: "po-{$po->id}",                  // never runs twice for the same key
    deadlineSeconds: 120,                       // must start by then; no change starts after it
);

match ($result->status) {
    ActionStatus::Succeeded => $po->markOrdered($result->output['order_id']),
    ActionStatus::Rejected  => $po->markRejected($result->message),   // nothing changed: safe to retry
    ActionStatus::Partial   => $po->needsManualCleanup($result),      // something changed and stayed
    ActionStatus::Uncertain,
    ActionStatus::Timeout   => $po->needsVerification($result),       // NEVER resubmit automatically
    default                 => null,
};
```

- **Secrets never leave your app in the clear.** `run()` seals them to Scrappy's public key (libsodium sealed box, `ext-sodium`) before sending: in your queue, logs and Scrappy's database they are ciphertext, and Scrappy keeps them only while the job runs. They are only typed on or sent to `origins` (default: the spec's origin; pass `origins:` for more).
- **`session`** is your name for the browser session: the first job creates it, its cookies carry the login to the next job, and one job runs per session at a time (one account's cart is never in two jobs). `Scrappy::actions()->logout('shop-account')` starts it fresh.
- **`actionKey`**: calling `run()` again with the same key never starts a second job while the first is anything but rejected; it waits for (or returns) that one.
- **Waiting**: `run()` holds `?wait=` requests until the job ends, by default up to the deadline plus the spec's `timeout_seconds`. Pass `waitSeconds:` to wait less; you then get `Timeout`, and `$result->mutationStarted` says whether to treat it as uncertain. The final outcome also arrives by webhook (below).
- **Dry run**: `dryRun: true` runs everything up to the first step that would change something and stops (`Rejected`, reason `dry_run`); `$result->dryRunResult` says whether that step's element was found. Start every new spec with it.
- Without waiting: `submit(...)` (same arguments), then `get($id, wait: 25)`, `wait($id, $seconds)`, `cancel($id)`.

### Upload files

An `upload` step puts a file into a file field (`input[type=file]`, hidden or not). Pass the file to `run()` and refer to it in the spec:

```php
use Scrappy\Models\UploadFile;

$result = Scrappy::actions()->run(
    spec: [
        // ...
        'steps' => [
            ['id' => 'open', 'type' => 'navigate', 'url' => '/claim'],
            ['id' => 'choose', 'type' => 'upload', 'selector' => 'input[type=file]', 'file' => '{{files.report}}'],
            ['id' => 'send', 'type' => 'click', 'selector' => "button:has-text('Feltölt')", 'mutating' => true,
                'confirm' => ['selector' => '.upload-done']],
        ],
    ],
    files: ['report' => new UploadFile('jegyzokonyv.pdf', 'application/pdf', $pdfBytes)],
);
```

- At most 30 MB per file, 5 files per job. `UploadFile::fromPath($path, $mimeType)` reads one from disk.
- Protected like the secrets: each file is encrypted in your app with a key of its own, the key is sealed to Scrappy's public key, the file is only given to pages on `origins`, and Scrappy deletes it when the job ends.
- If the site uploads as soon as the file is chosen, mark the `upload` step itself `mutating` with a `confirm`.

### See where it ended

When an outcome is `Uncertain`, the result says where the page was, and the screenshot shows it:

```php
if ($result->needsVerification()) {
    logger()->warning("{$result->failedStep}: ended at {$result->finalUrl}, see {$result->dashboardUrl}");
    Scrappy::actions()->downloadScreenshot($result->id, storage_path("app/actions/{$result->id}.png"));
}
```

`$result->pageText` has the page's visible text when the site refused a step or nothing confirmed it. If the site can say no, describe that in the step, and the outcome is `Rejected` with your own reason instead of `Uncertain`:

```php
'not_applied_if' => ['selector' => 'text=This parcel number already exists', 'reason' => 'already_exists'],
// …
if ($result->reason === 'already_exists') { /* $result->message quotes the page */ }
```

`Rejected` means nothing changed, so `safeToRetry()` is true; submitting the same data again would be refused again.

The screenshot arrives just after the job ended: `downloadScreenshot()` throws `NotFoundException` until then (and when there is none), so call it from a queued job with a few seconds' delay.

### Download files

A `fetch` step with `"response": "file"` downloads a file (a picture) and Scrappy stores it for up to 7 days. `$result->files` lists every stored file, **whatever the outcome**: when a later step failed, the earlier files are still there, and `stepId` says which step each came from. `downloadFile()` streams it to disk (never into memory), checks its size and sha256, and on any error throws and leaves no partial file.

```php
$spec = [
    'version' => 1,
    'origin' => 'https://i.shop.example',
    'steps' => array_map(fn (int $i, string $url) => [
        'id' => "photo{$i}", 'type' => 'fetch', 'url' => $url,
        'response' => 'file', 'save_as' => "photo{$i}",
        'max_bytes' => 10 * 1024 * 1024,                     // default 10 MB, at most 15 MB
        'accept' => ['image/jpeg', 'image/png', 'image/webp'], // decided by the bytes, not the header
    ], array_keys($urls), $urls),
];

$result = Scrappy::actions()->run(spec: $spec, session: 'shop-account');

foreach ($result->files as $file) {                          // Scrappy\Models\ActionFile
    $path = storage_path("app/returns/{$return->id}/{$file->stepId}.".explode('/', $file->contentType)[1]);
    Scrappy::actions()->downloadFile($result->id, $file->fileId, $path);
}

if ($result->status !== ActionStatus::Succeeded) {
    logger()->warning("Return {$return->id}: {$result->failedStep} failed ({$result->reason})");
}
```

A failed file step has `reason` `file_too_large`, `file_type_not_allowed`, `unexpected_status`, `fetch_blocked`, `file_upload_failed` or `too_many_files`. `downloadFile()` throws `NotFoundException` for a job of another API key, `ScrappyException` with `errorCode()` `file_expired` (410) after the file was deleted, and `checksum_mismatch` / `download_incomplete` if the bytes did not arrive whole.

With `Route::scrappyWebhook()`, every ending also dispatches `Scrappy\Events\ActionCompleted` (`$event->action` is the `ActionResult`), and `ActionReconciled` when a late worker report settles an uncertain job.

## Read a job

Results also stay readable for 24 hours after a job ends:

```php
$job = Scrappy::jobs()->get($jobId);

if ($job->status === 'completed') {
    $status = $job->result?->httpStatus;
    $html = $job->result?->html;
}
```

## Verify a webhook yourself

`Route::scrappyWebhook()` does this for you. For a hand-written receiver:

```php
if (! Scrappy::webhooks()->verify($request->getContent(), $request->header('X-Scrappy-Signature'))) {
    abort(401);
}
$event = Scrappy::webhooks()->parse($request->getContent()); // Scrappy\Models\WebhookEvent
```

Pass the **raw** body (`$request->getContent()`): re-encoding the JSON
changes the bytes and breaks the HMAC.

## Test your webhook receiver

```php
$result = Scrappy::webhooks()->test(); // the key's webhook URL, or pass one
// $result['delivered'] === true, $result['response_status'] === 200
```

The test delivery is signed with your key's secret, so it exercises the
same verification as real deliveries (and fires `WebhookTestReceived`).

## Upgrading from 0.1

- Webhooks are verified with one key-level secret (`SCRAPPY_WEBHOOK_SECRET`)
  instead of a secret stored per job. Create it in the dashboard first;
  `verify()` throws a `ScrappyException` (`config_error`) without one.
- `Route::scrappyWebhook()` replaces a hand-written receiver.
- `Scrappy::jobs()->createMany()` submits batches.
- `JobCreated::$webhookSecretSource` and `JobResult::$outcome` are new.

## Account snapshot

```php
$snap = Scrappy::me()->get();

echo $snap->planName();             // 'Pro'
echo $snap->monthlyUsed();          // 1234
echo $snap->monthlyRemaining();     // 8766
```

## Errors

Every non-2xx response throws a typed exception you can pattern-match. When no response came back at all (timeout, connection error, DNS), the SDK throws `NetworkException`; when a gateway answered instead of Scrappy (502–504, 520–524, usually for seconds during a restart), its subclass `GatewayException`. Every exception extends `ScrappyException`:

```php
use Scrappy\Exceptions\{
    ScrappyException,
    AuthenticationException,
    RateLimitException,
    QuotaExceededException,
    ValidationException,
    NotFoundException,
    NetworkException,
};

try {
    Scrappy::jobs()->create(['url' => 'https://example.com']);
} catch (RateLimitException $e) {
    sleep($e->retryAfterSeconds());
    // retry…
} catch (QuotaExceededException $e) {
    // surface upgrade CTA to the user
    return redirect($e->upgradeUrl());
} catch (ValidationException $e) {
    foreach ($e->fieldErrors() as $field => $errors) {
        // render errors next to the form field
    }
} catch (AuthenticationException) {
    abort(500, 'Scrappy api key is missing or invalid');
} catch (NetworkException $e) {
    // Scrappy could not be reached (timeout, connection, DNS, 502 …): try again later,
    // with the same idempotency key. $e->statusCode() is 0 or the gateway's status
    $this->release(30);
} catch (ScrappyException $e) {
    Log::error('scrappy', [
        'code' => $e->errorCode(),
        'status' => $e->statusCode(),
        'payload' => $e->payload(),
    ]);
    throw $e;
}
```

The SDK already repeats such a request by itself, twice at most (after 0.5 and 1.5 s) and within the call's timeout: GET, DELETE and downloads always, a POST only with an `idempotencyKey` or `actionKey`. Without one a repeat could create a second job, so pass one wherever you can.

## Configuration

`config/scrappy.php` (after `vendor:publish`):

| Key                       | Env var                  | Default                     | Notes |
|---------------------------|--------------------------|-----------------------------|-------|
| `api_key`                 | `SCRAPPY_API_KEY`        | —                           | Required. |
| `timeout`                 | `SCRAPPY_TIMEOUT`        | `30`                        | Per-call HTTP timeout (seconds). |
| `retries`                 | `SCRAPPY_RETRIES`        | `2`                         | Repeats after a transient error, where safe (see Errors). `0` turns it off. |
| `webhook_secret`          | `SCRAPPY_WEBHOOK_SECRET` | —                           | The key's webhook signing secret (dashboard → API keys → Webhook). Required for receiving webhooks. |
| `replay_window_seconds`   | —                        | `300`                       | Reject signatures older than this. |

The base URL is intentionally not configurable from Laravel — every
Laravel-driven instance points at `https://api.scrappy.hu`. Plain-PHP
users can still override it via the `Scrappy` constructor for tests
or unusual self-hosted setups.

## Plain PHP usage

The package works outside Laravel too — instantiate the client directly:

```php
$scrappy = new \Scrappy\Scrappy(
    apiKey: getenv('SCRAPPY_API_KEY'),
);
$job = $scrappy->jobs()->create(['url' => 'https://example.com']);
```

## Testing your own code

The SDK throws on api errors instead of returning bad data, which makes
mocking straightforward:

```php
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;

$handler = new MockHandler([
    new Response(201, [], json_encode([
        'job_id' => 'test-id',
        'status' => 'queued',
        'created_at' => '2026-05-08T10:00:00Z',
    ])),
]);
$scrappy = new \Scrappy\Scrappy('sk_live_test', guzzle: new Client([
    'handler' => HandlerStack::create($handler),
    'base_uri' => 'https://api.scrappy.hu/',
]));
```

## API reference

Full reference + interactive API explorer:

- <https://scrappy.hu/docs> — long-form reference
- <https://scrappy.hu/docs/api> — interactive (Scalar)
- <https://scrappy.hu/openapi.json> — OpenAPI 3.1 spec (machine-readable)

## Versioning

This SDK follows semver. Breaking changes go in major versions; new
methods + bug fixes go in minors / patches. Tracked at
<https://github.com/scrappy-hu/laravel/releases>.

## License

[MIT](LICENSE).

# Changelog

## 0.7.0

- `ActionResult::$pageText`: the page's visible text when the site refused a step or nothing confirmed it, else null. The last constructor argument, with a default. A step's `not_applied_if` can name its own `reason`, which arrives in `$reason`; `$message` quotes the refusal found.

## 0.6.0

- `ActionResult::$finalUrl` (the address the page was at when the job ended) and `$dashboardUrl` (the job in the Scrappy dashboard, with its screenshots and trace). Null while the job runs, or from an API that doesn't send them. They are the last constructor arguments and have defaults, so existing `new ActionResult(...)` calls keep working.
- `Scrappy::actions()->downloadScreenshot(string $actionId, string $targetPath): void` downloads the page as it was at the end (PNG). `NotFoundException` when there is none.

## 0.5.1

- `Scrappy\Exceptions\GatewayException` (extends `NetworkException`): thrown for 502, 503, 504 and Cloudflare's 520–524, whatever the body, by JSON calls and `downloadFile()`. A `catch (NetworkException)` now handles these too; until now they were a `ScrappyException` with `malformed_response` or the body's own error code. `errorCode()` is `gateway_error`, `statusCode()` and `getCode()` are the HTTP status. The message starts like every `NetworkException`'s. Other statuses are unchanged.
- Transient errors (`NetworkException`, `GatewayException`) are retried, at most twice, after 0.5 and 1.5 s: GET, DELETE and downloads always, POST only with an idempotency key or an action key. All attempts together stay within the timeout, or within the wait of a `wait` request. New setting `retries` / `SCRAPPY_RETRIES` (`0`: off), and `retries:` on the `Scrappy` constructor.
- If your tests mock a network error on a GET, pass `retries: 0` or queue an answer for each attempt.

## 0.5.0

- `Scrappy::actions()->run(files: ['invoice' => new UploadFile($name, $mimeType, $content)])` (also on `submit()`): files for a spec's `upload` steps, referred to as `{{files.invoice}}`. At most 30 MB each, 5 per job. Each file is encrypted in the SDK with a fresh key and uploaded; its key, name and type are sealed with the secrets, and Scrappy deletes the file when the job ends. `UploadFile::fromPath()` reads one from disk. `files` is the last argument, so existing calls keep working.
- `Client::putBytes()`; `seal()` takes an optional third argument.
- README: uploading files.

## 0.4.0

- `Scrappy::actions()->downloadFile(string $actionId, string $fileId, string $targetPath): void` downloads a file an action job's fetch step stored (`response: "file"`). It streams into a temporary file next to the target (never into memory), checks the size and the `X-Scrappy-Sha256` checksum, then renames it into place. On any error it throws and leaves no partial file, and an existing file at the target stays as it was. `NotFoundException` for another API key's job; `ScrappyException` with `file_expired` (410) after the retention (at most 7 days), `checksum_mismatch` / `download_incomplete` for a broken transfer, `download_failed` for an unwritable directory; `NetworkException` as before.
- `ActionResult::$files` (`list<Scrappy\Models\ActionFile>`: `fileId`, `stepId`, `contentType`, `sizeBytes`, `sha256`, `expiresAt`) lists every stored file whatever the outcome, and `ActionResult::file($stepId)` finds one. The webhook events' `ActionResult` carries it too. It is the last constructor argument and has a default, so existing `new ActionResult(...)` calls keep working.
- README: downloading files.

## 0.3.2

- `Scrappy\Exceptions\NetworkException` (extends `ScrappyException`): thrown when no HTTP response came back from the Scrappy API (connection error, timeout, DNS, dropped connection). Catch it by class instead of matching the message. The message (`Network error talking to …`), `errorCode()` (`network_error`), `statusCode()` (`0`) and the original Guzzle exception as `getPrevious()` are unchanged, and existing `catch (ScrappyException)` blocks still catch it. Errors that come with an HTTP response (4xx, 5xx) are unaffected.
- The `User-Agent` header reports the right SDK version again (it still said 0.3.0 in 0.3.1).

## 0.3.1

- Laravel 13 support: `illuminate/contracts` and `illuminate/support` accept `^13.0`; dev dependencies `orchestra/testbench` `^11.0`, `phpunit/phpunit` `^12.0`. No code changes. Tested on Laravel 13 (testbench 11, PHPUnit 12) and Laravel 12.

## 0.3.0

- `Scrappy::actions()`: action jobs (preview). `run()` submits and waits for the outcome (`ActionResult` with an `ActionStatus` enum: Succeeded, Rejected, Partial, Uncertain, Timeout); `submit()`, `get()`, `wait()`, `cancel()`, `logout()`.
- Secrets are sealed to Scrappy's public key in the SDK (`ext-sodium`, libsodium sealed box) before they are sent; the key is fetched once and again after a rotation.
- `session` (continue a named browser session), `actionKey` (never runs twice; a repeat call follows the earlier job), `dryRun`.
- Webhooks: `action.completed` → `Scrappy\Events\ActionCompleted`, `action.reconciled` → `ActionReconciled`; `WebhookEvent::action()`.
- `Client::get()` / `post()` take a per-request timeout.

## 0.2.1

- `SCRAPPY_WEBHOOK_SECRET` is read again: in `config/scrappy.php` the `webhook_secret` key sat inside an unclosed comment block, so `verify()` and `Route::scrappyWebhook()` threw `config_error` unless the secret was set in code. If you published the config, republish it (`php artisan vendor:publish --tag=scrappy-config --force`) or close the comment above `webhook_secret` yourself.

## 0.2.0 — 2026-10-28

Breaking: webhooks are verified with the API key's own signing secret.

- `Route::scrappyWebhook($uri)` registers a ready webhook receiver: it verifies the signature (401 otherwise), answers 200 and dispatches `Scrappy\Events\JobCompleted`, `JobFailed` or `WebhookTestReceived` with a typed `WebhookEvent`.
- `Scrappy::webhooks()->verify($body, $header)` uses `SCRAPPY_WEBHOOK_SECRET` (the key-level secret from the dashboard) and throws a `config_error` without one; `parse()` returns a `WebhookEvent`. `test()` takes an optional URL (default: the key's webhook URL).
- `Scrappy::jobs()->createMany()` submits through `POST /v1/jobs/batch`, 100 per request, with per-chunk idempotency keys.
- `JobCreated::$webhookSecretSource`, `JobResult::$outcome`.
- The `Scrappy` constructor takes `webhookSecret` and an optional Guzzle client (for tests).

## 0.1.1

- Laravel 9 and Testbench 7 support.

## 0.1.0

- First release.

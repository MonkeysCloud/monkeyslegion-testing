# MonKeysLegion Testing

Testing toolkit for the MonKeysLegion framework — HTTP testing DSL, database traits, fake subsystems, and snapshot assertions.

## Features

- **HTTP testing DSL** — `get()`, `post()`, `put()`, `delete()` with fluent assertions
- **TestResponse** — `assertStatus()`, `assertJson()`, `assertJsonPath()`, `assertHeader()`
- **Browser testing** — optional Playwright/Chromium scenarios with a PHP DSL
- **Database traits** — `RefreshDatabase`, `DatabaseTransactions`, `InteractsWithDatabase`; see [parallel database names and isolation](docs/database-isolation.md)
- **Fake subsystems** — queue, mail, events, PSR-20 clock, PSR-16 cache, outbound HTTP, notifications, storage, job dispatch, Sockets broadcasts, and Apex AI
- **Snapshot testing** — `assertMatchesSnapshot()` for view/JSON/XML output
- **Fixture loader** — load test data from JSON/PHP fixture files
- **Pest adapter** — Pest PHP compatibility layer
- **Auth testing** — `actingAs()`, `InteractsWithAuth` trait

## Installation

```bash
composer require --dev monkeyscloud/monkeyslegion-testing
```

## Usage

```php
use MonkeysLegion\Testing\TestCase;
use MonkeysLegion\Testing\Concerns\RefreshDatabase;

final class UserApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_create_user(): void
    {
        $response = $this->post('/api/users', [
            'name' => 'Bob',
            'email' => 'bob@example.com',
        ]);

        $response->assertStatus(201);
        $response->assertJsonPath('data.name', 'Bob');
    }
}
```

### Browser tests with Playwright

Install Node.js 20+ and Playwright in your test project's Node directory, commit the npm lockfile, and install Chromium on the test machine:

```bash
npm install --save-dev playwright
npx playwright install chromium   # add --with-deps on a fresh Linux CI image
```

Start your test app separately and wait for its loopback health endpoint before running PHPUnit. Use a disposable database; a PHPUnit transaction cannot roll back writes on the browser server's separate connection. Each `run()` starts a new Chromium instance and context; cookies persist between steps of a scenario but not across runs.

```php
use MonkeysLegion\Testing\Browser\Browser;

(new Browser('http://127.0.0.1:8080'))
    ->visit('/tasks')
    ->fill('#title', 'Send the report')
    ->click('#save')
    ->waitForVisible('[data-task-saved]')
    ->assertSee('Send the report')
    ->run();
```

`assertSee()` waits for exact visible text (with Playwright's whitespace normalization). After a Live or MonkeysJS update, wait for the specific changed text or an application-provided marker; there is no framework-wide quiescence detector. Step and scenario timeouts are configurable with `stepTimeoutMs` and `runTimeoutMs`. `nodeProject` selects the project with `node_modules/playwright` (default: PHP's current directory). CI can use `npm ci`, then run `npx playwright install --with-deps chromium`. Run the package's own Chromium integration by setting `ML_TEST_PLAYWRIGHT_PROJECT` to that directory.

The runner is for trusted local or staging test apps. `visit()` starts at the configured origin, but the browser can follow redirects and load resources as it normally would. Use fixtures, not production credentials. Failure messages include the step number and action but omit selectors, values and raw browser errors.

### Deterministic clock

Inject `Psr\Clock\ClockInterface` into time-dependent services. In a framework test that uses `MonkeysLegion\Testing\Concerns\FakesServices`, call `fakeClock()` before resolving those services:

```php
$clock = $this->fakeClock(new \DateTimeImmutable('2026-12-17T09:30:00Z'));
// Resolve and exercise the service, then move the clock without sleeping.
$clock->advance(new \DateInterval('PT15M'));
$clock->setNow(new \DateTimeImmutable('2026-12-18T09:30:00Z'));
```

In a standalone unit test, instantiate `MonkeysLegion\Testing\Fakes\ClockFake` directly. Without a starting instant, both forms use the Unix epoch in UTC. Time stays fixed until `advance()` or `setNow()` is called. The fake only affects code using the injected clock; it does not change `time()` or PHP's global clock.

### PSR-16 cache fake

In a test using `MonkeysLegion\Testing\Concerns\FakesServices`, call `fakeCache()` before resolving services that inject `Psr\SimpleCache\CacheInterface`. For a standalone unit test, construct `MonkeysLegion\Testing\Fakes\CacheFake` and inject it directly.

```php
$clock = $this->fakeClock();
$cache = $this->fakeCache($clock);
$cache->set('products.42', ['name' => 'Widget'], ttl: 60);
$cache->assertHas('products.42');

$clock->advance(new \DateInterval('PT60S'));
$cache->assertMissing('products.42');
```

Each instance starts empty and stores serializable values only in memory. A null TTL does not expire; zero or negative TTL removes the entry. Integer TTLs are in seconds, and `DateInterval` is also supported. Without an injected clock, expiration uses the system clock. These helpers do not replace concrete cache clients or cache calls that bypass the container.

### Outbound HTTP fake

Call `fakeHttp()` before resolving consumers of `MonkeysLegion\HttpClient\HttpClient` or its `TransportInterface`. This is separate from the inbound HTTP test DSL and does not intercept PSR-18 clients or other transports created outside these bindings. Pass a `ClientConfig` to preserve settings your test needs, such as the base URL; otherwise the fake client uses defaults.

```php
use MonkeysLegion\HttpClient\DTO\ClientConfig;
use MonkeysLegion\HttpClient\DTO\RequestContext;
use MonkeysLegion\HttpClient\Enum\HttpMethod;

$http = $this->fakeHttp(new ClientConfig(baseUrl: 'https://billing.example.test'));
$http->enqueueJson(['id' => 42], statusCode: 201);

// Resolve and exercise the code that posts the invoice.
$http->assertSent(static fn (RequestContext $request): bool =>
    $request->method === HttpMethod::POST
    && $request->url === 'https://billing.example.test/invoices'
);
$http->assertSentCount(1);
```

`assertSent()` also accepts an exact URL (including the query string), or no argument to match any request. Use `assertNothingSent()` for code that should not call out. `sent()` returns the recorded `RequestContext` objects. Responses are consumed in send order, not matched by URL. A request without a queued response is recorded and throws `LogicException`; the fake never falls back to a live transport. In standalone tests, use `new HttpFake()` from `MonkeysLegion\Testing\Fakes` as the `transport` argument to `HttpClient`.

These helpers and the fakes below are per-instance and opt-in; `fakeAll()` still swaps only queue, mail, and events.

### Queue job property assertions

Use `MonkeysLegion\Testing\Fakes\QueueFake` after calling `$this->fakeQueue()` and exercising the code that dispatches your jobs:

```php
QueueFake::assertPushedWith(SendReceipt::class, [
    'orderId' => static fn (mixed $value): bool => $value === 42,
    'email' => static fn (mixed $value): bool => is_string($value) && str_ends_with($value, '@example.com'),
]);

QueueFake::assertNotPushedWith(SendReceipt::class, [
    'orderId' => static fn (mixed $value): bool => $value === 99,
]);
```

Predicates receive raw values from the recorded `payload`, keyed by serialized property name. All predicates must return `true` for the **same** job of the exact class. Missing keys do not match; a present `null` is passed to the predicate. Jobs are not reconstructed or unserialized. An empty predicate map checks the class alone. Like `assertPushed()`, these assertions search immediate and bulk pushes across all queues, not delayed jobs. The existing `assertPushed($jobClass, $callback)` still accepts a callback over the entire job record.

### Additional side-effect fakes

Call the `FakesServices` helpers **before** resolving consumers. Each call creates a fresh fake. You can also instantiate the classes in `MonkeysLegion\Testing\Fakes` and inject them directly in standalone unit tests. The optional packages below are not installed transitively by Testing; install the corresponding package in your project if it is not already present.

| Helper | Container binding(s) | Package |
| --- | --- | --- |
| `fakeBus()` | `QueueDispatcherInterface` | Queue (already required) |
| `fakeNotifications()` | `ChannelInterface`, `NotificationManager` | `monkeyscloud/monkeyslegion-notifications:^1.1.3` |
| `fakeStorage()` | `StorageInterface`, `FilesManager` | `monkeyscloud/monkeyslegion-files:^2.1.1` |
| `fakeBroadcasts()` | `BroadcasterInterface` | `monkeyscloud/monkeyslegion-sockets:^1.2.14` |
| `fakeApex()` | `ProviderInterface`, `AI` | `monkeyscloud/monkeyslegion-apex:^1.1.2` |

#### Bus: dispatch intent

```php
$bus = $this->fakeBus();
// Exercise code that injects QueueDispatcherInterface.
$bus->assertDispatched(SendReceipt::class, static fn (SendReceipt $job): bool => $job->orderId === 42);
$bus->assertNotDispatched(SendReceipt::class, static fn (SendReceipt $job): bool => $job->orderId === 99);
$bus->assertDispatchedCount(1);
```

`BusFake` records `dispatch()` and `dispatchAt()`, including queue, relative delay or absolute timestamp. `dispatched()` returns those records in order. Matching uses `instanceof` and predicates receive the original job object, not a serialized snapshot. Nothing executes, including `ShouldSync` jobs. The fake does not replace concrete `QueueDispatcher` consumers or simulate chains, batches, workers or durable acceptance. Use `fakeQueue()` separately to assert what was pushed to the queue driver.

#### Notifications: recipient and channel

```php
$notifications = $this->fakeNotifications();
// Exercise code that injects NotificationManager.
$notifications->assertSent(
    static fn ($recipient, $notification, string $channel): bool =>
        $recipient === $customer && $notification instanceof ReceiptReady && $channel === 'mail',
);
$notifications->assertSentCount(1);
```

`NotificationsFake` can be injected directly as a channel with an optional channel label (default `fake`). Its `manager()` substitute shares the log; `send()` and `sendNow()` record one attempt per recipient and channel returned by `via()`. Inspect records with `sent()` or use `assertNotSent()`; all three assertion methods accept a predicate over recipient, notification and channel. The fake does not render payloads, run channel factories, enqueue jobs or emit notification events. It does not change provider static registries, existing listeners or concrete channel instances.

#### Storage: files and metadata without a disk

```php
$clock = $this->fakeClock();
$storage = $this->fakeStorage($clock, disk: 'reports');
// Exercise code that injects StorageInterface or uses FilesManager's reports disk.
$storage->assertExists('daily/report.csv');
$storage->assertContents('daily/report.csv', "id\n42\n");
$storage->assertMissing('daily/report.tmp');
```

`StorageFake` implements the core storage contract in memory: contents and streams, metadata, visibility, copy/move, and sorted file and directory listings. Write timestamps use the supplied clock or a clock frozen at the Unix epoch. MIME sniffing uses `fileinfo` when available. The replacement `FilesManager` has one disk (`local` by default) and does not carry over app validators, cache or other disk settings. For multi-disk tests, construct a `FilesManager` with a separate `StorageFake` for each disk. URLs are placeholders; there are no cloud drivers, signed URLs or real filesystem permission checks.

#### Sockets: outbound broadcasts

```php
$broadcasts = $this->fakeBroadcasts();
// Exercise code that injects BroadcasterInterface.
$broadcasts->assertBroadcasted(static fn (array $message): bool =>
    $message['event'] === 'report.ready'
    && $message['target'] === 'private:team.42'
    && $message['data'] === ['reportId' => 7]
);
$broadcasts->assertNotBroadcasted('report.failed');
$broadcasts->assertBroadcastCount(1);
```

`BroadcastFake` records `type`, `target`, `event` and `data` in call order (`broadcasts()`). Assertions accept an exact event name, a record predicate, or no filter. The fluent target is consumed by `emit()`, `raw()` or `broadcast()`, as with the Redis and Unix broadcasters. For raw messages the event is `raw`. The fake does not encode payloads or simulate Redis, sockets, channel authorization or client delivery.

#### Apex: scripted provider calls

```php
use MonkeysLegion\Apex\DTO\Response;
use MonkeysLegion\Apex\DTO\ToolCall;
use MonkeysLegion\Apex\DTO\Usage;
use MonkeysLegion\Apex\Enum\FinishReason;

$apex = $this->fakeApex();
$apex->enqueueChat(new Response('Ready', FinishReason::Stop, new Usage(0, 0)));
// Exercise code that injects AI or ProviderInterface.
$apex->assertRequested('chat');
$apex->assertRequestCount(1);
$apex->assertScriptConsumed();
```

Add `enqueueStream()` with a list of `StreamChunk` objects or `enqueueEmbeddings()` with a list of `EmbeddingVector` objects. All three operations share one FIFO. Unscripted and out-of-order attempts are recorded and throw `LogicException` without consuming the next entry. `assertRequested()` also accepts a predicate over a request record: `operation` with `messages` and `options`, or with `inputs` for embeddings. Pass `models:` with a list of `ModelInfo` objects if your code uses model metadata.

For a chat response with `toolCalls: [new ToolCall('call-1', 'lookup_report', ['id' => 7])]`, use `assertToolCallReturned('lookup_report')` or a predicate to check its arguments. Stream assertions include raw tool-call payloads only after the corresponding chunks are yielded. `assertReturnedToolCallCount()` counts those returned observations. **Returning a tool call is not executing it.** The fake provider never executes tools; the real `AI` facade can still execute tools you give it. Register test doubles for side-effecting tools and assert their calls, or inspect the next provider request for the tool result. The helper does not replace independently constructed providers, agents or pipelines.

## Worker request-isolation tests

Extend `MonkeysLegion\Testing\WorkerTestCase` and call `assertRequestIsolation($boot, $first, $second)`. The boot callback must create a fresh handler and reset external fixture state each time. The harness compares the second request on a cold handler to the same request after a different request on a reused handler. Supply request factories rather than reusing PSR-7 messages with mutable streams. Choose different identities, tenants, or locales in your scenarios.

The default comparison covers status, headers, and body. Supply an optional observer for per-request nonces, timestamps, or application state not visible in the response. Keep the observer deterministic, retain security-relevant headers, and do not expose actual credentials in assertion output. This harness does not configure or start a production runtime.

## License

MIT © MonKeysCloud

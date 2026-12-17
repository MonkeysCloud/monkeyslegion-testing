# MonKeysLegion Testing

Testing toolkit for the MonKeysLegion framework — HTTP testing DSL, database traits, fake subsystems, and snapshot assertions.

## Features

- **HTTP testing DSL** — `get()`, `post()`, `put()`, `delete()` with fluent assertions
- **TestResponse** — `assertStatus()`, `assertJson()`, `assertJsonPath()`, `assertHeader()`
- **Database traits** — `RefreshDatabase`, `DatabaseTransactions`, `InteractsWithDatabase`
- **Fake subsystems** — queue, mail, events, PSR-20 clock, PSR-16 cache, and outbound HTTP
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

The cache and HTTP fakes are per-instance and opt-in; `fakeAll()` still swaps only queue, mail, and events.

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

## Worker request-isolation tests

Extend `MonkeysLegion\Testing\WorkerTestCase` and call `assertRequestIsolation($boot, $first, $second)`. The boot callback must create a fresh handler and reset external fixture state each time. The harness compares the second request on a cold handler to the same request after a different request on a reused handler. Supply request factories rather than reusing PSR-7 messages with mutable streams. Choose different identities, tenants, or locales in your scenarios.

The default comparison covers status, headers, and body. Supply an optional observer for per-request nonces, timestamps, or application state not visible in the response. Keep the observer deterministic, retain security-relevant headers, and do not expose actual credentials in assertion output. This harness does not configure or start a production runtime.

## License

MIT © MonKeysCloud

# MonKeysLegion Testing

Testing toolkit for the MonKeysLegion framework — HTTP testing DSL, database traits, fake subsystems, and snapshot assertions.

## Features

- **HTTP testing DSL** — `get()`, `post()`, `put()`, `delete()` with fluent assertions
- **TestResponse** — `assertStatus()`, `assertJson()`, `assertJsonPath()`, `assertHeader()`
- **Database traits** — `RefreshDatabase`, `DatabaseTransactions`, `InteractsWithDatabase`
- **Fake subsystems** — `QueueFake`, `MailFake`, `EventFake` with assertion methods, plus a deterministic PSR-20 `ClockFake`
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

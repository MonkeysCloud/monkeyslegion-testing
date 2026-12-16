# MonKeysLegion Testing

Testing toolkit for the MonKeysLegion framework — HTTP testing DSL, database traits, fake subsystems, and snapshot assertions.

## Features

- **HTTP testing DSL** — `get()`, `post()`, `put()`, `delete()` with fluent assertions
- **TestResponse** — `assertStatus()`, `assertJson()`, `assertJsonPath()`, `assertHeader()`
- **Database traits** — `RefreshDatabase`, `DatabaseTransactions`, `InteractsWithDatabase`
- **Fake subsystems** — `QueueFake`, `MailFake`, `EventFake` with assertion methods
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

## Worker request-isolation tests

Extend `MonkeysLegion\Testing\WorkerTestCase` and call `assertRequestIsolation($boot, $first, $second)`. The boot callback must create a fresh handler and reset external fixture state each time. The harness compares the second request on a cold handler to the same request after a different request on a reused handler. Supply request factories rather than reusing PSR-7 messages with mutable streams. Choose different identities, tenants, or locales in your scenarios.

The default comparison covers status, headers, and body. Supply an optional observer for per-request nonces, timestamps, or application state not visible in the response. Keep the observer deterministic, retain security-relevant headers, and do not expose actual credentials in assertion output. This harness does not configure or start a production runtime.

## License

MIT © MonKeysCloud

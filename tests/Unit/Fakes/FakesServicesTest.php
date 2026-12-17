<?php
declare(strict_types=1);

namespace MonkeysLegion\Testing\Tests\Unit\Fakes;

use DateInterval;
use DateTimeImmutable;
use MonkeysLegion\DI\Container;
use MonkeysLegion\HttpClient\Contracts\TransportInterface;
use MonkeysLegion\HttpClient\DTO\ClientConfig;
use MonkeysLegion\HttpClient\HttpClient;
use MonkeysLegion\Testing\Concerns\FakesServices;
use MonkeysLegion\Testing\Fakes\ClockFake;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Psr\SimpleCache\CacheInterface;

final class FakesServicesTest extends TestCase
{
    #[Test]
    public function fake_clock_swaps_the_psr_clock_binding(): void
    {
        $container = new Container();
        $original = new ClockFake();
        $container->set(ClockInterface::class, $original);
        $harness = new FakeServiceHarness($container);

        self::assertSame($original, $container->get(ClockInterface::class));
        $start = new DateTimeImmutable('2026-12-17T09:30:00Z');
        $fake = $harness->fakeClock($start);
        $resolved = $container->get(ClockInterface::class);

        self::assertSame($fake, $resolved);
        self::assertSame($start, $resolved->now());
        $fake->advance(new DateInterval('PT15M'));
        self::assertSame('09:45:00', $resolved->now()->format('H:i:s'));

        $defaultFake = $harness->fakeClock();
        self::assertSame($defaultFake, $container->get(ClockInterface::class));
        self::assertSame('1970-01-01T00:00:00+00:00', $defaultFake->now()->format(DATE_ATOM));
    }

    #[Test]
    public function fake_cache_replaces_the_resolved_binding_with_a_fresh_cache(): void
    {
        $container = new Container();
        $original = $this->createMock(CacheInterface::class);
        $original->expects(self::never())->method('set');
        $container->set(CacheInterface::class, $original);
        self::assertSame($original, $container->get(CacheInterface::class));
        $harness = new FakeServiceHarness($container);

        $clock = $harness->fakeClock();
        $fake = $harness->fakeCache($clock);
        $resolved = $container->get(CacheInterface::class);
        self::assertSame($fake, $resolved);
        $resolved->set('temporary', 42, 1);
        $resolved->set('permanent', true);
        $clock->advance(new DateInterval('PT1S'));
        $fake->assertMissing('temporary');
        $fake->assertHas('permanent');

        $fresh = $harness->fakeCache();
        self::assertSame($fresh, $container->get(CacheInterface::class));
        $fresh->assertMissing('permanent');
    }

    #[Test]
    public function fake_http_replaces_both_client_and_transport_bindings(): void
    {
        $container = new Container();
        $original = $this->createMock(TransportInterface::class);
        $original->expects(self::never())->method('send');
        $container->set(TransportInterface::class, $original);
        $originalClient = new HttpClient(transport: $original);
        $container->set(HttpClient::class, $originalClient);
        self::assertSame($originalClient, $container->get(HttpClient::class));
        self::assertSame($original, $container->get(TransportInterface::class));
        $harness = new FakeServiceHarness($container);

        $fake = $harness->fakeHttp(new ClientConfig(baseUrl: 'https://example.test'));
        $fake->enqueueJson(['status' => 'ok']);
        $client = $container->get(HttpClient::class);
        self::assertSame($fake, $client->transport());
        self::assertSame($fake, $container->get(TransportInterface::class));
        self::assertSame(['status' => 'ok'], $client->get('/health')->json());
        $fake->assertSent('https://example.test/health');

        $fresh = $harness->fakeHttp();
        $fresh->assertNothingSent();
        $fake->assertSentCount(1);
    }
}

final class FakeServiceHarness
{
    use FakesServices {
        fakeClock as public;
        fakeCache as public;
        fakeHttp as public;
    }

    public function __construct(private readonly Container $container) {}

    protected function swap(string $id, object $instance): void
    {
        $this->container->set($id, $instance);
    }
}

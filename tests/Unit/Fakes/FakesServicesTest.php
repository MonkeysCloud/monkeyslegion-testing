<?php
declare(strict_types=1);

namespace MonkeysLegion\Testing\Tests\Unit\Fakes;

use DateInterval;
use DateTimeImmutable;
use MonkeysLegion\Apex\AI;
use MonkeysLegion\Apex\Contract\ProviderInterface;
use MonkeysLegion\DI\Container;
use MonkeysLegion\Files\Contracts\StorageInterface;
use MonkeysLegion\Files\FilesManager;
use MonkeysLegion\HttpClient\Contracts\TransportInterface;
use MonkeysLegion\HttpClient\DTO\ClientConfig;
use MonkeysLegion\HttpClient\HttpClient;
use MonkeysLegion\Notifications\Channels\ChannelInterface;
use MonkeysLegion\Notifications\Contracts\NotifiableInterface;
use MonkeysLegion\Notifications\Contracts\NotificationInterface;
use MonkeysLegion\Notifications\NotificationManager;
use MonkeysLegion\Queue\Contracts\QueueDispatcherInterface;
use MonkeysLegion\Queue\Contracts\QueueInterface;
use MonkeysLegion\Sockets\Contracts\BroadcasterInterface;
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

    #[Test]
    public function fake_bus_is_independent_from_the_queue_driver(): void
    {
        $container = new Container();
        $queue = $this->createStub(QueueInterface::class);
        $container->set(QueueInterface::class, $queue);
        $container->set(QueueDispatcherInterface::class, $this->createStub(QueueDispatcherInterface::class));
        $harness = new FakeServiceHarness($container);

        $fake = $harness->fakeBus();
        self::assertSame($fake, $container->get(QueueDispatcherInterface::class));
        self::assertSame($queue, $container->get(QueueInterface::class));
    }

    #[Test]
    public function faking_broadcasts_replaces_the_binding_and_starts_fresh(): void
    {
        $container = new Container();
        $original = $this->createMock(BroadcasterInterface::class);
        $original->expects(self::never())->method('emit');
        $container->set(BroadcasterInterface::class, $original);
        $harness = new FakeServiceHarness($container);

        $fake = $harness->fakeBroadcasts();
        $container->get(BroadcasterInterface::class)->emit('ready');
        $fake->assertBroadcasted('ready');
        $harness->fakeBroadcasts()->assertNotBroadcasted();
        $fake->assertBroadcastCount(1);
    }

    #[Test]
    public function fake_notifications_swaps_the_manager_and_channel(): void
    {
        $container = new Container();
        $harness = new FakeServiceHarness($container);
        $original = new NotificationManager();
        $container->set(NotificationManager::class, $original);

        $fake = $harness->fakeNotifications('test');
        $recipient = $this->createStub(NotifiableInterface::class);
        $notification = $this->createStub(NotificationInterface::class);
        $notification->method('via')->willReturn(['mail']);
        $channel = $container->get(ChannelInterface::class);
        $manager = $container->get(NotificationManager::class);
        self::assertSame($fake, $channel);
        self::assertNotSame($original, $manager);
        $channel->send($recipient, $notification);
        $manager->send($recipient, $notification);
        self::assertSame(['test', 'mail'], array_column($fake->sent(), 'channel'));
    }

    #[Test]
    public function fake_storage_shares_one_disk_between_the_contract_and_files_manager(): void
    {
        $container = new Container();
        $harness = new FakeServiceHarness($container);
        $clock = $harness->fakeClock(new DateTimeImmutable('@123'));

        $fake = $harness->fakeStorage($clock, disk: 'reports');
        $manager = $container->get(FilesManager::class);
        self::assertSame($fake, $container->get(StorageInterface::class));
        self::assertSame($fake, $manager->disk());
        self::assertSame($fake, $manager->disk('reports'));
        $manager->disk()->put('report.txt', 'complete');
        $fake->assertContents('report.txt', 'complete');
        self::assertSame(123, $fake->lastModified('report.txt'));
        $harness->fakeStorage()->assertMissing('report.txt');
    }

    #[Test]
    public function fake_apex_shares_the_provider_with_the_ai_facade(): void
    {
        $container = new Container();
        $harness = new FakeServiceHarness($container);

        $fake = $harness->fakeApex(name: 'local');
        self::assertSame($fake, $container->get(ProviderInterface::class));
        self::assertSame($fake, $container->get(AI::class)->provider());
        self::assertSame('local', $fake->name());
    }
}

final class FakeServiceHarness
{
    use FakesServices {
        fakeClock as public;
        fakeCache as public;
        fakeHttp as public;
        fakeBus as public;
        fakeBroadcasts as public;
        fakeNotifications as public;
        fakeStorage as public;
        fakeApex as public;
    }

    public function __construct(private readonly Container $container) {}

    protected function swap(string $id, object $instance): void
    {
        $this->container->set($id, $instance);
    }
}

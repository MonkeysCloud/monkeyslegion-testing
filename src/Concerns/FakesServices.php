<?php
declare(strict_types=1);

namespace MonkeysLegion\Testing\Concerns;

use DateTimeImmutable;
use MonkeysLegion\Apex\AI;
use MonkeysLegion\Apex\Contract\ProviderInterface;
use MonkeysLegion\Apex\DTO\ModelInfo;
use MonkeysLegion\Files\Contracts\StorageInterface;
use MonkeysLegion\Files\FilesManager;
use MonkeysLegion\HttpClient\Contracts\TransportInterface as HttpTransportInterface;
use MonkeysLegion\HttpClient\DTO\ClientConfig;
use MonkeysLegion\HttpClient\HttpClient;
use MonkeysLegion\Mail\TransportInterface;
use MonkeysLegion\Notifications\Channels\ChannelInterface;
use MonkeysLegion\Notifications\NotificationManager;
use MonkeysLegion\Queue\Contracts\QueueDispatcherInterface;
use MonkeysLegion\Queue\Contracts\QueueInterface;
use MonkeysLegion\Sockets\Contracts\BroadcasterInterface;
use MonkeysLegion\Testing\Fakes\ApexFake;
use MonkeysLegion\Testing\Fakes\BroadcastFake;
use MonkeysLegion\Testing\Fakes\BusFake;
use MonkeysLegion\Testing\Fakes\CacheFake;
use MonkeysLegion\Testing\Fakes\ClockFake;
use MonkeysLegion\Testing\Fakes\EventFake;
use MonkeysLegion\Testing\Fakes\HttpFake;
use MonkeysLegion\Testing\Fakes\MailFake;
use MonkeysLegion\Testing\Fakes\NotificationsFake;
use MonkeysLegion\Testing\Fakes\QueueFake;
use MonkeysLegion\Testing\Fakes\StorageFake;
use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\SimpleCache\CacheInterface;

/**
 * MonKeysLegion Framework — Testing Package
 *
 * Trait for swapping real subsystem implementations with fakes in the container.
 *
 * Usage:
 *   $this->fakeQueue();
 *   $this->fakeMail();
 *   $this->fakeEvents();
 *
 * Then use the static assertion methods:
 *   QueueFake::assertPushed(MyJob::class);
 *   MailFake::assertSent();
 *   EventFake::assertDispatched(MyEvent::class);
 *
 * @copyright 2026 MonkeysCloud Team
 * @license   MIT
 */
trait FakesServices
{
    /**
     * Swap the queue implementation with a QueueFake.
     */
    protected function fakeQueue(): QueueFake
    {
        $fake = new QueueFake();
        QueueFake::setInstance($fake);
        $this->swap(QueueInterface::class, $fake);
        return $fake;
    }

    /**
     * Swap the mail transport with a MailFake.
     */
    protected function fakeMail(): MailFake
    {
        $fake = new MailFake();
        MailFake::setInstance($fake);
        $this->swap(TransportInterface::class, $fake);
        return $fake;
    }

    /**
     * Swap the event dispatcher with an EventFake.
     */
    protected function fakeEvents(): EventFake
    {
        $fake = new EventFake();
        EventFake::setInstance($fake);
        $this->swap(EventDispatcherInterface::class, $fake);
        return $fake;
    }

    /**
     * Swap the PSR-20 clock before resolving services that depend on it.
     */
    protected function fakeClock(?DateTimeImmutable $now = null): ClockFake
    {
        $fake = $now === null ? new ClockFake() : new ClockFake($now);
        $this->swap(ClockInterface::class, $fake);
        return $fake;
    }

    /**
     * Swap the PSR-16 cache before resolving services that depend on it.
     */
    protected function fakeCache(?ClockInterface $clock = null): CacheFake
    {
        $fake = new CacheFake($clock);
        $this->swap(CacheInterface::class, $fake);
        return $fake;
    }

    /**
     * Swap the outbound client and transport before resolving their consumers.
     */
    protected function fakeHttp(?ClientConfig $config = null): HttpFake
    {
        $fake = new HttpFake();
        $this->swap(HttpTransportInterface::class, $fake);
        $this->swap(HttpClient::class, new HttpClient($config ?? new ClientConfig(), $fake));
        return $fake;
    }

    protected function fakeBus(): BusFake
    {
        $fake = new BusFake();
        $this->swap(QueueDispatcherInterface::class, $fake);
        return $fake;
    }

    protected function fakeBroadcasts(): BroadcastFake
    {
        $fake = new BroadcastFake();
        $this->swap(BroadcasterInterface::class, $fake);
        return $fake;
    }

    protected function fakeNotifications(string $channel = 'fake'): NotificationsFake
    {
        $fake = new NotificationsFake($channel);
        $this->swap(ChannelInterface::class, $fake);
        $this->swap(NotificationManager::class, $fake->manager());
        return $fake;
    }

    protected function fakeStorage(?ClockInterface $clock = null, string $disk = 'local'): StorageFake
    {
        $fake = new StorageFake($clock);
        $this->swap(StorageInterface::class, $fake);
        $this->swap(FilesManager::class, new FilesManager([$disk => $fake], defaultDisk: $disk));
        return $fake;
    }

    /** @param list<ModelInfo> $models */
    protected function fakeApex(string $name = 'fake', array $models = []): ApexFake
    {
        $fake = new ApexFake($name, $models);
        $this->swap(ProviderInterface::class, $fake);
        $this->swap(AI::class, new AI($fake));
        return $fake;
    }

    /**
     * Fake the queue, mail, and event subsystems at once.
     */
    protected function fakeAll(): void
    {
        $this->fakeQueue();
        $this->fakeMail();
        $this->fakeEvents();
    }

    /**
     * Reset all fakes (called automatically in tearDown).
     */
    protected function resetFakes(): void
    {
        QueueFake::reset();
        MailFake::reset();
        EventFake::reset();
    }
}

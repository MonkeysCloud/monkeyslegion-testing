<?php
declare(strict_types=1);

namespace MonkeysLegion\Testing\Concerns;

use DateTimeImmutable;
use MonkeysLegion\HttpClient\Contracts\TransportInterface as HttpTransportInterface;
use MonkeysLegion\HttpClient\DTO\ClientConfig;
use MonkeysLegion\HttpClient\HttpClient;
use MonkeysLegion\Mail\TransportInterface;
use MonkeysLegion\Queue\Contracts\QueueInterface;
use MonkeysLegion\Testing\Fakes\CacheFake;
use MonkeysLegion\Testing\Fakes\ClockFake;
use MonkeysLegion\Testing\Fakes\EventFake;
use MonkeysLegion\Testing\Fakes\HttpFake;
use MonkeysLegion\Testing\Fakes\MailFake;
use MonkeysLegion\Testing\Fakes\QueueFake;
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

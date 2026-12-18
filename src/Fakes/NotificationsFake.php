<?php
declare(strict_types=1);

namespace MonkeysLegion\Testing\Fakes;

use MonkeysLegion\Notifications\Channels\ChannelInterface;
use MonkeysLegion\Notifications\Contracts\NotifiableInterface;
use MonkeysLegion\Notifications\Contracts\NotificationInterface;
use MonkeysLegion\Notifications\NotificationManager;
use PHPUnit\Framework\Assert;

/**
 * Per-instance log of notification delivery attempts, not successful deliveries.
 * Direct sends use the configured channel label; manager sends use via() names.
 * Neither path renders notification payloads or invokes a real channel.
 *
 * @phpstan-type Delivery array{recipient: NotifiableInterface, notification: NotificationInterface, channel: string}
 */
final class NotificationsFake implements ChannelInterface
{
    /** @var list<Delivery> */
    private array $deliveries = [];

    public function __construct(private readonly string $channel = 'fake') {}

    public function send(NotifiableInterface $notifiable, NotificationInterface $notification): void
    {
        $this->record($notifiable, $notification, $this->channel);
    }

    /** A manager substitute that writes to this same log, without a queue or event dispatcher. */
    public function manager(): NotificationManager
    {
        return new NotificationManagerFake($this->record(...));
    }

    /**
     * One entry per recipient/channel pair, in call order, with original object references.
     *
     * @param (callable(NotifiableInterface, NotificationInterface, string): bool)|null $predicate
     * @return list<Delivery>
     */
    public function sent(?callable $predicate = null): array
    {
        if ($predicate === null) {
            return $this->deliveries;
        }

        return array_values(array_filter($this->deliveries, static fn (array $delivery): bool => $predicate(
            $delivery['recipient'],
            $delivery['notification'],
            $delivery['channel'],
        )));
    }

    /** @param (callable(NotifiableInterface, NotificationInterface, string): bool)|null $predicate */
    public function assertSent(?callable $predicate = null): void
    {
        Assert::assertNotEmpty($this->sent($predicate), 'No recorded notification matched.');
    }

    /** @param (callable(NotifiableInterface, NotificationInterface, string): bool)|null $predicate */
    public function assertNotSent(?callable $predicate = null): void
    {
        Assert::assertCount(0, $this->sent($predicate), 'Unexpected matching notifications were recorded.');
    }

    /** @param (callable(NotifiableInterface, NotificationInterface, string): bool)|null $predicate */
    public function assertSentCount(int $expected, ?callable $predicate = null): void
    {
        Assert::assertCount($expected, $this->sent($predicate), 'Unexpected matching notification count.');
    }

    private function record(NotifiableInterface $recipient, NotificationInterface $notification, string $channel): void
    {
        $this->deliveries[] = ['recipient' => $recipient, 'notification' => $notification, 'channel' => $channel];
    }
}

<?php
declare(strict_types=1);

namespace MonkeysLegion\Testing\Tests\Unit\Fakes;

use MonkeysLegion\Notifications\Channels\ChannelInterface;
use MonkeysLegion\Notifications\Contracts\NotifiableInterface;
use MonkeysLegion\Notifications\Contracts\NotificationInterface;
use MonkeysLegion\Notifications\NotificationManager;
use MonkeysLegion\Queue\Contracts\ShouldQueue;
use MonkeysLegion\Testing\Fakes\NotificationsFake;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class NotificationsFakeTest extends TestCase
{
    protected function setUp(): void
    {
        if (!interface_exists(ChannelInterface::class)) {
            self::markTestSkipped('Requires the optional Notifications package.');
        }
    }

    #[Test]
    public function direct_channel_injection_logs_only_the_configured_channel_without_routing_or_rendering(): void
    {
        $fake = new NotificationsFake('mail');
        $recipient = $this->recipient();
        $notification = $this->notification();
        $notification->expects(self::never())->method('via');

        $consumer = new class ($fake) {
            public function __construct(private readonly ChannelInterface $channel) {}

            public function notify(NotifiableInterface $recipient, NotificationInterface $notification): void
            {
                $this->channel->send($recipient, $notification);
            }
        };
        $consumer->notify($recipient, $notification);

        self::assertSame([
            ['recipient' => $recipient, 'notification' => $notification, 'channel' => 'mail'],
        ], $fake->sent());
        $fake->assertSent();
        $fake->assertSentCount(1);
    }

    #[Test]
    public function manager_records_recipient_specific_channels_in_order_without_resolving_drivers(): void
    {
        $fake = new NotificationsFake();
        $manager = $fake->manager();
        self::assertInstanceOf(NotificationManager::class, $manager);
        $manager->extend('mail', static fn () => self::fail('The registered driver must not be resolved.'));

        $first = $this->recipient();
        $second = $this->recipient();
        $skipped = $this->recipient();
        $notification = new class ($first, $second) implements NotificationInterface, ShouldQueue {
            /** @var list<NotifiableInterface> */
            public array $routed = [];

            public function __construct(
                private readonly NotifiableInterface $first,
                private readonly NotifiableInterface $second,
            ) {}

            public function via(NotifiableInterface $notifiable): array
            {
                $this->routed[] = $notifiable;

                return match ($notifiable) {
                    $this->first => ['mail', 'unregistered', 'mail'],
                    $this->second => ['database'],
                    default => [],
                };
            }

            public function toArray(NotifiableInterface $notifiable): array
            {
                TestCase::fail('Notifications must not be rendered.');
            }

            public function toDatabase(NotifiableInterface $notifiable): array
            {
                TestCase::fail('Notifications must not be rendered.');
            }

            public function toMail(NotifiableInterface $notifiable): mixed
            {
                TestCase::fail('Notifications must not be rendered.');
            }
        };

        $manager->send([$first, $skipped, $second], $notification);
        $manager->sendNow($second, $notification);
        $manager->sendNow([], $notification);

        self::assertSame([$first, $skipped, $second, $second], $notification->routed);
        self::assertSame([
            ['recipient' => $first, 'notification' => $notification, 'channel' => 'mail'],
            ['recipient' => $first, 'notification' => $notification, 'channel' => 'unregistered'],
            ['recipient' => $first, 'notification' => $notification, 'channel' => 'mail'],
            ['recipient' => $second, 'notification' => $notification, 'channel' => 'database'],
            ['recipient' => $second, 'notification' => $notification, 'channel' => 'database'],
        ], $fake->sent());
        $fake->assertSentCount(5);
    }

    #[Test]
    public function predicates_match_recipient_notification_and_channel_on_the_same_record(): void
    {
        $fake = new NotificationsFake('mail');
        $first = $this->recipient();
        $second = $this->recipient();
        $mail = $this->notification();
        $database = $this->notification();
        $database->expects(self::once())->method('via')->with($second)->willReturn(['database']);

        $fake->send($first, $mail);
        $fake->manager()->send($second, $database);

        $matches = static fn (NotifiableInterface $recipient, NotificationInterface $notice, string $channel): bool =>
            $recipient === $second && $notice === $database && $channel === 'database';
        $fake->assertSent($matches);
        $fake->assertSentCount(1, $matches);
        self::assertSame([
            ['recipient' => $second, 'notification' => $database, 'channel' => 'database'],
        ], $fake->sent($matches));

        $fake->assertNotSent(static fn (NotifiableInterface $recipient, NotificationInterface $notice, string $channel): bool =>
            $recipient === $first && $notice === $database && $channel === 'mail');
    }

    #[Test]
    public function separate_fakes_do_not_share_history(): void
    {
        $first = new NotificationsFake();
        $second = new NotificationsFake();
        $recipient = $this->recipient();
        $notification = $this->notification();
        $notification->expects(self::once())->method('via')->willReturn(['mail']);

        $first->send($recipient, $notification);
        $second->assertNotSent();
        $second->manager()->sendNow($recipient, $notification);

        self::assertSame('fake', $first->sent()[0]['channel']);
        self::assertSame('mail', $second->sent()[0]['channel']);
        $first->assertSentCount(1);
        $second->assertSentCount(1);
    }

    #[Test]
    #[DataProvider('failedAssertions')]
    public function unmet_assertions_fail(string $method, array $arguments, string $message): void
    {
        $fake = new NotificationsFake();
        $fake->send($this->recipient(), $this->notification());

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage($message);
        $fake->{$method}(...$arguments);
    }

    /** @return iterable<string, array{string, list<mixed>, string}> */
    public static function failedAssertions(): iterable
    {
        yield 'missing match' => ['assertSent', [static fn (): bool => false], 'No recorded notification matched.'];
        yield 'unexpected match' => ['assertNotSent', [static fn (): bool => true], 'Unexpected matching notifications'];
        yield 'wrong filtered count' => ['assertSentCount', [1, static fn (): bool => false], 'Unexpected matching notification count.'];
    }

    private function recipient(): NotifiableInterface
    {
        $recipient = $this->createMock(NotifiableInterface::class);
        $recipient->expects(self::never())->method('routeNotificationFor');

        return $recipient;
    }

    private function notification(): NotificationInterface
    {
        $notification = $this->createMock(NotificationInterface::class);
        foreach (['toArray', 'toDatabase', 'toMail'] as $method) {
            $notification->expects(self::never())->method($method);
        }

        return $notification;
    }
}

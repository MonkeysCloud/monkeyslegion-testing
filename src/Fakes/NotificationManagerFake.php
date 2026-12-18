<?php
declare(strict_types=1);

namespace MonkeysLegion\Testing\Fakes;

use Closure;
use MonkeysLegion\Notifications\Contracts\NotifiableInterface;
use MonkeysLegion\Notifications\Contracts\NotificationInterface;
use MonkeysLegion\Notifications\NotificationManager;

/** @internal Use NotificationsFake::manager() to create this substitute. */
final class NotificationManagerFake extends NotificationManager
{
    /** @param Closure(NotifiableInterface, NotificationInterface, string): void $record */
    public function __construct(private readonly Closure $record)
    {
        parent::__construct();
    }

    // Keep the manager's recipient and via() handling, stopping before driver resolution and events.
    protected function sendToChannel(
        NotifiableInterface $notifiable,
        NotificationInterface $notification,
        string $channelName,
    ): void {
        ($this->record)($notifiable, $notification, $channelName);
    }
}

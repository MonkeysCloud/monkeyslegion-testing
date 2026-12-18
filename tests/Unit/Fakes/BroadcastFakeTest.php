<?php
declare(strict_types=1);

namespace MonkeysLegion\Testing\Tests\Unit\Fakes;

use MonkeysLegion\Sockets\Contracts\BroadcasterInterface;
use MonkeysLegion\Sockets\Contracts\MessageInterface;
use MonkeysLegion\Testing\Fakes\BroadcastFake;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class BroadcastFakeTest extends TestCase
{
    #[Test]
    public function it_records_all_targets_and_resets_the_fluent_target_after_every_send(): void
    {
        $fake = new BroadcastFake();
        $message = $this->createMock(MessageInterface::class);
        $message->expects(self::once())->method('getPayload')->willReturn('frame');

        self::assertInstanceOf(BroadcasterInterface::class, $fake);
        $fake->publicChannel('updates')->emit('ready', ['id' => 42]);
        $fake->privateChannel('team')->raw('private');
        $fake->to('workers')->toConnection('abc')->raw($message);
        $fake->channel('team.{id}.{part}', ['id' => 42, 'part' => 'updates'])->emit('changed');
        $fake->to('workers')->emit('work');
        $fake->broadcast('everyone');
        $fake->emit('reset');

        self::assertSame([
            ['type' => 'tag', 'target' => 'public:updates', 'event' => 'ready', 'data' => ['id' => 42]],
            ['type' => 'tag', 'target' => 'private:team', 'event' => 'raw', 'data' => 'private'],
            ['type' => 'connection', 'target' => 'abc', 'event' => 'raw', 'data' => 'frame'],
            ['type' => 'tag', 'target' => 'team.42.updates', 'event' => 'changed', 'data' => []],
            ['type' => 'tag', 'target' => 'workers', 'event' => 'work', 'data' => []],
            ['type' => 'broadcast', 'target' => null, 'event' => 'raw', 'data' => 'everyone'],
            ['type' => 'broadcast', 'target' => null, 'event' => 'reset', 'data' => []],
        ], $fake->broadcasts());
        $fake->assertBroadcasted('ready');
        $fake->assertBroadcasted(static fn (array $message): bool =>
            $message['target'] === 'public:updates' && $message['data'] === ['id' => 42]
        );
        $fake->assertNotBroadcasted('deleted');
        $fake->assertBroadcastCount(7);
        (new BroadcastFake())->assertNotBroadcasted();
    }

    #[Test]
    public function an_unresolved_channel_placeholder_fails_before_recording(): void
    {
        $fake = new BroadcastFake();
        try {
            $fake->channel('team.{id}', [])->emit('ready');
            self::fail('Expected an unresolved channel exception.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('unresolved placeholders', $exception->getMessage());
        }
        $fake->assertNotBroadcasted();
    }

    #[Test]
    public function assertions_fail_when_the_expected_event_was_not_sent(): void
    {
        $fake = new BroadcastFake();
        $fake->emit('wrong');
        $this->expectException(AssertionFailedError::class);
        $fake->assertBroadcasted('right');
    }

    #[Test]
    public function assertions_fail_when_a_forbidden_event_was_sent(): void
    {
        $fake = new BroadcastFake();
        $fake->emit('wrong');
        $this->expectException(AssertionFailedError::class);
        $fake->assertNotBroadcasted('wrong');
    }
}

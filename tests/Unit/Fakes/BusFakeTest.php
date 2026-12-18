<?php
declare(strict_types=1);

namespace MonkeysLegion\Testing\Tests\Unit\Fakes;

use MonkeysLegion\Queue\Contracts\DispatchableJobInterface;
use MonkeysLegion\Queue\Contracts\QueueDispatcherInterface;
use MonkeysLegion\Queue\Contracts\ShouldSync;
use MonkeysLegion\Testing\Fakes\BusFake;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class BusFakeTest extends TestCase
{
    #[Test]
    public function it_records_every_dispatch_mode_without_executing_even_sync_jobs(): void
    {
        $fake = new BusFake();
        $bus = static fn (QueueDispatcherInterface $dispatcher): QueueDispatcherInterface => $dispatcher;
        $first = new BusTestJob(10);
        $second = new BusTestJob(42);
        $bus($fake)->dispatch($first);
        $bus($fake)->dispatch($second, queue: 'mail', delay: 15);
        $bus($fake)->dispatchAt($first, timestamp: 0, queue: 'later');

        self::assertSame([
            ['job' => $first, 'queue' => 'default', 'delay' => null, 'timestamp' => null],
            ['job' => $second, 'queue' => 'mail', 'delay' => 15, 'timestamp' => null],
            ['job' => $first, 'queue' => 'later', 'delay' => null, 'timestamp' => 0],
        ], $fake->dispatched());
        $fake->assertDispatched(DispatchableJobInterface::class);
        $fake->assertDispatched(BusTestJob::class, static fn (BusTestJob $job): bool => $job->orderId === 42);
        $fake->assertNotDispatched(BusTestJob::class, static fn (BusTestJob $job): bool => $job->orderId === 99);
        $fake->assertDispatchedCount(3);
        (new BusFake())->assertDispatchedCount(0);
    }

    #[Test]
    public function a_non_matching_predicate_fails_the_positive_assertion(): void
    {
        $fake = new BusFake();
        $fake->dispatch(new BusTestJob(1));

        $this->expectException(AssertionFailedError::class);
        $fake->assertDispatched(BusTestJob::class, static fn (BusTestJob $job): bool => $job->orderId === 2);
    }

    #[Test]
    public function a_matching_predicate_fails_the_negative_assertion(): void
    {
        $fake = new BusFake();
        $fake->dispatch(new BusTestJob(1));

        $this->expectException(AssertionFailedError::class);
        $fake->assertNotDispatched(BusTestJob::class, static fn (BusTestJob $job): bool => $job->orderId === 1);
    }
}

final readonly class BusTestJob implements DispatchableJobInterface, ShouldSync
{
    public function __construct(public int $orderId) {}

    public function handle(): void
    {
        throw new \LogicException('The bus fake must never execute the job.');
    }
}

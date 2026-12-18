<?php
declare(strict_types=1);

namespace MonkeysLegion\Testing\Fakes;

use MonkeysLegion\Queue\Contracts\DispatchableJobInterface;
use MonkeysLegion\Queue\Contracts\QueueDispatcherInterface;
use PHPUnit\Framework\Assert;

/** Records dispatch intent without running jobs or touching the queue driver. */
final class BusFake implements QueueDispatcherInterface
{
    /** @var list<array{job: DispatchableJobInterface, queue: string, delay: ?int, timestamp: ?int}> */
    private array $jobs = [];

    public function dispatch(DispatchableJobInterface $job, string $queue = 'default', ?int $delay = null): void
    {
        $this->jobs[] = ['job' => $job, 'queue' => $queue, 'delay' => $delay, 'timestamp' => null];
    }

    public function dispatchAt(DispatchableJobInterface $job, int $timestamp, string $queue = 'default'): void
    {
        $this->jobs[] = ['job' => $job, 'queue' => $queue, 'delay' => null, 'timestamp' => $timestamp];
    }

    /** @return list<array{job: DispatchableJobInterface, queue: string, delay: ?int, timestamp: ?int}> */
    public function dispatched(): array
    {
        return $this->jobs;
    }

    /**
     * @template T of DispatchableJobInterface
     * @param class-string<T> $jobClass
     * @param (callable(T): bool)|null $predicate
     */
    public function assertDispatched(string $jobClass, ?callable $predicate = null): void
    {
        Assert::assertTrue($this->matches($jobClass, $predicate), "No dispatched job matched {$jobClass}.");
    }

    /**
     * @template T of DispatchableJobInterface
     * @param class-string<T> $jobClass
     * @param (callable(T): bool)|null $predicate
     */
    public function assertNotDispatched(string $jobClass, ?callable $predicate = null): void
    {
        Assert::assertFalse($this->matches($jobClass, $predicate), "A dispatched job matched {$jobClass}.");
    }

    public function assertDispatchedCount(int $expected): void
    {
        Assert::assertCount($expected, $this->jobs);
    }

    /**
     * @template T of DispatchableJobInterface
     * @param class-string<T> $jobClass
     * @param (callable(T): bool)|null $predicate
     */
    private function matches(string $jobClass, ?callable $predicate): bool
    {
        foreach ($this->jobs as ['job' => $job]) {
            if ($job instanceof $jobClass && ($predicate === null || $predicate($job) === true)) {
                return true;
            }
        }

        return false;
    }
}

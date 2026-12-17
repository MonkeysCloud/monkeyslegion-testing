<?php
declare(strict_types=1);

namespace MonkeysLegion\Testing\Fakes;

use DateInterval;
use DateTimeImmutable;
use Psr\Clock\ClockInterface;

/** A PSR-20 clock that only moves when the test changes it. */
final class ClockFake implements ClockInterface
{
    public function __construct(
        private DateTimeImmutable $current = new DateTimeImmutable('1970-01-01T00:00:00Z'),
    ) {}

    public function now(): DateTimeImmutable
    {
        return $this->current;
    }

    public function setNow(DateTimeImmutable $instant): void
    {
        $this->current = $instant;
    }

    public function advance(DateInterval $interval): void
    {
        $this->current = $this->current->add($interval);
    }
}

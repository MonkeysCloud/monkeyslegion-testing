<?php
declare(strict_types=1);

namespace MonkeysLegion\Testing\Tests\Unit\Fakes;

use DateInterval;
use DateTimeImmutable;
use MonkeysLegion\Testing\Fakes\ClockFake;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;

final class ClockFakeTest extends TestCase
{
    #[Test]
    public function starts_at_a_fixed_utc_instant_by_default(): void
    {
        $clock = new ClockFake();

        self::assertInstanceOf(ClockInterface::class, $clock);
        self::assertSame('1970-01-01T00:00:00+00:00', $clock->now()->format(DATE_ATOM));
        self::assertSame($clock->now(), $clock->now());
    }

    #[Test]
    public function advances_only_when_told_and_leaves_prior_instants_unchanged(): void
    {
        $start = new DateTimeImmutable('2026-12-17T09:30:00.123456-05:00');
        $clock = new ClockFake($start);
        $previous = $clock->now();
        $clock->advance(new DateInterval('PT10S'));
        $clock->advance(new DateInterval('PT5S'));

        self::assertSame($start, $previous);
        self::assertSame('09:30:00.123456-05:00', $previous->format('H:i:s.uP'));
        self::assertSame('09:30:15.123456-05:00', $clock->now()->format('H:i:s.uP'));
    }

    #[Test]
    public function can_jump_to_another_instant_without_affecting_other_clocks(): void
    {
        $start = new DateTimeImmutable('2026-12-17T09:30:00Z');
        $clock = new ClockFake($start);
        $other = new ClockFake($start);
        $earlier = new DateTimeImmutable('2026-12-16T08:00:00+02:00');

        $clock->setNow($earlier);

        self::assertSame($earlier, $clock->now());
        self::assertSame($start, $other->now());
    }
}

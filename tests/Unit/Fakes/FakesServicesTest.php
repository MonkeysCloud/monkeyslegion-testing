<?php
declare(strict_types=1);

namespace MonkeysLegion\Testing\Tests\Unit\Fakes;

use DateInterval;
use DateTimeImmutable;
use MonkeysLegion\DI\Container;
use MonkeysLegion\Testing\Concerns\FakesServices;
use MonkeysLegion\Testing\Fakes\ClockFake;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;

final class FakesServicesTest extends TestCase
{
    #[Test]
    public function fake_clock_swaps_the_psr_clock_binding(): void
    {
        $container = new Container();
        $original = new ClockFake();
        $container->set(ClockInterface::class, $original);
        $harness = new class ($container) {
            use FakesServices { fakeClock as public; }

            public function __construct(private readonly Container $container) {}

            protected function swap(string $id, object $instance): void
            {
                $this->container->set($id, $instance);
            }
        };

        self::assertSame($original, $container->get(ClockInterface::class));
        $start = new DateTimeImmutable('2026-12-17T09:30:00Z');
        $fake = $harness->fakeClock($start);
        $resolved = $container->get(ClockInterface::class);

        self::assertSame($fake, $resolved);
        self::assertSame($start, $resolved->now());
        $fake->advance(new DateInterval('PT15M'));
        self::assertSame('09:45:00', $resolved->now()->format('H:i:s'));

        $defaultFake = $harness->fakeClock();
        self::assertSame($defaultFake, $container->get(ClockInterface::class));
        self::assertSame('1970-01-01T00:00:00+00:00', $defaultFake->now()->format(DATE_ATOM));
    }
}

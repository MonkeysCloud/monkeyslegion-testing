<?php
declare(strict_types=1);

namespace MonkeysLegion\Testing\Tests\Unit\Fakes;

use DateInterval;
use MonkeysLegion\Testing\Fakes\CacheFake;
use MonkeysLegion\Testing\Fakes\ClockFake;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\SimpleCache\InvalidArgumentException;
use stdClass;

final class CacheFakeTest extends TestCase
{
    #[Test]
    public function stores_values_by_copy_and_distinguishes_cached_null_from_a_miss(): void
    {
        $cache = new CacheFake();
        $value = (object) ['count' => 1];
        self::assertTrue($cache->set('value', $value));
        $value->count++;
        $copy = $cache->get('value');
        self::assertInstanceOf(stdClass::class, $copy);
        self::assertSame(1, $copy->count);
        $copy->count++;
        self::assertSame(1, $cache->get('value')->count);

        $cache->set('nil', null);
        $cache->assertHas('nil');
        self::assertNull($cache->get('nil', 'fallback'));
        self::assertSame('fallback', $cache->get('missing', 'fallback'));
        self::assertTrue($cache->delete('nil'));
        $cache->assertMissing('nil');
        self::assertTrue($cache->delete('nil'));
        self::assertTrue($cache->clear());
        $cache->assertMissing('value');
    }

    #[Test]
    public function expires_at_the_deadline_and_treats_non_positive_ttls_as_deletes(): void
    {
        $clock = new ClockFake();
        $cache = new CacheFake($clock);
        $cache->set('seconds', 'one', 10);
        $cache->set('interval', 'two', new DateInterval('PT20S'));
        $cache->set('forever', 'three');

        $clock->advance(new DateInterval('PT9S'));
        self::assertSame('one', $cache->get('seconds'));
        $clock->advance(new DateInterval('PT1S'));
        self::assertSame('expired', $cache->get('seconds', 'expired'));
        $cache->assertHas('interval');
        $clock->advance(new DateInterval('PT10S'));
        $cache->assertMissing('interval');
        $cache->assertHas('forever');

        $negative = new DateInterval('PT1S');
        $negative->invert = 1;
        foreach ([0, -1, new DateInterval('PT0S'), $negative] as $ttl) {
            $cache->set('overwrite', true);
            self::assertTrue($cache->set('overwrite', false, $ttl));
            $cache->assertMissing('overwrite');
        }
    }

    #[Test]
    public function bulk_operations_accept_iterables_and_apply_ttl_and_defaults(): void
    {
        $clock = new ClockFake();
        $cache = new CacheFake($clock);
        self::assertTrue($cache->setMultiple((static function (): iterable {
            yield 'nil' => null;
            yield '42' => false;
        })(), new DateInterval('PT5S')));
        $result = [];
        foreach ($cache->getMultiple(new \ArrayIterator(['nil', '42', 'missing']), 'miss') as $key => $value) {
            $result[] = [$key, $value];
        }
        self::assertSame([['nil', null], ['42', false], ['missing', 'miss']], $result);

        self::assertTrue($cache->deleteMultiple(new \ArrayIterator(['nil', 'missing'])));
        $cache->assertMissing('nil');
        $cache->assertHas('42');
        $clock->advance(new DateInterval('PT5S'));
        $cache->assertMissing('42');
        self::assertTrue($cache->setMultiple(['42' => 'numeric array key']));
        self::assertSame('numeric array key', $cache->get('42'));
    }

    #[Test]
    #[DataProvider('invalidOperations')]
    public function rejects_invalid_keys_with_the_psr_exception(string $method, array $arguments): void
    {
        $cache = new CacheFake();
        $cache->set('valid', 42);
        try {
            $cache->{$method}(...$arguments);
            self::fail('Expected a PSR-16 invalid argument exception.');
        } catch (InvalidArgumentException) {
            self::assertSame(42, $cache->get('valid'));
        }
    }

    public static function invalidOperations(): iterable
    {
        yield ['get', ['']];
        yield ['has', ['x@y']];
        yield ['set', ['bad/key', 1]];
        yield ['delete', ['bad\\key']];
        yield ['getMultiple', [['valid', 1]]];
        yield ['setMultiple', [['valid' => 9, 'bad:key' => 0]]];
        yield ['deleteMultiple', [['valid', 'bad(key)']]];
    }
}

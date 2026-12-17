<?php
declare(strict_types=1);

namespace MonkeysLegion\Testing\Fakes;

use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Assert;
use Psr\Clock\ClockInterface;
use Psr\SimpleCache\CacheInterface;

/** A per-instance PSR-16 cache with no external storage. */
final class CacheFake implements CacheInterface
{
    /** @var array<string, array{value: string, expiresAt: ?DateTimeImmutable}> */
    private array $entries = [];

    public function __construct(private readonly ?ClockInterface $clock = null) {}

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->has($key) ? unserialize($this->entries[$key]['value']) : $default;
    }

    public function set(string $key, mixed $value, int|DateInterval|null $ttl = null): bool
    {
        self::validateKey($key);
        [$now, $expiresAt] = $this->expiration($ttl);
        $this->store($key, $value, $now, $expiresAt);
        return true;
    }

    public function delete(string $key): bool
    {
        self::validateKey($key);
        unset($this->entries[$key]);
        return true;
    }

    public function clear(): bool
    {
        $this->entries = [];
        return true;
    }

    public function getMultiple(iterable $keys, mixed $default = null): iterable
    {
        $pairs = [];
        foreach (self::validatedKeys($keys) as $key) {
            $pairs[] = [$key, $this->get($key, $default)];
        }

        // A generator preserves numeric string keys, unlike a PHP array.
        return (static function () use ($pairs): iterable {
            foreach ($pairs as [$key, $value]) {
                yield $key => $value;
            }
        })();
    }

    public function setMultiple(iterable $values, int|DateInterval|null $ttl = null): bool
    {
        $pairs = [];
        foreach ($values as $key => $value) {
            // PHP coerces numeric string array keys to ints before we receive them.
            $key = is_array($values) && is_int($key) ? (string) $key : $key;
            self::validateKey($key);
            $pairs[] = [$key, $value];
        }

        [$now, $expiresAt] = $this->expiration($ttl);
        foreach ($pairs as [$key, $value]) {
            $this->store($key, $value, $now, $expiresAt);
        }
        return true;
    }

    public function deleteMultiple(iterable $keys): bool
    {
        foreach (self::validatedKeys($keys) as $key) {
            unset($this->entries[$key]);
        }
        return true;
    }

    public function has(string $key): bool
    {
        self::validateKey($key);
        if (!isset($this->entries[$key])) {
            return false;
        }

        $expiresAt = $this->entries[$key]['expiresAt'];
        if ($expiresAt !== null && $expiresAt <= $this->now()) {
            unset($this->entries[$key]);
            return false;
        }
        return true;
    }

    public function assertHas(string $key): void
    {
        Assert::assertTrue($this->has($key), sprintf('Expected cache key "%s" to be present.', $key));
    }

    public function assertMissing(string $key): void
    {
        Assert::assertFalse($this->has($key), sprintf('Expected cache key "%s" to be missing.', $key));
    }

    private function now(): DateTimeImmutable
    {
        return $this->clock?->now() ?? new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    /** @return array{DateTimeImmutable, ?DateTimeImmutable} */
    private function expiration(int|DateInterval|null $ttl): array
    {
        $now = $this->now();
        return [$now, match (true) {
            $ttl === null => null,
            $ttl instanceof DateInterval => $now->add($ttl),
            $ttl <= 0 => $now,
            default => $now->add(new DateInterval("PT{$ttl}S")),
        }];
    }

    private function store(string $key, mixed $value, DateTimeImmutable $now, ?DateTimeImmutable $expiresAt): void
    {
        if ($expiresAt !== null && $expiresAt <= $now) {
            unset($this->entries[$key]);
            return;
        }
        $this->entries[$key] = ['value' => serialize($value), 'expiresAt' => $expiresAt];
    }

    private static function validateKey(mixed $key): void
    {
        if (!is_string($key) || $key === '' || strpbrk($key, '{}()/\\@:') !== false) {
            throw new InvalidCacheKey('Cache keys must be non-empty strings without reserved PSR-16 characters.');
        }
    }

    /** @return list<string> */
    private static function validatedKeys(iterable $keys): array
    {
        $validated = [];
        foreach ($keys as $key) {
            self::validateKey($key);
            $validated[] = $key;
        }
        return $validated;
    }
}

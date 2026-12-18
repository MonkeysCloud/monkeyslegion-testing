<?php
declare(strict_types=1);

namespace MonkeysLegion\Testing\Fakes;

use finfo;
use InvalidArgumentException;
use MonkeysLegion\Files\Contracts\StorageInterface;
use MonkeysLegion\Files\Exception\FileNotFoundException;
use MonkeysLegion\Files\Visibility;
use PHPUnit\Framework\Assert;
use Psr\Clock\ClockInterface;

/**
 * Per-instance, in-memory Files disk. The default clock is frozen at the Unix
 * epoch; pass a PSR-20 clock to control content-write timestamps in a test.
 * Paths are slash-separated and relative to the fake's root. Neither paths nor
 * URLs refer to a real disk or service.
 */
final class StorageFake implements StorageInterface
{
    /** @var array<array{contents: string, visibility: Visibility, modified: int}> */
    private array $entries = [];

    /** @var array<true> Explicit and automatically created directories, excluding the root. */
    private array $dirs = [];

    private readonly ClockInterface $clock;

    public function __construct(
        ?ClockInterface $clock = null,
        private readonly Visibility $defaultVisibility = Visibility::Private,
    ) {
        $this->clock = $clock ?? new ClockFake();
    }

    /** The only supported write option is a Visibility enum in 'visibility'. */
    public function put(string $path, string $contents, array $options = []): bool
    {
        return $this->store(self::normalize($path), $contents, $options['visibility'] ?? $this->defaultVisibility);
    }

    /** Read from the current position without closing the caller's stream. */
    public function putStream(string $path, mixed $stream, array $options = []): bool
    {
        if (!is_resource($stream) || get_resource_type($stream) !== 'stream') {
            return false;
        }

        $mode = stream_get_meta_data($stream)['mode'];
        if (!str_starts_with($mode, 'r') && !str_contains($mode, '+')) {
            return false;
        }

        $contents = @stream_get_contents($stream);

        return $contents !== false && $this->put($path, $contents, $options);
    }

    /** Append and prepend create missing files and preserve existing visibility. */
    public function append(string $path, string $contents): bool
    {
        $path = self::normalize($path);

        return $this->store(
            $path,
            ($this->entries[$path]['contents'] ?? '') . $contents,
            $this->entries[$path]['visibility'] ?? $this->defaultVisibility,
        );
    }

    public function prepend(string $path, string $contents): bool
    {
        $path = self::normalize($path);

        return $this->store(
            $path,
            $contents . ($this->entries[$path]['contents'] ?? ''),
            $this->entries[$path]['visibility'] ?? $this->defaultVisibility,
        );
    }

    public function get(string $path): ?string
    {
        return $this->entries[self::normalize($path)]['contents'] ?? null;
    }

    /** Return a fresh stream positioned at byte zero; the caller closes it. */
    public function getStream(string $path): mixed
    {
        $contents = $this->get($path);
        if ($contents === null) {
            return null;
        }

        $stream = fopen('php://memory', 'r+b');
        if ($stream === false) {
            return null;
        }
        if (fwrite($stream, $contents) !== strlen($contents) || !rewind($stream)) {
            fclose($stream);
            return null;
        }

        return $stream;
    }

    public function delete(string $path): bool
    {
        unset($this->entries[self::normalize($path)]);
        return true;
    }

    public function exists(string $path): bool
    {
        return isset($this->entries[self::normalize($path)]);
    }

    public function size(string $path): ?int
    {
        $contents = $this->get($path);
        return $contents === null ? null : strlen($contents);
    }

    /** Sniff contents with fileinfo when the extension is available. */
    public function mimeType(string $path): ?string
    {
        $contents = $this->get($path);
        if ($contents === null || !class_exists(finfo::class, false)) {
            return null;
        }

        return (new finfo(FILEINFO_MIME_TYPE))->buffer($contents) ?: null;
    }

    public function lastModified(string $path): ?int
    {
        return $this->entries[self::normalize($path)]['modified'] ?? null;
    }

    public function checksum(string $path, string $algo = 'sha256'): ?string
    {
        $contents = $this->get($path);
        return $contents === null ? null : hash($algo, $contents);
    }

    public function visibility(string $path): ?Visibility
    {
        return $this->entries[self::normalize($path)]['visibility'] ?? null;
    }

    /** Visibility changes do not modify the content timestamp. */
    public function setVisibility(string $path, Visibility $visibility): void
    {
        $path = self::normalize($path);
        $this->entry($path);
        $this->entries[$path]['visibility'] = $visibility;
    }

    /** Copy and move preserve visibility and timestamp the destination as a new write. */
    public function copy(string $source, string $destination): bool
    {
        $source = self::normalize($source);
        $destination = self::normalize($destination);
        $entry = $this->entry($source);

        return $source === $destination || $this->store($destination, $entry['contents'], $entry['visibility']);
    }

    public function move(string $source, string $destination): bool
    {
        $source = self::normalize($source);
        $destination = self::normalize($destination);
        if (!$this->copy($source, $destination)) {
            return false;
        }

        return $source === $destination || $this->delete($source);
    }

    /** Stable placeholder only, with no existence check or cloud URL generation. */
    public function url(string $path): string
    {
        return '/memory/' . self::normalize($path);
    }

    /** @return list<string> Lexically sorted paths relative to the fake's root. */
    public function files(string $directory = '', bool $recursive = false): array
    {
        return self::listing($this->entries, $directory, $recursive);
    }

    /** @return list<string> Lexically sorted paths, including empty directories. */
    public function directories(string $directory = '', bool $recursive = false): array
    {
        return self::listing($this->dirs, $directory, $recursive);
    }

    public function makeDirectory(string $path): bool
    {
        $pending = [];
        for ($path = self::normalize($path); $path !== '' && !isset($this->dirs[$path]); $path = self::parent($path)) {
            if (isset($this->entries[$path])) {
                return false;
            }
            $pending[] = $path;
        }

        foreach ($pending as $directory) {
            $this->dirs[$directory] = true;
        }

        return true;
    }

    /** Delete a subtree only; deleting the root clears the entire fake. */
    public function deleteDirectory(string $path): bool
    {
        $path = self::normalize($path);
        if ($path === '') {
            $this->entries = [];
            $this->dirs = [];
            return true;
        }

        foreach ($this->files($path, recursive: true) as $file) {
            unset($this->entries[$file]);
        }
        foreach ($this->directories($path, recursive: true) as $directory) {
            unset($this->dirs[$directory]);
        }
        unset($this->dirs[$path]);

        return true;
    }

    public function getDriver(): string
    {
        return 'memory';
    }

    public function assertExists(string $path): void
    {
        Assert::assertTrue($this->exists($path), sprintf('Expected storage file "%s" to exist.', $path));
    }

    public function assertMissing(string $path): void
    {
        Assert::assertFalse($this->exists($path), sprintf('Expected storage file "%s" to be missing.', $path));
    }

    public function assertContents(string $path, string $expected): void
    {
        Assert::assertSame($expected, $this->get($path), sprintf('Unexpected contents for storage file "%s".', $path));
    }

    private function store(string $path, string $contents, Visibility $visibility): bool
    {
        if ($path === '' || isset($this->dirs[$path]) || !$this->makeDirectory(self::parent($path))) {
            return false;
        }

        $this->entries[$path] = [
            'contents' => $contents,
            'visibility' => $visibility,
            'modified' => $this->clock->now()->getTimestamp(),
        ];

        return true;
    }

    /** @return array{contents: string, visibility: Visibility, modified: int} */
    private function entry(string $path): array
    {
        return $this->entries[$path] ?? throw new FileNotFoundException($path);
    }

    /** Collapse repeated slashes and '.' segments; reject traversal and NUL bytes. */
    private static function normalize(string $path): string
    {
        $segments = [];
        foreach (explode('/', $path) as $segment) {
            if ($segment === '..' || str_contains($segment, "\0")) {
                throw new InvalidArgumentException('Storage paths cannot contain ".." segments or NUL bytes.');
            }
            if ($segment !== '' && $segment !== '.') {
                $segments[] = $segment;
            }
        }

        return implode('/', $segments);
    }

    private static function parent(string $path): string
    {
        $separator = strrpos($path, '/');
        return $separator === false ? '' : substr($path, 0, $separator);
    }

    /**
     * @param array<mixed> $paths
     * @return list<string>
     */
    private static function listing(array $paths, string $directory, bool $recursive): array
    {
        $directory = self::normalize($directory);
        $prefix = $directory === '' ? '' : $directory . '/';
        $results = [];
        foreach (array_keys($paths) as $key) {
            $path = (string) $key; // PHP coerces numeric string array keys to integers.
            if (str_starts_with($path, $prefix) && ($recursive || self::parent($path) === $directory)) {
                $results[] = $path;
            }
        }
        sort($results, SORT_STRING);

        return $results;
    }
}

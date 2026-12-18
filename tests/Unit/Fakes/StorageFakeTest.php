<?php
declare(strict_types=1);

namespace MonkeysLegion\Testing\Tests\Unit\Fakes;

use DateInterval;
use DateTimeImmutable;
use InvalidArgumentException;
use MonkeysLegion\Files\Contracts\StorageInterface;
use MonkeysLegion\Files\Exception\FileNotFoundException;
use MonkeysLegion\Files\Visibility;
use MonkeysLegion\Testing\Fakes\ClockFake;
use MonkeysLegion\Testing\Fakes\StorageFake;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class StorageFakeTest extends TestCase
{
    #[Test]
    public function stores_binary_and_empty_files_with_metadata_without_sharing_state(): void
    {
        $storage = new StorageFake();
        self::assertInstanceOf(StorageInterface::class, $storage);
        $data = "\xff\0foo";
        self::assertTrue($storage->put('/docs//./binary/', $data, ['visibility' => Visibility::Public]));
        $storage->assertExists('docs/binary');
        $storage->assertContents('docs/binary', $data);
        self::assertSame(5, $storage->size('docs/binary'));
        self::assertSame(hash('sha256', $data), $storage->checksum('docs/binary'));
        self::assertSame(hash('md5', $data), $storage->checksum('docs/binary', 'md5'));
        self::assertSame(0, $storage->lastModified('docs/binary'));
        self::assertSame(Visibility::Public, $storage->visibility('docs/binary'));
        (new StorageFake())->assertMissing('docs/binary');

        self::assertTrue($storage->put('docs/binary', ''));
        $storage->assertContents('docs/binary', '');
        self::assertSame(0, $storage->size('docs/binary'));
        self::assertSame(Visibility::Private, $storage->visibility('docs/binary'));
        self::assertSame(0, $storage->lastModified('docs/binary'));
        self::assertTrue($storage->delete('docs/binary'));
        self::assertTrue($storage->delete('docs/binary'));
        $storage->assertMissing('docs/binary');
        self::assertNull($storage->get('docs/binary'));
        self::assertNull($storage->getStream('docs/binary'));
        self::assertNull($storage->size('docs/binary'));
        self::assertNull($storage->mimeType('docs/binary'));
        self::assertNull($storage->checksum('docs/binary'));
        self::assertNull($storage->lastModified('docs/binary'));
        self::assertNull($storage->visibility('docs/binary'));
    }

    #[Test]
    public function sniffs_mime_type_from_contents_not_extension(): void
    {
        $storage = new StorageFake();
        $storage->put('note.png', "Just plain text.\n");

        self::assertSame(extension_loaded('fileinfo') ? 'text/plain' : null, $storage->mimeType('note.png'));
    }

    #[Test]
    public function content_writes_use_the_clock_and_append_and_prepend_preserve_visibility(): void
    {
        $clock = new ClockFake(new DateTimeImmutable('@100'));
        $storage = new StorageFake($clock, defaultVisibility: Visibility::Public);
        self::assertTrue($storage->append('words', 'middle'));
        self::assertSame(100, $storage->lastModified('words'));
        self::assertSame(Visibility::Public, $storage->visibility('words'));
        $clock->advance(new DateInterval('PT3S'));
        $storage->setVisibility('words', Visibility::Private);
        self::assertSame(100, $storage->lastModified('words'));

        self::assertTrue($storage->append('words', '-end'));
        self::assertSame(103, $storage->lastModified('words'));
        self::assertSame(Visibility::Private, $storage->visibility('words'));
        $clock->advance(new DateInterval('PT2S'));
        self::assertTrue($storage->prepend('words', 'start-'));
        $storage->assertContents('words', 'start-middle-end');
        self::assertSame(105, $storage->lastModified('words'));
        self::assertSame(Visibility::Private, $storage->visibility('words'));

        self::assertTrue($storage->prepend('another', 'first'));
        self::assertSame(Visibility::Public, $storage->visibility('another'));
        $storage->assertContents('another', 'first');
    }

    #[Test]
    public function streams_use_the_current_input_position_and_return_independent_readers(): void
    {
        $storage = new StorageFake(new ClockFake(new DateTimeImmutable('@123')));
        $input = fopen('php://memory', 'r+b');
        self::assertIsResource($input);
        try {
            fwrite($input, 'prefix:payload');
            fseek($input, 7);
            self::assertTrue($storage->putStream('data', $input, ['visibility' => Visibility::Public]));
            self::assertSame(14, ftell($input));
        } finally {
            fclose($input);
        }

        self::assertSame(123, $storage->lastModified('data'));
        self::assertSame(Visibility::Public, $storage->visibility('data'));
        self::assertFalse($storage->putStream('data', $input));
        self::assertFalse($storage->putStream('data', 'invalid'));
        $writeOnly = fopen('php://output', 'wb');
        self::assertIsResource($writeOnly);
        try {
            self::assertFalse($storage->putStream('data', $writeOnly));
        } finally {
            fclose($writeOnly);
        }
        $storage->assertContents('data', 'payload');

        $first = $storage->getStream('data');
        $second = $storage->getStream('data');
        self::assertIsResource($first);
        self::assertIsResource($second);
        try {
            self::assertSame('pay', fread($first, 3));
            self::assertSame('payload', stream_get_contents($second));
            fwrite($first, '!');
            $storage->assertContents('data', 'payload');
        } finally {
            fclose($first);
            fclose($second);
        }
    }

    #[Test]
    public function copies_and_moves_contents_and_visibility_with_a_new_destination_timestamp(): void
    {
        $clock = new ClockFake();
        $storage = new StorageFake($clock);
        $storage->put('original', 'content', ['visibility' => Visibility::Public]);
        $storage->put('copied/file', 'stale');
        $clock->advance(new DateInterval('PT10S'));
        self::assertTrue($storage->copy('original', 'copied/file'));
        $storage->assertContents('original', 'content');
        $storage->assertContents('copied/file', 'content');
        self::assertSame(0, $storage->lastModified('original'));
        self::assertSame(10, $storage->lastModified('copied/file'));
        self::assertSame(Visibility::Public, $storage->visibility('copied/file'));

        $clock->advance(new DateInterval('PT10S'));
        self::assertFalse($storage->move('copied/file', 'original/blocked'));
        $storage->assertExists('copied/file');
        self::assertTrue($storage->move('copied/file', 'moved/file'));
        $storage->assertMissing('copied/file');
        $storage->assertContents('moved/file', 'content');
        self::assertSame(20, $storage->lastModified('moved/file'));
        self::assertSame(Visibility::Public, $storage->visibility('moved/file'));

        $clock->advance(new DateInterval('PT10S'));
        self::assertTrue($storage->move('moved/file', '/moved//file'));
        self::assertTrue($storage->copy('moved/file', '/moved//file'));
        $storage->assertContents('moved/file', 'content');
        self::assertSame(20, $storage->lastModified('moved/file'));
    }

    #[Test]
    #[DataProvider('missingSourceOperations')]
    public function operations_that_require_an_existing_file_throw(string $method, array $arguments): void
    {
        $storage = new StorageFake();
        $this->expectException(FileNotFoundException::class);
        $storage->$method('missing', ...$arguments);
    }

    public static function missingSourceOperations(): iterable
    {
        yield 'copy' => ['copy', ['destination']];
        yield 'move' => ['move', ['destination']];
        yield 'visibility' => ['setVisibility', [Visibility::Public]];
    }

    #[Test]
    public function lists_and_deletes_directory_trees_including_empty_directories(): void
    {
        $storage = new StorageFake();
        $storage->put('tree/z.txt', 'z');
        $storage->put('tree/nested/deeper/a.txt', 'a');
        $storage->put('treehouse/keep.txt', 'keep');
        $storage->put('42', 'root file');
        self::assertTrue($storage->makeDirectory('/tree//empty/inner'));
        self::assertTrue($storage->makeDirectory('10'));
        self::assertTrue($storage->makeDirectory('2'));
        self::assertTrue($storage->makeDirectory('tree/empty'));
        self::assertFalse($storage->put('tree', 'blocked'));
        self::assertFalse($storage->makeDirectory('tree/z.txt/blocked'));
        self::assertFalse($storage->put('/', 'blocked'));

        self::assertSame(['42'], $storage->files());
        self::assertSame(['10', '2', 'tree', 'treehouse'], $storage->directories());
        self::assertSame(['tree/z.txt'], $storage->files('tree'));
        self::assertSame(['tree/nested/deeper/a.txt', 'tree/z.txt'], $storage->files('/tree/', recursive: true));
        self::assertSame(['tree/empty', 'tree/nested'], $storage->directories('tree'));
        self::assertSame(
            ['tree/empty', 'tree/empty/inner', 'tree/nested', 'tree/nested/deeper'],
            $storage->directories('tree', recursive: true),
        );
        self::assertSame([], $storage->files('missing', recursive: true));
        $storage->assertMissing('tree'); // Existence checks are for files, not directories.

        self::assertTrue($storage->delete('tree/nested/deeper/a.txt'));
        self::assertSame(['tree/nested/deeper'], $storage->directories('tree/nested'));
        self::assertTrue($storage->deleteDirectory('tree'));
        self::assertTrue($storage->deleteDirectory('tree'));
        $storage->assertMissing('tree/z.txt');
        self::assertSame(['10', '2', 'treehouse'], $storage->directories(recursive: true));
        $storage->assertContents('treehouse/keep.txt', 'keep');
        self::assertTrue($storage->deleteDirectory('/'));
        self::assertSame([], $storage->files(recursive: true));
        self::assertSame([], $storage->directories(recursive: true));
    }

    #[Test]
    public function exposes_the_memory_driver_identity_and_a_placeholder_url(): void
    {
        $storage = new StorageFake();
        self::assertSame('memory', $storage->getDriver());
        self::assertSame('/memory/docs/a.txt', $storage->url('/docs//./a.txt'));
        $storage->assertMissing('docs/a.txt');
    }

    #[Test]
    #[DataProvider('invalidPaths')]
    public function rejects_invalid_paths(string $path): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new StorageFake())->put($path, 'content');
    }

    public static function invalidPaths(): iterable
    {
        yield 'traversal' => ['sub/../file'];
        yield 'NUL' => ["file\0.txt"];
    }

    #[Test]
    #[DataProvider('failingAssertions')]
    public function assertions_fail_with_the_path_in_the_message(string $method, string $path, array $arguments): void
    {
        $storage = new StorageFake();
        $storage->put('exists.txt', 'actual');
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage($path);
        $storage->$method($path, ...$arguments);
    }

    public static function failingAssertions(): iterable
    {
        yield 'missing file' => ['assertExists', 'absent.txt', []];
        yield 'unexpected file' => ['assertMissing', 'exists.txt', []];
        yield 'incorrect contents' => ['assertContents', 'exists.txt', ['expected']];
        yield 'missing is not empty' => ['assertContents', 'absent.txt', ['']];
    }
}

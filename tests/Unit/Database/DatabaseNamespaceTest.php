<?php
declare(strict_types=1);

namespace MonkeysLegion\Testing\Tests\Unit\Database;

use InvalidArgumentException;
use MonkeysLegion\Testing\Database\DatabaseNamespace;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DatabaseNamespaceTest extends TestCase
{
    public function testNamingIsDeterministicAndAcceptsNumericWorkerTokens(): void
    {
        $name = DatabaseNamespace::forWorker('Accounts API', 0, 'run-1');

        self::assertSame($name, DatabaseNamespace::forWorker('Accounts API', '0', 'run-1'));
        self::assertStringStartsWith('ml_test_accounts_api_', $name);
        self::assertNotSame($name, DatabaseNamespace::forWorker('Accounts API', '00', 'run-1'));
    }

    public function testNamesDistinguishSerialWorkersAndConcurrentRuns(): void
    {
        $names = [
            DatabaseNamespace::forWorker('accounts'),
            DatabaseNamespace::forWorker('accounts', 'serial'),
            DatabaseNamespace::forWorker('accounts', 1),
            DatabaseNamespace::forWorker('accounts', 2),
            DatabaseNamespace::forWorker('accounts', 1, 'run-1'),
            DatabaseNamespace::forWorker('accounts', 1, 'run-2'),
        ];

        self::assertCount(count($names), array_unique($names));
    }

    public function testNormalizationAndTruncationDoNotMergeDifferentInputs(): void
    {
        $prefix = str_repeat('a', 80);
        $first = DatabaseNamespace::forWorker($prefix . 'x', 'task-1', 'build-1');
        $second = DatabaseNamespace::forWorker($prefix . 'y', 'task-1', 'build-1');

        self::assertSame(63, strlen($first));
        self::assertNotSame($first, $second);
        self::assertNotSame(
            DatabaseNamespace::forWorker('API-suite', 'a/b', 'c'),
            DatabaseNamespace::forWorker('api_suite', 'a/b', 'c'),
        );
        self::assertNotSame(
            DatabaseNamespace::forWorker('api_suite', 'a/b', 'c'),
            DatabaseNamespace::forWorker('api_suite', 'a', 'b/c'),
        );
    }

    public function testArbitraryLabelsProduceOnlyPortableIdentifierCharacters(): void
    {
        $name = DatabaseNamespace::forWorker('数据', '../worker:1', 'job.1/2');

        self::assertMatchesRegularExpression('/\Aml_test_suite_[a-f0-9]{32}\z/', $name);
    }

    #[DataProvider('blankInputs')]
    public function testBlankInputsAreRejected(string $suite, string|int|null $worker, ?string $run): void
    {
        $this->expectException(InvalidArgumentException::class);

        DatabaseNamespace::forWorker($suite, $worker, $run);
    }

    /** @return iterable<string, array{string, string|int|null, ?string}> */
    public static function blankInputs(): iterable
    {
        yield 'empty suite' => ['', null, null];
        yield 'whitespace suite' => [" \t", null, null];
        yield 'empty worker' => ['accounts', '', null];
        yield 'whitespace worker' => ['accounts', "\n", null];
        yield 'empty run' => ['accounts', 1, ''];
        yield 'whitespace run' => ['accounts', 1, ' '];
    }
}

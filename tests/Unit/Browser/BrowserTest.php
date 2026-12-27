<?php
declare(strict_types=1);

namespace MonkeysLegion\Testing\Tests\Unit\Browser;

use InvalidArgumentException;
use MonkeysLegion\Testing\Browser\Browser;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class BrowserTest extends TestCase
{
    #[TestWith(['file:///tmp'])]
    #[TestWith(['https://name:password@example.com'])]
    #[TestWith(['https://example.com/path'])]
    public function testRejectsInvalidBaseUrl(string $url): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Browser($url);
    }

    #[TestWith(['//example.com'])]
    #[TestWith(['/\\example.com'])]
    #[TestWith(["/\t/example.com"])]
    public function testVisitRequiresRootRelativePath(string $path): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new Browser('http://localhost'))->visit($path);
    }

    public function testRejectsEmptyScenario(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new Browser('http://localhost'))->run();
    }

    public function testBrowserWaitsForVisibleUpdatesAndIsolatesRuns(): void
    {
        $nodeProject = getenv('ML_TEST_PLAYWRIGHT_PROJECT');
        if ($nodeProject === false || $nodeProject === '') {
            self::markTestSkipped('Set ML_TEST_PLAYWRIGHT_PROJECT to run the Chromium integration.');
        }
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($socket);
        $address = stream_socket_get_name($socket, false);
        fclose($socket);
        $server = proc_open([PHP_BINARY, '-S', $address, __DIR__ . '/fixture.php'],
            [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        self::assertIsResource($server);
        fclose($pipes[0]);
        try {
            for ($i = 0; $i < 50; $i++) {
                $connection = @stream_socket_client('tcp://' . $address, timeout: 0.1);
                if (is_resource($connection)) {
                    fclose($connection);
                    break;
                }
                usleep(20_000);
            }
            self::assertLessThan(50, $i, 'The fixture server did not start.');
            $browser = new Browser('http://' . $address, stepTimeoutMs: 2_000, nodeProject: $nodeProject);
            $browser->visit('/')->assertSee('Fresh')->fill('#value', 'Hello')->click('#submit')
                ->waitForVisible('#result')->assertSee('Saved: Hello')
                ->visit('/#result')->assertSee('Saved: Hello')->run();
            $browser->visit('/')->assertSee('Fresh')->run();

            try {
                $browser->visit('/missing')->run();
                self::fail('A 404 response should fail the visit.');
            } catch (AssertionFailedError $error) {
                self::assertSame('Browser step 1 (visit) failed or timed out.', $error->getMessage());
            }

            $this->expectException(AssertionFailedError::class);
            $this->expectExceptionMessage('Browser step 2 (see) failed or timed out.');
            $browser->visit('/')->assertSee('Hidden text')->run();
        } finally {
            proc_terminate($server);
            proc_close($server);
        }
    }
}

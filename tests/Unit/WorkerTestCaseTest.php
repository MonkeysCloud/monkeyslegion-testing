<?php

declare(strict_types=1);

namespace MonkeysLegion\Testing\Tests\Unit;

use MonkeysLegion\Http\Message\Response;
use MonkeysLegion\Http\Message\ServerRequest;
use MonkeysLegion\Http\Message\Stream;
use MonkeysLegion\Http\Message\Uri;
use MonkeysLegion\Testing\WorkerTestCase;
use PHPUnit\Framework\AssertionFailedError;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class WorkerTestCaseTest extends WorkerTestCase
{
    public function testProbeMatchesAcrossIndependentFixtures(): void
    {
        $this->assertRequestIsolation(
            boot: static fn (): RequestHandlerInterface => new ExampleWorker(false),
            first: static fn (): ServerRequestInterface => self::request('/en'),
            second: static fn (): ServerRequestInterface => self::request('/es'),
        );
    }

    public function testHarnessDetectsRetainedFixtureState(): void
    {
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('The probe response or worker state changed');
        $this->assertRequestIsolation(
            boot: static fn (): RequestHandlerInterface => new ExampleWorker(true),
            first: static fn (): ServerRequestInterface => self::request('/en'),
            second: static fn (): ServerRequestInterface => self::request('/es'),
            observe: static fn (ResponseInterface $response): array => ['locale' => $response->getHeaderLine('Content-Language')],
        );
    }

    private static function request(string $path): ServerRequestInterface
    {
        return new ServerRequest(method: 'GET', uri: new Uri($path), body: Stream::empty());
    }
}

final class ExampleWorker implements RequestHandlerInterface
{
    private ?string $locale = null;

    public function __construct(private readonly bool $retainState) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $locale = ltrim($request->getUri()->getPath(), '/');
        if ($this->retainState) {
            $locale = $this->locale ??= $locale;
        }
        return Response::html($locale)->withHeader('Content-Language', $locale);
    }
}

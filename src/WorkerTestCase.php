<?php

declare(strict_types=1);

namespace MonkeysLegion\Testing;

use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/** Compare a request after a different request against its cold baseline. */
abstract class WorkerTestCase extends TestCase
{
    /**
     * @param callable(): RequestHandlerInterface $boot Creates an independent worker fixture.
     * @param callable(): ServerRequestInterface $first Creates the warm-up request.
     * @param callable(): ServerRequestInterface $second Creates a fresh equivalent probe per call.
     * @param null|callable(ResponseInterface, RequestHandlerInterface): array<string, mixed> $observe
     *        Optional deterministic projection of the response and worker state.
     */
    final protected function assertRequestIsolation(
        callable $boot,
        callable $first,
        callable $second,
        ?callable $observe = null,
    ): void {
        $observe ??= self::observeResponse(...);
        $cold = $boot();
        $coldProbe = $second();
        $expected = $observe($cold->handle($coldProbe), $cold);

        $warm = $boot();
        self::assertNotSame($cold, $warm, 'The fixture must boot two independent workers.');
        $warm->handle($first());
        $warmProbe = $second();
        self::assertNotSame($coldProbe, $warmProbe, 'Each probe must use a fresh request and streams.');
        $actual = $observe($warm->handle($warmProbe), $warm);

        self::assertSame($expected, $actual, 'The probe response or worker state changed after another request.');
    }

    /** @return array{status:int, headers:array<string, list<string>>, body:string} */
    private static function observeResponse(ResponseInterface $response): array
    {
        $headers = array_change_key_case($response->getHeaders(), CASE_LOWER);
        ksort($headers);

        return [
            'status' => $response->getStatusCode(),
            'headers' => $headers,
            'body' => (string) $response->getBody(),
        ];
    }
}

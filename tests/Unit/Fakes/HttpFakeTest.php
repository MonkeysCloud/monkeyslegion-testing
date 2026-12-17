<?php
declare(strict_types=1);

namespace MonkeysLegion\Testing\Tests\Unit\Fakes;

use LogicException;
use MonkeysLegion\HttpClient\DTO\ClientConfig;
use MonkeysLegion\HttpClient\DTO\HttpResponse;
use MonkeysLegion\HttpClient\DTO\RequestContext;
use MonkeysLegion\HttpClient\Enum\HttpMethod;
use MonkeysLegion\HttpClient\HttpClient;
use MonkeysLegion\Testing\Fakes\HttpFake;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class HttpFakeTest extends TestCase
{
    #[Test]
    public function returns_queued_responses_in_order_and_records_request_details(): void
    {
        $fake = new HttpFake();
        $fake->assertNothingSent();
        $response = new HttpResponse(204, '');
        $fake->enqueueJson(['id' => 42], statusCode: 201)->enqueue($response);
        $client = new HttpClient(new ClientConfig(baseUrl: 'https://example.test'), $fake);

        $created = $client->withHeader('X-Request', 'fixture')->post('/invoices', ['amount' => 12]);
        self::assertSame(201, $created->statusCode);
        self::assertSame('application/json', $created->header('Content-Type'));
        self::assertSame(['id' => 42], $created->json());
        self::assertSame($response, $client->get('/health', query: ['probe' => 'ready']));

        $fake->assertSent();
        $fake->assertSent('https://example.test/health?probe=ready');
        $fake->assertSent(static fn (RequestContext $request): bool =>
            $request->method === HttpMethod::POST
            && $request->url === 'https://example.test/invoices'
            && $request->headers['X-Request'] === 'fixture'
            && $request->body === '{"amount":12}'
        );
        $fake->assertSentCount(2);
        self::assertSame([HttpMethod::POST, HttpMethod::GET], array_column($fake->sent(), 'method'));
    }

    #[Test]
    public function assert_sent_fails_on_a_partial_url_and_does_not_dump_request_data(): void
    {
        $fake = (new HttpFake())->enqueue(new HttpResponse(200, ''));
        $fake->send(new RequestContext(HttpMethod::GET, 'https://example.test/path?secret=fixture'));

        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('No outbound request matched; 1 recorded.');
        $fake->assertSent('https://example.test/path');
    }

    #[Test]
    public function exhausted_queue_records_the_attempt_and_fails_without_a_network_fallback(): void
    {
        $fake = (new HttpFake())->enqueue(new HttpResponse(200, ''));
        $client = new HttpClient(transport: $fake);
        $client->get('https://example.test/stubbed');

        try {
            $client->get('https://example.test/unexpected');
            self::fail('Expected the fake to reject an unstubbed request.');
        } catch (LogicException $e) {
            self::assertSame('HttpFake has no queued response for this request.', $e->getMessage());
        }
        $fake->assertSentCount(2);
        $fake->assertSent('https://example.test/unexpected');
    }
}

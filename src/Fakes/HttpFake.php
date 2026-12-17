<?php
declare(strict_types=1);

namespace MonkeysLegion\Testing\Fakes;

use LogicException;
use MonkeysLegion\HttpClient\Contracts\TransportInterface;
use MonkeysLegion\HttpClient\DTO\HttpResponse;
use MonkeysLegion\HttpClient\DTO\RequestContext;
use PHPUnit\Framework\Assert;
use SplQueue;

/** A strict outbound transport that never makes network requests. */
final class HttpFake implements TransportInterface
{
    /** @var SplQueue<HttpResponse> */
    private readonly SplQueue $responses;

    /** @var list<RequestContext> */
    private array $sent = [];

    public function __construct()
    {
        $this->responses = new SplQueue();
    }

    public function enqueue(HttpResponse $response): self
    {
        $this->responses->enqueue($response);
        return $this;
    }

    /** @param array<string, mixed> $data */
    public function enqueueJson(array $data, int $statusCode = 200): self
    {
        return $this->enqueue(new HttpResponse(
            statusCode: $statusCode,
            body: json_encode($data, JSON_THROW_ON_ERROR),
            headers: ['Content-Type' => 'application/json'],
        ));
    }

    public function send(RequestContext $request): HttpResponse
    {
        $this->sent[] = $request;
        if ($this->responses->isEmpty()) {
            throw new LogicException('HttpFake has no queued response for this request.');
        }
        return $this->responses->dequeue();
    }

    /** @return list<RequestContext> Requests in send order, including attempts without a stub. */
    public function sent(): array
    {
        return $this->sent;
    }

    /** @param string|(callable(RequestContext): bool)|null $match Exact URL, predicate, or any request. */
    public function assertSent(string|callable|null $match = null): void
    {
        Assert::assertTrue($this->hasSent($match), sprintf('No outbound request matched; %d recorded.', count($this->sent)));
    }

    public function assertNothingSent(): void
    {
        $this->assertSentCount(0);
    }

    public function assertSentCount(int $expected): void
    {
        Assert::assertSame($expected, count($this->sent), 'Unexpected outbound request count.');
    }

    /** @param string|(callable(RequestContext): bool)|null $match */
    private function hasSent(string|callable|null $match): bool
    {
        foreach ($this->sent as $request) {
            if (match (true) {
                $match === null => true,
                is_string($match) => $request->url === $match,
                default => $match($request) === true,
            }) {
                return true;
            }
        }
        return false;
    }
}

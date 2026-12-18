<?php
declare(strict_types=1);

namespace MonkeysLegion\Testing\Fakes;

use Generator;
use InvalidArgumentException;
use LogicException;
use MonkeysLegion\Apex\Contract\ProviderInterface;
use MonkeysLegion\Apex\DTO\EmbeddingVector;
use MonkeysLegion\Apex\DTO\Message;
use MonkeysLegion\Apex\DTO\ModelInfo;
use MonkeysLegion\Apex\DTO\Response;
use MonkeysLegion\Apex\DTO\StreamChunk;
use MonkeysLegion\Apex\DTO\ToolCall;
use MonkeysLegion\Apex\Enum\StreamEvent;
use PHPUnit\Framework\Assert;
use SplQueue;

/**
 * An offline provider with one FIFO script for chat, streamChat and embed.
 * Tool calls are output observations, not evidence of tool execution.
 *
 * @phpstan-type Request array{operation: 'chat'|'streamChat', messages: list<Message>, options: array<string, mixed>}
 *     |array{operation: 'embed', inputs: list<string>}
 * @phpstan-type Step array{operation: 'chat', result: Response}
 *     |array{operation: 'streamChat', result: list<StreamChunk>}
 *     |array{operation: 'embed', result: list<EmbeddingVector>}
 */
final class ApexFake implements ProviderInterface
{
    /** @var SplQueue<Step> */
    private readonly SplQueue $script;

    /** @var array<string, ModelInfo> */
    private array $models = [];

    /** @var list<Request> */
    private array $requests = [];

    /** @var list<ToolCall|array<array-key, mixed>> */
    private array $returnedToolCalls = [];

    /** @param list<ModelInfo> $models */
    public function __construct(private readonly string $name = 'fake', array $models = [])
    {
        self::requireListOf($models, ModelInfo::class);
        $this->script = new SplQueue();
        foreach ($models as $model) {
            if (isset($this->models[$model->name])) {
                throw new InvalidArgumentException('ApexFake model names must be unique.');
            }
            $this->models[$model->name] = $model;
        }
    }

    public function enqueueChat(Response $response): self
    {
        $this->script->enqueue(['operation' => 'chat', 'result' => $response]);
        return $this;
    }

    /** @param list<StreamChunk> $chunks */
    public function enqueueStream(array $chunks): self
    {
        self::requireListOf($chunks, StreamChunk::class);
        $this->script->enqueue(['operation' => 'streamChat', 'result' => $chunks]);
        return $this;
    }

    /** @param list<EmbeddingVector> $vectors */
    public function enqueueEmbeddings(array $vectors): self
    {
        self::requireListOf($vectors, EmbeddingVector::class);
        $this->script->enqueue(['operation' => 'embed', 'result' => $vectors]);
        return $this;
    }

    /**
     * @param list<Message> $messages
     * @param array<string, mixed> $options
     */
    public function chat(array $messages, array $options = []): Response
    {
        $this->requests[] = ['operation' => 'chat', 'messages' => $messages, 'options' => $options];
        $response = $this->take('chat');
        foreach ($response->toolCalls ?? [] as $call) {
            $this->returnedToolCalls[] = $call;
        }
        return $response;
    }

    /**
     * Records the request and reserves its script entry at invocation, not at iteration.
     * Tool payloads are observed only as their chunks are yielded.
     *
     * @param list<Message> $messages
     * @param array<string, mixed> $options
     * @return Generator<int, StreamChunk>
     */
    public function streamChat(array $messages, array $options = []): Generator
    {
        $this->requests[] = ['operation' => 'streamChat', 'messages' => $messages, 'options' => $options];
        return $this->emit($this->take('streamChat'));
    }

    /**
     * @param list<string> $inputs
     * @return list<EmbeddingVector>
     */
    public function embed(array $inputs): array
    {
        $this->requests[] = ['operation' => 'embed', 'inputs' => $inputs];
        return $this->take('embed');
    }

    public function modelInfo(string $model): ModelInfo
    {
        return $this->models[$model] ?? throw new LogicException('ApexFake has no metadata for the requested model.');
    }

    /** @return list<ModelInfo> */
    public function listModels(): array
    {
        return array_values($this->models);
    }

    public function name(): string
    {
        return $this->name;
    }

    /** @return list<Request> Includes rejected attempts; metadata lookups are not requests. */
    public function requests(): array
    {
        return $this->requests;
    }

    /** @return list<ToolCall|array<array-key, mixed>> Chat DTOs and raw yielded ToolCall-event payloads. */
    public function returnedToolCalls(): array
    {
        return $this->returnedToolCalls;
    }

    /** @param string|(callable(Request): bool)|null $match Operation, predicate, or any request. */
    public function assertRequested(string|callable|null $match = null): void
    {
        $found = array_any($this->requests, static fn (array $request): bool => match (true) {
            $match === null => true,
            is_string($match) => $request['operation'] === $match,
            default => $match($request) === true,
        });
        Assert::assertTrue($found, sprintf('No Apex request matched; %d recorded.', count($this->requests)));
    }

    public function assertRequestCount(int $expected): void
    {
        Assert::assertSame($expected, count($this->requests), 'Unexpected Apex request count.');
    }

    /** @param string|(callable(ToolCall|array<array-key, mixed>): bool)|null $match Exact name, predicate, or any call. */
    public function assertToolCallReturned(string|callable|null $match = null): void
    {
        $found = array_any($this->returnedToolCalls, static fn (ToolCall|array $call): bool => match (true) {
            $match === null => true,
            is_string($match) => ($call instanceof ToolCall ? $call->name : ($call['name'] ?? null)) === $match,
            default => $match($call) === true,
        });
        Assert::assertTrue(
            $found,
            sprintf('No returned Apex tool call matched; %d recorded.', count($this->returnedToolCalls)),
        );
    }

    public function assertReturnedToolCallCount(int $expected): void
    {
        Assert::assertSame($expected, count($this->returnedToolCalls), 'Unexpected returned Apex tool call count.');
    }

    /** A reserved stream counts as consumed even if its generator has not been read. */
    public function assertScriptConsumed(): void
    {
        Assert::assertCount(0, $this->script, 'Unused Apex script entries remain.');
    }

    /**
     * @param 'chat'|'streamChat'|'embed' $operation
     * @return ($operation is 'chat' ? Response : ($operation is 'streamChat' ? list<StreamChunk> : list<EmbeddingVector>))
     */
    private function take(string $operation): Response|array
    {
        if ($this->script->isEmpty()) {
            throw new LogicException("ApexFake has no queued result for {$operation}.");
        }
        $step = $this->script->bottom();
        if ($step['operation'] !== $operation) {
            throw new LogicException(
                "ApexFake expected {$step['operation']}, got {$operation}; script entry was not consumed.",
            );
        }
        $this->script->dequeue();
        return $step['result'];
    }

    /**
     * @param list<StreamChunk> $chunks
     * @return Generator<int, StreamChunk>
     */
    private function emit(array $chunks): Generator
    {
        foreach ($chunks as $chunk) {
            if ($chunk->event === StreamEvent::ToolCall && $chunk->toolCall !== null) {
                $this->returnedToolCalls[] = $chunk->toolCall;
            }
            yield $chunk;
        }
    }

    /**
     * @param array<array-key, mixed> $values
     * @param class-string $type
     */
    private static function requireListOf(array $values, string $type): void
    {
        if (!array_is_list($values)) {
            throw new InvalidArgumentException("ApexFake expects a list of {$type}.");
        }
        foreach ($values as $value) {
            if (!$value instanceof $type) {
                throw new InvalidArgumentException("ApexFake expects a list of {$type}.");
            }
        }
    }
}

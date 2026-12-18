<?php
declare(strict_types=1);

namespace MonkeysLegion\Testing\Tests\Unit\Fakes;

use InvalidArgumentException;
use LogicException;
use MonkeysLegion\Apex\AI;
use MonkeysLegion\Apex\DTO\EmbeddingVector;
use MonkeysLegion\Apex\DTO\Message;
use MonkeysLegion\Apex\DTO\ModelInfo;
use MonkeysLegion\Apex\DTO\Response;
use MonkeysLegion\Apex\DTO\StreamChunk;
use MonkeysLegion\Apex\DTO\ToolCall;
use MonkeysLegion\Apex\DTO\Usage;
use MonkeysLegion\Apex\Enum\FinishReason;
use MonkeysLegion\Apex\Enum\ModelTier;
use MonkeysLegion\Apex\Enum\Role;
use MonkeysLegion\Apex\Enum\StreamEvent;
use MonkeysLegion\Apex\Tool\Attribute\Tool;
use MonkeysLegion\Testing\Fakes\ApexFake;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ApexFakeTest extends TestCase
{
    #[Test]
    public function uses_one_fifo_and_preserves_dtos_and_stream_payloads(): void
    {
        $usage = new Usage(3, 4);
        $response = new Response('First', FinishReason::Stop, $usage, metadata: ['fixture' => true]);
        $payload = ['id' => 'stream-1', 'name' => 'lookup', 'arguments' => ['key' => 'A']];
        $chunks = [
            new StreamChunk(StreamEvent::TextDelta, delta: 'prefix '),
            new StreamChunk(StreamEvent::ToolCall, toolCall: $payload),
            new StreamChunk(StreamEvent::ObjectPartial, partialObject: ['status' => 'draft']),
            new StreamChunk(StreamEvent::Done, usage: $usage, finishReason: FinishReason::ToolCall->value),
        ];
        $vectors = [new EmbeddingVector('hello', [0.5, -0.5], 2, 'fixture-embedding')];
        $fake = (new ApexFake())->enqueueChat($response)->enqueueStream($chunks)->enqueueEmbeddings($vectors);
        $messages = [Message::user('hello')];
        $options = ['model' => 'fixture'];

        self::assertSame($response, $fake->chat($messages, $options));
        $stream = $fake->streamChat($messages, $options);
        self::assertSame($vectors, $fake->embed(['hello']));
        $fake->assertScriptConsumed();
        $fake->assertReturnedToolCallCount(0);
        self::assertSame($chunks, iterator_to_array($stream));
        self::assertSame([$payload], $fake->returnedToolCalls());
        $fake->assertToolCallReturned('lookup');
        $fake->assertToolCallReturned(static fn (ToolCall|array $call): bool => is_array($call) && $call === $payload);
        $fake->assertRequestCount(3);
        $fake->assertRequested('embed');
        $fake->assertRequested(static fn (array $request): bool =>
            $request['operation'] === 'streamChat'
            && $request['messages'] === $messages
            && $request['options'] === $options
        );
        self::assertSame([
            ['operation' => 'chat', 'messages' => $messages, 'options' => $options],
            ['operation' => 'streamChat', 'messages' => $messages, 'options' => $options],
            ['operation' => 'embed', 'inputs' => ['hello']],
        ], $fake->requests());
    }

    #[Test]
    public function mismatch_records_the_attempt_without_consuming_the_next_entry(): void
    {
        $fake = (new ApexFake())->enqueueEmbeddings([]);
        try {
            $fake->chat([]);
            self::fail('Expected an out-of-order request to fail.');
        } catch (LogicException $e) {
            self::assertSame('ApexFake expected embed, got chat; script entry was not consumed.', $e->getMessage());
        }
        $fake->assertRequested('chat');
        self::assertSame([], $fake->embed([]));
        $fake->assertScriptConsumed();
    }

    #[Test]
    #[DataProvider('operations')]
    public function unscripted_operations_fail_at_invocation_and_record_the_attempt(string $operation): void
    {
        $fake = new ApexFake();
        try {
            $fake->{$operation}([]);
            self::fail('Expected the missing script entry to fail.');
        } catch (LogicException $e) {
            self::assertSame("ApexFake has no queued result for {$operation}.", $e->getMessage());
        }
        $fake->assertRequested($operation);
        $fake->assertRequestCount(1);
        (new ApexFake())->assertRequestCount(0);
    }

    /** @return iterable<list<string>> */
    public static function operations(): iterable
    {
        yield ['chat'];
        yield ['streamChat'];
        yield ['embed'];
    }

    #[Test]
    public function exposes_only_registered_model_metadata_without_consuming_the_script(): void
    {
        $first = new ModelInfo('first', 'offline', ModelTier::Fast, 2048, 128, 0.0, 0.0);
        $second = new ModelInfo('second', 'offline', ModelTier::Fast, 4096, 256, 0.0, 0.0);
        $fake = (new ApexFake(name: 'offline', models: [$first, $second]))->enqueueEmbeddings([]);

        self::assertSame('offline', $fake->name());
        self::assertSame([$first, $second], $fake->listModels());
        self::assertSame($second, $fake->modelInfo('second'));
        $fake->assertRequestCount(0);
        self::assertSame([], $fake->embed([]));
        $this->expectException(LogicException::class);
        $fake->modelInfo('unknown');
    }

    #[Test]
    public function rejects_invalid_script_payloads_at_setup(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new ApexFake())->enqueueStream([new Usage(0, 0)]);
    }

    #[Test]
    public function returning_a_call_does_not_execute_it_but_real_ai_sends_the_result_on_follow_up(): void
    {
        $tool = new class {
            public int $runs = 0;

            #[Tool(name: 'double', description: 'Double an integer.')]
            public function double(int $value): int
            {
                $this->runs++;
                return $value * 2;
            }
        };
        $call = new ToolCall('call-7', 'double', ['value' => 21]);
        $proposal = new Response('', FinishReason::ToolCall, new Usage(1, 1), toolCalls: [$call]);
        $final = new Response('The answer is 42.', FinishReason::Stop, new Usage(2, 4));
        $fake = (new ApexFake())->enqueueChat($proposal)->enqueueChat($proposal)->enqueueChat($final);

        self::assertSame($proposal, $fake->chat([Message::user('double 21')], ['tools' => [$tool]]));
        $fake->assertToolCallReturned(static fn (ToolCall|array $returned): bool => $returned === $call);
        self::assertSame(0, $tool->runs);

        self::assertSame($final, (new AI($fake))->generate('double 21', options: ['tools' => [$tool]]));
        self::assertSame(1, $tool->runs);
        $fake->assertRequestCount(3);
        $fake->assertReturnedToolCallCount(2); // The assistant message in the follow-up isn't counted again.
        $fake->assertRequested(static function (array $request) use ($call): bool {
            if ($request['operation'] !== 'chat' || count($request['messages']) !== 3) {
                return false;
            }
            [$user, $assistant, $result] = $request['messages'];
            return $user->role === Role::User
                && $assistant->role === Role::Assistant
                && $assistant->toolCalls === [$call]
                && $result->role === Role::Tool
                && $result->toolCallId === $call->id
                && $result->content === '42';
        });
        $fake->assertScriptConsumed();
    }

    #[Test]
    #[DataProvider('assertionFailures')]
    public function assertions_fail_when_expectations_are_not_met(string $method, array $args, string $message): void
    {
        $response = new Response('', FinishReason::ToolCall, new Usage(0, 0), toolCalls: [new ToolCall('1', 'lookup')]);
        $fake = (new ApexFake())->enqueueChat($response)->enqueueChat($response);
        $fake->chat([]);
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage($message);
        $fake->{$method}(...$args);
    }

    /** @return iterable<array{string, list<mixed>, string}> */
    public static function assertionFailures(): iterable
    {
        yield ['assertRequested', [static fn (array $request): bool => false], 'No Apex request matched'];
        yield ['assertToolCallReturned', ['look'], 'No returned Apex tool call matched'];
        yield ['assertScriptConsumed', [], 'Unused Apex script entries remain'];
    }
}

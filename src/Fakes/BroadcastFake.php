<?php
declare(strict_types=1);

namespace MonkeysLegion\Testing\Fakes;

use MonkeysLegion\Sockets\Contracts\BroadcasterInterface;
use MonkeysLegion\Sockets\Contracts\MessageInterface;
use PHPUnit\Framework\Assert;
use RuntimeException;

/** Records the outbound envelope (without a wall-clock timestamp or transport). */
final class BroadcastFake implements BroadcasterInterface
{
    private string $type = 'broadcast';
    private ?string $target = null;

    /** @var list<array{type: string, target: ?string, event: string, data: mixed}> */
    private array $messages = [];

    public function broadcast(MessageInterface|string $message): void
    {
        $this->raw($message);
    }

    public function to(string $tag): self
    {
        $this->type = 'tag';
        $this->target = $tag;
        return $this;
    }

    public function toConnection(string $connectionId): self
    {
        $this->type = 'connection';
        $this->target = $connectionId;
        return $this;
    }

    public function publicChannel(string $name): self
    {
        return $this->to("public:{$name}");
    }

    public function privateChannel(string $name): self
    {
        return $this->to("private:{$name}");
    }

    /** @param array<string, scalar> $parameters */
    public function channel(string $pattern, array $parameters): self
    {
        foreach ($parameters as $key => $value) {
            $pattern = str_replace('{' . $key . '}', (string) $value, $pattern);
        }

        if (preg_match('/\{[a-zA-Z0-9_]+\}/', $pattern)) {
            throw new RuntimeException('Broadcast channel has unresolved placeholders.');
        }

        return $this->to($pattern);
    }

    public function emit(string $event, mixed $data = []): void
    {
        $this->messages[] = ['type' => $this->type, 'target' => $this->target, 'event' => $event, 'data' => $data];
        $this->type = 'broadcast';
        $this->target = null;
    }

    public function raw(MessageInterface|string $message): void
    {
        $this->emit('raw', $message instanceof MessageInterface ? $message->getPayload() : $message);
    }

    /** @return list<array{type: string, target: ?string, event: string, data: mixed}> */
    public function broadcasts(): array
    {
        return $this->messages;
    }

    /** @param string|(callable(array{type: string, target: ?string, event: string, data: mixed}): bool)|null $match */
    public function assertBroadcasted(string|callable|null $match = null): void
    {
        Assert::assertTrue($this->matches($match), 'No broadcast matched.');
    }

    /** @param string|(callable(array{type: string, target: ?string, event: string, data: mixed}): bool)|null $match */
    public function assertNotBroadcasted(string|callable|null $match = null): void
    {
        Assert::assertFalse($this->matches($match), 'A broadcast matched.');
    }

    public function assertBroadcastCount(int $expected): void
    {
        Assert::assertCount($expected, $this->messages);
    }

    /** @param string|(callable(array{type: string, target: ?string, event: string, data: mixed}): bool)|null $match */
    private function matches(string|callable|null $match): bool
    {
        foreach ($this->messages as $message) {
            if ($match === null || (is_string($match) ? $message['event'] === $match : $match($message) === true)) {
                return true;
            }
        }

        return false;
    }
}

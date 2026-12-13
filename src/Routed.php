<?php

declare(strict_types=1);

namespace Flezha;

use Flezha\Exception\FlezhaException;

/**
 * One request of a routed call end: the relay and entry channel it goes to,
 * the key that chooses a partition group's member, and the value, which is
 * all the call sends. A Response's request holds only that value.
 */
final readonly class Routed
{
    public function __construct(
        public string $relay,
        public string $channel,
        public mixed $value,
        public ?string $key = null,
    ) {
    }

    /**
     * The request a model's tool call names: the entry of `$callable` (as
     * {@see Ctx::callable()} gives it) called `$name`, its `$arguments` split
     * into relay, key and value as the MCP endpoint splits them.
     *
     * @param list<array<string, mixed>> $callable
     * @param array<string, mixed>       $arguments
     * @throws FlezhaException `relay.not_allowed` for a name `$callable` does not hold
     */
    public static function fromTool(array $callable, string $name, array $arguments): self
    {
        foreach ($callable as $entry) {
            if ($entry['name'] !== $name) {
                continue;
            }
            $relay = $arguments['relay'] ?? null;
            $key = $arguments['key'] ?? null;
            unset($arguments['relay'], $arguments['key']);
            $argument = $entry['argument'] ?? null;

            return new self(
                is_string($relay) ? $relay : '',
                (string) $entry['channel'],
                $argument === null ? $arguments : ($arguments[$argument] ?? null),
                is_string($key) ? $key : null,
            );
        }
        $only = implode(', ', array_values(array_unique(array_column($callable, 'factory'))));

        throw new FlezhaException('relay.not_allowed', ['target' => $name, 'only' => $only]);
    }
}

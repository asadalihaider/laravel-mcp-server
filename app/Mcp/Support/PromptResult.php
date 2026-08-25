<?php

declare(strict_types=1);

namespace App\Mcp\Support;

/**
 * The messages a prompt expands into, in MCP's `prompts/get` shape.
 */
final class PromptResult
{
    /** @var list<array<string, mixed>> */
    private array $messages = [];

    public function __construct(public readonly string $description) {}

    public function user(string $text): self
    {
        return $this->message('user', $text);
    }

    public function assistant(string $text): self
    {
        return $this->message('assistant', $text);
    }

    private function message(string $role, string $text): self
    {
        $this->messages[] = [
            'role' => $role,
            'content' => ['type' => 'text', 'text' => $text],
        ];

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'description' => $this->description,
            'messages' => $this->messages,
        ];
    }
}

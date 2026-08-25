<?php

declare(strict_types=1);

namespace App\Mcp\Server;

/**
 * Per-connection protocol state.
 *
 * stdio holds one of these for the life of the process. The HTTP transport
 * serialises it into the cache under the Mcp-Session-Id so that a handshake on
 * one request is still in force on the next.
 */
final class SessionState
{
    public bool $initialized = false;

    public ?string $protocolVersion = null;

    /** @var array<string, mixed>|null */
    public ?array $clientInfo = null;

    /** @var array<string, mixed> */
    public array $clientCapabilities = [];

    public function clientName(): ?string
    {
        $name = $this->clientInfo['name'] ?? null;
        $version = $this->clientInfo['version'] ?? null;

        if (! is_string($name)) {
            return null;
        }

        return is_string($version) ? $name.'/'.$version : $name;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'initialized' => $this->initialized,
            'protocolVersion' => $this->protocolVersion,
            'clientInfo' => $this->clientInfo,
            'clientCapabilities' => $this->clientCapabilities,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        $state = new self;
        $state->initialized = (bool) ($data['initialized'] ?? false);
        $state->protocolVersion = is_string($data['protocolVersion'] ?? null) ? $data['protocolVersion'] : null;
        $state->clientInfo = is_array($data['clientInfo'] ?? null) ? $data['clientInfo'] : null;
        $state->clientCapabilities = is_array($data['clientCapabilities'] ?? null) ? $data['clientCapabilities'] : [];

        return $state;
    }
}

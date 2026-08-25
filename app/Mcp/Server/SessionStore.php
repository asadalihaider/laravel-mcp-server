<?php

declare(strict_types=1);

namespace App\Mcp\Server;

use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Support\Str;

/**
 * Persists streamable-HTTP session state between requests.
 *
 * stdio does not need this: one process is one session. HTTP does, because the
 * handshake happens on one request and every later request has to be recognised
 * as belonging to the same negotiated session.
 */
final class SessionStore
{
    private const PREFIX = 'mcp:session:';

    public function __construct(
        private readonly Cache $cache,
        private readonly int $ttlSeconds = 3600,
    ) {}

    public function create(): string
    {
        // Cryptographically random, not sequential: a session id is a bearer
        // credential for the duration of the session.
        $id = bin2hex(random_bytes(16));

        $this->put($id, new SessionState);

        return $id;
    }

    public function exists(string $id): bool
    {
        return $this->cache->has(self::PREFIX.$id);
    }

    public function get(string $id): ?SessionState
    {
        $data = $this->cache->get(self::PREFIX.$id);

        return is_array($data) ? SessionState::fromArray($data) : null;
    }

    public function put(string $id, SessionState $state): void
    {
        $this->cache->put(self::PREFIX.$id, $state->toArray(), $this->ttlSeconds);
    }

    public function forget(string $id): void
    {
        $this->cache->forget(self::PREFIX.$id);
    }

    public static function isWellFormed(string $id): bool
    {
        // The spec requires visible ASCII; this server issues hex, so anything else
        // is rejected before it reaches the cache.
        return $id !== '' && Str::length($id) <= 128 && preg_match('/^[a-zA-Z0-9._-]+$/', $id) === 1;
    }
}

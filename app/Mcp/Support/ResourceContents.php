<?php

declare(strict_types=1);

namespace App\Mcp\Support;

/**
 * The body of a `resources/read` result for one URI.
 */
final readonly class ResourceContents
{
    private function __construct(
        public string $uri,
        public string $mimeType,
        public ?string $text = null,
        public ?string $blob = null,
    ) {}

    public static function text(string $uri, string $mimeType, string $text): self
    {
        return new self($uri, $mimeType, text: $text);
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    public static function json(string $uri, array $data): self
    {
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return new self($uri, 'application/json', text: $json === false ? '{}' : $json);
    }

    public static function markdown(string $uri, string $text): self
    {
        return new self($uri, 'text/markdown', text: $text);
    }

    /** Binary payloads travel base64-encoded in the `blob` member. */
    public static function binary(string $uri, string $mimeType, string $bytes): self
    {
        return new self($uri, $mimeType, blob: base64_encode($bytes));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $payload = ['uri' => $this->uri, 'mimeType' => $this->mimeType];

        if ($this->text !== null) {
            $payload['text'] = $this->text;
        }

        if ($this->blob !== null) {
            $payload['blob'] = $this->blob;
        }

        return $payload;
    }
}

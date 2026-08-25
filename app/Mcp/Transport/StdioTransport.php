<?php

declare(strict_types=1);

namespace App\Mcp\Transport;

use App\Mcp\Contracts\Transport;
use Illuminate\Support\Str;

/**
 * Newline-delimited JSON-RPC over stdin/stdout.
 *
 * This is the transport Claude Desktop and Claude Code use: the client spawns the
 * server as a child process and talks to it over the pipe.
 *
 * The single most important property of this class is that stdout carries nothing
 * but protocol frames. One stray `echo`, `dd()`, deprecation notice or progress
 * bar and the client's parser desynchronises and the session dies. Logging is
 * routed to a file channel, PHP's own display_errors is pointed at stderr, and
 * anything this class wants to say to a human goes to stderr too.
 */
final class StdioTransport implements Transport
{
    /** @var resource */
    private $input;

    /** @var resource */
    private $output;

    private bool $closed = false;

    private readonly string $sessionId;

    /**
     * @param  resource|null  $input
     * @param  resource|null  $output
     */
    public function __construct($input = null, $output = null, ?string $sessionId = null)
    {
        $this->input = $input ?? STDIN;
        $this->output = $output ?? STDOUT;
        $this->sessionId = $sessionId ?? (string) Str::uuid();
    }

    public function name(): string
    {
        return 'stdio';
    }

    public function sessionId(): string
    {
        // Narrower than the interface allows: a stdio process is exactly one session.
        return $this->sessionId;
    }

    public function receive(): ?string
    {
        if ($this->closed) {
            return null;
        }

        while (true) {
            $line = fgets($this->input);

            if ($line === false) {
                // EOF: the client closed the pipe.
                return null;
            }

            $line = trim($line);

            // Blank lines between frames are legal noise; skip them rather than
            // answering each one with a parse error.
            if ($line !== '') {
                return $line;
            }
        }
    }

    public function send(string $frame): void
    {
        if ($this->closed) {
            return;
        }

        // A frame must be exactly one line: strip any embedded newlines that
        // somehow survived JSON encoding before writing.
        fwrite($this->output, str_replace(["\r", "\n"], '', $frame)."\n");
        fflush($this->output);
    }

    /** Diagnostics for humans go to stderr, never stdout. */
    public static function stderr(string $message): void
    {
        fwrite(STDERR, rtrim($message, "\n")."\n");
    }

    public function close(): void
    {
        $this->closed = true;
    }
}

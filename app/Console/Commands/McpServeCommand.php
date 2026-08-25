<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Mcp\Registry\PromptRegistry;
use App\Mcp\Registry\ResourceRegistry;
use App\Mcp\Registry\ToolRegistry;
use App\Mcp\Server\McpServer;
use App\Mcp\Transport\StdioTransport;
use Illuminate\Console\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * Runs the MCP server over stdio.
 *
 * This is the entry point a desktop MCP client spawns. The single hard rule is
 * that stdout carries nothing but JSON-RPC frames, so this command:
 *
 *   - points PHP's own error output at stderr and turns display_errors off for stdout,
 *   - writes every human-readable message to stderr via the console's error output,
 *   - never calls $this->info() / $this->line(), which would go to stdout.
 *
 * Anything that breaks that rule shows up as an unparseable frame on the client
 * side and kills the session, usually with a confusing error, so it is worth the
 * paranoia.
 */
class McpServeCommand extends Command
{
    protected $signature = 'mcp:serve
                            {--allow-writes : Permit destructive tools for this process, overriding MCP_ALLOW_WRITES}';

    protected $description = 'Serve the MCP endpoint over stdio (newline-delimited JSON-RPC 2.0)';

    public function handle(McpServer $server): int
    {
        $this->protectStdout();

        if ($this->option('allow-writes')) {
            config(['mcp.allow_writes' => true]);
        }

        $transport = new StdioTransport;

        $this->stderr(sprintf(
            '%s %s ready on stdio (writes %s, %d tools, %d resources, %d prompts)',
            (string) config('mcp.name'),
            (string) config('mcp.version'),
            config('mcp.allow_writes') ? 'ENABLED' : 'disabled',
            app(ToolRegistry::class)->count(),
            app(ResourceRegistry::class)->count(),
            app(PromptRegistry::class)->count(),
        ));

        try {
            $server->serve($transport);
        } catch (Throwable $e) {
            $this->stderr('fatal: '.$e::class.': '.$e->getMessage());

            return self::FAILURE;
        } finally {
            $transport->close();
        }

        $this->stderr('client disconnected');

        return self::SUCCESS;
    }

    /**
     * Make it as hard as possible for anything else to write to stdout.
     */
    private function protectStdout(): void
    {
        ini_set('display_errors', 'stderr');
        ini_set('log_errors', '1');

        // Symfony's console helper writes to stdout by default; swapping the verbosity
        // to quiet stops any framework-level chatter from reaching the stream.
        $this->output->setVerbosity(OutputInterface::VERBOSITY_QUIET);
    }

    private function stderr(string $message): void
    {
        StdioTransport::stderr($message);
    }
}

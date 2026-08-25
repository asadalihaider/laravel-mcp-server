<?php

declare(strict_types=1);

namespace App\Providers;

use App\Mcp\Protocol\JsonRpcCodec;
use App\Mcp\Registry\PromptRegistry;
use App\Mcp\Registry\ResourceRegistry;
use App\Mcp\Registry\ToolRegistry;
use App\Mcp\Schema\SchemaValidator;
use App\Mcp\Server\McpServer;
use App\Mcp\Server\SessionStore;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class McpServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(SchemaValidator::class);
        $this->app->singleton(JsonRpcCodec::class);

        // The three registries are singletons because discovery walks the filesystem
        // and reflects over every candidate class: worth doing once per process.
        $this->app->singleton(ToolRegistry::class, function (Application $app): ToolRegistry {
            $registry = new ToolRegistry($app);
            $registry->discover($app->path('Mcp/Tools'), 'App\\Mcp\\Tools');

            return $registry;
        });

        $this->app->singleton(ResourceRegistry::class, function (Application $app): ResourceRegistry {
            $registry = new ResourceRegistry($app);
            $registry->discover($app->path('Mcp/Resources'), 'App\\Mcp\\Resources');

            return $registry;
        });

        $this->app->singleton(PromptRegistry::class, function (Application $app): PromptRegistry {
            $registry = new PromptRegistry($app);
            $registry->discover($app->path('Mcp/Prompts'), 'App\\Mcp\\Prompts');

            return $registry;
        });

        $this->app->singleton(SessionStore::class, fn (Application $app): SessionStore => new SessionStore(
            $app->make('cache.store'),
            (int) $app->make('config')->get('mcp.http.session_ttl', 3600),
        ));

        // Deliberately NOT a singleton: one McpServer holds one session's protocol
        // state, and a queue worker or test suite may drive several in one process.
        $this->app->bind(McpServer::class);
    }

    public function boot(): void
    {
        $this->registerHttpRoutes();
    }

    /**
     * The HTTP transport is opt-in; the route only exists when it is enabled, so a
     * default deployment exposes no MCP surface over the network at all.
     */
    private function registerHttpRoutes(): void
    {
        if (! filter_var(config('mcp.http.enabled', false), FILTER_VALIDATE_BOOLEAN)) {
            return;
        }

        Route::middleware('mcp')
            ->group(base_path('routes/mcp.php'));
    }
}

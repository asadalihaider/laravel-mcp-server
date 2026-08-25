<?php

declare(strict_types=1);

use App\Http\Middleware\AuthenticateMcpRequest;
use App\Http\Middleware\ThrottleMcpRequest;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // The MCP HTTP transport is stateless: no session cookie, no CSRF token,
        // just a bearer token and a rate limit.
        $middleware->group('mcp', [
            ThrottleMcpRequest::class,
            AuthenticateMcpRequest::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();

<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Web routes
|--------------------------------------------------------------------------
|
| This project is an MCP server, not a web application: there is no UI. The
| root route exists so that hitting the host in a browser explains what the
| service is. The MCP endpoint itself lives in routes/mcp.php and is only
| registered when MCP_HTTP_ENABLED=true.
|
*/

Route::get('/', function (Request $request) {
    return response()->json([
        'service' => config('mcp.name'),
        'version' => config('mcp.version'),
        'protocol' => 'Model Context Protocol over JSON-RPC 2.0',
        'transports' => [
            'stdio' => 'php artisan mcp:serve',
            'http' => config('mcp.http.enabled')
                ? $request->getSchemeAndHttpHost().'/'.config('mcp.http.path')
                : 'disabled (set MCP_HTTP_ENABLED=true)',
        ],
        'writes_enabled' => (bool) config('mcp.allow_writes'),
    ]);
});

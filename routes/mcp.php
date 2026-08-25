<?php

declare(strict_types=1);

use App\Http\Controllers\McpController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| MCP streamable HTTP transport
|--------------------------------------------------------------------------
|
| Registered only when MCP_HTTP_ENABLED=true (see App\Providers\McpServiceProvider).
| The `mcp` middleware group applies bearer authentication and rate limiting.
|
*/

$path = (string) config('mcp.http.path', 'mcp');

Route::post($path, [McpController::class, 'handle'])->name('mcp.handle');
Route::get($path, [McpController::class, 'listen'])->name('mcp.listen');
Route::delete($path, [McpController::class, 'terminate'])->name('mcp.terminate');

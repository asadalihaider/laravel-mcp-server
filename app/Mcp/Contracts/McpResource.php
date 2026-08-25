<?php

declare(strict_types=1);

namespace App\Mcp\Contracts;

use App\Mcp\Support\ResourceContents;

/**
 * A readable resource addressed by URI, e.g. `store://catalog/categories`.
 *
 * Resources are application-controlled context: the client decides when to read
 * them, so they should be cheap, stable and self-describing.
 */
interface McpResource
{
    public function uri(): string;

    public function name(): string;

    public function title(): string;

    public function description(): string;

    public function mimeType(): string;

    public function read(): ResourceContents;
}

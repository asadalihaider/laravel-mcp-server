<?php

declare(strict_types=1);

namespace App\Mcp\Resources;

use App\Mcp\Contracts\McpResource;
use App\Mcp\Support\ResourceContents;
use App\Models\OrderStatus;

/**
 * A prose description of the data model.
 *
 * Served as Markdown rather than JSON on purpose: this is documentation aimed at
 * a language model, and the conventions section (cents, ISO dates, which statuses
 * count as revenue) removes most of the guesswork that otherwise shows up as
 * subtly wrong tool arguments.
 */
final class SchemaResource implements McpResource
{
    public function uri(): string
    {
        return 'store://schema';
    }

    public function name(): string
    {
        return 'store_schema';
    }

    public function title(): string
    {
        return 'Store data model';
    }

    public function description(): string
    {
        return 'How the store data is structured — entities, relationships, and the wire conventions used by every tool (money in cents, ISO-8601 dates, which order statuses count as revenue).';
    }

    public function mimeType(): string
    {
        return 'text/markdown';
    }

    public function read(): ResourceContents
    {
        $statuses = implode(', ', OrderStatus::values());
        $revenue = implode(', ', OrderStatus::revenueBearing());

        $markdown = <<<MD
        # Store data model

        A marine engine spare-parts store. Five entities, all reachable through the tools.

        ## Entities

        ### category
        A department of the catalog.

        | field | type | notes |
        |---|---|---|
        | `id` | integer | |
        | `slug` | string | Stable machine key, e.g. `impellers-water-pumps`. Use this in tool arguments. |
        | `name` | string | Display name, e.g. "Impellers & Water Pumps". Also accepted as a filter value. |
        | `description` | string | |

        ### product
        One stocked part. Belongs to exactly one category.

        | field | type | notes |
        |---|---|---|
        | `id` | integer | |
        | `sku` | string | Unique stock keeping unit, e.g. `FIL-1003`. Matching is case-insensitive. |
        | `name`, `brand`, `description` | string | Searched by `search_products`. |
        | `price_cents`, `cost_cents` | integer | Minor units. Margin = price - cost. |
        | `stock_on_hand` | integer | Units physically available. Never negative. |
        | `reorder_threshold` | integer | At or below this level the part is "low stock". |
        | `is_active` | boolean | False means discontinued; excluded from searches by default. |

        ### customer
        | field | type | notes |
        |---|---|---|
        | `id` | integer | |
        | `name`, `email` | string | Email is unique and is a valid lookup key for `get_customer`. |
        | `company`, `city`, `country` | string | `country` is a two-letter ISO code. |

        ### order
        A sales order. Belongs to one customer, has one or more lines.

        | field | type | notes |
        |---|---|---|
        | `reference` | string | Human-facing key, e.g. `SO-2025-00042`. |
        | `status` | enum | One of: {$statuses}. |
        | `placed_at` | datetime | ISO-8601. All date filters and report buckets use this. |
        | `subtotal_cents`, `shipping_cents`, `tax_cents`, `total_cents` | integer | Minor units. total = subtotal + shipping + tax. |

        ### order_line
        | field | type | notes |
        |---|---|---|
        | `sku`, `name` | string | Copied from the product at the time of sale, so historic orders survive catalog edits. |
        | `quantity` | integer | |
        | `unit_price_cents`, `line_total_cents` | integer | line_total = quantity x unit_price. |

        ### stock_adjustment
        Append-only audit trail. Every accepted `adjust_stock` call writes one row recording
        the delta, the stock level before and after, the reason, and the MCP session that
        asked for it.

        ## Relationships

        ```
        category 1---* product 1---* order_line *---1 order *---1 customer
                                \\
                                 *---* stock_adjustment
        ```

        ## Conventions

        - **Money** is always an integer number of euro cents, alongside a `formatted`
          display string. 4290 means EUR 42.90.
        - **Dates** on input are `YYYY-MM-DD` and are inclusive at both ends. Dates on
          output are ISO-8601 timestamps.
        - **Revenue** counts only these statuses: {$revenue}. Cancelled and refunded
          orders are excluded from every aggregate.
        - **Pagination** uses `page` (1-based) and `per_page` (max 100), and every paged
          result returns a `pagination` object with `total` and `has_more`.
        - **Writes**: only `adjust_stock` mutates anything, it is disabled unless the
          server was started with writes enabled, and it always requires `confirm: true`.
        MD;

        return ResourceContents::markdown($this->uri(), $markdown);
    }
}

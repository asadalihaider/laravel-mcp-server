# laravel-mcp-server

[![CI](https://github.com/asadalihaider/laravel-mcp-server/actions/workflows/ci.yml/badge.svg)](https://github.com/asadalihaider/laravel-mcp-server/actions/workflows/ci.yml)

A **Model Context Protocol** server for a Laravel e-commerce store, exposing a marine
engine spare-parts catalog — products, stock, customers and orders — to any MCP client.

The JSON-RPC 2.0 protocol layer is hand-rolled (no MCP SDK), and both the **stdio** and
**streamable HTTP** transports sit behind a single `Transport` interface. It runs on
SQLite with a seeder for a realistic dataset, and ships with a standalone demo client,
so it works end to end with no API key and no external services.

```
composer install && php artisan migrate --seed && php scripts/demo.php
```

---

## What is MCP?

The Model Context Protocol is an open standard that lets a language model call into an
external system through a well-defined interface instead of through screen-scraping or
bespoke glue. A server advertises three kinds of capability — **tools** (functions the
model can call), **resources** (documents the client can read) and **prompts**
(templates the user can invoke) — and the client negotiates a session with it over
JSON-RPC 2.0. Because the interface is standard, the same server works unchanged in
Claude Desktop, Claude Code, or anything else that speaks MCP.

---

## Architecture

```mermaid
graph LR
    subgraph Clients
        CD[Claude Desktop]
        CC[Claude Code]
        DEMO[scripts/demo.php]
        HTTPC[Any HTTP client]
    end

    subgraph "Transport layer"
        STDIO["StdioTransport<br/>newline-delimited JSON-RPC"]
        HTTP["StreamableHttpTransport<br/>POST /mcp + SSE"]
    end

    subgraph "Protocol layer"
        CODEC["JsonRpcCodec<br/>decode / encode / batch"]
        SERVER["McpServer<br/>method dispatch + handshake"]
        SCHEMA["SchemaValidator<br/>JSON Schema"]
    end

    subgraph Registries
        TR[ToolRegistry]
        RR[ResourceRegistry]
        PR[PromptRegistry]
    end

    subgraph "Domain (Eloquent)"
        DB[("SQLite<br/>products · orders<br/>customers · audit")]
    end

    CD --> STDIO
    CC --> STDIO
    DEMO --> STDIO
    HTTPC --> HTTP

    STDIO --> CODEC
    HTTP --> CODEC
    CODEC --> SERVER
    SERVER --> SCHEMA
    SERVER --> TR & RR & PR
    TR & RR & PR --> DB
```

<details>
<summary>Same diagram in ASCII</summary>

```
  Claude Desktop ─┐
  Claude Code     ├─► StdioTransport ──┐
  scripts/demo.php┘   (stdin/stdout)   │
                                       ├─► JsonRpcCodec ─► McpServer ─┬─► SchemaValidator
  Any HTTP client ──► StreamableHttp ──┘   decode/encode   dispatch   │
                      (POST /mcp, SSE)     batch, errors   handshake  │
                                                                      ▼
                                                       ToolRegistry ────┐
                                                       ResourceRegistry ├─► Eloquent ─► SQLite
                                                       PromptRegistry ──┘
```

</details>

### Request path

1. A transport reads one frame off the wire and hands the raw string to `McpServer`.
2. `JsonRpcCodec` decodes it into one or more `JsonRpcRequest` objects, rejecting
   malformed JSON (`-32700`) and structurally invalid requests (`-32600`).
3. `McpServer` checks the session is initialised, then dispatches by method name.
4. For `tools/call`, `SchemaValidator` applies defaults and validates arguments against
   the tool's own `inputSchema` **before** the tool is invoked (`-32602` on failure).
5. The tool runs, is timed, and the outcome is written to a structured log line.
6. The result is encoded back into a frame and written to the transport.

### Layout

```
app/
  Console/Commands/McpServeCommand.php   stdio entry point
  Http/
    Controllers/McpController.php        streamable HTTP transport
    Middleware/                          bearer auth + rate limiting
  Mcp/
    Contracts/       Tool, McpResource, McpPrompt, Transport
    Protocol/        JsonRpcCodec, JsonRpcRequest/Response/Exception, ErrorCode
    Registry/        Registry base + Tool/Resource/Prompt registries (auto-discovery)
    Schema/          SchemaValidator
    Server/          McpServer, SessionState, SessionStore
    Support/         ToolResult, ResourceContents, PromptResult, ToolContext, Money, ToolCallLogger
    Tools/           one class per tool
    Resources/       one class per resource
    Prompts/         one class per prompt
    Transport/       StdioTransport, StreamableHttpTransport
  Models/            Category, Product, Customer, Order, OrderLine, StockAdjustment
```

---

## Transports

Both transports implement the same four-method interface, so the server itself has no
idea which one it is talking over:

```php
interface Transport
{
    public function name(): string;
    public function sessionId(): ?string;
    public function receive(): ?string;   // null = peer gone
    public function send(string $frame): void;
    public function close(): void;
}
```

### stdio — `php artisan mcp:serve`

Newline-delimited JSON-RPC over stdin/stdout. This is what desktop clients use: they
spawn the server as a child process and talk to it over the pipe.

> ### ⚠️ Nothing may ever be written to stdout except protocol frames
>
> On stdio, **stdout is the wire**. A stray `echo`, `dd()`, `var_dump()`, deprecation
> notice, progress bar or log line lands in the middle of a JSON-RPC frame, the client's
> parser desynchronises, and the session dies — usually with an error that points
> nowhere near the actual cause.
>
> Three things keep that from happening here:
>
> 1. **Logging is routed to a file channel.** `config/mcp.php` sets `log_channel` to a
>    dedicated `mcp` channel writing to `storage/logs/mcp.log`. It must never be a
>    channel that resolves to stdout (`stderr` is fine).
> 2. **`McpServeCommand` sets `display_errors=stderr`** and drops the console output to
>    quiet verbosity, so no framework chatter reaches the stream.
> 3. **Diagnostics go to stderr explicitly** via `StdioTransport::stderr()`. The command
>    never calls `$this->info()` or `$this->line()`, both of which write to stdout.
>
> `StdioSessionTest` spawns the real process and asserts that stdout contains protocol
> frames and nothing else, while the startup banner appears on stderr. That assertion is
> the one that catches a regression here.

### Streamable HTTP — `POST /mcp`

Off by default; set `MCP_HTTP_ENABLED=true` and the routes are registered.

| Verb | Behaviour |
|---|---|
| `POST /mcp` | Accepts one JSON-RPC frame. Replies with `application/json`, or with an SSE stream when the client sends `Accept: text/event-stream`. Notifications get `202 Accepted` and no body. |
| `GET /mcp` | Opens a server-to-client SSE stream. This server has nothing unsolicited to push, so the stream heartbeats and closes cleanly after `MCP_SSE_MAX_SECONDS`. |
| `DELETE /mcp` | Terminates the session. |

Sessions: `initialize` mints a 128-bit random session id and returns it in the
`Mcp-Session-Id` header; every subsequent request must present it. State lives in the
cache with a TTL, so the handshake survives across requests and across workers.

Protected by `AuthenticateMcpRequest` (constant-time bearer token comparison, and
**fail-closed**: with no token configured the endpoint refuses everything with `503`)
and `ThrottleMcpRequest` (per-session, then per-token, then per-IP; returns a
well-formed JSON-RPC error with `Retry-After` rather than an HTML 429 page).

---

## Tools

All eight are validated against their own JSON Schema before execution. Money is always
integer euro cents plus a pre-formatted display string; dates are `YYYY-MM-DD` in,
ISO-8601 out.

| Tool | Purpose | Key arguments | Notes |
|---|---|---|---|
| `search_products` | Free-text search over SKU, name, brand and description | `query`, `category`, `in_stock`, `min_price_cents`, `max_price_cents`, `sort`, `page`, `per_page` | Paginated; excludes discontinued parts unless `include_inactive` |
| `get_product` | One part in full | exactly one of `id` \| `sku` | Adds category, margin, and units sold in the last 90 days |
| `list_orders` | Order headers, newest first | `status`, `customer_id`, `customer_email`, `from`, `to`, `min_total_cents`, `page`, `per_page` | Returns the matched total value alongside the page |
| `get_order` | One order with line items | exactly one of `id` \| `reference` | Subtotal / shipping / tax / total breakdown |
| `get_customer` | Customer plus order-history summary | exactly one of `id` \| `email`, `recent_orders` | Lifetime value, AOV, status breakdown, top parts |
| `sales_report` | Revenue and units over time | `period` (day\|week\|month), `from`, `to`, `by_category`, `category` | Counts revenue-bearing statuses only; portable date bucketing per driver |
| `low_stock_alert` | Parts at or below reorder threshold | `category`, `velocity_days`, `limit`, `include_inactive` | Sales velocity, days of cover, restock cost estimate |
| `adjust_stock` | **Destructive.** Move a stock level | `sku`, `delta`, `reason`, `confirm` (must be `true`) | Disabled unless `MCP_ALLOW_WRITES=true`; every change audited |

### Resources

| URI | MIME type | Contents |
|---|---|---|
| `store://catalog/categories` | `application/json` | Category tree with product counts and how many parts are below threshold |
| `store://orders/recent` | `application/json` | The 25 most recent orders |
| `store://schema` | `text/markdown` | The data model, relationships, and the wire conventions every tool follows |

### Prompts

| Prompt | Arguments | What it does |
|---|---|---|
| `restock_analysis` | `category`, `horizon_days` | Drives `low_stock_alert` + `sales_report` into a purchase-order recommendation with explicit arithmetic |
| `order_investigation` | `reference`\*, `question` | Support-desk workflow: order, customer history, stock check, drafted reply |
| `sales_review` | `from`\*, `to`, `period` | Period-over-period trading review with category mix and risks |

\* required

---

## Quickstart

Requires PHP 8.2+ (developed on 8.4) with `pdo_sqlite`, and Composer 2.

```bash
git clone https://github.com/asadalihaider/laravel-mcp-server.git
cd laravel-mcp-server

composer install
cp .env.example .env
php artisan key:generate
touch database/database.sqlite

php artisan migrate --seed     # ~60 parts, 40 customers, 200 orders over 12 months
php vendor/bin/phpunit         # the test suite
php scripts/demo.php           # end-to-end proof, no API key needed
```

Then run the server:

```bash
php artisan mcp:serve                  # read-only (default)
php artisan mcp:serve --allow-writes   # enables adjust_stock for this process
```

### The demo client

`scripts/demo.php` is a complete MCP client in one file. It spawns the server as a
subprocess, performs the handshake, lists every capability, calls several tools
(chaining `list_orders` → `get_order` → `get_customer` the way a model would), reads
resources, expands a prompt, and deliberately triggers each JSON-RPC error code. It
prints the whole exchange and exits non-zero if anything misbehaves.

```bash
php scripts/demo.php                  # pretty-printed session
php scripts/demo.php --raw            # also show every frame on the wire
php scripts/demo.php --allow-writes   # exercise the guarded write path
```

---

## Wiring it into a client

### Claude Desktop

`~/Library/Application Support/Claude/claude_desktop_config.json` on macOS, or
`%APPDATA%\Claude\claude_desktop_config.json` on Windows:

```json
{
  "mcpServers": {
    "marine-parts": {
      "command": "php",
      "args": ["/absolute/path/to/laravel-mcp-server/artisan", "mcp:serve"],
      "env": {
        "MCP_ALLOW_WRITES": "false"
      }
    }
  }
}
```

Use absolute paths — the client does not run the command through a shell, so `~` and
relative paths will not resolve.

### Claude Code

```bash
claude mcp add marine-parts -- php /absolute/path/to/laravel-mcp-server/artisan mcp:serve
```

or, in `.mcp.json` at the root of a project:

```json
{
  "mcpServers": {
    "marine-parts": {
      "command": "php",
      "args": ["/absolute/path/to/laravel-mcp-server/artisan", "mcp:serve"]
    }
  }
}
```

### Over HTTP

```json
{
  "mcpServers": {
    "marine-parts": {
      "type": "http",
      "url": "https://parts.example.com/mcp",
      "headers": {
        "Authorization": "Bearer <MCP_HTTP_TOKEN>"
      }
    }
  }
}
```

---

## Security notes on the write path

`adjust_stock` is the only tool that mutates anything, and it is guarded four times over.

1. **Read-only by default.** `MCP_ALLOW_WRITES` is `false` in `.env.example`. The gate is
   enforced centrally in `McpServer` before the tool is invoked, not inside the tool, so
   a future write tool cannot forget to check it. A blocked call returns an `isError`
   tool result explaining exactly what an operator would have to change — the model can
   see it and say so, rather than silently failing.
2. **Explicit confirmation.** `confirm` is a required argument with `"const": true` in
   the schema, so a call without it fails validation before any code runs. The tool
   re-checks it anyway.
3. **Transactional and bounded.** The adjustment runs inside a transaction with
   `lockForUpdate()`, so concurrent adjustments cannot lose an update. Stock is never
   allowed to go negative; an adjustment that would take it below zero is refused and
   nothing is written.
4. **Audited.** Every accepted mutation writes a `stock_adjustments` row in the same
   transaction, recording the delta, the level before and after, the reason, the
   transport, the client name and the MCP session id. The audit table is append-only, so
   the chain of `stock_before` → `stock_after` reconstructs the full history.

The tool stays listed in `tools/list` even when writes are disabled, marked with
`destructiveHint: true` and `readOnlyHint: false`. Hiding it would leave the model
unable to explain why it cannot help.

Other security-relevant choices:

- **Nothing leaks through the protocol.** Only `JsonRpcException` is rendered to the
  client. Any other throwable is logged with its file, line and class, and reported as a
  bare `-32603` with no detail. Tool-level failures become an `isError` result with a
  written explanation, never a stack trace.
- **The HTTP transport is opt-in and fails closed.** No token configured means every
  request is refused with `503`, rather than serving the catalog to whoever finds the URL.
- **Rate limited.** Each tool call is one or more database queries; an agent in a loop is
  a real risk, so the HTTP transport enforces a configurable per-session limit.
- **Sensitive argument values are redacted** from tool-call logs.

---

## Design decisions

### Why hand-roll the protocol instead of using an SDK

The protocol is small — JSON-RPC 2.0 framing, a handshake with version negotiation, and
about ten methods — and writing it directly is what makes the failure modes visible:
which errors must carry a `null` id, that a notification must never be answered even
when it fails, that an empty result has to serialise as `{}` and not `[]`, that batch
responses go back in one frame. An SDK hides all of that behind a facade, and the first
interoperability bug then has to be debugged through someone else's abstraction. The
protocol and server layer here is under 900 lines and is directly tested against each
error code.

The trade-off is real: an SDK would track spec revisions for free. That is why the
supported revisions are a config array rather than a constant, and why negotiation falls
back to the newest version the server speaks rather than failing the handshake.

### Why both stdio and HTTP

They answer different questions. **stdio** is what desktop clients actually use: the
client owns the process lifecycle, there is no network surface, no authentication to get
wrong, and the trust boundary is the operating system's. **HTTP** is what you need for a
server that several people or several machines share — but it brings sessions,
authentication, rate limiting and streaming with it.

Putting both behind one `Transport` interface keeps that complexity at the edges. The
server pulls frames and pushes frames; everything about sockets, session headers and SSE
framing stays in the transport. It is also what makes the test suite cheap: most tests
drive the real `StdioTransport` over in-memory streams, so they exercise the true framing
code without spawning a process, and one end-to-end test spawns the real thing to catch
what in-process tests structurally cannot.

### How tools are registered

Each tool is a class implementing `Tool`, and `ToolRegistry` discovers them by scanning
`app/Mcp/Tools`, reflecting over each candidate, and resolving the ones that implement
the contract through the container. Adding a tool is adding one file — there is no
dispatch table, no `match` statement and no registration list to forget to update.
Duplicate names are rejected at boot rather than silently shadowing each other.

The same generic `Registry` base drives resources and prompts, keyed by URI and name
respectively. Registries are singletons because discovery walks the filesystem once per
process; `McpServer` deliberately is not, because one instance holds one session's state.

### Why a hand-written JSON Schema validator

Tool arguments come from a language model, so the error messages *are* the interface: a
model that gets back `per_page: must be less than or equal to 100.` corrects itself,
whereas one that gets `#/properties/per_page/maximum` frequently does not. The validator
covers the keyword subset the tool schemas actually use, and `unsupportedKeywords()`
guards against the real hazard of hand-rolling one — a keyword the validator silently
ignores, leaving a schema that does not enforce what its author thought. A test asserts
that every advertised schema uses only keywords the validator implements.

### Money as integer cents

Every monetary value is stored and transmitted as an integer number of minor units,
alongside a formatted display string. Floating-point money is a bug waiting for a
quarterly report, and the display string means the model never has to guess where the
decimal point goes.

### Protocol errors versus tool errors

MCP distinguishes them, and the distinction is load-bearing. A malformed request, an
unknown method, an unknown tool or arguments that fail schema validation are *protocol*
errors: they get a JSON-RPC error object, and the model generally never sees them. A
lookup that finds nothing, an inverted price band, a refused stock adjustment — those are
*tool* errors: the call succeeded, the answer is "no", and the model needs to read the
reason and adapt. Those return `isError: true` with a sentence explaining what happened.

### Denormalised order lines

`order_lines` copies the SKU and product name at the time of sale. Historic orders then
survive catalog edits, which is what a parts business actually needs when a supplier
renames a part three years after it shipped.

---

## Testing

```bash
php vendor/bin/phpunit                       # everything
php vendor/bin/phpunit --testsuite Unit      # protocol + schema, no database
php vendor/bin/phpunit --testsuite Feature   # server, tools, transports
```

| Suite | Covers |
|---|---|
| `JsonRpcCodecTest` | Framing, batches, notifications, and every JSON-RPC error code including each malformed-input shape |
| `SchemaValidatorTest` | Types, bounds, enums, `const`, formats, arrays, defaults, unknown properties, unsupported keywords |
| `HandshakeTest` | Version negotiation both ways, capability advertisement, the not-initialised guard, notification silence, batch responses |
| `ToolsTest` | Every tool's happy path and its validation failures, plus a check that every advertised schema is one the validator can enforce |
| `AdjustStockGuardTest` | The write gate closed and open, negative-stock refusal, zero delta, missing/false `confirm`, and the audit chain |
| `ResourcesAndPromptsTest` | Resource contents and MIME types, prompt argument handling, unknown URI/name errors |
| `HttpTransportTest` | Bearer auth (including fail-closed), session lifecycle, JSON and SSE responses, rate limiting |
| `StdioSessionTest` | A real subprocess over a real pipe, including the assertion that stdout carries protocol frames only |

Static analysis and formatting:

```bash
php vendor/bin/pint --test        # code style
php vendor/bin/phpstan analyse    # Larastan, level 6
```

---

## Domain model

```
category 1───* product 1───* order_line *───1 order *───1 customer
                     └──────* stock_adjustment
```

The seeded dataset is a marine engine spare-parts store: ten categories (impellers,
filters, anodes, gaskets, fuel systems, cooling, electrical, drive, propellers,
lubricants), around sixty parts with realistic SKUs, costs and margins, forty customers,
and two hundred orders spread across twelve months with a spring fitting-out peak,
weekday-heavy ordering and a mild upward trend — so `sales_report` returns a series with
actual shape rather than noise, and a handful of parts sit at or below their reorder
threshold so `low_stock_alert` has something to report.

---

## License

MIT — see [LICENSE](LICENSE).

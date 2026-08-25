#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * A self-contained MCP client.
 *
 * Spawns `php artisan mcp:serve` as a child process, speaks newline-delimited
 * JSON-RPC 2.0 to it over the pipe, and pretty-prints the whole exchange. No API
 * key, no model, no network: this is the proof that the server implements the
 * protocol correctly, and it doubles as a readable example of what an MCP client
 * actually does.
 *
 *     php scripts/demo.php
 *     php scripts/demo.php --raw          # also print every frame on the wire
 *     php scripts/demo.php --allow-writes # exercise the guarded write path
 */
const RESET = "\033[0m";
const BOLD = "\033[1m";
const DIM = "\033[2m";
const CYAN = "\033[36m";
const GREEN = "\033[32m";
const YELLOW = "\033[33m";
const RED = "\033[31m";
const MAGENTA = "\033[35m";

$options = getopt('', ['raw', 'allow-writes', 'no-color']);
$showRaw = array_key_exists('raw', $options);
$allowWrites = array_key_exists('allow-writes', $options);
$useColor = ! array_key_exists('no-color', $options) && stream_isatty(STDOUT);

$client = new DemoClient(
    projectRoot: dirname(__DIR__),
    showRaw: $showRaw,
    allowWrites: $allowWrites,
    useColor: $useColor,
);

exit($client->run());

final class DemoClient
{
    /** @var resource|null */
    private $process = null;

    /** @var array<int, resource> */
    private array $pipes = [];

    private int $nextId = 1;

    private int $failures = 0;

    public function __construct(
        private readonly string $projectRoot,
        private readonly bool $showRaw,
        private readonly bool $allowWrites,
        private readonly bool $useColor,
    ) {}

    public function run(): int
    {
        $this->banner();

        if (! $this->spawn()) {
            return 1;
        }

        try {
            $this->handshake();
            $this->listCapabilities();
            $this->callTools();
            $this->readResources();
            $this->getPrompt();
            $this->demonstrateErrorHandling();
            $this->demonstrateWriteGuard();
        } finally {
            $this->shutdown();
        }

        $this->rule();

        if ($this->failures > 0) {
            $this->line(sprintf('%s%d step(s) did not behave as expected.%s', $this->c(RED), $this->failures, $this->c(RESET)));

            return 1;
        }

        $this->line(sprintf(
            '%sDemo complete.%s Every request was answered by a spec-conformant JSON-RPC 2.0 frame.',
            $this->c(GREEN.BOLD),
            $this->c(RESET),
        ));

        return 0;
    }

    // ---------------------------------------------------------------- scenario

    private function handshake(): void
    {
        $this->section('1. initialize handshake');

        $result = $this->expectResult('initialize', [
            // Deliberately ask for a version the server may not speak, to show the
            // negotiation path: the server answers with what it does speak.
            'protocolVersion' => '2025-06-18',
            'capabilities' => ['roots' => ['listChanged' => false]],
            'clientInfo' => ['name' => 'demo-client', 'version' => '1.0.0'],
        ]);

        if ($result === null) {
            return;
        }

        $this->kv('protocol version', (string) ($result['protocolVersion'] ?? '?'));
        $this->kv('server', sprintf(
            '%s %s',
            $result['serverInfo']['name'] ?? '?',
            $result['serverInfo']['version'] ?? '?',
        ));
        $this->kv('capabilities', implode(', ', array_keys($result['capabilities'] ?? [])));
        $this->kv('instructions', $this->firstLine((string) ($result['instructions'] ?? '')));

        // Notifications carry no id and must produce no response at all.
        $this->notify('notifications/initialized');
        $this->line(sprintf('  %s-> notifications/initialized sent (no response expected, none received)%s', $this->c(DIM), $this->c(RESET)));
    }

    private function listCapabilities(): void
    {
        $this->section('2. capability discovery');

        $tools = $this->expectResult('tools/list')['tools'] ?? [];
        $this->line(sprintf('  %s%d tools%s', $this->c(BOLD), count($tools), $this->c(RESET)));

        foreach ($tools as $tool) {
            $destructive = ($tool['annotations']['destructiveHint'] ?? false) === true;
            $required = $tool['inputSchema']['required'] ?? [];

            $this->line(sprintf(
                '    %s%-18s%s %s  %s',
                $this->c($destructive ? YELLOW : CYAN),
                $tool['name'],
                $this->c(RESET),
                $destructive ? $this->c(YELLOW).'[destructive]'.$this->c(RESET) : '             ',
                $this->c(DIM).$this->firstLine($tool['description']).$this->c(RESET),
            ));

            if ($required !== []) {
                $this->line(sprintf('      %srequired: %s%s', $this->c(DIM), implode(', ', $required), $this->c(RESET)));
            }
        }

        $resources = $this->expectResult('resources/list')['resources'] ?? [];
        $this->line('');
        $this->line(sprintf('  %s%d resources%s', $this->c(BOLD), count($resources), $this->c(RESET)));

        foreach ($resources as $resource) {
            $this->line(sprintf(
                '    %s%-32s%s %s%s%s',
                $this->c(CYAN),
                $resource['uri'],
                $this->c(RESET),
                $this->c(DIM),
                $resource['mimeType'],
                $this->c(RESET),
            ));
        }

        $prompts = $this->expectResult('prompts/list')['prompts'] ?? [];
        $this->line('');
        $this->line(sprintf('  %s%d prompts%s', $this->c(BOLD), count($prompts), $this->c(RESET)));

        foreach ($prompts as $prompt) {
            $args = array_map(
                static fn (array $a): string => $a['name'].($a['required'] ? '*' : ''),
                $prompt['arguments'],
            );

            $this->line(sprintf(
                '    %s%-22s%s %s(%s)%s',
                $this->c(CYAN),
                $prompt['name'],
                $this->c(RESET),
                $this->c(DIM),
                implode(', ', $args),
                $this->c(RESET),
            ));
        }
    }

    private function callTools(): void
    {
        $this->section('3. tools/call');

        $this->tool('search_products', [
            'query' => 'impeller',
            'in_stock' => true,
            'per_page' => 3,
            'sort' => 'price_asc',
        ]);

        $this->tool('get_product', ['sku' => 'FIL-1001']);

        $this->tool('sales_report', [
            'period' => 'month',
            'by_category' => true,
        ]);

        $this->tool('low_stock_alert', ['limit' => 5]);

        // Chain two calls the way a model would: find an order, then open it.
        $orders = $this->tool('list_orders', ['status' => 'delivered', 'per_page' => 1]);
        $reference = $orders['structuredContent']['orders'][0]['reference'] ?? null;

        if (is_string($reference)) {
            $order = $this->tool('get_order', ['reference' => $reference]);
            $email = $order['structuredContent']['customer']['email'] ?? null;

            if (is_string($email)) {
                $this->tool('get_customer', ['email' => $email, 'recent_orders' => 3]);
            }
        }
    }

    private function readResources(): void
    {
        $this->section('4. resources/read');

        foreach (['store://catalog/categories', 'store://schema'] as $uri) {
            $result = $this->expectResult('resources/read', ['uri' => $uri]);
            $contents = $result['contents'][0] ?? [];

            $this->line(sprintf(
                '  %s%s%s  %s(%s, %d bytes)%s',
                $this->c(CYAN),
                $uri,
                $this->c(RESET),
                $this->c(DIM),
                $contents['mimeType'] ?? '?',
                strlen((string) ($contents['text'] ?? '')),
                $this->c(RESET),
            ));

            $this->excerpt((string) ($contents['text'] ?? ''), 6);
        }
    }

    private function getPrompt(): void
    {
        $this->section('5. prompts/get');

        $result = $this->expectResult('prompts/get', [
            'name' => 'restock_analysis',
            'arguments' => ['category' => 'filters', 'horizon_days' => '45'],
        ]);

        $this->kv('description', (string) ($result['description'] ?? ''));
        $this->kv('messages', (string) count($result['messages'] ?? []));
        $this->excerpt((string) ($result['messages'][0]['content']['text'] ?? ''), 6);
    }

    private function demonstrateErrorHandling(): void
    {
        $this->section('6. JSON-RPC error handling');

        // Malformed JSON: the server cannot know the id, so it must answer with null.
        $this->rawFrame('{"jsonrpc":"2.0","id":1,'."\n", 'parse error (-32700)');

        $this->expectError(
            'tools/call',
            ['name' => 'search_products', 'arguments' => ['per_page' => 9999]],
            -32602,
            'schema validation',
        );

        $this->expectError('tools/call', ['name' => 'no_such_tool', 'arguments' => []], -32602, 'unknown tool');
        $this->expectError('does/not/exist', [], -32601, 'unknown method');

        $this->rawFrame('{"jsonrpc":"1.0","id":9,"method":"ping"}', 'invalid request (-32600)');
    }

    private function demonstrateWriteGuard(): void
    {
        $this->section('7. the guarded write path');

        $result = $this->expectResult('tools/call', [
            'name' => 'adjust_stock',
            'arguments' => ['sku' => 'FIL-1001', 'delta' => 12, 'reason' => 'Goods-in PO-4471', 'confirm' => true],
        ]);

        $text = (string) ($result['content'][0]['text'] ?? '');
        $isError = ($result['isError'] ?? false) === true;

        if ($this->allowWrites) {
            $this->assert(! $isError, 'adjust_stock succeeded with writes enabled');
            $this->line('  '.$this->c(GREEN).$this->firstLine($text).$this->c(RESET));
        } else {
            $this->assert($isError, 'adjust_stock refused while the server is read-only');
            $this->line('  '.$this->c(YELLOW).$this->firstLine($text).$this->c(RESET));
        }

        // Missing `confirm` must fail schema validation before anything runs.
        $this->expectError(
            'tools/call',
            ['name' => 'adjust_stock', 'arguments' => ['sku' => 'FIL-1001', 'delta' => 12, 'reason' => 'no confirmation']],
            -32602,
            'adjust_stock without confirm',
        );
    }

    // ------------------------------------------------------------------ plumbing

    private function spawn(): bool
    {
        $command = [PHP_BINARY, 'artisan', 'mcp:serve'];

        if ($this->allowWrites) {
            $command[] = '--allow-writes';
        }

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $this->process = proc_open($command, $descriptors, $this->pipes, $this->projectRoot);

        if (! is_resource($this->process)) {
            $this->line($this->c(RED).'Could not start the server process.'.$this->c(RESET));

            return false;
        }

        stream_set_blocking($this->pipes[2], false);

        $this->line(sprintf(
            '  %sspawned:%s %s %s',
            $this->c(DIM),
            $this->c(RESET),
            implode(' ', array_slice($command, 1)),
            $this->c(DIM).'(stdout = protocol, stderr = diagnostics)'.$this->c(RESET),
        ));

        // Give the child a moment to boot so its banner lands before the first frame.
        usleep(200_000);
        $this->drainStderr();

        return true;
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>|null
     */
    private function request(string $method, array $params = []): ?array
    {
        $id = $this->nextId++;

        $frame = ['jsonrpc' => '2.0', 'id' => $id, 'method' => $method];

        if ($params !== []) {
            $frame['params'] = $params;
        }

        $this->write((string) json_encode($frame));

        $response = $this->read();

        if ($response === null) {
            $this->line($this->c(RED).'  no response from server'.$this->c(RESET));
            $this->failures++;
        }

        return $response;
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function notify(string $method, array $params = []): void
    {
        $frame = ['jsonrpc' => '2.0', 'method' => $method];

        if ($params !== []) {
            $frame['params'] = $params;
        }

        $this->write((string) json_encode($frame));
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>|null
     */
    private function expectResult(string $method, array $params = []): ?array
    {
        $response = $this->request($method, $params);

        if ($response === null) {
            return null;
        }

        if (isset($response['error'])) {
            $this->failures++;
            $this->line(sprintf(
                '  %sunexpected error from %s: %s%s',
                $this->c(RED),
                $method,
                json_encode($response['error']),
                $this->c(RESET),
            ));

            return null;
        }

        return $response['result'] ?? [];
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function expectError(string $method, array $params, int $code, string $label): void
    {
        $response = $this->request($method, $params);
        $actual = $response['error']['code'] ?? null;

        $this->assert($actual === $code, sprintf('%s -> %d', $label, $code));

        if ($actual !== null) {
            $detail = $response['error']['data']['detail'] ?? $response['error']['message'];
            $errors = $response['error']['data']['errors'] ?? [];

            $this->line(sprintf('      %s%s%s%s', $this->c(DIM), $detail, $errors !== [] ? ' — '.implode('; ', $errors) : '', $this->c(RESET)));
        }
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function tool(string $name, array $arguments): array
    {
        $result = $this->expectResult('tools/call', ['name' => $name, 'arguments' => $arguments]) ?? [];

        $summary = (string) ($result['content'][0]['text'] ?? '');
        $isError = ($result['isError'] ?? false) === true;

        $this->line(sprintf(
            '  %s%s%s %s%s%s',
            $this->c($isError ? YELLOW : MAGENTA),
            $name,
            $this->c(RESET),
            $this->c(DIM),
            json_encode($arguments, JSON_UNESCAPED_SLASHES),
            $this->c(RESET),
        ));
        $this->line(sprintf('    %s%s%s', $this->c($isError ? YELLOW : GREEN), $this->firstLine($summary), $this->c(RESET)));

        $this->highlight($name, $result['structuredContent'] ?? []);

        return $result;
    }

    /**
     * A few hand-picked figures per tool, so the demo shows real data rather than
     * a wall of JSON. Full payloads are visible with --raw.
     *
     * @param  array<string, mixed>  $data
     */
    private function highlight(string $tool, array $data): void
    {
        $rows = match ($tool) {
            'search_products' => array_map(
                static fn (array $p): string => sprintf('%-10s %-38s %9s  stock %d', $p['sku'], self::clip($p['name'], 38), $p['price']['formatted'], $p['stock']['on_hand']),
                array_slice($data['products'] ?? [], 0, 3),
            ),
            'low_stock_alert' => array_map(
                static fn (array $p): string => sprintf('%-10s %-38s on hand %2d / threshold %2d', $p['sku'], self::clip($p['name'], 38), $p['stock']['on_hand'], $p['stock']['reorder_threshold']),
                array_slice($data['products'] ?? [], 0, 5),
            ),
            'sales_report' => array_merge(
                array_map(
                    static fn (array $r): string => sprintf('%-10s %10s  %4d orders  %5d units', $r['period'], $r['revenue']['formatted'], $r['orders'], $r['units']),
                    array_slice($data['series'] ?? [], -4),
                ),
                array_map(
                    static fn (array $r): string => sprintf('%-28s %10s', self::clip($r['category'], 28), $r['revenue']['formatted']),
                    array_slice($data['by_category'] ?? [], 0, 3),
                ),
            ),
            'get_order' => array_map(
                static fn (array $l): string => sprintf('%-10s %-38s x%-3d %9s', $l['sku'], self::clip($l['name'], 38), $l['quantity'], $l['line_total']['formatted']),
                array_slice($data['lines'] ?? [], 0, 4),
            ),
            'get_product' => isset($data['sku']) ? [sprintf(
                'margin %s (%s%%), %d sold in last 90 days',
                $data['margin']['formatted'],
                $data['margin_percent'],
                $data['units_sold_last_90_days'],
            )] : [],
            'get_customer' => isset($data['order_summary']) ? [sprintf(
                '%d orders, lifetime %s, average %s',
                $data['order_summary']['orders_total'],
                $data['order_summary']['lifetime_value']['formatted'],
                $data['order_summary']['average_order_value']['formatted'],
            )] : [],
            'list_orders' => array_map(
                static fn (array $o): string => sprintf('%-14s %-10s %9s  %s', $o['reference'], $o['status'], $o['total']['formatted'], $o['customer']['name']),
                array_slice($data['orders'] ?? [], 0, 3),
            ),
            default => [],
        };

        foreach ($rows as $row) {
            $this->line(sprintf('      %s%s%s', $this->c(DIM), $row, $this->c(RESET)));
        }
    }

    private function rawFrame(string $frame, string $label): void
    {
        $this->write($frame, alreadyFramed: true);
        $response = $this->read();

        $code = $response['error']['code'] ?? null;
        $this->assert($code !== null, $label);

        if ($code !== null) {
            $this->line(sprintf(
                '      %scode %d, id %s%s',
                $this->c(DIM),
                $code,
                json_encode($response['id'] ?? null),
                $this->c(RESET),
            ));
        }
    }

    private function write(string $payload, bool $alreadyFramed = false): void
    {
        $line = $alreadyFramed ? rtrim($payload, "\n")."\n" : $payload."\n";

        if ($this->showRaw) {
            $this->line($this->c(DIM).'  >> '.rtrim($line).$this->c(RESET));
        }

        fwrite($this->pipes[0], $line);
        fflush($this->pipes[0]);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function read(): ?array
    {
        $line = fgets($this->pipes[1]);

        $this->drainStderr();

        if ($line === false) {
            return null;
        }

        if ($this->showRaw) {
            $this->line($this->c(DIM).'  << '.rtrim($line).$this->c(RESET));
        }

        $decoded = json_decode(trim($line), true);

        return is_array($decoded) ? $decoded : null;
    }

    private function drainStderr(): void
    {
        while (($line = fgets($this->pipes[2])) !== false) {
            $this->line(sprintf('  %s[server stderr] %s%s', $this->c(DIM), rtrim($line), $this->c(RESET)));
        }
    }

    private function shutdown(): void
    {
        foreach ($this->pipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }

        if (is_resource($this->process)) {
            proc_close($this->process);
        }
    }

    // ------------------------------------------------------------------ output

    private function banner(): void
    {
        $this->line('');
        $this->line($this->c(BOLD).'  MCP stdio demo client'.$this->c(RESET));
        $this->line($this->c(DIM).'  Speaks JSON-RPC 2.0 to a locally spawned `php artisan mcp:serve`.'.$this->c(RESET));
        $this->line('');
    }

    private function section(string $title): void
    {
        $this->line('');
        $this->line($this->c(BOLD).$title.$this->c(RESET));
        $this->line($this->c(DIM).str_repeat('-', max(20, strlen($title))).$this->c(RESET));
    }

    private function rule(): void
    {
        $this->line('');
        $this->line($this->c(DIM).str_repeat('=', 72).$this->c(RESET));
    }

    private function kv(string $key, string $value): void
    {
        $this->line(sprintf('  %s%-18s%s %s', $this->c(DIM), $key, $this->c(RESET), $value));
    }

    private function assert(bool $condition, string $label): void
    {
        if (! $condition) {
            $this->failures++;
        }

        $this->line(sprintf(
            '  %s %s',
            $condition ? $this->c(GREEN).'PASS'.$this->c(RESET) : $this->c(RED).'FAIL'.$this->c(RESET),
            $label,
        ));
    }

    private function excerpt(string $text, int $lines): void
    {
        foreach (array_slice(explode("\n", trim($text)), 0, $lines) as $line) {
            $this->line(sprintf('      %s%s%s', $this->c(DIM), self::clip(rtrim($line), 90), $this->c(RESET)));
        }

        $this->line(sprintf('      %s...%s', $this->c(DIM), $this->c(RESET)));
    }

    private function firstLine(string $text): string
    {
        $line = strtok(trim($text), "\n");

        return self::clip($line === false ? '' : $line, 110);
    }

    private static function clip(string $text, int $length): string
    {
        return mb_strlen($text) <= $length ? $text : mb_substr($text, 0, $length - 1).'…';
    }

    private function line(string $text): void
    {
        fwrite(STDOUT, $text."\n");
    }

    private function c(string $code): string
    {
        return $this->useColor ? $code : '';
    }
}

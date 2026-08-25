<?php

declare(strict_types=1);

namespace App\Mcp\Registry;

use Illuminate\Contracts\Container\Container;
use InvalidArgumentException;
use ReflectionClass;
use SplFileInfo;
use Symfony\Component\Finder\Finder;

/**
 * Shared machinery for the tool/resource/prompt registries.
 *
 * Capabilities are discovered by scanning a directory for classes implementing
 * the registry's contract and resolving them through the container, so a new
 * tool is a new file and nothing else. Explicit register() remains available for
 * tests and for anything that needs constructor arguments.
 *
 * @template TItem of object
 */
abstract class Registry
{
    /** @var array<string, TItem> */
    private array $items = [];

    public function __construct(private readonly Container $container) {}

    /** Fully-qualified interface that discovered classes must implement. */
    abstract protected function contract(): string;

    /**
     * The unique key an item is addressed by (tool name, resource URI, ...).
     *
     * @param  TItem  $item
     */
    abstract protected function keyFor(object $item): string;

    /**
     * @param  TItem  $item
     */
    public function register(object $item): void
    {
        $contract = $this->contract();

        if (! $item instanceof $contract) {
            throw new InvalidArgumentException(sprintf(
                '%s can only register instances of %s, got %s.',
                static::class,
                $contract,
                $item::class,
            ));
        }

        $key = $this->keyFor($item);

        if (isset($this->items[$key])) {
            throw new InvalidArgumentException(sprintf(
                'Duplicate registration for "%s" (%s conflicts with %s).',
                $key,
                $item::class,
                $this->items[$key]::class,
            ));
        }

        $this->items[$key] = $item;
    }

    /**
     * Register every class under $directory that implements the contract.
     *
     * @param  string  $namespace  PSR-4 namespace the directory maps to
     */
    public function discover(string $directory, string $namespace): void
    {
        if (! is_dir($directory)) {
            return;
        }

        $classes = [];

        foreach (Finder::create()->files()->name('*.php')->in($directory)->sortByName() as $file) {
            $class = $this->classFor($file, $directory, $namespace);

            if ($class === null || ! class_exists($class)) {
                continue;
            }

            $reflection = new ReflectionClass($class);

            if ($reflection->isAbstract() || ! $reflection->implementsInterface($this->contract())) {
                continue;
            }

            $classes[] = $class;
        }

        foreach ($classes as $class) {
            /** @var TItem $instance */
            $instance = $this->container->make($class);

            $this->register($instance);
        }
    }

    /**
     * @return array<string, TItem>
     */
    public function all(): array
    {
        ksort($this->items);

        return $this->items;
    }

    public function has(string $key): bool
    {
        return isset($this->items[$key]);
    }

    /**
     * @return TItem|null
     */
    public function get(string $key): ?object
    {
        return $this->items[$key] ?? null;
    }

    /**
     * @return list<string>
     */
    public function keys(): array
    {
        return array_keys($this->all());
    }

    public function count(): int
    {
        return count($this->items);
    }

    private function classFor(SplFileInfo $file, string $directory, string $namespace): ?string
    {
        $relative = substr($file->getRealPath() ?: '', strlen(realpath($directory) ?: $directory) + 1);

        if ($relative === '' || ! str_ends_with($relative, '.php')) {
            return null;
        }

        return rtrim($namespace, '\\').'\\'.str_replace('/', '\\', substr($relative, 0, -4));
    }
}

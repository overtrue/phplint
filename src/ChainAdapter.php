<?php

declare(strict_types=1);

/*
 * This file is part of the overtrue/phplint package
 *
 * (c) overtrue
 *
 * This source file is subject to the MIT license that is bundled
 * with this source code in the file LICENSE.
 */

namespace Overtrue\PHPLint;

use Symfony\Component\Cache\Adapter\AdapterInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\ChainAdapter as SymfonyChainAdapter;
use Symfony\Component\Cache\Adapter\NullAdapter;
use Symfony\Component\Cache\Adapter\ProxyAdapter;
use Symfony\Contracts\Cache\NamespacedPoolInterface;

use BadMethodCallException;
use LogicException;
use Countable;
use JsonSerializable;

use function class_exists;
use function count;
use function get_debug_type;
use function in_array;
use function sprintf;
use function str_contains;
use function trim;
use function ucfirst;

/**
 * Base on Symfony Chain Adapter that differs by :
 * - avoid duplication of same category of adapter declared more than once
 * - implements the PHP \Countable and \JsonSerializable interfaces
 *
 * @author Laurent Laville
 * @since Release 9.8.4
 */
final class ChainAdapter extends SymfonyChainAdapter implements Countable, JsonSerializable, NamespacedPoolInterface
{
    private array $adapters = [];
    private array $classes = [];

    /**
     * - Level 0 (L0) no cache with Null adapter (the slowest)
     * - Level 1 (L1) cache : local memory (Apcu, Array adapters) (the fastest)
     * - Level 2 (L2) cache : other persistent adapters (like Filesystem) less responsive than memory
     *
     * @param array<string | AdapterInterface> $adapters
     */
    public function __construct(array $adapters, string $namespace = '', int $defaultLifetime = 0, string $cacheDir = '')
    {
        $adapters = $this->init($adapters, $namespace, $defaultLifetime, $cacheDir);

        if (count($adapters) === 0) {
            // be sure to have at least a Level 1 cache instance,
            // as fallback strategy if other adapters are disabled or not available on current platform
            $adapters = [new ArrayAdapter(defaultLifetime: $defaultLifetime)];
        }

        parent::__construct($adapters, $defaultLifetime);

        foreach ($adapters as $adapter) {
            $type = get_debug_type($adapter);
            if (in_array($type, $this->classes)) {
                // skip to avoid duplicated instance
                continue;
            }
            $this->classes[] = $type;

            if ($adapter instanceof AdapterInterface) {
                $instance = $adapter;
            } else {
                $instance = new ProxyAdapter($adapter);
            }

            $this->adapters[] = $instance;
        }
    }

    public function count(): int
    {
        return count($this->adapters);
    }

    public function jsonSerialize(): mixed
    {
        $chainAdapters = [];
        foreach ($this->adapters as $adapter) {
            $chainAdapters[] = get_debug_type($adapter);
        }

        return $chainAdapters;
    }

    public function withSubNamespace(string $namespace): static
    {
        $clone = clone $this;
        $adapters = [];

        foreach ($this->adapters as $adapter) {
            if (!$adapter instanceof NamespacedPoolInterface) {
                throw new BadMethodCallException('All adapters must implement NamespacedPoolInterface to support namespaces.');
            }

            $adapters[] = $adapter->withSubNamespace($namespace);
        }
        $clone->adapters = $adapters;

        return $clone;
    }

    /**
     * @param array<string | AdapterInterface> $adapterCandidates
     * @return AdapterInterface[]
     */
    private function init(array $adapterCandidates, string $namespace, int $defaultLifetime, string $cacheDir): array
    {
        if (count($adapterCandidates) === 0) {
            return [new NullAdapter()];
        }

        $adapters = [];

        foreach ($adapterCandidates as $adapterCandidate) {
            if ($adapterCandidate instanceof AdapterInterface) {
                $adapters[] = $adapterCandidate;
                continue;
            }

            if (in_array($adapterCandidate, ['null', 'never'])) {
                return [new NullAdapter()];
            }

            if (\strcasecmp($adapterCandidate, 'apcu') === 0 && 'cli' === \PHP_SAPI && !filter_var(\ini_get('apc.enable_cli'), \FILTER_VALIDATE_BOOL)) {
                continue; // skip putting APCu in the chain when the backend is disabled
            }

            if (str_contains($adapterCandidate, '\\')) {
                // should be a user class adapter
                $cachePoolAdapter = $adapterCandidate;
                if (!class_exists($cachePoolAdapter, true)) {
                    throw new LogicException(sprintf('Unable to load class "%s"', $cachePoolAdapter));
                }
                $adapters[] = new $cachePoolAdapter($defaultLifetime);
                continue;
            }

            $adapterCandidate = ucfirst(trim($adapterCandidate));
            // should be alias for standard Symfony Cache Adapters
            $cachePoolAdapter = 'Symfony\\Component\\Cache\\Adapter\\' . $adapterCandidate . 'Adapter';
            if (!class_exists($cachePoolAdapter, true)) {
                throw new LogicException(sprintf('Unable to load class "%s"', $cachePoolAdapter));
            }

            $adapters[] = match ($adapterCandidate) {
                'Filesystem' => new $cachePoolAdapter(namespace: $namespace, defaultLifetime: $defaultLifetime, directory: $cacheDir),
                'Null' => new $cachePoolAdapter(),
                default => new $cachePoolAdapter(defaultLifetime: $defaultLifetime),
            };
        }

        return $adapters;
    }
}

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
use Symfony\Component\Cache\Adapter\ApcuAdapter;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\ChainAdapter as SymfonyChainAdapter;
use Symfony\Component\Cache\Adapter\ProxyAdapter;
use Symfony\Contracts\Cache\NamespacedPoolInterface;

use Countable;
use JsonSerializable;

use function count;
use function filter_var;
use function get_debug_type;
use function in_array;
use function ini_get;

use const FILTER_VALIDATE_BOOL;
use const PHP_SAPI;

/**
 * Base on Symfony Chain Adapter that differs by :
 * - APCu adapter (if not available) is not skipped, but replaced by the Array adapter (to keep always a cache level 1: memory)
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

    // Because $adapters property of Symfony ChainAdapter is private and class not final, we cannot use it in state !
    public function __construct(array $adapters, int $defaultLifetime = 0)
    {
        parent::__construct($adapters, $defaultLifetime);

        foreach ($adapters as $adapter) {
            if ('cli' === PHP_SAPI && $adapter instanceof ApcuAdapter && !filter_var(ini_get('apc.enable_cli'), FILTER_VALIDATE_BOOL)) {
                // replace putting APCu in the chain when the backend is disabled, by Array with short TTL to prevent stale local data
                $adapter = new ArrayAdapter(defaultLifetime: $defaultLifetime);
            }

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
        foreach ($this->adapters as $adapter) {
            $adapter = $adapter->withSubNamespace($namespace);
        }

        return $this;
    }
}

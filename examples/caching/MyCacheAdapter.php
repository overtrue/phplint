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

use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;

use Symfony\Component\Cache\CacheItem;

/**
 * User Cache example (caching feature not implemented, this is just to prove multiple cache adapters behavior).
 *
 * @author Laurent Laville
 * @since Release 9.8.4
 */
final class MyCacheAdapter implements CacheItemPoolInterface
{
    public function __construct(private int $defaultLifetime = 0)
    {
    }

    public function getItem(string $key): CacheItemInterface
    {
        return new CacheItem();
    }

    public function getItems(array $keys = []): iterable
    {
        return [];
    }

    public function hasItem(string $key): bool
    {
        return false;
    }

    public function clear(): bool
    {
        return true;
    }

    public function deleteItem(string $key): bool
    {
        return true;
    }

    public function deleteItems(array $keys): bool
    {
        return true;
    }

    public function save(CacheItemInterface $item): bool
    {
        return true;
    }

    public function saveDeferred(CacheItemInterface $item): bool
    {
        return true;
    }

    public function commit(): bool
    {
        return true;
    }
}

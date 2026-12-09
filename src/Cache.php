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

use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Cache\InvalidArgumentException;

use Symfony\Component\Cache\Adapter\AdapterInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\TraceableAdapter;
use Symfony\Component\Cache\PruneableInterface;
use Symfony\Contracts\Cache\ItemInterface;

use function get_debug_type;
use function is_readable;
use function is_string;
use function md5_file;
use function str_replace;
use function str_split;

use const PHP_VERSION_ID;

/**
 * @author Overtrue
 * @author Laurent Laville (code-rewrites since v9.0)
 */
final class Cache
{
    private CacheItemPoolInterface $pool;
    private AdapterInterface $adapter;
    private int $hits = 0;
    private int $misses = 0;

    public function __construct(?AdapterInterface $cachePoolAdapter = null)
    {
        $this->adapter = $cachePoolAdapter ?? new ArrayAdapter();
        $this->pool = $this->createCachePool($this->adapter);
    }

    public function createCachePool(AdapterInterface $adapter): CacheItemPoolInterface
    {
        return new TraceableAdapter($adapter);
    }

    /**
     * @throws InvalidArgumentException
     */
    public function hasItem(string $filename): bool
    {
        return $this->pool->hasItem($this->getKey($filename));
    }

    /**
     * @throws InvalidArgumentException
     */
    public function getItem(string $filename): CacheItemInterface
    {
        return $this->pool->getItem($this->getKey($filename));
    }

    public function saveItem(CacheItemInterface $item): bool
    {
        return $this->pool->save($item);
    }

    public function clear(string $prefix = ''): bool
    {
        if ($this->pool instanceof AdapterInterface) {
            return $this->pool->clear($prefix);
        }
        return $this->pool->clear();
    }

    /**
     * @throws InvalidArgumentException
     */
    public function isHit(string $filename): bool
    {
        $currentFingerprint = $this->getFingerprint($filename);

        // Try to fetch item from cache
        $item = $this->pool->getItem($this->getKey($filename, $currentFingerprint));
        if (!$item->isHit()) {
            ++$this->misses;
            return false;
        }

        $fingerprintSaved = $item->get();

        if ($currentFingerprint !== $fingerprintSaved) {
            ++$this->misses;
            return false;
        }

        ++$this->hits;
        return true;
    }

    public function getCalls(): array
    {
        if ($this->pool instanceof TraceableAdapter) {
            return $this->pool->getCalls();
        }
        return [];
    }

    public function __debugInfo(): array
    {
        return [
            'inner-adapter' => get_debug_type($this->adapter),
            'cache-pool' => get_debug_type($this->pool),
            'hits' => $this->hits,
            'misses' => $this->misses,
            'calls' => $this->getCalls(),
        ];
    }

    private function getKey(string $filename, ?string $fingerprint = null): string
    {
        $fingerprint ??= $this->getFingerprint($filename);
        if (null !== $fingerprint) {
            return PHP_VERSION_ID . '.' . $fingerprint;
        }

        return str_replace(str_split(ItemInterface::RESERVED_CHARACTERS), '_', $filename);
    }

    private function getFingerprint(string $filename): ?string
    {
        if (!is_readable($filename)) {
            return null;
        }

        $fingerprint = md5_file($filename);

        return is_string($fingerprint) ? $fingerprint : null;
    }

    /**
     * @since Release 9.6.0
     */
    public function prune(): bool
    {
        return $this->pool instanceof PruneableInterface && $this->pool->prune();
    }
}

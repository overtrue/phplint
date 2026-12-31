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

namespace Overtrue\PHPLint\Tests\Cache;

use Closure;
use Generator;
use Overtrue\PHPLint\Cache;
use Overtrue\PHPLint\Finder;
use Overtrue\PHPLint\Linter;
use Overtrue\PHPLint\Tests\TestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\CacheItem;

use function dirname;
use function is_readable;
use function md5_file;
use function sha1_file;
use function str_replace;

use const PHP_VERSION_ID;

/**
 * @author Laurent Laville
 * @since Release 9.0.0
 */
#[CoversClass(Cache::class)]
final class CacheTest extends TestCase
{
    private static Cache $cache;
    private static Closure $createCacheItem;

    protected function setUp(): void
    {
        self::$createCacheItem = Closure::bind(
            static function ($key, $value, $isHit) {
                $item = new CacheItem();
                $item->key = $key;
                $item->value = $value;
                $item->isHit = $isHit;
                return $item;
            },
            null,
            CacheItem::class
        );

        $testsDir = dirname(__DIR__);

        $cache = new Cache();
        // initialize cache value(s)
        $values = [
            // considered as hit
            __FILE__ => md5_file(...),
            // considered as missed (wrong fingerprint)
            $testsDir . '/Configuration/YamlConfigTest.php' => sha1_file(...),
            // considered as purely missed
            $testsDir . '/End2End/LintCommandTest.php' => null,
        ];
        foreach ($this->generateItems($values) as $filename => $item) {
            $cache->saveItem($item);
        }
        self::$cache = $cache;
    }

    public function testHasItem(): void
    {
        $this->assertTrue(self::$cache->hasItem(__FILE__));
    }

    public function testGetItem(): void
    {
        // expected
        $item = $this->generateItems([__FILE__ => md5_file(...)])->current();
        // actual
        $cacheItem = self::$cache->getItem(__FILE__);

        $this->assertSame($item->getKey(), $cacheItem->getKey());
        $this->assertSame($item->get(), $cacheItem->get());
    }

    public function testSaveItem(): void
    {
        $filename = dirname(__DIR__) . '/EndToEnd/LintCommandTest.php';
        $fingerprint = md5_file($filename);

        $cacheItem = self::$cache->getItem($filename);
        $cacheItem->set($fingerprint);
        $saved = self::$cache->saveItem($cacheItem);

        $this->assertTrue($saved);
        $this->assertEquals($fingerprint, self::$cache->getItem($filename)->get());
    }

    public function testWarningIsReportedAfterRunWithoutWarningOption(): void
    {
        $cache = new Cache();
        $finder = new Finder(paths: [dirname(__DIR__) . '/fixtures/syntax_warning.php'], fileExtensions: ['php']);

        (new Linter(cache: $cache))->lintFiles($finder->getFiles());
        $results = (new Linter(cache: $cache, showWarning: true))->lintFiles($finder->getFiles());

        $this->assertCount(1, $results->getWarnings());
    }

    public function testClearPool(): void
    {
        $cleared = self::$cache->clear();
        $this->assertTrue($cleared);
    }

    public function testCacheHit(): void
    {
        $this->assertTrue(self::$cache->isHit(__FILE__));
    }

    public function testCacheMissForEntriesFromAnUnknownOrDifferentPhpVersion(): void
    {
        $adapter = new ArrayAdapter();
        $cache = new Cache($adapter);
        $fingerprint = md5_file(__FILE__);
        foreach ([$fingerprint, (PHP_VERSION_ID + 1) . '.' . $fingerprint] as $key) {
            $item = $adapter->getItem($key);
            $item->set($fingerprint);
            $adapter->save($item);
        }

        $this->assertFalse($cache->isHit(__FILE__));
    }

    public function testCacheMiss(): void
    {
        $this->assertFalse(self::$cache->isHit(dirname(__DIR__) . '/EndToEnd/LintCommandTest.php'));
    }

    public function testCacheMissWithFileUnknown(): void
    {
        $this->assertFalse(self::$cache->isHit(dirname(__DIR__) . '/Finder/FinderTest.php'));
    }

    public function testCacheMissWithWrongFileFingerprint(): void
    {
        $this->assertFalse(self::$cache->isHit(dirname(__DIR__) . '/Configuration/ConfigResolverTest.php'));
    }

    public function testGetCalls(): void
    {
        // cache init calls count
        $this->assertCount(3, self::$cache->getCalls());
    }

    public function testFilenameHasReservedCharacters(): void
    {
        $filename = dirname(__DIR__) . '/EndToEnd/Reserved@Keywords.php';
        $fingerprint = md5_file($filename);

        $cacheItem = self::$cache->getItem($filename);
        $cacheItem->set($fingerprint);
        $saved = self::$cache->saveItem($cacheItem);

        $this->assertTrue($saved);
        $this->assertEquals($fingerprint, self::$cache->getItem($filename)->get());
    }

    public function testSameContentsShareCacheItem(): void
    {
        $firstFilename = __DIR__ . '/Fixtures/releases/3118/test.fixture';
        $secondFilename = __DIR__ . '/Fixtures/releases/3119/test.fixture';
        $fingerprint = md5_file($firstFilename);

        $firstCacheItem = self::$cache->getItem($firstFilename);
        $secondCacheItem = self::$cache->getItem($secondFilename);

        $this->assertSame($firstCacheItem->getKey(), $secondCacheItem->getKey());

        $firstCacheItem->set($fingerprint);
        $saved = self::$cache->saveItem($firstCacheItem);

        $this->assertTrue($saved);
        $this->assertTrue(self::$cache->isHit($secondFilename));
    }

    private function generateItems(array $values): Generator
    {
        foreach ($values as $filename => $processor) {
            if (is_readable($filename)) {
                $key = PHP_VERSION_ID . '.' . md5_file($filename);
            } else {
                $key = str_replace('/', '_', $filename);
            }
            $value = $processor ? $processor($filename) : null;
            $isHit = (null !== $value);
            yield $key => (self::$createCacheItem)($key, $value, $isHit);
        }
    }
}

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

namespace Overtrue\PHPLint\Extension;

use Overtrue\PHPLint\Cache;
use Overtrue\PHPLint\ChainAdapter;
use Overtrue\PHPLint\Configuration\OptionDefinition;
use Overtrue\PHPLint\Console\ApplicationInterface;
use Overtrue\PHPLint\Console\SectionEnum;
use Overtrue\PHPLint\Event\AfterCheckingEvent;
use Overtrue\PHPLint\Event\Events;
use Overtrue\PHPLint\Metadata\ConfigurationSettings;
use Overtrue\PHPLint\Metadata\MetadataCollection;

use Psr\Cache\InvalidArgumentException;

use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidFactory;

use Symfony\Component\Cache\Adapter\ApcuAdapter;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\NullAdapter;
use Symfony\Component\Cache\Exception\CacheException;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleCommandEvent;
use Symfony\Component\Console\Event\ConsoleEvent;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

use LogicException;

use function in_array;
use function intval;
use function json_decode;
use function json_encode;
use function sprintf;
use function trim;
use function ucfirst;

use const JSON_UNESCAPED_SLASHES;

/**
 * @author Laurent Laville
 * @since Release 9.8.0
 */
final class CacheManager extends AbstractManager implements
    ExtensionInterface,
    EventSubscriberInterface
{
    private MetadataCollection $metadataCollection;

    private static Cache $cache;

    public function getName(): string
    {
        return ExtensionEnum::CACHE_MANAGER->value;
    }

    public static function getSubscribedEvents(): array
    {
        return [
            ConsoleEvents::COMMAND => ['initialize', 90],
            Events::AFTER_CHECKING => ['afterExecute', 90],
        ];
    }

    public static function getDefinition(): InputDefinition
    {
        return new InputDefinition([
            new InputOption(
                OptionDefinition::CACHE_ADAPTER,
                null,
                InputOption::VALUE_REQUIRED,
                'Adapter ' .
                ' (<info>auto, never, Filesystem, Apcu, ...</info>)',
            ),
            new inputOption(
                OptionDefinition::CACHE,
                null,
                InputOption::VALUE_REQUIRED,
                'Path to the cache directory (<comment>Deprecated option, use "cache-dir" instead</comment>)'
            ),
            new InputOption(
                OptionDefinition::CACHE_DIR,
                null,
                InputOption::VALUE_REQUIRED,
                'Path to the cache directory'
            ),
            new InputOption(
                OptionDefinition::CACHE_TTL,
                null,
                InputOption::VALUE_REQUIRED,
                'Limit cached data for a period of time'
                . ' (<info>>0: time to live in seconds</info>)',
                OptionDefinition::DEFAULT_CACHE_TTL
            ),
            new InputOption(
                OptionDefinition::NO_CACHE,
                null,
                InputOption::VALUE_NONE,
                'Ignore cached data (<comment>Deprecated option, use "--cache-adapter never" instead</comment>)'
            )
        ]);
    }

    /**
     * @throws InvalidArgumentException
     * @throws CacheException
     */
    public function initialize(ConsoleCommandEvent $event): void
    {
        $this->describeEvent($event);

        if (!$this->allowEvent($event)) {
            return;
        }

        $metadata = $this->metadataCollection->getMetadata(ConfigurationSettings::class);
        $settings = json_decode($metadata->describe('value'), true);

        $withoutCache = $settings[OptionDefinition::NO_CACHE];
        $defaultLifetime = intval($settings[OptionDefinition::CACHE_TTL]);
        $cacheDir = $settings[OptionDefinition::CACHE_DIR];
        $adapterCandidates = $settings[OptionDefinition::CACHE_ADAPTER];

        $adapters = [];

        if ($withoutCache || empty($adapterCandidates) || in_array('never', (array) $adapterCandidates)) {
            $withoutCache = true;
            $adapters[] = new NullAdapter();
        }

        $application = $event->getCommand()->getApplication();

        if ($application instanceof ApplicationInterface) {
            $runner = $application->getRunner();
            $envConfig = $runner::getEnvConfig();

            $factory = new UuidFactory();
            $uuid = $factory->uuid5(Uuid::NAMESPACE_DNS, $envConfig->getUser());
            $namespace = $uuid->toString();
        } else {
            $namespace = '';
        }

        if (!$withoutCache) {
            // Level 1 (L1) cache : local memory
            if (ChainAdapter::isApcuSupported()) {
                $adapters[] = new ApcuAdapter(namespace: $namespace, defaultLifetime: $defaultLifetime);
            } else {
                $adapters[] = (new ArrayAdapter(defaultLifetime: $defaultLifetime))->withSubNamespace($namespace);
            }

            // Level 2 (L2) cache : other adapters less responsive than memory (the fastest)
            foreach ($adapterCandidates as $adapterCandidate) {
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
                    'Array' => (new $cachePoolAdapter(defaultLifetime: $defaultLifetime))->withSubNamespace($namespace),
                    'Filesystem' => new $cachePoolAdapter(namespace: $namespace, defaultLifetime: $defaultLifetime, directory: $cacheDir),
                    default => new $cachePoolAdapter(namespace: $namespace, defaultLifetime: $defaultLifetime),
                };
            }
        }
        // @link https://symfony.com/doc/current/cache.html#creating-a-cache-chain
        $chainAdapter = (new ChainAdapter($adapters, $defaultLifetime))->withSubNamespace($namespace);
        self::$cache = new Cache($chainAdapter);

        $message = sprintf(
            '<comment>%s</comment> %s',
            'The "Cache" was initialized with following adapters"',
            ': {adapters}'
        );

        $this->logger->notice(
            $message,
            [
                '__section__' => SectionEnum::PLUGIN->label(),
                '__style__' => SectionEnum::PLUGIN->value,
                'adapters' => json_encode($chainAdapter, JSON_UNESCAPED_SLASHES),
            ]
        );

        if ($defaultLifetime < OptionDefinition::DEFAULT_CACHE_TTL) {
            self::$cache->clear();
        }
    }

    public function afterExecute(AfterCheckingEvent $event): void
    {
        $this->describeEvent($event);

        self::$cache->prune();
    }

    public static function getCacheInstance(): Cache
    {
        return self::$cache ?? new Cache(new NullAdapter());
    }

    protected function allowEvent(ConsoleEvent $event): bool
    {
        if (!parent::allowEvent($event)) {
            return false;
        }

        $command = $event->getCommand();

        $application = $command->getApplication();

        if (!$application instanceof ApplicationInterface) {
            return false;
        }

        $this->metadataCollection = $application->getMetadata();

        return (null !== $this->metadataCollection->getMetadata(ConfigurationSettings::class));
    }
}

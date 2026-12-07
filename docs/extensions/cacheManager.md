# Cache Manager

This extension is in charge to speed-up execution of previous scan.

> [!CAUTION]
> Behaviour changed since version 9.8.4
> We always use a [Chain Adapter][chain-adapter], internally to accept one or more adapter (see `cache-adapter` option usage). 

## Options

The Cache Manager provides three extra options for the `lint` command : 

- `cache-adapter` -- Aliases list of [available adapters](https://symfony.com/doc/current/cache.html#available-cache-adapters).

> [!NOTE]
> Since version 9.8.4, it may accept also an array of string 

> [!TIP]
> If you specify `never` value, the PHPLint Cache class will use the `null` adapter of the [Symfony Cache Component][symfony/cache], 
> even if there are other adapters declared.

- `cache-dir` -- Change default directory (`./.phplint.cache/`), if you used the [Filesystem Adapter][filesystem-adapter].
- `cache-ttl` -- Change the default lifetime (in seconds) for cache items, if you used the [Filesystem Adapter][filesystem-adapter] or your own PSR-6 class.

If you have a [PSR-6][psr-6] compatible user class, you can declare it with the `cache-adapter` option. 

> [!WARNING]
> Take care to declare a FQCN, otherwise it will be considered as an alias for Symfony Adapter(s).

In this case (User Class), the Symfony Cache Component (Chain Adapter) will use the [Proxy Adapter][proxy-adapter].

Your user class will receive the default lifetime value as first argument of the class constructor.

For examples: 

```yaml
cache-adapter:
  - \MyCacheAdapter  # see examples/caching folder
  - filesystem
```

When verbose mode is active, you can see in log such following lines : 

When APCu is not supported in your platform, so Array adapter is added as a fallback strategy to cache level 1 (L1) : local memory (with lifetime set to 60 secondes)

```text
[notice] [Plugin] The "Cache" was initialized with following adapters" : ["Symfony\\Component\\Cache\\Adapter\\ArrayAdapter","Symfony\\Component\\Cache\\Adapter\\ProxyAdapter","Symfony\\Component\\Cache\\Adapter\\FilesystemAdapter"]
```

When APCu is support in your platform, the cache level 1 (L1) : local memory (with lifetime set to 60 secondes)

```text
[notice] [Plugin] The "Cache" was initialized with following adapters" : ["Symfony\\Component\\Cache\\Adapter\\ApcuAdapter","Symfony\\Component\\Cache\\Adapter\\ProxyAdapter","Symfony\\Component\\Cache\\Adapter\\FilesystemAdapter"]
```

Proxy and Filesystem adapters are the cache level 2 (L2)

## Adapters

### Null

This adapter is used as cache level 0 (L0) : none cache.

### [APCu][apcu-adapter]

This adapter is used as cache level 1 (L1) : local memory.

### [Array][array-adapter]

Alternation to APCu if not available (or disabled) on your platform.

This adapter is used as cache level 1 (L1) : local memory.

> [!TIP]
> Invoke PHPLINT with `php -d apc.enable_cli=1` to enable it.

### [Filesystem][filesystem-adapter] 

This adapter is used as cache level 2 (L2) : persistent results. 

The `namespace` is now a [UUID v5 Name-based(SHA-1)][uuid-v5] on your User Account.

That will allow to use a cache directory for all users without conflict. 
Previous PHPLint versions used hard-coding `paths` sub-folder as namespace. Now each User as its own sub-folder into the cache directory. 

[apcu-adapter]: https://symfony.com/doc/current/cache/adapters/apcu_adapter.html
[array-adapter]: https://symfony.com/doc/current/cache/adapters/array_cache_adapter.html
[chain-adapter]: https://symfony.com/doc/current/cache.html#creating-a-cache-chain
[filesystem-adapter]: https://symfony.com/doc/current/components/cache/adapters/filesystem_adapter.html
[proxy-adapter]: https://symfony.com/doc/current/cache/adapters/proxy_adapter.html
[psr-6]: https://www.php-fig.org/psr/psr-6/
[symfony/cache]: https://github.com/symfony/cache
[uuid-v5]: https://uuid.ramsey.dev/en/stable/rfc4122/version5.html
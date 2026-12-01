# Profile Manager

This extension is in charge to display what are resources consumed by PHPLint.

> [!NOTE]
> It will expose one additional flag (`--profile`) to the core `lint` command (the only one allowed).

Supported values are:

- `auto` : Print profiler output (time and memory consumed; cache hits and missed) 
- `never`: Suppress any profiler output 

> [!CAUTION]
> The `profile_manager` extension/plugin is allowed/loaded only :
>
> - on four modes (`PLINT_MODE`) : `off`, legacy`, develop`, `profile`
> - when the frontend (`PLINT_FRONTEND`) is interactive (TRUE on default `cli` PHP SAPI).
 
You should consider to enable it explicitly in other cases :

```shell
PLINT_FRONTEND=cli PLINT_ALLOW_PLUGINS=profile_manager phplint lint -x profile_manager /path/to/source/code -e ci
PLINT_FRONTEND=cli PLINT_ALLOW_PLUGINS=profile_manager PLINT_DEFAULT_PLUGINS=profile_manager phplint lint /path/to/source/code -e ci
```

## Default profiler display

With `--profile auto` flag :

Here is preview of what it will look like :

![Standard Profiler](../assets/profiler-standard.png)

> [!TIP]
> You can filter profiling results by category
>
> Categories available are : `time`, `memory`, `cache`
>
> For example: `--profile cache`

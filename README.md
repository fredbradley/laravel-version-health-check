# fredbradley/laravel-version-health-check

[Spatie Laravel Health](https://spatie.be/docs/laravel-health/v1/introduction) checks that compare your application's **Laravel** and **PHP** versions against the latest releases, and warn you before (and after) your version falls out of active support.

## Requirements

- PHP 8.3+
- Laravel 12 or 13
- `spatie/laravel-health` ^1.37

## Installation

First, make sure [Spatie Laravel Health](https://spatie.be/docs/laravel-health/v1/introduction) is set up and working on your application.

Then install this package:

```bash
composer require fredbradley/laravel-version-health-check
```

That's it. The package's service provider is auto-discovered, and it registers two checks:

| Check name          | Class                       |
|---------------------|-----------------------------|
| **Laravel Version** | `LaravelVersionHealthCheck` |
| **PHP Version**     | `PhpVersionHealthCheck`     |

> If you already register checks with either of those names, they will conflict.

You don't need to add them to your own `Health::checks([...])` call. They appear alongside your other checks on the health dashboard, in `php artisan health:list`, and in notifications.

## How it works

Both checks follow the same rules:

1. **On the latest release** → ✅ ok
2. **On the latest major version (Laravel) or cycle (PHP), but not the newest patch** → ✅ ok, showing the version you're running. Minor and patch updates are not flagged.
3. **On an older major version / cycle** → the result depends on that version's *end of active support* date from [endoflife.date](https://endoflife.date):
   - support still active → ⚠️ warning
   - support ends within 7 days → ❌ failed
   - support has ended → ❌ failed
   - support date unknown → ⚠️ warning

Every warning and failure names the version you're running, so it's clear what needs upgrading.

### Example results

**Laravel Version**

| Situation                                     | Status  | Message                                               |
|-----------------------------------------------|---------|-------------------------------------------------------|
| Running the latest release                    | ok      | Up to date                                            |
| Running 12.5.0, latest is 12.6.1              | ok      | Running 12.5.0                                        |
| Running 12.5.0, latest is 13.x, 12 supported  | warning | Running 12.5.0                                        |
| Active support for 12 ends in 3 days          | failed  | Running 12.5.0 (active support ends Jun 18, 2026)     |
| Running 10.48.29, support ended               | failed  | Running 10.48.29 (active support ended Aug 6, 2024)   |
| endoflife.date has no data for your version   | warning | Running 10.48.29 (support status unknown)             |
| GitHub unreachable                            | warning | Could not fetch latest Laravel version                |

**PHP Version**

| Situation                                     | Status  | Message                                               |
|-----------------------------------------------|---------|-------------------------------------------------------|
| Running the latest release (e.g. 8.5.2)       | ok      | 8.5                                                   |
| Running 8.5.0, latest is 8.5.2                | ok      | Running 8.5.0                                         |
| Running 8.4.3, 8.4 still supported            | warning | Running 8.4.3                                         |
| Running 8.2.29, support ended                 | failed  | Running 8.2.29 (active support ended Dec 31, 2024)    |
| endoflife.date unreachable                    | warning | Could not fetch PHP release data                      |

Each result also has `current_version` and `latest_version` in its `meta`, so you can use them in custom notifications or the JSON results endpoint.

### Data sources and caching

| Data                         | Source                                                                                      | Cached for |
|------------------------------|---------------------------------------------------------------------------------------------|------------|
| Latest Laravel release       | [GitHub API](https://api.github.com/repos/laravel/framework/releases/latest)                | 6 hours    |
| Laravel support dates        | [endoflife.date/api/v1/products/laravel](https://endoflife.date/api/v1/products/laravel)    | 1 day      |
| PHP releases & support dates | [endoflife.date/api/v1/products/php](https://endoflife.date/api/v1/products/php)            | 6 hours    |

Responses are stored in your application's default cache store. Failed requests are not cached, so the next run tries again. Each request times out after 10 seconds. If an API can't be reached, the check reports a warning rather than crashing.

To force a fresh lookup, clear the cache keys:

```php
use FredBradley\LaravelVersionHealthCheck\LaravelVersionHealthCheck;
use FredBradley\LaravelVersionHealthCheck\PhpVersionHealthCheck;

Cache::forget(LaravelVersionHealthCheck::LATEST_VERSION_CACHE_KEY);
Cache::forget(LaravelVersionHealthCheck::RELEASES_CACHE_KEY);
Cache::forget(PhpVersionHealthCheck::RELEASES_CACHE_KEY);
```

## Testing

```bash
composer test            # run the test suite
composer test-coverage   # run with coverage (requires pcov or xdebug), enforcing 100%
vendor/bin/pint          # fix code style
vendor/bin/phpstan analyse
```

GitHub Actions runs the tests against Laravel 12 and 13 (lowest and latest dependencies), plus code style, static analysis and coverage checks, on every push and pull request. When the tests pass on `main`, the **Bump version** workflow tags a new patch release and publishes it with a changelog. To release a minor or major version instead, tag the commit yourself; the workflow then skips that commit. Dependabot opens a pull request each month when a GitHub Action it uses has a new release.

## Contribution

You're very welcome to submit PRs.

### Suggested features you could work on

- Ability to customise the Health Check names.
- Configurable cache durations and the "fails within N days" threshold.
- A GitHub auth token, so we're less likely to be rate limited, *or* switching the Laravel check to the packagist.org API.

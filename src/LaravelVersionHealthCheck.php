<?php

namespace FredBradley\LaravelVersionHealthCheck;

use Carbon\Carbon;
use FredBradley\LaravelVersionHealthCheck\Concerns\EvaluatesActiveSupport;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Spatie\Health\Checks\Check;
use Spatie\Health\Checks\Result;

/**
 * Compares the application's Laravel version with the latest release on GitHub.
 *
 *  - On the latest release                                  => ok      "Up to date"
 *  - Same major version, but a newer minor/patch is out     => ok      "Running 12.1.0"
 *  - Older major version, still in active support           => warning "Running 11.9.0"
 *  - Older major version, active support ends within 7 days => failed  "Running 11.9.0 (active support ends Mar 12, 2026)"
 *  - Older major version, active support has ended          => failed  "Running 10.48.0 (active support ended Aug 6, 2024)"
 *  - Support dates unavailable                              => warning "Running 10.48.0 (support status unknown)"
 *  - GitHub unreachable                                     => warning
 */
class LaravelVersionHealthCheck extends Check
{
    use EvaluatesActiveSupport;

    public const LATEST_VERSION_CACHE_KEY = 'laravel-version-latest';

    public const RELEASES_CACHE_KEY = 'laravel-end-of-active-support';

    public function run(): Result
    {
        $result = Result::make();

        $rawLatest = $this->getLatestLaravelVersion();
        if ($rawLatest === null) {
            return $result->warning('Could not fetch latest Laravel version');
        }

        // GitHub release names are prefixed with "v", e.g. "v12.0.0".
        $latestVersion = ltrim($rawLatest, 'v');
        $currentVersion = $this->getCurrentVersion();

        $result->meta([
            'current_version' => $currentVersion,
            'latest_version' => $latestVersion,
        ]);

        if ($latestVersion === $currentVersion) {
            return $result->shortSummary('Up to date')->ok();
        }

        $currentMajor = $this->majorVersion($currentVersion);

        // Minor and patch updates within the current major are not flagged.
        if ($this->majorVersion($latestVersion) === $currentMajor) {
            return $result->shortSummary('Running '.$currentVersion)->ok();
        }

        $release = collect($this->getLaravelReleases() ?? [])
            ->firstWhere('name', (string) $currentMajor);

        return $this->evaluateActiveSupport($result, $currentVersion, $release['eoasFrom'] ?? null);
    }

    /**
     * The version of Laravel the application is running, e.g. "12.0.1".
     */
    protected function getCurrentVersion(): string
    {
        return app()->version();
    }

    /**
     * The name of the latest Laravel release on GitHub (e.g. "v12.0.1"),
     * cached for 6 hours.
     */
    protected function getLatestLaravelVersion(): ?string
    {
        return Cache::remember(self::LATEST_VERSION_CACHE_KEY, Carbon::now()->addHours(6), function (): ?string {
            try {
                $response = Http::baseUrl('https://api.github.com')
                    ->accept('application/vnd.github+json')
                    ->timeout(10)
                    ->get('repos/laravel/framework/releases/latest');
            } catch (ConnectionException) {
                return null;
            }

            $name = $response->successful() ? $response->json('name') : null;

            return is_string($name) && $name !== '' ? $name : null;
        });
    }

    /**
     * Laravel release cycles from endoflife.date, cached for a day.
     *
     * @return array<int, array<string, mixed>>|null
     */
    protected function getLaravelReleases(): ?array
    {
        return Cache::remember(self::RELEASES_CACHE_KEY, Carbon::now()->addDay(), function (): ?array {
            return $this->fetchEndOfLifeReleases('laravel');
        });
    }

    private function majorVersion(string $version): int
    {
        return (int) explode('.', $version)[0];
    }
}

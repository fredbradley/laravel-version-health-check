<?php

namespace FredBradley\LaravelVersionHealthCheck;

use Carbon\Carbon;
use FredBradley\LaravelVersionHealthCheck\Concerns\EvaluatesActiveSupport;
use Illuminate\Support\Facades\Cache;
use Spatie\Health\Checks\Check;
use Spatie\Health\Checks\Result;

/**
 * Compares the running PHP version with release data from endoflife.date.
 *
 *  - On the latest release                                   => ok      "8.5"
 *  - On the latest cycle (e.g. 8.5), but an older patch      => ok      "Running 8.5.0"
 *  - Older cycle, still in active support                    => warning "Running 8.4.3"
 *  - Older cycle, active support ends within 7 days          => failed  "Running 8.3.15 (active support ends Dec 31, 2025)"
 *  - Older cycle, active support has ended                   => failed  "Running 8.2.29 (active support ended Dec 31, 2024)"
 *  - Cycle missing from the data, or has no support date     => warning "Running 8.2.29 (support status unknown)"
 *  - endoflife.date unreachable                              => warning
 */
class PhpVersionHealthCheck extends Check
{
    use EvaluatesActiveSupport;

    public const RELEASES_CACHE_KEY = 'php-version-releases';

    public function run(): Result
    {
        $result = Result::make();

        $releases = $this->getPhpReleases();
        if (empty($releases)) {
            return $result->warning('Could not fetch PHP release data');
        }

        $currentVersion = $this->getCurrentVersion();
        $currentCycle = implode('.', array_slice(explode('.', $currentVersion), 0, 2));

        // endoflife.date returns releases with the newest cycle first.
        $latestRelease = $releases[0];

        $result->meta([
            'current_version' => $currentVersion,
            'latest_version' => $latestRelease['latest']['name'] ?? '',
        ]);

        if (($latestRelease['latest']['name'] ?? null) === $currentVersion) {
            return $result->shortSummary($currentCycle)->ok();
        }

        if (($latestRelease['name'] ?? null) === $currentCycle) {
            return $result->shortSummary('Running '.$currentVersion)->ok();
        }

        $release = collect($releases)->firstWhere('name', $currentCycle);

        return $this->evaluateActiveSupport($result, $currentVersion, $release['eoasFrom'] ?? null);
    }

    /**
     * The version of PHP that is running, e.g. "8.4.3".
     */
    protected function getCurrentVersion(): string
    {
        return PHP_VERSION;
    }

    /**
     * PHP release cycles from endoflife.date, cached for 6 hours.
     *
     * @return array<int, array<string, mixed>>|null
     */
    protected function getPhpReleases(): ?array
    {
        return Cache::remember(self::RELEASES_CACHE_KEY, Carbon::now()->addHours(6), function (): ?array {
            return $this->fetchEndOfLifeReleases('php');
        });
    }
}

<?php

namespace FredBradley\LaravelVersionHealthCheck\Concerns;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Spatie\Health\Checks\Result;
use Throwable;

/**
 * Shared logic for checks that compare the running version against
 * release data from the endoflife.date API.
 */
trait EvaluatesActiveSupport
{
    /**
     * How many days before the end of active support the check starts failing.
     */
    protected int $failWhenActiveSupportEndsWithinDays = 7;

    /**
     * Fetch the list of release cycles for a product from endoflife.date.
     *
     * Returns null if the API cannot be reached or returns an error, so the
     * caller can report a warning rather than crash the health check.
     *
     * @see https://endoflife.date/docs/api/v1/
     *
     * @return array<int, array<string, mixed>>|null newest release cycle first
     */
    protected function fetchEndOfLifeReleases(string $product): ?array
    {
        try {
            $response = Http::baseUrl('https://endoflife.date/api/v1/products/')
                ->acceptJson()
                ->timeout(10)
                ->get($product);
        } catch (ConnectionException) {
            return null;
        }

        $releases = $response->successful() ? $response->json('result.releases') : null;

        return is_array($releases) ? $releases : null;
    }

    /**
     * Decide the result for a version that is behind the latest release cycle,
     * based on when its active support ends ("eoasFrom" on endoflife.date).
     *
     *  - support date unknown              => warning
     *  - active support already ended      => failed
     *  - active support ends within N days => failed
     *  - otherwise                         => warning
     *
     * Every message starts with the running version, so whoever reads the
     * notification knows exactly what needs upgrading.
     */
    protected function evaluateActiveSupport(Result $result, string $currentVersion, mixed $eoasFrom): Result
    {
        $result->shortSummary($currentVersion);

        $eoas = $this->parseDate($eoasFrom);

        if ($eoas === null) {
            return $result->warning("Running {$currentVersion} (support status unknown)");
        }

        $date = $eoas->toFormattedDateString();

        if ($eoas->isPast()) {
            return $result->failed("Running {$currentVersion} (active support ended {$date})");
        }

        if ($eoas->lte(Carbon::now()->addDays($this->failWhenActiveSupportEndsWithinDays))) {
            return $result->failed("Running {$currentVersion} (active support ends {$date})");
        }

        return $result->warning("Running {$currentVersion}");
    }

    private function parseDate(mixed $value): ?CarbonInterface
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        try {
            return Carbon::createFromFormat('Y-m-d', $value)?->startOfDay() ?: null;
        } catch (Throwable) {
            return null;
        }
    }
}

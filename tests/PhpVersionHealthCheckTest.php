<?php

use Carbon\Carbon;
use FredBradley\LaravelVersionHealthCheck\PhpVersionHealthCheck;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Spatie\Health\Enums\Status;

/**
 * A check that pretends to be running the given PHP version.
 */
function phpCheckRunning(string $version): PhpVersionHealthCheck
{
    return new class($version) extends PhpVersionHealthCheck
    {
        public function __construct(private string $fakeVersion) {}

        protected function getCurrentVersion(): string
        {
            return $this->fakeVersion;
        }
    };
}

/**
 * Fake endoflife.date with a realistic set of PHP cycles; newest first, as the API returns them.
 */
function fakePhpReleases(array $overrides = []): void
{
    $releases = [
        '8.5' => ['name' => '8.5', 'eoasFrom' => '2027-12-31', 'latest' => ['name' => '8.5.2']],
        '8.4' => ['name' => '8.4', 'eoasFrom' => '2026-12-31', 'latest' => ['name' => '8.4.12']],
        '8.3' => ['name' => '8.3', 'eoasFrom' => '2025-12-31', 'latest' => ['name' => '8.3.25']],
        '8.2' => ['name' => '8.2', 'eoasFrom' => '2024-12-31', 'latest' => ['name' => '8.2.29']],
    ];

    foreach ($overrides as $cycle => $release) {
        if ($release === null) {
            unset($releases[$cycle]);
        } else {
            $releases[$cycle] = array_merge($releases[$cycle] ?? [], $release);
        }
    }

    Http::fake([
        'endoflife.date/*' => Http::response(['result' => ['releases' => array_values($releases)]]),
    ]);
}

beforeEach(function () {
    Cache::flush();
    Carbon::setTestNow('2026-06-15 12:00:00');
});

afterEach(function () {
    Carbon::setTestNow();
});

it('returns ok showing the cycle when running the latest PHP release', function () {
    fakePhpReleases();

    $result = phpCheckRunning('8.5.2')->run();

    expect($result->status)->toBe(Status::ok())
        ->and($result->shortSummary)->toBe('8.5')
        ->and($result->meta)->toBe(['current_version' => '8.5.2', 'latest_version' => '8.5.2']);
});

it('uses the real PHP version by default', function () {
    $cycle = PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION;

    Http::fake([
        'endoflife.date/*' => Http::response(['result' => ['releases' => [
            ['name' => $cycle, 'eoasFrom' => '2099-01-01', 'latest' => ['name' => PHP_VERSION]],
        ]]]),
    ]);

    $result = PhpVersionHealthCheck::new()->run();

    expect($result->status)->toBe(Status::ok())
        ->and($result->shortSummary)->toBe($cycle);
});

it('returns ok showing the version when on the latest cycle but an older patch', function () {
    fakePhpReleases();

    $result = phpCheckRunning('8.5.0')->run();

    expect($result->status)->toBe(Status::ok())
        ->and($result->shortSummary)->toBe('Running 8.5.0');
});

it('returns a warning when behind the latest cycle but still actively supported', function () {
    fakePhpReleases();

    $result = phpCheckRunning('8.4.3')->run();

    expect($result->status)->toBe(Status::warning())
        ->and($result->notificationMessage)->toBe('Running 8.4.3')
        ->and($result->shortSummary)->toBe('8.4.3');
});

it('fails with the version and date when active support ends within 7 days', function () {
    fakePhpReleases(['8.4' => ['eoasFrom' => '2026-06-20']]);

    $result = phpCheckRunning('8.4.3')->run();

    expect($result->status)->toBe(Status::failed())
        ->and($result->notificationMessage)->toBe('Running 8.4.3 (active support ends Jun 20, 2026)');
});

it('returns a warning when active support ends in just over 7 days', function () {
    fakePhpReleases(['8.4' => ['eoasFrom' => '2026-06-23']]);

    expect(phpCheckRunning('8.4.3')->run()->status)->toBe(Status::warning());
});

it('fails with the version and date when active support has already ended', function () {
    fakePhpReleases();

    $result = phpCheckRunning('8.2.29')->run();

    expect($result->status)->toBe(Status::failed())
        ->and($result->notificationMessage)->toBe('Running 8.2.29 (active support ended Dec 31, 2024)')
        ->and($result->shortSummary)->toBe('8.2.29');
});

it('returns a warning with unknown support status when the cycle is missing from endoflife data', function () {
    fakePhpReleases();

    $result = phpCheckRunning('7.4.33')->run();

    expect($result->status)->toBe(Status::warning())
        ->and($result->notificationMessage)->toBe('Running 7.4.33 (support status unknown)');
});

it('returns a warning with unknown support status when the cycle has no support date', function () {
    fakePhpReleases(['8.3' => ['eoasFrom' => null]]);

    expect(phpCheckRunning('8.3.1')->run()->notificationMessage)
        ->toBe('Running 8.3.1 (support status unknown)');
});

it('returns a warning when endoflife.date returns an error', function () {
    Http::fake(['endoflife.date/*' => Http::response(null, 500)]);

    $result = phpCheckRunning('8.5.2')->run();

    expect($result->status)->toBe(Status::warning())
        ->and($result->notificationMessage)->toBe('Could not fetch PHP release data');
});

it('returns a warning when endoflife.date cannot be reached', function () {
    Http::fake(fn () => throw new ConnectionException('timeout'));

    expect(phpCheckRunning('8.5.2')->run()->notificationMessage)
        ->toBe('Could not fetch PHP release data');
});

it('returns a warning when endoflife.date returns no releases', function (mixed $body) {
    Http::fake(['endoflife.date/*' => Http::response($body)]);

    expect(phpCheckRunning('8.5.2')->run()->notificationMessage)
        ->toBe('Could not fetch PHP release data');
})->with([
    'empty list' => [['result' => ['releases' => []]]],
    'missing key' => [['result' => []]],
    'wrong type' => [['result' => ['releases' => 'nope']]],
]);

it('caches the release data so repeated runs only call the API once', function () {
    fakePhpReleases();

    phpCheckRunning('8.5.2')->run();
    phpCheckRunning('8.5.2')->run();

    Http::assertSentCount(1);
    expect(Cache::has(PhpVersionHealthCheck::RELEASES_CACHE_KEY))->toBeTrue();
});

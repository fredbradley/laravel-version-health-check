<?php

use Carbon\Carbon;
use FredBradley\LaravelVersionHealthCheck\LaravelVersionHealthCheck;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Spatie\Health\Enums\Status;

/**
 * A check that pretends the application is running the given Laravel version.
 */
function laravelCheckRunning(string $version): LaravelVersionHealthCheck
{
    return new class($version) extends LaravelVersionHealthCheck
    {
        public function __construct(private string $fakeVersion) {}

        protected function getCurrentVersion(): string
        {
            return $this->fakeVersion;
        }
    };
}

function fakeLaravelApis(string $latest, array $releases = []): void
{
    Http::fake([
        'api.github.com/*' => Http::response(['name' => $latest]),
        'endoflife.date/*' => Http::response(['result' => ['releases' => $releases]]),
    ]);
}

beforeEach(function () {
    Cache::flush();
    Carbon::setTestNow('2026-06-15 12:00:00');
});

afterEach(function () {
    Carbon::setTestNow();
});

it('returns ok when running the latest Laravel version', function () {
    fakeLaravelApis('v12.5.0');

    $result = laravelCheckRunning('12.5.0')->run();

    expect($result->status)->toBe(Status::ok())
        ->and($result->shortSummary)->toBe('Up to date')
        ->and($result->meta)->toBe(['current_version' => '12.5.0', 'latest_version' => '12.5.0']);
});

it('uses the real application version by default', function () {
    fakeLaravelApis('v'.app()->version());

    $result = LaravelVersionHealthCheck::new()->run();

    expect($result->status)->toBe(Status::ok())
        ->and($result->shortSummary)->toBe('Up to date');
});

it('strips the leading v from the GitHub release name before comparing', function () {
    fakeLaravelApis('v12.5.0');

    expect(laravelCheckRunning('12.5.0')->run()->status)->toBe(Status::ok());
});

it('returns ok showing the version when a newer minor or patch release is available', function () {
    fakeLaravelApis('v12.6.1');

    $result = laravelCheckRunning('12.5.0')->run();

    expect($result->status)->toBe(Status::ok())
        ->and($result->shortSummary)->toBe('Running 12.5.0');

    // No need to look up support dates when the major version matches.
    Http::assertNotSent(fn ($request) => str_contains($request->url(), 'endoflife.date'));
});

it('returns a warning when on an older major version that is still actively supported', function () {
    fakeLaravelApis('v13.0.0', [
        ['name' => '13', 'eoasFrom' => '2027-08-01'],
        ['name' => '12', 'eoasFrom' => '2026-08-13'],
    ]);

    $result = laravelCheckRunning('12.5.0')->run();

    expect($result->status)->toBe(Status::warning())
        ->and($result->notificationMessage)->toBe('Running 12.5.0')
        ->and($result->shortSummary)->toBe('12.5.0');
});

it('fails with the version and date when active support ends within 7 days', function () {
    fakeLaravelApis('v13.0.0', [
        ['name' => '12', 'eoasFrom' => '2026-06-18'],
    ]);

    $result = laravelCheckRunning('12.5.0')->run();

    expect($result->status)->toBe(Status::failed())
        ->and($result->notificationMessage)->toBe('Running 12.5.0 (active support ends Jun 18, 2026)');
});

it('fails with the version and date when active support has already ended', function () {
    fakeLaravelApis('v13.0.0', [
        ['name' => '10', 'eoasFrom' => '2024-08-06'],
    ]);

    $result = laravelCheckRunning('10.48.29')->run();

    expect($result->status)->toBe(Status::failed())
        ->and($result->notificationMessage)->toBe('Running 10.48.29 (active support ended Aug 6, 2024)')
        ->and($result->shortSummary)->toBe('10.48.29');
});

it('treats the end of active support date itself as ended', function () {
    fakeLaravelApis('v13.0.0', [
        ['name' => '12', 'eoasFrom' => '2026-06-15'],
    ]);

    $result = laravelCheckRunning('12.5.0')->run();

    expect($result->notificationMessage)->toBe('Running 12.5.0 (active support ended Jun 15, 2026)');
});

it('returns a warning when the GitHub API returns an error', function () {
    Http::fake(['api.github.com/*' => Http::response(null, 500)]);

    $result = laravelCheckRunning('12.5.0')->run();

    expect($result->status)->toBe(Status::warning())
        ->and($result->notificationMessage)->toBe('Could not fetch latest Laravel version');
});

it('returns a warning when GitHub cannot be reached', function () {
    Http::fake(fn () => throw new ConnectionException('timeout'));

    $result = laravelCheckRunning('12.5.0')->run();

    expect($result->status)->toBe(Status::warning())
        ->and($result->notificationMessage)->toBe('Could not fetch latest Laravel version');
});

it('returns a warning when GitHub returns no release name', function () {
    Http::fake(['api.github.com/*' => Http::response([])]);

    expect(laravelCheckRunning('12.5.0')->run()->notificationMessage)
        ->toBe('Could not fetch latest Laravel version');
});

it('returns a warning with unknown support status when endoflife.date returns an error', function () {
    Http::fake([
        'api.github.com/*' => Http::response(['name' => 'v13.0.0']),
        'endoflife.date/*' => Http::response(null, 500),
    ]);

    $result = laravelCheckRunning('12.5.0')->run();

    expect($result->status)->toBe(Status::warning())
        ->and($result->notificationMessage)->toBe('Running 12.5.0 (support status unknown)');
});

it('returns a warning with unknown support status when endoflife.date cannot be reached', function () {
    Http::fake([
        'api.github.com/*' => Http::response(['name' => 'v13.0.0']),
        'endoflife.date/*' => fn () => throw new ConnectionException('timeout'),
    ]);

    expect(laravelCheckRunning('12.5.0')->run()->notificationMessage)
        ->toBe('Running 12.5.0 (support status unknown)');
});

it('returns a warning with unknown support status when the major version is missing from endoflife data', function () {
    fakeLaravelApis('v13.0.0', [['name' => '13', 'eoasFrom' => '2027-08-01']]);

    expect(laravelCheckRunning('12.5.0')->run()->notificationMessage)
        ->toBe('Running 12.5.0 (support status unknown)');
});

it('returns a warning with unknown support status when the support date is invalid', function (mixed $eoasFrom) {
    fakeLaravelApis('v13.0.0', [['name' => '12', 'eoasFrom' => $eoasFrom]]);

    $result = laravelCheckRunning('12.5.0')->run();

    expect($result->status)->toBe(Status::warning())
        ->and($result->notificationMessage)->toBe('Running 12.5.0 (support status unknown)');
})->with([
    'null' => [null],
    'empty' => [''],
    'not a date' => ['soon'],
    'boolean' => [true],
]);

it('caches API responses so repeated runs do not hit the network', function () {
    fakeLaravelApis('v13.0.0', [['name' => '12', 'eoasFrom' => '2027-01-01']]);

    laravelCheckRunning('12.5.0')->run();
    laravelCheckRunning('12.5.0')->run();

    Http::assertSentCount(2); // one GitHub call, one endoflife.date call
    expect(Cache::get(LaravelVersionHealthCheck::LATEST_VERSION_CACHE_KEY))->toBe('v13.0.0')
        ->and(Cache::get(LaravelVersionHealthCheck::RELEASES_CACHE_KEY))->toBe([['name' => '12', 'eoasFrom' => '2027-01-01']]);
});

it('does not cache failed API calls', function () {
    Http::fake(['api.github.com/*' => Http::response(null, 500)]);

    laravelCheckRunning('12.5.0')->run();
    laravelCheckRunning('12.5.0')->run();

    Http::assertSentCount(2);
});

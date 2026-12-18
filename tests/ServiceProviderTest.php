<?php

use FredBradley\LaravelVersionHealthCheck\LaravelVersionHealthCheck;
use FredBradley\LaravelVersionHealthCheck\PhpVersionHealthCheck;
use Spatie\Health\Facades\Health;

it('registers both checks with their display names', function () {
    $checks = collect(Health::registeredChecks())
        ->mapWithKeys(fn ($check) => [$check->getName() => $check::class]);

    expect($checks->all())->toMatchArray([
        'Laravel Version' => LaravelVersionHealthCheck::class,
        'PHP Version' => PhpVersionHealthCheck::class,
    ]);
});

<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\CacheEventMutex;
use Illuminate\Console\Scheduling\Schedule;
use Tests\TestCase;

uses(TestCase::class);

it('releases an abandoned ingestion scheduler mutex after three minutes', function (string $command): void {
    $event = collect(app(Schedule::class)->events())->first(fn ($event): bool => str_contains($event->command ?? '', $command));
    $mutex = app(CacheEventMutex::class);

    expect($event)->not->toBeNull()
        ->and($event->withoutOverlapping)->toBeTrue()
        ->and($mutex->create($event))->toBeTrue();
    try {
        $this->travel(2)->minutes();
        expect($mutex->create($event))->toBeFalse();
        $this->travel(2)->minutes();
        expect($mutex->create($event))->toBeTrue();
    } finally {
        $mutex->forget($event);
        $this->travelBack();
    }
})->with(['ingestion:verify-pending', 'ingestion:parse-pending', 'ingestion:validate-pending']);

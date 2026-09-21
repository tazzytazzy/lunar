<?php

use Illuminate\Console\Scheduling\Schedule;
use Lunar\Tests\Core\TestCase;

uses(TestCase::class);

test('the core recovery sweeps are scheduled out of the box', function () {
    $events = collect(app(Schedule::class)->events());
    $commands = $events->map(fn ($event) => $event->command);
    $placementRecovery = $events->first(
        fn ($event) => str_contains((string) $event->command, 'lunar:orders:dispatch-pending-placed-events'),
    );

    expect($commands->contains(fn ($command) => str_contains((string) $command, 'lunar:stock:release-expired')))->toBeTrue()
        ->and($placementRecovery)->not->toBeNull()
        ->and($placementRecovery->expression)->toBe('* * * * *')
        ->and($placementRecovery->withoutOverlapping)->toBeTrue();
});

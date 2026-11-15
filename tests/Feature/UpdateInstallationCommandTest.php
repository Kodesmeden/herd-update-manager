<?php

use App\Models\Installation;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Sleep;

it('runs all update steps and marks installation as completed', function () {
    Process::fake(['*' => Process::result('ok')]);

    $installation = Installation::factory()->create();

    $this->artisan('app:update-installation', ['id' => $installation->id])
        ->assertSuccessful();

    expect($installation->fresh())
        ->status->toBe('completed')
        ->progress->toBe(100)
        ->current_step->toBeNull()
        ->output->not->toBeEmpty()
        ->last_updated_at->not->toBeNull();
});

it('marks installation as failed when a step fails', function () {
    Process::fake([
        'composer update' => Process::result('ok'),
        '*npm update*' => Process::result(output: '', errorOutput: 'npm ERR! network error', exitCode: 1),
    ]);

    $installation = Installation::factory()->create();

    $this->artisan('app:update-installation', ['id' => $installation->id])
        ->assertFailed();

    expect($installation->fresh())
        ->status->toBe('failed')
        ->progress->toBe(50)
        ->current_step->toBe('NPM update')
        ->output->toContain('npm ERR!');
});

it('captures output from all steps', function () {
    Process::fake([
        'composer update' => Process::result('Updating dependencies'),
        '*npm update*' => Process::result('updated 5 packages'),
        'npm run build' => Process::result('built successfully'),
        '*optimize:clear*' => Process::result('Caches cleared successfully'),
    ]);

    $installation = Installation::factory()->create();

    $this->artisan('app:update-installation', ['id' => $installation->id])
        ->assertSuccessful();

    $output = $installation->fresh()->output;

    expect($output)
        ->toContain('Updating dependencies')
        ->toContain('updated 5 packages')
        ->toContain('built successfully')
        ->toContain('Caches cleared successfully');
});

it('runs exactly composer update, npm update, npm run build and optimize:clear', function () {
    Process::fake(['*' => Process::result('ok')]);

    $installation = Installation::factory()->create();

    $this->artisan('app:update-installation', ['id' => $installation->id])
        ->assertSuccessful();

    Process::assertRan('composer update');
    Process::assertRan('npm update --no-audit --no-fund');
    Process::assertRan('npm run build');
    Process::assertRan(fn ($process) => str_ends_with($process->command, 'artisan optimize:clear'));

    Process::assertDidntRun(fn ($process) => str_contains($process->command, 'view:clear'));
    Process::assertDidntRun(fn ($process) => str_contains($process->command, 'config:clear'));
    Process::assertDidntRun(fn ($process) => str_contains($process->command, 'route:clear'));
});

it('does not leak this application\'s database config into the project', function () {
    Process::fake(['*' => Process::result('ok')]);

    $installation = Installation::factory()->create();

    $this->artisan('app:update-installation', ['id' => $installation->id])
        ->assertSuccessful();

    // A project on MySQL would otherwise inherit this app's sqlite connection
    // and run artisan against the wrong database
    Process::assertRan(fn ($process) => str_ends_with($process->command, 'artisan optimize:clear')
        && $process->environment['DB_CONNECTION'] === false
        && $process->environment['APP_KEY'] === false
        && $process->environment['PATH'] !== false);
});

it('holds its own update back while another installation is busy', function (string $busyState) {
    Sleep::fake();
    Process::fake(['*' => Process::result('ok')]);

    $other = Installation::factory()->{$busyState}()->create();
    $self = Installation::factory()->thisApplication()->create();

    Sleep::whenFakingSleep(function () use ($other, $self) {
        Process::assertNothingRan();
        expect($self->fresh()->current_step)->toBe('Waiting for others');

        $other->update(['status' => 'completed']);
    });

    $this->artisan('app:update-installation', ['id' => $self->id])
        ->assertSuccessful();

    Sleep::assertSleptTimes(1);
    Process::assertRan('composer update');
    expect($self->fresh()->status)->toBe('completed');
})->with([
    'updating' => 'running',
    'pushing' => 'pushing',
]);

it('updates any other installation without waiting', function () {
    Sleep::fake();
    Process::fake(['*' => Process::result('ok')]);

    Installation::factory()->running()->create();
    $installation = Installation::factory()->create();

    $this->artisan('app:update-installation', ['id' => $installation->id])
        ->assertSuccessful();

    Sleep::assertNeverSlept();
});

it('stops waiting after 30 minutes for an installation that never finishes', function () {
    $this->freezeTime();
    Sleep::fake(syncWithCarbon: true);
    Process::fake(['*' => Process::result('ok')]);

    Installation::factory()->running()->create();
    $self = Installation::factory()->thisApplication()->create();
    $startedAt = now();

    $this->artisan('app:update-installation', ['id' => $self->id])
        ->assertSuccessful();

    expect($self->fresh()->status)->toBe('completed');
    expect((int) $startedAt->diffInMinutes(now()))->toBe(30);
});

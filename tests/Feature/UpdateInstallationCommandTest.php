<?php

use App\Models\Installation;
use App\Models\Section;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;

beforeEach(function () {
    // Keep the Composer slots away from the ones a real update may be holding
    config()->set('cache.stores.file', ['driver' => 'array']);
});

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

it('waits for a free slot when four other composer updates are running', function () {
    Sleep::fake();
    Process::fake(['*' => Process::result('ok')]);

    $slots = collect(range(1, 4))->map(fn (int $slot) => Cache::store('file')->lock('composer-update'.$slot, 60));
    $slots->each->get();

    $installation = Installation::factory()->create();

    Sleep::whenFakingSleep(function () use ($slots, $installation) {
        Process::assertNothingRan();
        expect($installation->fresh()->current_step)->toBe('Waiting for Composer');

        $slots->first()->release();
    });

    $this->artisan('app:update-installation', ['id' => $installation->id])
        ->assertSuccessful();

    Sleep::assertSleptTimes(1);
    Process::assertRan('composer update');
    expect($installation->fresh()->status)->toBe('completed');
});

it('frees its composer slot when composer update fails', function () {
    Process::fake(['composer update' => Process::result(errorOutput: 'curl error 28', exitCode: 1)]);

    $installation = Installation::factory()->create();

    $this->artisan('app:update-installation', ['id' => $installation->id])
        ->assertFailed();

    expect(Cache::store('file')->lock('composer-update1', 60)->get())->toBeTrue();
});

it('runs only the steps that fit a section project', function (array $files, array $commands) {
    Process::fake(['*' => Process::result('ok')]);
    $path = sys_get_temp_dir().'/herd-section-project-'.Str::random(12);

    foreach ($files as $name => $contents) {
        File::ensureDirectoryExists(dirname($path.'/'.$name));
        File::put($path.'/'.$name, $contents);
    }

    $plugin = Installation::factory()->for(Section::factory())->create(['path' => $path]);

    $this->artisan('app:update-installation', ['id' => $plugin->id])->assertSuccessful();

    File::deleteDirectory($path);

    $ran = [];
    Process::assertRanTimes(function ($process) use (&$ran) {
        $ran[] = $process->command;

        return true;
    }, count($commands));

    expect($ran)->toBe($commands);
    expect($plugin->fresh())->status->toBe('completed')->progress->toBe(100);
})->with([
    'no manifests' => [['plugin.php' => '<?php'], []],
    'composer only' => [['composer.json' => '{}'], ['composer update']],
    'vendor shipped without dev packages' => [
        ['composer.json' => '{}', 'vendor/composer/installed.json' => '{"packages": [], "dev": false}'],
        ['composer update --no-dev'],
    ],
    'npm without a build script' => [['package.json' => '{}'], ['npm update --no-audit --no-fund']],
    'composer and npm with a build script' => [
        ['composer.json' => '{}', 'package.json' => '{"scripts": {"build": "vite build"}}'],
        ['composer update', 'npm update --no-audit --no-fund', 'npm run build'],
    ],
]);

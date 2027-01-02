<?php

use App\Models\Installation;
use App\Models\Section;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;

/**
 * Fake the filesystem so syncInstallations finds the given installations on disk.
 *
 * @param  Collection<int, Installation>|Installation[]  $installations
 */
function fakeSyncFor(iterable $installations = []): void
{
    $paths = collect($installations)->map(fn (Installation $i) => $i->path)->all();
    $real = app(Filesystem::class);

    File::partialMock()
        ->shouldReceive('isDirectory')
        ->andReturn(true)
        ->shouldReceive('directories')
        ->andReturn($paths)
        ->shouldReceive('exists')
        ->andReturnUsing(function (string $path) use ($paths, $real) {
            foreach ($paths as $installPath) {
                if ($path === $installPath.'/artisan') {
                    return true;
                }
            }

            return $real->exists($path);
        });
}

it('displays the home page with installations', function () {
    $installations = Installation::factory()->count(3)->create();
    fakeSyncFor($installations);

    $this->get(route('home'))
        ->assertSuccessful()
        ->assertInertia(fn ($page) => $page
            ->component('welcome')
            ->has('installations', 3)
            ->has('showHidden')
            ->has('herdPath')
            ->where('hiddenCount', 0)
        );
});

it('hides hidden installations by default', function () {
    $visible = Installation::factory()->count(2)->create();
    $hidden = Installation::factory()->hidden()->create();
    fakeSyncFor([...$visible, $hidden]);

    $this->get(route('home'))
        ->assertSuccessful()
        ->assertInertia(fn ($page) => $page
            ->has('installations', 2)
            ->where('showHidden', false)
            ->where('hiddenCount', 1)
        );
});

it('shows hidden installations when requested', function () {
    $visible = Installation::factory()->count(2)->create();
    $hidden = Installation::factory()->hidden()->create();
    fakeSyncFor([...$visible, $hidden]);

    $this->get(route('home', ['show_hidden' => true]))
        ->assertSuccessful()
        ->assertInertia(fn ($page) => $page
            ->has('installations', 3)
            ->where('showHidden', true)
        );
});

it('lists the update manager itself when it lives in the Herd directory', function () {
    fakeSyncFor([
        Installation::factory()->make(['name' => 'update', 'path' => config('herd.path').'/update']),
    ]);

    $this->get(route('home'))
        ->assertSuccessful()
        ->assertInertia(fn ($page) => $page
            ->has('installations', 1)
            ->where('installations.0.name', 'update')
        );
});

it('keeps known installations when the Herd directory is unavailable', function () {
    Installation::factory()->count(2)->create();

    File::partialMock()
        ->shouldReceive('isDirectory')
        ->andReturn(false)
        ->shouldReceive('directories')
        ->never();

    $this->get(route('home'))
        ->assertSuccessful()
        ->assertInertia(fn ($page) => $page->has('installations', 2));
});

it('auto-resets completed installations after 10 seconds', function () {
    $old = Installation::factory()->completed()->create([
        'last_updated_at' => now()->subSeconds(15),
    ]);

    $recent = Installation::factory()->completed()->create([
        'last_updated_at' => now()->subSeconds(5),
    ]);

    fakeSyncFor([$old, $recent]);

    $this->get(route('home'));

    expect($old->fresh())
        ->status->toBe('idle')
        ->progress->toBe(0);

    expect($recent->fresh())
        ->status->toBe('completed');
});

it('can dismiss an installation status', function () {
    $installation = Installation::factory()->failed()->create();

    $this->patch(route('installations.dismiss', $installation))
        ->assertRedirect();

    expect($installation->fresh())
        ->status->toBe('idle')
        ->progress->toBe(0)
        ->current_step->toBeNull()
        ->output->toBeNull();
});

it('can hide an installation', function () {
    $installation = Installation::factory()->create();

    $this->patch(route('installations.hide', $installation))
        ->assertRedirect();

    expect($installation->fresh()->hidden)->toBeTrue();
});

it('can unhide an installation', function () {
    $installation = Installation::factory()->hidden()->create();

    $this->patch(route('installations.unhide', $installation))
        ->assertRedirect();

    expect($installation->fresh()->hidden)->toBeFalse();
});

it('sets status to running when triggering update', function () {
    $installation = Installation::factory()->create();

    $this->post(route('installations.update', $installation))
        ->assertRedirect();

    expect($installation->fresh())
        ->status->toBe('running')
        ->progress->toBe(0);

    expect($this->backgroundCommands())->toBe([
        ['command' => 'app:update-installation', 'installation_id' => $installation->id],
    ]);
});

it('sets status to pushing when triggering push', function () {
    $installation = Installation::factory()->create();

    $this->post(route('installations.push', $installation), ['message' => 'Test commit'])
        ->assertRedirect();

    expect($installation->fresh())
        ->status->toBe('pushing')
        ->progress->toBe(0);

    expect($this->backgroundCommands())->toBe([
        [
            'command' => "app:push-installation --message='Test commit'",
            'installation_id' => $installation->id,
        ],
    ]);
});

it('escapes the commit message before handing it to the shell', function () {
    $installation = Installation::factory()->create();

    $this->post(route('installations.push', $installation), ['message' => "it's a 'quoted' one"])
        ->assertRedirect();

    expect($this->backgroundCommands()[0]['command'])
        ->toBe("app:push-installation --message='it'\\''s a '\\''quoted'\\'' one'");
});

it('asks the push command to let Claude write the message, with Update as fallback', function () {
    $installation = Installation::factory()->create();

    $this->post(route('installations.push', $installation), ['generate_message' => true])
        ->assertRedirect();

    expect($this->backgroundCommands()[0]['command'])
        ->toBe("app:push-installation --message='Update' --generate-message");
});

it('tells the page whether Claude can write commit messages', function (?string $key, bool $enabled) {
    config(['ai.providers.anthropic.key' => $key]);
    fakeSyncFor();

    $this->get(route('home'))
        ->assertSuccessful()
        ->assertInertia(fn ($page) => $page->where('claudeEnabled', $enabled));
})->with([
    'with an API key' => ['test-key', true],
    'without an API key' => [null, false],
]);

it('sets all visible installations to running on update all', function () {
    $visible = Installation::factory()->count(3)->create();
    $hidden = Installation::factory()->hidden()->create();

    $this->post(route('installations.update-all'))
        ->assertRedirect();

    foreach ($visible as $installation) {
        expect($installation->fresh())->status->toBe('running');
    }

    expect($hidden->fresh())->status->toBe('idle');

    expect($this->backgroundCommands())
        ->toHaveCount(3)
        ->each->toMatchArray(['command' => 'app:update-installation']);
});

it('starts its own update last on update all', function () {
    $self = Installation::factory()->thisApplication()->create();
    Installation::factory()->count(2)->create();

    $this->post(route('installations.update-all'))
        ->assertRedirect();

    expect($this->backgroundCommands())
        ->toHaveCount(3)
        ->{2}->toBe(['command' => 'app:update-installation', 'installation_id' => $self->id]);
});

it('sets all visible installations to pushing on push all', function () {
    Process::fake(['git rev-parse --is-inside-work-tree*' => Process::result("true\n\n")]);

    $visible = Installation::factory()->count(2)->create();
    $hidden = Installation::factory()->hidden()->create();

    $this->post(route('installations.push-all'), ['message' => 'Batch push'])
        ->assertRedirect();

    foreach ($visible as $installation) {
        expect($installation->fresh())->status->toBe('pushing');
    }

    expect($hidden->fresh())->status->toBe('idle');

    expect($this->backgroundCommands())
        ->toHaveCount(2)
        ->each->toMatchArray(['command' => "app:push-installation --message='Batch push'"]);
});

/**
 * Fake a clean repository sitting on the given branch for the fetch-all loop.
 *
 * @return array<string, mixed>
 */
function fakeFetchableRepositoryOn(string $branch): array
{
    return [
        'git rev-parse --is-inside-work-tree*' => Process::result('true'),
        'git fetch --all --prune' => Process::result(''),
        'git remote set-head*' => Process::result(''),
        'git status --porcelain*' => Process::result(''),
        'git pull --ff-only' => Process::result('Already up to date.'),
        'gh repo view*' => Process::result('main'),
        'git branch --show-current*' => Process::result($branch),
        'git fetch origin*' => Process::result(''),
    ];
}

it('fast-forwards the local default branch when fetching from a feature branch', function () {
    Process::fake(fakeFetchableRepositoryOn('develop'));

    Installation::factory()->create();

    $this->postJson(route('installations.fetch-all'))
        ->assertSuccessful()
        ->assertJsonPath('fetched', 1);

    Process::assertRan(fn ($process) => str_contains($process->command, 'git fetch origin')
        && str_contains($process->command, 'main'));

    // The active branch must never be swapped out from under the user
    Process::assertDidntRun(fn ($process) => str_contains($process->command, 'git checkout'));
});

it('leaves the default branch to the ordinary pull when it is already checked out', function () {
    Process::fake(fakeFetchableRepositoryOn('main'));

    Installation::factory()->create();

    $this->postJson(route('installations.fetch-all'))->assertSuccessful();

    Process::assertRan('git pull --ff-only');
    Process::assertDidntRun(fn ($process) => str_starts_with($process->command, 'git fetch origin'));
});

it('reports the installations whose fetch failed', function () {
    Process::fake([
        ...fakeFetchableRepositoryOn('main'),
        'git fetch --all --prune' => Process::result(errorOutput: 'Could not resolve host: github.com', exitCode: 1),
    ]);

    $installation = Installation::factory()->create();

    $this->postJson(route('installations.fetch-all'))
        ->assertSuccessful()
        ->assertJsonPath('success', false)
        ->assertJsonPath('fetched', 0)
        ->assertJsonPath('failed', [$installation->name]);
});

it('skips directories that are not git repositories', function () {
    Process::fake([
        'git rev-parse --is-inside-work-tree*' => Process::result(output: '', exitCode: 1),
    ]);

    Installation::factory()->create();

    $this->postJson(route('installations.fetch-all'))
        ->assertSuccessful()
        ->assertJsonPath('fetched', 0);

    Process::assertDidntRun('git fetch --all --prune');
});

it('shows only the installations of the requested section', function () {
    $section = Section::factory()->create();
    $site = Installation::factory()->create();
    $plugin = Installation::factory()->for($section)->create();
    fakeSyncFor([$site]);

    $this->get(route('home'))->assertInertia(fn ($page) => $page
        ->has('installations', 1)
        ->where('installations.0.id', $site->id)
        ->where('activeSectionId', null)
        ->where('sections.0.name', $section->name));

    $this->get(route('home', ['section' => $section->id]))->assertInertia(fn ($page) => $page
        ->has('installations', 1)
        ->where('installations.0.id', $plugin->id)
        ->where('activeSectionId', $section->id));
});

it('limits the all actions to the requested section', function (string $route) {
    Process::fake(['git rev-parse --is-inside-work-tree*' => Process::result("true\n\n")]);
    $section = Section::factory()->create();
    $site = Installation::factory()->create();
    $plugin = Installation::factory()->for($section)->create();

    $this->post(route($route, ['section' => $section->id]))->assertRedirect();

    expect(array_column($this->backgroundCommands(), 'installation_id'))->toBe([$plugin->id]);

    $this->post(route($route))->assertRedirect();

    expect(array_column($this->backgroundCommands(), 'installation_id'))->toBe([$plugin->id, $site->id]);
})->with(['installations.update-all', 'installations.push-all']);

it('leaves folders without their own repository out of push all', function () {
    Process::fake(['git rev-parse --is-inside-work-tree*' => Process::result("true\nwp-content/plugins/acme/\n")]);
    $plugin = Installation::factory()->for(Section::factory())->create();

    $this->post(route('installations.push-all', ['section' => $plugin->section_id]))->assertRedirect();

    expect($this->backgroundCommands())->toBe([]);
});

it('names the sections with work in progress', function () {
    $section = Section::factory()->create();
    $site = Installation::factory()->create();
    Installation::factory()->running()->for($section)->create();
    Installation::factory()->pushing()->for($section)->create();
    fakeSyncFor([$site]);

    $this->get(route('home'))->assertInertia(fn ($page) => $page->where('busySectionIds', [$section->id]));
});

it('still shows an update that finished while another section was open', function () {
    $plugin = Installation::factory()->completed()->for(Section::factory())->create([
        'last_updated_at' => now()->subMinute(),
    ]);
    fakeSyncFor();

    $this->get(route('home'));

    $this->get(route('home', ['section' => $plugin->section_id]))
        ->assertInertia(fn ($page) => $page->where('installations.0.status', 'completed'));

    expect($plugin->fresh()->status)->toBe('idle');
});

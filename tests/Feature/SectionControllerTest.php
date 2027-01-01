<?php

use App\Models\Installation;
use App\Models\Section;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->herdPath = realpath(sys_get_temp_dir()).'/herd-sections-'.Str::random(12);
    $this->plugins = $this->herdPath.'/shop/wp-content/plugins';

    File::ensureDirectoryExists($this->plugins.'/acme-seo/.git');
    File::ensureDirectoryExists($this->plugins.'/akismet');

    config(['herd.path' => $this->herdPath]);
});

afterEach(function () {
    File::deleteDirectory($this->herdPath);
});

it('suggests WordPress folders in the Herd directory, those with repositories first', function () {
    File::ensureDirectoryExists($this->herdPath.'/blog/web/app/plugins');

    $this->getJson(route('sections.suggestions'))
        ->assertSuccessful()
        ->assertJsonPath('suggestions', [
            ['path' => $this->plugins, 'site' => 'shop', 'type' => 'Plugins', 'repositories' => 1],
            ['path' => $this->herdPath.'/blog/web/app/plugins', 'site' => 'blog', 'type' => 'Plugins', 'repositories' => 0],
        ]);
});

it('lists the projects in a folder and where they are already used', function () {
    $section = Section::factory()->create(['name' => 'Mine']);
    Installation::factory()->for($section)->create(['path' => $this->plugins.'/akismet']);

    $this->getJson(route('sections.folders', ['path' => $this->plugins.'/']))
        ->assertSuccessful()
        ->assertJsonPath('path', $this->plugins)
        ->assertJsonPath('projects', [
            ['name' => 'acme-seo', 'path' => $this->plugins.'/acme-seo', 'is_repository' => true, 'section_id' => null, 'used_in' => null],
            ['name' => 'akismet', 'path' => $this->plugins.'/akismet', 'is_repository' => false, 'section_id' => $section->id, 'used_in' => 'Mine'],
        ]);
});

it('offers the folder itself when it is a repository', function () {
    $this->getJson(route('sections.folders', ['path' => $this->plugins.'/acme-seo']))
        ->assertSuccessful()
        ->assertJsonPath('projects.0.path', $this->plugins.'/acme-seo');
});

it('returns 422 for a folder that cannot be found', function (string $path) {
    $this->getJson(route('sections.folders', ['path' => $path]))->assertUnprocessable();
})->with(['missing' => '/no/such/folder', 'relative' => 'app']);

it('creates a section with the chosen projects and opens it', function () {
    $response = $this->post(route('sections.store'), [
        'name' => 'Plugins',
        'paths' => [$this->plugins.'/acme-seo'],
    ]);

    $section = Section::query()->sole();

    $response->assertRedirect(route('home', ['section' => $section->id]));
    expect($section->name)->toBe('Plugins');
    expect($section->installations()->pluck('name', 'path')->all())
        ->toBe([$this->plugins.'/acme-seo' => 'acme-seo']);
});

it('rejects a section that cannot be saved as given', function (Closure $data, string $error) {
    Section::factory()->create(['name' => 'Taken']);
    Installation::factory()->create(['path' => $this->plugins.'/akismet']);

    $this->post(route('sections.store'), $data->call($this))->assertInvalid($error);

    expect(Section::query()->count())->toBe(1);
})->with([
    'a name already in use' => [fn () => ['name' => 'Taken', 'paths' => [$this->plugins.'/acme-seo']], 'name'],
    'no projects' => [fn () => ['name' => 'Plugins', 'paths' => []], 'paths'],
    'a missing folder' => [fn () => ['name' => 'Plugins', 'paths' => [$this->plugins.'/gone']], 'paths.0'],
    'a project shown in another tab' => [fn () => ['name' => 'Plugins', 'paths' => [$this->plugins.'/akismet']], 'paths.0'],
]);

it('renames a section and changes its projects, keeping the state of those that stay', function () {
    $section = Section::factory()->create();
    $kept = Installation::factory()->hidden()->for($section)->create(['path' => $this->plugins.'/acme-seo']);
    $removed = Installation::factory()->for($section)->create();

    $this->put(route('sections.update', $section), [
        'name' => 'Renamed',
        'paths' => [$kept->path, $this->plugins.'/akismet'],
    ])->assertRedirect(route('home', ['section' => $section->id]));

    expect($section->fresh()->name)->toBe('Renamed');
    expect($kept->fresh()->hidden)->toBeTrue();
    expect($removed->fresh())->toBeNull();
    expect($section->installations()->count())->toBe(2);
});

it('deletes a section with its projects but leaves the folders and the Laravel sites alone', function () {
    $site = Installation::factory()->create();
    $plugin = Installation::factory()->for(Section::factory())->create(['path' => $this->plugins.'/acme-seo']);

    $this->delete(route('sections.destroy', $plugin->section_id))->assertRedirect(route('home'));

    expect(Section::query()->count())->toBe(0);
    expect(Installation::query()->pluck('id')->all())->toBe([$site->id]);
    expect(File::isDirectory($this->plugins.'/acme-seo'))->toBeTrue();
});

it('drops a deleted project on page load but keeps those whose parent folder is unavailable', function () {
    $section = Section::factory()->create();
    $present = Installation::factory()->for($section)->create(['path' => $this->plugins.'/acme-seo']);
    $deleted = Installation::factory()->for($section)->create(['path' => $this->plugins.'/gone']);
    $unavailable = Installation::factory()->for($section)->create(['path' => '/no/such/disk/plugin']);

    $this->get(route('home'))->assertSuccessful();

    expect($section->installations()->orderBy('id')->pluck('id')->all())->toBe([$present->id, $unavailable->id]);
    expect($deleted->fresh())->toBeNull();
});

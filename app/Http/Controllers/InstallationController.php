<?php

namespace App\Http\Controllers;

use App\Ai\Agents\CommitMessageAgent;
use App\Models\Installation;
use App\Models\Section;
use App\Support\BackgroundCommand;
use App\Support\GitRepository;
use App\Support\HerdEnvironment;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\File;
use Inertia\Inertia;
use Inertia\Response;

class InstallationController extends Controller
{
    public function __construct(private readonly BackgroundCommand $background) {}

    /**
     * List the installations of one section, syncing with filesystem.
     */
    public function index(): Response
    {
        $this->syncInstallations();
        $this->removeMissingProjects();

        $section = Section::query()->find($this->sectionId());

        $showHidden = (bool) request()->query('show_hidden');

        $query = Installation::query()->inSection($section?->id)->orderBy('name');

        if (! $showHidden) {
            $query->where('hidden', false);
        }

        $installations = $query->get();

        // Reset only what this response shows, and only after reading it, so an
        // update that finishes while another section is open is still seen once
        Installation::query()
            ->whereKey($installations->modelKeys())
            ->where('status', 'completed')
            ->where('last_updated_at', '<', now()->subSeconds(10))
            ->update(['status' => 'idle', 'progress' => 0, 'current_step' => null]);

        return Inertia::render('welcome', [
            'installations' => $installations,
            'showHidden' => $showHidden,
            'hiddenCount' => Installation::query()->inSection($section?->id)->where('hidden', true)->count(),
            'sections' => Section::query()->orderBy('id')->get(['id', 'name']),
            'activeSectionId' => $section?->id,
            'busySectionIds' => Installation::query()
                ->whereIn('status', ['running', 'pushing'])
                ->distinct()
                ->pluck('section_id'),
            'herdPath' => HerdEnvironment::shortenHome((string) config('herd.path')),
            'claudeEnabled' => CommitMessageAgent::isConfigured(),
        ]);
    }

    /**
     * The section the request is about, or null for the Laravel sites.
     */
    private function sectionId(): ?int
    {
        return request()->integer('section') ?: null;
    }

    /**
     * The installations the "all" actions work on: the visible ones in the requested section.
     *
     * @return Collection<int, Installation>
     */
    private function visibleInstallations(): Collection
    {
        return Installation::query()
            ->inSection($this->sectionId())
            ->where('hidden', false)
            ->get();
    }

    /**
     * Fetch latest from remote for all visible installations in the section.
     */
    public function fetchAll(): JsonResponse
    {
        $installations = $this->visibleInstallations();

        $fetched = 0;
        $failed = [];

        foreach ($installations as $installation) {
            $repository = new GitRepository($installation->path);

            if (! $repository->isRepository()) {
                continue;
            }

            if (! $repository->fetchAllRemotes()->successful()) {
                $failed[] = $installation->name;

                continue;
            }

            $repository->updateRemoteHead();

            // Pull latest changes if working tree is clean and fast-forward is possible
            if (! $repository->hasUncommittedChanges()) {
                $repository->pullFastForwardOnly();
            }

            // Keep the local default branch current too. Pulling only ever touches the
            // active branch, so working on a feature branch would leave it behind.
            $defaultBranch = $repository->defaultBranch();

            if ($repository->currentBranch() !== $defaultBranch) {
                $repository->fastForwardFromOrigin($defaultBranch);
            }

            $fetched++;
        }

        return response()->json(['success' => $failed === [], 'fetched' => $fetched, 'failed' => $failed]);
    }

    /**
     * Dismiss the status and output for an installation.
     */
    public function dismiss(Installation $installation): RedirectResponse
    {
        $installation->update([
            'status' => 'idle',
            'progress' => 0,
            'current_step' => null,
            'output' => null,
            'last_updated_at' => null,
        ]);

        return back();
    }

    /**
     * Hide an installation from the list.
     */
    public function hide(Installation $installation): RedirectResponse
    {
        $installation->update(['hidden' => true]);

        return back();
    }

    /**
     * Unhide an installation, making it visible again.
     */
    public function unhide(Installation $installation): RedirectResponse
    {
        $installation->update(['hidden' => false]);

        return back();
    }

    /**
     * Run update on a single installation in the background.
     */
    public function update(Installation $installation): RedirectResponse
    {
        $installation->update(['status' => 'running', 'progress' => 0, 'current_step' => null, 'output' => null]);
        $this->startBackgroundCommand($installation, 'app:update-installation');

        return back();
    }

    /**
     * Commit and push a single installation in the background.
     */
    public function push(Installation $installation): RedirectResponse
    {
        $command = $this->pushCommand();
        $installation->update(['status' => 'pushing', 'progress' => 0, 'current_step' => null, 'output' => null]);
        $this->startBackgroundCommand($installation, $command);

        return back();
    }

    /**
     * Commit and push all visible installations in the section in the background.
     */
    public function pushAll(): RedirectResponse
    {
        $command = $this->pushCommand();

        // Folders without their own repository have nothing to push
        $installations = $this->visibleInstallations()
            ->filter(fn (Installation $installation): bool => (new GitRepository($installation->path))->isRepository());

        foreach ($installations as $installation) {
            $installation->update(['status' => 'pushing', 'progress' => 0, 'current_step' => null, 'output' => null]);
            $this->startBackgroundCommand($installation, $command);
        }

        return back();
    }

    /**
     * Run update on all visible installations in the section in the background.
     */
    public function updateAll(): RedirectResponse
    {
        // This application goes last, so every other installation is already
        // marked as running by the time its own update checks whether to wait
        $installations = $this->visibleInstallations()
            ->sortBy(fn (Installation $installation): bool => $installation->isSelf());

        foreach ($installations as $installation) {
            $installation->update(['status' => 'running', 'progress' => 0, 'current_step' => null, 'output' => null]);
            $this->startBackgroundCommand($installation, 'app:update-installation');
        }

        return back();
    }

    /**
     * The push command for a push request, with the commit message falling back to the default.
     */
    private function pushCommand(): string
    {
        $validated = request()->validate([
            'message' => ['nullable', 'string', 'max:200'],
            'generate_message' => ['boolean'],
        ]);

        $message = trim($validated['message'] ?? '') ?: 'Update';
        $command = 'app:push-installation --message='.escapeshellarg($message);

        return ($validated['generate_message'] ?? false) ? $command.' --generate-message' : $command;
    }

    /**
     * Start an artisan command as a background process for an installation.
     */
    private function startBackgroundCommand(Installation $installation, string $command): void
    {
        $this->background->start($command, $installation->id);
    }

    /**
     * Sync filesystem directories with the installations table.
     */
    private function syncInstallations(): void
    {
        $herdPath = (string) config('herd.path');

        // Scanning a missing directory throws, and every installation would
        // otherwise look deleted just because the path was unavailable
        if (! File::isDirectory($herdPath)) {
            return;
        }

        $directories = collect(File::directories($herdPath))
            ->map(fn (string $path) => basename($path))
            ->filter(fn (string $name) => File::exists($herdPath.'/'.$name.'/artisan'))
            ->values();

        foreach ($directories as $name) {
            Installation::query()->firstOrCreate(
                ['path' => $herdPath.'/'.$name],
                ['name' => $name],
            );
        }

        Installation::query()
            ->inSection(null)
            ->whereNotIn('name', $directories)
            ->delete();
    }

    /**
     * Drop section projects whose folder was deleted.
     *
     * When the parent folder is gone too, the disk or site is more likely
     * unavailable than deleted, so the hand-picked project is kept.
     */
    private function removeMissingProjects(): void
    {
        Installation::query()
            ->whereNotNull('section_id')
            ->get()
            ->filter(fn (Installation $project): bool => ! File::isDirectory($project->path)
                && File::isDirectory(dirname($project->path)))
            ->each->delete();
    }
}

<?php

namespace App\Http\Controllers;

use App\Http\Requests\SaveSectionRequest;
use App\Models\Installation;
use App\Models\Section;
use App\Support\HerdEnvironment;
use App\Support\ProjectFolders;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;

class SectionController extends Controller
{
    /**
     * Suggest WordPress plugin and theme folders found in the Herd directory.
     */
    public function suggestions(): JsonResponse
    {
        return response()->json(['suggestions' => ProjectFolders::suggestions()]);
    }

    /**
     * List the projects in a folder, noting which tab already shows them.
     */
    public function folders(): JsonResponse
    {
        $validated = request()->validate(['path' => ['required', 'string']]);
        $folder = ProjectFolders::resolve($validated['path']);

        if ($folder === null) {
            return response()->json(['error' => 'The folder does not exist. Use the full path.'], 422);
        }

        $projects = ProjectFolders::in($folder);

        $installations = Installation::query()
            ->with('section')
            ->whereIn('path', array_column($projects, 'path'))
            ->get()
            ->keyBy('path');

        return response()->json([
            'path' => $folder,
            'display_path' => HerdEnvironment::shortenHome($folder),
            'projects' => array_map(function (array $project) use ($installations): array {
                $installation = $installations->get($project['path']);

                return [
                    ...$project,
                    'section_id' => $installation?->section_id,
                    'used_in' => $installation ? ($installation->section->name ?? 'Laravel sites') : null,
                ];
            }, $projects),
        ]);
    }

    /**
     * The folders currently in a section, hidden ones included.
     */
    public function show(Section $section): JsonResponse
    {
        return response()->json([
            'projects' => $section->installations()->orderBy('name')->get(['name', 'path']),
        ]);
    }

    /**
     * Create a section and open it.
     */
    public function store(SaveSectionRequest $request): RedirectResponse
    {
        $section = DB::transaction(function () use ($request): Section {
            $section = Section::query()->create($request->safe()->only('name'));
            $section->syncProjects($request->validated('paths'));

            return $section;
        });

        return to_route('home', ['section' => $section->id]);
    }

    /**
     * Rename a section and change which projects it contains.
     */
    public function update(SaveSectionRequest $request, Section $section): RedirectResponse
    {
        DB::transaction(function () use ($request, $section): void {
            $section->update($request->safe()->only('name'));
            $section->syncProjects($request->validated('paths'));
        });

        return to_route('home', ['section' => $section->id]);
    }

    /**
     * Remove a section from the dashboard. The project folders stay on disk.
     */
    public function destroy(Section $section): RedirectResponse
    {
        $section->delete();

        return to_route('home');
    }
}

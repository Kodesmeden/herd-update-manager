<?php

namespace App\Support;

use Illuminate\Support\Facades\File;

/**
 * Finds folders on disk that can be added to a section.
 */
class ProjectFolders
{
    /**
     * Plugin and theme folders relative to a site, for WordPress and Bedrock.
     */
    private const array WORDPRESS_FOLDERS = [
        'wp-content/plugins',
        'wp-content/themes',
        'public/wp-content/plugins',
        'public/wp-content/themes',
        'web/app/plugins',
        'web/app/themes',
    ];

    /**
     * WordPress plugin and theme folders in the Herd directory, those with git repositories first.
     *
     * @return array<int, array{path: string, site: string, type: string, repositories: int}>
     */
    public static function suggestions(): array
    {
        $herdPath = (string) config('herd.path');

        return collect(self::WORDPRESS_FOLDERS)
            ->flatMap(fn (string $folder): array => array_map(
                fn (string $path): array => [
                    'path' => $path,
                    'site' => basename(substr($path, 0, -strlen('/'.$folder))),
                    'type' => ucfirst(basename($folder)),
                    'repositories' => count(File::glob($path.'/*/.git')),
                ],
                File::glob($herdPath.'/*/'.$folder, GLOB_ONLYDIR),
            ))
            ->sortBy([['repositories', 'desc'], ['site', 'asc'], ['type', 'asc']])
            ->values()
            ->all();
    }

    /**
     * The folder a typed path points at, or null when there is none.
     */
    public static function resolve(string $path): ?string
    {
        $path = trim($path);

        if ($path === '~' || str_starts_with($path, '~/') || str_starts_with($path, '~\\')) {
            $path = HerdEnvironment::home().substr($path, 1);
        }

        $isAbsolute = str_starts_with($path, '/') || preg_match('/^[A-Za-z]:[\\\\\/]/', $path) === 1;
        $resolved = $isAbsolute ? realpath($path) : false;

        return $resolved !== false && File::isDirectory($resolved) ? $resolved : null;
    }

    /**
     * The projects in a folder, those with their own git repository first.
     *
     * A folder that is a repository itself is offered too, so the path to a
     * single project works as well as the path to a folder full of them.
     *
     * @return array<int, array{name: string, path: string, is_repository: bool}>
     */
    public static function in(string $folder): array
    {
        $paths = File::directories($folder);

        if (File::exists($folder.'/.git')) {
            array_unshift($paths, $folder);
        }

        return collect($paths)
            ->map(fn (string $path): array => [
                'name' => basename($path),
                'path' => $path,
                'is_repository' => File::exists($path.'/.git'),
            ])
            ->sortByDesc('is_repository')
            ->values()
            ->all();
    }
}

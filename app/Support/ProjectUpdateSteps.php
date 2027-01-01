<?php

namespace App\Support;

use Illuminate\Support\Facades\File;

/**
 * Picks the update commands that fit what a project folder contains.
 */
class ProjectUpdateSteps
{
    /**
     * @return array<int, array{command: string, label: string, progress: int, env?: array<string, string>}>
     */
    public static function for(string $path): array
    {
        $steps = [];

        if (File::exists($path.'/composer.json')) {
            $steps[] = [
                'command' => self::vendorExcludesDevPackages($path) ? 'composer update --no-dev' : 'composer update',
                'label' => 'Composer update',
            ];
        }

        if (File::exists($path.'/package.json')) {
            $steps[] = [
                'command' => 'npm update --no-audit --no-fund',
                'label' => 'NPM update',
                'env' => ['PUPPETEER_SKIP_DOWNLOAD' => 'true'],
            ];

            if (isset(self::json($path.'/package.json')['scripts']['build'])) {
                $steps[] = ['command' => 'npm run build', 'label' => 'Build assets'];
            }
        }

        if (File::exists($path.'/artisan')) {
            $steps[] = ['command' => 'php artisan optimize:clear', 'label' => 'Clear caches'];
        }

        $total = count($steps);

        return array_map(
            fn (array $step, int $index): array => [...$step, 'progress' => (int) round(($index + 1) / $total * 100)],
            $steps,
            array_keys($steps),
        );
    }

    /**
     * Whether the installed vendor directory was built without dev packages.
     *
     * Plugins often ship their vendor directory, and a plain update would add
     * the dev packages to the next release.
     */
    private static function vendorExcludesDevPackages(string $path): bool
    {
        return (self::json($path.'/vendor/composer/installed.json')['dev'] ?? null) === false;
    }

    /**
     * @return array<string, mixed>
     */
    private static function json(string $file): array
    {
        $contents = File::exists($file) ? json_decode(File::get($file), true) : null;

        return is_array($contents) ? $contents : [];
    }
}

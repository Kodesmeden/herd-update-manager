<?php

namespace App\Console\Commands;

use App\Models\Installation;
use App\Support\HerdEnvironment;
use App\Support\ProjectUpdateSteps;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Sleep;

#[Signature('app:update-installation {id}')]
#[Description('Run update commands for a Herd installation')]
class UpdateInstallation extends Command
{
    private const int MAX_WAIT_SECONDS = 1800;

    private const int MAX_CONCURRENT_COMPOSER_UPDATES = 4;

    private const int STEP_TIMEOUT_SECONDS = 600;

    /**
     * @return array<int, array{command: string, label: string, progress: int, env?: array<string, string>}>
     */
    private function steps(string $path): array
    {
        $artisan = $path.DIRECTORY_SEPARATOR.'artisan';

        return [
            ['command' => 'composer update', 'label' => 'Composer update', 'progress' => 25],
            // --no-audit skips a registry call that regularly stalls for minutes
            // and whose output this command does not use anyway
            ['command' => 'npm update --no-audit --no-fund', 'label' => 'NPM update', 'progress' => 50, 'env' => ['PUPPETEER_SKIP_DOWNLOAD' => 'true']],
            ['command' => 'npm run build', 'label' => 'Build assets', 'progress' => 75],
            ['command' => "php {$artisan} optimize:clear", 'label' => 'Clear caches', 'progress' => 100],
        ];
    }

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $installation = Installation::findOrFail($this->argument('id'));

        $installation->update([
            'status' => 'running',
            'progress' => 0,
            'current_step' => null,
            'output' => null,
        ]);

        if ($installation->isSelf()) {
            $this->waitForOtherInstallations($installation);
        }

        $output = '';
        $env = HerdEnvironment::projectEnv();

        $steps = $installation->section_id === null
            ? $this->steps($installation->path)
            : ProjectUpdateSteps::for($installation->path);

        if ($steps === []) {
            $output = 'Nothing to update: the folder has no composer.json or package.json.';
        }

        foreach ($steps as $step) {
            $runStep = function () use ($installation, $step, $env): ProcessResult {
                $installation->update(['current_step' => $step['label']]);

                return Process::path($installation->path)
                    ->env(array_merge($env, $step['env'] ?? []))
                    ->timeout(self::STEP_TIMEOUT_SECONDS)
                    ->run($step['command']);
            };

            $result = str_starts_with($step['command'], 'composer update')
                ? $this->runInComposerSlot($installation, $runStep)
                : $runStep();

            $output .= $result->output().$result->errorOutput();

            if (! $result->successful()) {
                $installation->update([
                    'status' => 'failed',
                    'progress' => $step['progress'],
                    'current_step' => $step['label'],
                    'output' => $output,
                    'last_updated_at' => now(),
                ]);

                return self::FAILURE;
            }

            $installation->update([
                'progress' => $step['progress'],
            ]);
        }

        $installation->update([
            'status' => 'completed',
            'progress' => 100,
            'current_step' => null,
            'output' => $output,
            'last_updated_at' => now(),
        ]);

        return self::SUCCESS;
    }

    /**
     * Run a Composer step once one of the shared slots is free.
     *
     * Updating every installation at once opens so many connections that
     * Packagist requests time out. The slots live in the file store, because
     * polling the SQLite cache from every process could lock the database.
     *
     * @param  callable(): ProcessResult  $runStep
     */
    private function runInComposerSlot(Installation $installation, callable $runStep): ProcessResult
    {
        $installation->update(['current_step' => 'Waiting for Composer']);

        return Cache::store('file')->funnel('composer-update')
            ->limit(self::MAX_CONCURRENT_COMPOSER_UPDATES)
            ->releaseAfter(self::STEP_TIMEOUT_SECONDS + 60)
            ->block(self::MAX_WAIT_SECONDS)
            ->then($runStep, $runStep);
    }

    /**
     * Hold this application's own update back until no other installation is busy.
     *
     * Every background command runs on this application's vendor directory, so
     * replacing it mid-run can break the commands that are still working. The
     * wait is capped, because a command that died leaves its status behind.
     */
    private function waitForOtherInstallations(Installation $installation): void
    {
        $installation->update(['current_step' => 'Waiting for others']);

        $deadline = now()->addSeconds(self::MAX_WAIT_SECONDS);

        while (now()->lt($deadline) && $this->otherInstallationsAreBusy($installation)) {
            Sleep::for(2)->seconds();
        }
    }

    /**
     * Whether any other installation has an update or a push in flight.
     */
    private function otherInstallationsAreBusy(Installation $installation): bool
    {
        return Installation::query()
            ->whereKeyNot($installation->id)
            ->whereIn('status', ['running', 'pushing'])
            ->exists();
    }
}

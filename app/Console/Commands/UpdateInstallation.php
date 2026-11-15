<?php

namespace App\Console\Commands;

use App\Models\Installation;
use App\Support\HerdEnvironment;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Sleep;

#[Signature('app:update-installation {id}')]
#[Description('Run update commands for a Herd installation')]
class UpdateInstallation extends Command
{
    private const int MAX_WAIT_SECONDS = 1800;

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

        foreach ($this->steps($installation->path) as $step) {
            $installation->update([
                'current_step' => $step['label'],
            ]);

            $result = Process::path($installation->path)
                ->env(array_merge($env, $step['env'] ?? []))
                ->timeout(600)
                ->run($step['command']);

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

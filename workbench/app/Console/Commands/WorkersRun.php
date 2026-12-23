<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Symfony\Component\Process\Process;
use Tevkert\QueuePrefork\Master;

/**
 * A long-running command that starts Horizon workers itself, with no Horizon master in its process, as the
 * README's "A command of your own that starts workers" describes: forked while the package runs, stock otherwise.
 */
class WorkersRun extends Command
{
    private const GROUP = 'workers-run';

    protected $signature = 'workers:run
        {--workers=2 : how many workers to keep running}
        {--queue=default : the queue they work on}';

    protected $description = 'Keep a fixed number of horizon:work workers running from this process';

    private bool $stopping = false;

    public function handle(): int
    {
        $master = Master::of($this->laravel);
        $master->start(fn (string $line) => $this->components->warn($line), inline: true);

        $this->trap([SIGTERM, SIGINT], function () {
            $this->stopping = true;
        });

        $workers = [];

        while (! $this->stopping) {
            $master->tick();

            for ($slot = 0; $slot < (int) $this->option('workers'); $slot++) {
                $worker = $workers[$slot] ?? null;

                if ($worker?->isRunning()) {
                    continue;
                }

                if ($worker === null || $master->retires($worker, self::GROUP)) {
                    $worker = $workers[$slot] = $this->worker($master);
                }

                $worker->start(null, ['WORKBENCH_WORKER' => (string) $slot]);
            }

            usleep(500000);
        }

        foreach ($workers as $worker) {
            $worker->stop(10);
        }

        return self::SUCCESS;
    }

    private function worker(Master $master): Process
    {
        $line = 'exec '.escapeshellarg(PHP_BINARY).' artisan horizon:work redis --name=default --supervisor='.self::GROUP
            .' --queue='.escapeshellarg((string) $this->option('queue')).' --sleep=1 --tries=1';

        return $master->worker(self::GROUP, $line) ?? Process::fromShellCommandline($line, base_path())->setTimeout(null)->disableOutput();
    }
}

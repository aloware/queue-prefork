<?php

namespace Tevkert\QueuePrefork\Tests\Integration;

/**
 * A command of the app's own (the workbench's `workers:run`) that starts horizon:work workers with no Horizon
 * master in its process: the template forks them for it, and they are exec'd as stock when the package is off.
 * Runs in the prefork container, with Horizon stopped.
 */
class OwnCommandTest extends IntegrationCase
{
    private const WORKERS = 2;

    private const OFF = 'storage/framework/queue-prefork.off-horizon';

    protected function setUp(): void
    {
        parent::setUp();

        if (trim(self::exec(self::PREFORK, 'printenv HORIZON')[1]) !== 'true') {
            $this->markTestSkipped('Needs the prefork stack with Horizon (see docker/README.md)');
        }

        self::supervisorctl(self::PREFORK, 'stop horizon');
        self::waitUntil(fn () => self::inspect()['processes'] === [], 30, 'Horizon to stop');
        self::artisan(self::PREFORK, 'fixtures:results --reset');
    }

    protected function tearDown(): void
    {
        if (getenv('HP_INTEGRATION') !== '1') {
            return;
        }

        self::exec(self::PREFORK, 'rm -f '.self::OFF.'; pkill -TERM -f "[a]rtisan workers:run"');

        try {
            self::waitUntil(fn () => self::inspect()['processes'] === [], 30, 'workers:run and its workers to exit');
        } finally {
            self::ensureHorizonRunning(self::PREFORK);
        }
    }

    public function test_the_template_forks_the_commands_workers(): void
    {
        self::startCommand();
        $state = self::waitForWorkersOf('template');
        [$template] = self::role($state, 'template');
        [$command] = self::role($state, 'command');

        $this->assertSame($command['pid'], $template['ppid'], 'the template is the command\'s child');
        $this->assertSame([], self::role($state, 'fork-server'));

        self::artisan(self::PREFORK, 'fixtures:dispatch reads-argv --times=10');
        $rows = self::waitUntil(fn () => count($rows = self::results(self::PREFORK, 'ReadsArgv')) === 10 ? $rows : null, 30, '10 jobs to run once each');

        foreach (array_column($rows, 'value') as $seen) {
            $this->assertSame($template['pid'], $seen['ppid']);
            $this->assertSame(['artisan', 'horizon:work'], array_slice($seen['server_argv'], 0, 2));
            $this->assertContains($seen['worker_env'], ['0', '1'], 'the variable given to start() reaches the worker');
            $this->assertSame('true', $seen['queue_prefork_env'], 'and the command\'s own environment too');
        }
    }

    public function test_a_killed_worker_is_forked_again(): void
    {
        self::startCommand();
        $state = self::waitForWorkersOf('template');
        [$template] = self::role($state, 'template');
        [$killed] = self::role($state, 'worker');

        self::kill(self::PREFORK, $killed['pid']);

        $after = self::waitUntil(function () use ($killed) {
            $state = self::inspect();

            return self::workersOf($state, 'template') && ! in_array($killed['pid'], array_column(self::role($state, 'worker'), 'pid'), true) ? $state : null;
        }, 20, 'a new worker');

        $this->assertSame($template['pid'], self::role($after, 'template')[0]['pid'], 'forked by the same template');
    }

    public function test_a_worker_that_stops_after_its_template_died_is_forked_by_the_next_one(): void
    {
        self::startCommand();
        $state = self::waitForWorkersOf('template');
        [$old] = self::role($state, 'template');
        $workers = array_column(self::role($state, 'worker'), 'pid');

        self::kill(self::PREFORK, $old['pid']);
        $new = self::waitUntil(function () use ($old) {
            $templates = self::role(self::inspect(), 'template');

            return $templates !== [] && $templates[0]['pid'] !== $old['pid'] ? $templates[0] : null;
        }, 40, 'a new template');

        $this->assertSame($workers, array_column(self::role(self::inspect(), 'worker'), 'pid'), 'the workers outlive their template');

        self::kill(self::PREFORK, $workers[0], 'TERM');
        self::waitUntil(function () use ($new) {
            return array_filter(self::role(self::inspect(), 'worker'), fn (array $p) => $p['ppid'] === $new['pid']);
        }, 20, 'a worker forked by the new template');
        $this->assertCount(self::WORKERS, self::role(self::inspect(), 'worker'));
    }

    public function test_the_workers_and_the_template_end_with_the_command(): void
    {
        self::startCommand();
        $state = self::waitForWorkersOf('template');
        [$command] = self::role($state, 'command');

        self::kill(self::PREFORK, $command['pid']);

        self::waitUntil(fn () => self::inspect()['processes'] === [], 30, 'the template and the workers of a killed command to exit');
        $this->addToAssertionCount(1);
    }

    public function test_the_workers_are_stock_when_the_package_is_off(): void
    {
        self::exec(self::PREFORK, 'touch '.self::OFF);
        self::startCommand();
        $state = self::waitForWorkersOf('command');

        $this->assertSame([], self::role($state, 'template'));

        self::artisan(self::PREFORK, 'fixtures:dispatch reads-argv');
        [$row] = self::waitUntil(fn () => self::results(self::PREFORK, 'ReadsArgv'), 20, 'ReadsArgv to run');
        $this->assertContains($row['value']['worker_env'], ['0', '1']);

        [$killed] = self::role($state, 'worker');
        self::kill(self::PREFORK, $killed['pid']);
        self::waitUntil(function () use ($killed) {
            $state = self::inspect();

            return self::workersOf($state, 'command') && ! in_array($killed['pid'], array_column(self::role($state, 'worker'), 'pid'), true);
        }, 20, 'the stock worker to start again');
    }

    private static function startCommand(): void
    {
        self::exec(self::PREFORK, 'nohup php artisan workers:run --workers='.self::WORKERS.' > /tmp/workers-run.log 2>&1 &');
    }

    /** All of the command's workers are children of its $parent: `template` (forked) or `command` (stock). */
    private static function workersOf(array $state, string $parent): bool
    {
        $parents = array_column(self::role($state, $parent), 'pid');
        $workers = array_filter(self::role($state, 'worker'), fn (array $p) => in_array($p['ppid'], $parents, true));

        return count($workers) === self::WORKERS && count(self::role($state, 'worker')) === self::WORKERS;
    }

    private static function waitForWorkersOf(string $parent): array
    {
        return self::waitUntil(function () use ($parent) {
            $state = self::inspect();

            return self::workersOf($state, $parent) ? $state : null;
        }, 40, fn () => self::WORKERS." workers under the {$parent}: ".self::exec(self::PREFORK, 'cat /tmp/workers-run.log')[1]);
    }
}

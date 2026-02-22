<?php

namespace Laravel\Nightwatch\Console;

use Illuminate\Console\Command;
use Illuminate\Contracts\Foundation\Application;
use Symfony\Component\Console\Attribute\AsCommand;

use function file_exists;
use function file_get_contents;
use function posix_kill;
use function unlink;

use const SIGTERM;

/**
 * @internal
 */
#[AsCommand(name: 'nightwatch:terminate', description: 'Gracefully terminate the Nightwatch agent.')]
final class TerminateCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'nightwatch:terminate';

    /**
     * @var string
     */
    protected $description = 'Gracefully terminate the Nightwatch agent.';

    public function handle(Application $app): int
    {
        $pidFilePath = $app->storagePath('nightwatch-agent.pid');

        if (! file_exists($pidFilePath)) {
            $this->components->error('No Nightwatch agent PID file found');

            return 1;
        }

        $pid = (int) file_get_contents($pidFilePath);

        if ($pid <= 0 || ! posix_kill($pid, 0)) {
            @unlink($pidFilePath);

            $this->components->error('The Nightwatch agent is not running (stale PID file cleaned up)');

            return 1;
        }

        posix_kill($pid, SIGTERM);

        $this->components->info("Signal sent to Nightwatch agent (PID: {$pid})");

        return 0;
    }
}

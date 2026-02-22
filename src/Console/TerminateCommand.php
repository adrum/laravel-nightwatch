<?php

namespace Laravel\Nightwatch\Console;

use Illuminate\Console\Command;
use Illuminate\Contracts\Foundation\Application;
use Symfony\Component\Console\Attribute\AsCommand;

use function file_exists;
use function file_get_contents;
use function function_exists;
use function posix_kill;
use function unlink;
use function usleep;

use const PHP_OS_FAMILY;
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
        if (PHP_OS_FAMILY === 'Windows' || ! function_exists('posix_kill')) {
            $this->components->error('This command is not supported on this platform');

            return 1;
        }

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

        $this->components->info("Waiting for Nightwatch agent (PID: {$pid}) to shut down...");

        $timeout = 30;
        $elapsed = 0;

        while ($elapsed < $timeout && posix_kill($pid, 0)) {
            usleep(100_000);
            $elapsed += 0.1;
        }

        if (posix_kill($pid, 0)) {
            $this->components->error('The Nightwatch agent did not shut down within 30 seconds');

            return 1;
        }

        $this->components->info('The Nightwatch agent has been terminated');

        return 0;
    }
}

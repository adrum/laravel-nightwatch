<?php

namespace Tests\Feature\Console;

use Tests\TestCase;

use function file_exists;
use function file_get_contents;
use function file_put_contents;
use function posix_kill;
use function trim;
use function unlink;
use function usleep;

class TerminateCommandTest extends TestCase
{
    private string $pidFilePath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->pidFilePath = $this->app->storagePath('nightwatch-agent.pid');
    }

    protected function tearDown(): void
    {
        if (file_exists($this->pidFilePath)) {
            @unlink($this->pidFilePath);
        }

        parent::tearDown();
    }

    public function test_it_fails_when_no_pid_file_exists(): void
    {
        $this->artisan('nightwatch:terminate')
            ->expectsOutputToContain('No Nightwatch agent PID file found')
            ->assertExitCode(1);
    }

    public function test_it_cleans_up_stale_pid_file_when_process_is_not_running(): void
    {
        file_put_contents($this->pidFilePath, '999999999');

        $this->artisan('nightwatch:terminate')
            ->expectsOutputToContain('The Nightwatch agent is not running (stale PID file cleaned up)')
            ->assertExitCode(1);

        $this->assertFalse(file_exists($this->pidFilePath));
    }

    public function test_it_sends_sigterm_and_waits_for_process_to_exit(): void
    {
        // Launch a detached process so it's not a child of the test (avoids zombie issues with proc_open).
        $pidFile = $this->pidFilePath;
        exec("nohup php -r 'file_put_contents(\"{$pidFile}\", (string) getmypid()); sleep(30);' > /dev/null 2>&1 &");

        // Wait for the process to write its PID.
        $pid = 0;
        for ($i = 0; $i < 50; $i++) {
            if (file_exists($pidFile)) {
                $pid = (int) trim(file_get_contents($pidFile));
                if ($pid > 0 && posix_kill($pid, 0)) {
                    break;
                }
            }
            usleep(100_000);
        }

        $this->assertTrue($pid > 0 && posix_kill($pid, 0), 'Process should be running before terminate');

        $this->artisan('nightwatch:terminate')
            ->expectsOutputToContain('The Nightwatch agent has been terminated')
            ->assertExitCode(0);

        $this->assertFalse(posix_kill($pid, 0), 'Process should not be running after terminate');
    }
}

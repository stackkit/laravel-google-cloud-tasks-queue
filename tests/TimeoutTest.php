<?php

declare(strict_types=1);

namespace Tests;

use Override;
use Tests\Support\BaseJob;
use Tests\Support\DispatchedJob;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Tests\Support\JobThatRunsTooLong;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Process\Process;
use Illuminate\Support\Facades\Storage;
use Tests\Support\JobThatRunsOutOfMemory;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\JobThatRunsOutOfMemoryRowByRow;
use Tests\Support\JobThatTimesOutWithASlowListener;
use Tests\Support\JobThatRunsOutOfMemoryWithABrokenLog;
use Tests\Support\JobThatTimesOutWithShutdownFunctions;
use Stackkit\LaravelGoogleCloudTasksQueue\CloudTasksApi;
use Tests\Support\JobThatTimesOutWithABrokenFailedMethod;
use Tests\Support\JobThatRunsOutOfMemoryWithABrokenFailedMethod;

class TimeoutTest extends TestCase
{
    private const PORT = 8765;

    private ?Process $server = null;

    private string $shutdownLog;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        CloudTasksApi::fake();
        $this->shutdownLog = (string) tempnam(sys_get_temp_dir(), 'shutdown');
    }

    #[Override]
    protected function tearDown(): void
    {
        $this->server?->stop();
        unlink($this->shutdownLog);
        DB::table('failed_jobs')->delete();

        parent::tearDown();
    }

    #[Override]
    protected function connectionsToTransact(): array
    {
        return [];
    }

    #[Test]
    #[TestWith([new JobThatRunsTooLong], 'timeout')]
    #[TestWith([new JobThatTimesOutWithASlowListener], 'timeout with a slow listener')]
    #[TestWith([new JobThatTimesOutWithABrokenFailedMethod], 'timeout with a broken failed method')]
    #[TestWith([new JobThatRunsOutOfMemoryWithABrokenLog], 'out of memory with a broken log')]
    #[TestWith([new JobThatRunsOutOfMemory], 'out of memory')]
    #[TestWith([new JobThatRunsOutOfMemoryRowByRow], 'out of memory row by row')]
    public function a_job_that_kills_php_answers_204_over_http(BaseJob $job): void
    {
        // Arrange
        $dispatched = $this->dispatch($job);
        $this->startServer();

        // Act
        $response = $this->send($dispatched);

        // Assert
        $this->assertSame(204, $response->status());
    }

    #[Test]
    #[TestWith([new JobThatRunsTooLong], 'timeout')]
    #[TestWith([new JobThatRunsOutOfMemory], 'out of memory')]
    #[TestWith([new JobThatRunsOutOfMemoryRowByRow], 'out of memory row by row')]
    public function a_job_that_kills_php_exits_the_cloud_run_job_with_0(BaseJob $job): void
    {
        // Arrange
        $this->setConfigValue('cloud_run_job', true);
        $this->setConfigValue('cloud_run_job_name', 'my-worker-job');
        $command = $this->command($this->dispatch($job));

        // Act
        $command->run();

        // Assert
        $this->assertSame(0, $command->getExitCode(), $command->getOutput().$command->getErrorOutput());
    }

    #[Test]
    #[TestWith(['default'], 'the app changes nothing')]
    #[TestWith(['stopped'], 'the app stops the report')]
    #[TestWith(['ignored'], 'the app does not report fatal errors')]
    #[TestWith(['broken'], 'the report of the app throws')]
    #[TestWith(['custom'], 'the app has its own exception handler')]
    public function a_timeout_is_handled_once_however_the_app_reports_errors(string $reports): void
    {
        // Arrange
        $job = new JobThatRunsTooLong;
        $job->tries = 1;
        $dispatched = $this->dispatch($job);
        $this->startServer(['ERROR_REPORTS' => $reports, 'TIMEOUT_LOG' => $this->shutdownLog]);

        // Act
        $response = $this->send($dispatched);

        // Assert
        $this->assertSame(204, $response->status());
        $this->assertDatabaseCount('failed_jobs', 1);
        $this->assertStringEqualsFile($this->shutdownLog, 'JobTimedOut');
    }

    #[Test]
    #[TestWith([new JobThatRunsTooLong], 'timeout')]
    #[TestWith([new JobThatRunsOutOfMemory], 'out of memory')]
    public function a_job_that_kills_php_exits_with_0_when_the_app_stops_the_report(BaseJob $job): void
    {
        // Arrange
        $this->setConfigValue('cloud_run_job', true);
        $this->setConfigValue('cloud_run_job_name', 'my-worker-job');
        $job->tries = 1;
        $command = $this->command($this->dispatch($job), ['ERROR_REPORTS' => 'stopped']);

        // Act
        $command->run();

        // Assert
        $this->assertSame(0, $command->getExitCode(), $command->getOutput().$command->getErrorOutput());
        $this->assertDatabaseCount('failed_jobs', 1);
    }

    #[Test]
    #[TestWith([new JobThatTimesOutWithABrokenFailedMethod], 'timeout')]
    #[TestWith([new JobThatRunsOutOfMemoryWithABrokenFailedMethod], 'out of memory')]
    public function the_payload_file_is_deleted_when_the_failed_method_throws(BaseJob $job): void
    {
        // Arrange
        $this->setConfigValue('cloud_run_job', true);
        $this->setConfigValue('cloud_run_job_name', 'my-worker-job');
        $this->setConfigValue('payload_disk', 'local');
        $this->setConfigValue('payload_threshold', 1);
        $dispatched = $this->dispatch($job);
        $file = str($this->envOf($dispatched)['CLOUD_TASKS_PAYLOAD_PATH'])->after(':')->toString();
        $existed = Storage::disk('local')->exists($file);

        // Act
        $this->command($dispatched)->run();

        // Assert
        $this->assertSame([true, false], [$existed, Storage::disk('local')->exists($file)]);
        $this->assertDatabaseCount('failed_jobs', 1);
    }

    #[Test]
    public function shutdown_functions_run_after_a_timeout_over_http(): void
    {
        // Arrange
        $job = $this->dispatch(new JobThatTimesOutWithShutdownFunctions($this->shutdownLog));
        $this->startServer();

        // Act
        $response = $this->send($job);
        $this->waitForServer();

        // Assert
        $this->assertSame(204, $response->status());
        $this->assertDatabaseCount('failed_jobs', 1);
        $this->assertStringEqualsFile($this->shutdownLog, 'flushed flushed last');
    }

    #[Test]
    public function shutdown_functions_run_after_a_timeout_in_a_cloud_run_job(): void
    {
        // Arrange
        $this->setConfigValue('cloud_run_job', true);
        $this->setConfigValue('cloud_run_job_name', 'my-worker-job');
        $command = $this->command($this->dispatch(new JobThatTimesOutWithShutdownFunctions($this->shutdownLog)));

        // Act
        $command->run();

        // Assert
        $this->assertSame(0, $command->getExitCode(), $command->getOutput().$command->getErrorOutput());
        $this->assertDatabaseCount('failed_jobs', 1);
        $this->assertStringEqualsFile($this->shutdownLog, 'flushed flushed last');
    }

    #[Test]
    public function a_job_that_runs_out_of_memory_in_a_transaction_ends_in_failed_jobs(): void
    {
        // Arrange
        $job = $this->dispatch(new JobThatRunsOutOfMemory);
        $this->startServer();

        // Act
        $this->send($job);

        // Assert
        $this->assertDatabaseCount('failed_jobs', 1);
    }

    /**
     * @param  array<string, string>  $env
     */
    private function command(DispatchedJob $job, array $env = []): Process
    {
        return $this->php('cloud-run-job.php', ['APP_ENV' => 'production', ...$env, ...$this->envOf($job)]);
    }

    /**
     * @param  array<string, string>  $env
     */
    private function startServer(array $env = []): void
    {
        $this->server = $this->php('server.php', ['APP_ENV' => 'production', ...$env], ['-d', 'variables_order=EGPCS', '-S', '127.0.0.1:'.self::PORT]);

        $this->server->start();
        $this->server->waitUntil(fn ($type, $output) => str_contains($output, 'started'));
    }

    private function waitForServer(): void
    {
        Http::get('http://127.0.0.1:'.self::PORT);
    }

    private function send(DispatchedJob $job): Response
    {
        return Http::withHeaders(['X-CloudTasks-Taskname' => $this->taskNameOf($job)])
            ->withBody($job->payload)
            ->post('http://127.0.0.1:'.self::PORT.'/handle-task');
    }

    /**
     * @param  array<string, string>  $env
     * @param  array<int, string>  $options
     */
    private function php(string $script, array $env, array $options = []): Process
    {
        return new Process(
            [PHP_BINARY, '-d', 'memory_limit=128M', '-d', 'opcache.jit=disable', ...$options, __DIR__.'/Support/Timeout/'.$script],
            env: $env,
            timeout: 30,
        );
    }

    /**
     * @return array<string, string>
     */
    private function envOf(DispatchedJob $job): array
    {
        $body = json_decode($job->task->getHttpRequest()->getBody(), true);

        return collect($body['overrides']['containerOverrides'][0]['env'])->pluck('value', 'name')->all();
    }

    private function taskNameOf(DispatchedJob $job): string
    {
        return (string) str($job->task->getName())->after('/tasks/');
    }
}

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
use Tests\Support\JobThatRunsOutOfMemory;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Support\JobThatRunsOutOfMemoryRowByRow;
use Tests\Support\JobThatTimesOutWithASlowListener;
use Tests\Support\JobThatRunsOutOfMemoryWithABrokenLog;
use Stackkit\LaravelGoogleCloudTasksQueue\CloudTasksApi;
use Tests\Support\JobThatTimesOutWithABrokenFailedMethod;

class TimeoutTest extends TestCase
{
    private const PORT = 8765;

    private ?Process $server = null;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        CloudTasksApi::fake();
    }

    #[Override]
    protected function tearDown(): void
    {
        $this->server?->stop();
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
        $dispatched = $this->dispatch($job);
        $command = $this->php('cloud-run-job.php', ['APP_ENV' => 'production', ...$this->envOf($dispatched)]);

        // Act
        $command->run();

        // Assert
        $this->assertSame(0, $command->getExitCode(), $command->getOutput().$command->getErrorOutput());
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

    private function startServer(): void
    {
        $this->server = $this->php('server.php', ['APP_ENV' => 'production'], ['-d', 'variables_order=EGPCS', '-S', '127.0.0.1:'.self::PORT]);

        $this->server->start();
        $this->server->waitUntil(fn ($type, $output) => str_contains($output, 'started'));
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

<?php

declare(strict_types=1);

namespace Tests;

use Override;
use Tests\Support\DispatchedJob;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Tests\Support\JobThatRunsTooLong;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Process\Process;
use Stackkit\LaravelGoogleCloudTasksQueue\CloudTasksApi;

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

        parent::tearDown();
    }

    #[Test]
    public function a_timeout_answers_204_over_http(): void
    {
        // Arrange
        $job = $this->dispatch(new JobThatRunsTooLong);
        $this->startServer();

        // Act
        $response = $this->send($job);

        // Assert
        $this->assertSame(204, $response->status());
    }

    #[Test]
    public function a_timeout_exits_the_cloud_run_job_with_0(): void
    {
        // Arrange
        $this->setConfigValue('cloud_run_job', true);
        $this->setConfigValue('cloud_run_job_name', 'my-worker-job');
        $job = $this->dispatch(new JobThatRunsTooLong);
        $command = $this->php('cloud-run-job.php', ['APP_ENV' => 'production', ...$this->envOf($job)]);

        // Act
        $command->run();

        // Assert
        $this->assertSame(0, $command->getExitCode(), $command->getOutput().$command->getErrorOutput());
    }

    private function startServer(): void
    {
        $this->server = $this->php('server.php', ['APP_ENV' => 'production'], ['-S', '127.0.0.1:'.self::PORT]);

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
        return new Process([PHP_BINARY, ...$options, __DIR__.'/Support/Timeout/'.$script], env: $env, timeout: 30);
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

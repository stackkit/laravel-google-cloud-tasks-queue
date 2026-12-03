<?php

declare(strict_types=1);

namespace Tests;

use Google\Rpc\Code;
use Google\ApiCore\Call;
use Tests\Support\JobOutput;
use Tests\Support\SimpleJob;
use GuzzleHttp\Promise\Create;
use Google\ApiCore\ApiException;
use Tests\Support\DispatchedJob;
use Illuminate\Testing\TestResponse;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\Test;
use Illuminate\Support\Facades\Exceptions;
use PHPUnit\Framework\Attributes\TestWith;
use Google\ApiCore\Transport\TransportInterface;
use Google\Cloud\Tasks\V2\Client\CloudTasksClient;
use Stackkit\LaravelGoogleCloudTasksQueue\CloudTasksApi;
use Stackkit\LaravelGoogleCloudTasksQueue\CloudTasksApiConcrete;

class TaskExistsTest extends TestCase
{
    #[Test]
    public function a_task_that_is_not_found_does_not_exist(): void
    {
        // Arrange
        $api = $this->apiFailingWith('NOT_FOUND', Code::NOT_FOUND);

        // Act
        $exists = $api->exists('projects/p/locations/l/queues/q/tasks/t');

        // Assert
        $this->assertFalse($exists);
    }

    #[Test]
    #[TestWith(['PERMISSION_DENIED', Code::PERMISSION_DENIED])]
    #[TestWith(['INTERNAL', Code::INTERNAL])]
    #[TestWith(['UNKNOWN', Code::UNKNOWN])]
    public function an_api_error_is_not_mistaken_for_a_missing_task(string $status, int $code): void
    {
        // Arrange
        $api = $this->apiFailingWith($status, $code);

        // Act & Assert
        $this->expectException(ApiException::class);
        $api->exists('projects/p/locations/l/queues/q/tasks/t');
    }

    #[Test]
    public function the_handler_answers_not_found_when_cloud_tasks_does_not_know_the_task(): void
    {
        // Arrange
        Event::fake(JobOutput::class);
        Exceptions::fake();
        $job = $this->dispatchedJob();
        CloudTasksApi::swap($this->apiFailingWith('NOT_FOUND', Code::NOT_FOUND));

        // Act
        $response = $this->handle($job);

        // Assert
        $response->assertNotFound();
        Event::assertNotDispatched(JobOutput::class);
        Exceptions::assertNothingReported();
    }

    #[Test]
    #[TestWith(['PERMISSION_DENIED', Code::PERMISSION_DENIED])]
    #[TestWith(['INTERNAL', Code::INTERNAL])]
    public function the_handler_asks_cloud_tasks_to_retry_when_it_cannot_check_the_task(string $status, int $code): void
    {
        // Arrange
        Event::fake(JobOutput::class);
        Exceptions::fake();
        $job = $this->dispatchedJob();
        CloudTasksApi::swap($this->apiFailingWith($status, $code));

        // Act
        $response = $this->handle($job);

        // Assert
        $this->assertSame(500, $response->getStatusCode());
        Event::assertNotDispatched(JobOutput::class);
        Exceptions::assertReported(ApiException::class);
        Exceptions::assertReportedCount(1);
        $this->assertDatabaseCount('failed_jobs', 0);
    }

    private function dispatchedJob(): DispatchedJob
    {
        CloudTasksApi::fake();

        return $this->dispatch(new SimpleJob);
    }

    private function handle(DispatchedJob $job): TestResponse
    {
        return $this->call(
            'POST',
            route('cloud-tasks.handle-task'),
            server: ['HTTP_X_CLOUDTASKS_TASKNAME' => (string) str($job->task->getName())->after('/tasks/')],
            content: $job->payload,
        );
    }

    private function apiFailingWith(string $status, int $code): CloudTasksApiConcrete
    {
        $transport = new class($status, $code) implements TransportInterface
        {
            public function __construct(private string $status, private int $code)
            {
                //
            }

            public function startUnaryCall(Call $call, array $options)
            {
                return Create::rejectionFor(new ApiException($this->status, $this->code, $this->status));
            }

            public function startBidiStreamingCall(Call $call, array $options)
            {
                //
            }

            public function startClientStreamingCall(Call $call, array $options)
            {
                //
            }

            public function startServerStreamingCall(Call $call, array $options)
            {
                //
            }

            public function close()
            {
                //
            }
        };

        return new CloudTasksApiConcrete(new CloudTasksClient(['transport' => $transport]));
    }
}

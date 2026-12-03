<?php

declare(strict_types=1);

namespace Tests;

use Tests\Support\SimpleJob;
use Google\Cloud\Tasks\V2\Task;
use PHPUnit\Framework\Attributes\Test;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use Stackkit\LaravelGoogleCloudTasksQueue\CloudTasksApi;

class QueueAppEngineTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->withTaskType('appengine');
    }

    #[Test]
    public function an_app_engine_http_request_with_the_handler_url_is_made()
    {
        // Arrange
        CloudTasksApi::fake();

        // Act
        $this->dispatch(new SimpleJob);

        // Assert
        CloudTasksApi::assertTaskCreated(function (Task $task): bool {
            return $task->getAppEngineHttpRequest()->getRelativeUri() === '/handle-task';
        });
    }

    #[Test]
    public function it_routes_to_the_service()
    {
        // Arrange
        CloudTasksApi::fake();

        // Act
        $this->dispatch(new SimpleJob);

        // Assert
        CloudTasksApi::assertTaskCreated(function (Task $task): bool {
            return $task->getAppEngineHttpRequest()->getAppEngineRouting()->getService() === 'api';
        });
    }

    #[Test]
    public function it_contains_the_payload()
    {
        // Arrange
        CloudTasksApi::fake();

        // Act
        $this->dispatch($job = new SimpleJob);

        // Assert
        CloudTasksApi::assertTaskCreated(function (Task $task) use ($job): bool {
            $decoded = json_decode($task->getAppEngineHttpRequest()->getBody(), true);

            return $decoded['displayName'] === SimpleJob::class
                && $decoded['job'] === 'Illuminate\Queue\CallQueuedHandler@call'
                && $decoded['data']['command'] === serialize($job);
        });
    }

    #[Test]
    #[DefineEnvironment('disableTaskHandler')]
    public function it_dispatches_when_the_task_handler_is_disabled()
    {
        // Arrange
        CloudTasksApi::fake();

        // Act
        $this->dispatch(new SimpleJob);

        // Assert
        CloudTasksApi::assertTaskCreated(function (Task $task): bool {
            return $task->getAppEngineHttpRequest()->getRelativeUri() === '/handle-task';
        });
    }

    #[Test]
    #[DefineEnvironment('disableTaskHandler')]
    #[DefineEnvironment('useCustomUri')]
    public function it_uses_the_configured_uri_when_the_task_handler_is_disabled()
    {
        // Arrange
        CloudTasksApi::fake();

        // Act
        $this->dispatch(new SimpleJob);

        // Assert
        CloudTasksApi::assertTaskCreated(function (Task $task): bool {
            return $task->getAppEngineHttpRequest()->getRelativeUri() === '/custom/handler';
        });
    }

    #[Test]
    public function it_sets_the_configured_dispatch_deadline()
    {
        // Arrange
        CloudTasksApi::fake();
        $this->setConfigValue('dispatch_deadline', 1800);

        // Act
        $this->dispatch(new SimpleJob);

        // Assert
        CloudTasksApi::assertTaskCreated(function (Task $task): bool {
            return $task->getDispatchDeadline()?->getSeconds() === 1800;
        });
    }

    #[Test]
    public function it_has_no_dispatch_deadline_by_default()
    {
        // Arrange
        CloudTasksApi::fake();

        // Act
        $this->dispatch(new SimpleJob);

        // Assert
        CloudTasksApi::assertTaskCreated(function (Task $task): bool {
            return $task->getDispatchDeadline() === null;
        });
    }

    protected function disableTaskHandler($app): void
    {
        $app['config']->set('cloud-tasks.disable_task_handler', true);
    }

    protected function useCustomUri($app): void
    {
        $app['config']->set('cloud-tasks.uri', 'custom/handler');
    }
}

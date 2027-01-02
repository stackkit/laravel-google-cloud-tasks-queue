<?php

declare(strict_types=1);

namespace Tests\Support;

use Error;
use Tests\TestCase;
use Google\Cloud\Tasks\V2\Task;
use Illuminate\Testing\TestResponse;

class DispatchedJob
{
    public string $payload;

    public Task $task;

    public TestCase $testCase;

    public function __construct(string $payload, Task $task, TestCase $testCase)
    {
        $this->payload = $payload;
        $this->task = $task;
        $this->testCase = $testCase;
    }

    public function run(): void
    {
        $this->sendTo(route('cloud-tasks.handle-task'));
    }

    public function runOnItsOwnUrl(): TestResponse
    {
        return $this->sendTo($this->task->getHttpRequest()->getUrl());
    }

    private function sendTo(string $url): TestResponse
    {
        $header = match (true) {
            $this->task->hasHttpRequest() => 'HTTP_X_CLOUDTASKS_TASKNAME',
            $this->task->hasAppEngineHttpRequest() => 'HTTP_X_APPENGINE_TASKNAME',
            default => throw new Error('Task does not have a request.'),
        };

        return $this->testCase->call(
            method: 'POST',
            uri: $url,
            server: [
                $header => (string) str($this->task->getName())->after('/tasks/'),
            ],
            content: $this->payload,
        );
    }

    public function runAndGetReleasedJob(): self
    {
        $this->run();

        $releasedTask = end($this->testCase->createdTasks);

        if (! $releasedTask) {
            $this->testCase->fail('No task was released.');
        }

        $payload = $releasedTask->getAppEngineHttpRequest()?->getBody()
            ?: $releasedTask->getHttpRequest()->getBody();

        return new self(
            $payload,
            $releasedTask,
            $this->testCase
        );
    }
}

<?php

namespace Tests;

use Illuminate\Support\Facades\Log;
use Stackkit\LaravelGoogleCloudTasksQueue\CloudTasksApi;
use Stackkit\LaravelGoogleCloudTasksQueue\LogFake;
use Tests\Support\SimpleJob;

class TaskNameTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        CloudTasksApi::fake();
        Log::swap(new LogFake());
        $this->withTaskType('appengine');
        config()->set('cloud-tasks.dashboard.enabled', false);
    }

    /**
     * @test
     * @testWith ["default?", "existing-task"]
     *           ["default#", "existing-task"]
     *           ["default%3F", "existing-task"]
     *           ["..", "existing-task"]
     *           ["default\n", "existing-task"]
     *           ["défault", "existing-task"]
     *           ["default", "existing-task?"]
     *           ["default", "existing-task#"]
     *           ["default", "existing-task%3F"]
     *           ["default", ".."]
     *           ["default", "éxisting-task"]
     */
    public function it_refuses_malformed_names(string $queue, string $task)
    {
        // Act
        $response = $this->handleTask($queue, $task);

        // Assert
        $response->assertStatus(422);
        Log::assertNotLogged('SimpleJob:success');
    }

    /**
     * @test
     */
    public function it_runs_a_task_with_well_formed_names()
    {
        // Act
        $response = $this->handleTask('high_prio-2', 'existing-task_1');

        // Assert
        $response->assertOk();
        Log::assertLogged('SimpleJob:success');
    }

    private function handleTask(string $queue, string $task)
    {
        $job = (new SimpleJob())->onQueue($queue);

        $payload = [
            'uuid' => 'task-uuid',
            'job' => 'Illuminate\Queue\CallQueuedHandler@call',
            'data' => [
                'commandName' => SimpleJob::class,
                'command' => serialize($job),
            ],
            'internal' => ['attempts' => 0],
        ];

        return $this->postJson('/handle-task', $payload, ['X-AppEngine-TaskName' => $task]);
    }
}

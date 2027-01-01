<?php

declare(strict_types=1);

namespace Tests;

use Mockery;
use Override;
use RuntimeException;
use Tests\Support\JobOutput;
use Tests\Support\SimpleJob;
use Tests\Support\FailingJob;
use Google\Cloud\Tasks\V2\Task;
use Tests\Support\EncryptedJob;
use Tests\Support\JobThatCrashes;
use Illuminate\Support\Facades\DB;
use Illuminate\Queue\WorkerOptions;
use Google\Cloud\Tasks\V2\HttpMethod;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Test;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Tests\Support\JobThatWillBeReleased;
use Illuminate\Queue\Events\JobProcessed;
use Tests\Support\JobThatSignalsATimeout;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Exceptions;
use Tests\Support\FailingJobWithMaxExceptions;
use Stackkit\LaravelGoogleCloudTasksQueue\IncomingTask;
use Stackkit\LaravelGoogleCloudTasksQueue\CloudTasksApi;
use Stackkit\LaravelGoogleCloudTasksQueue\CloudTasksQueue;
use Stackkit\LaravelGoogleCloudTasksQueue\CloudTasksApiFake;

class CloudRunJobTest extends TestCase
{
    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        CloudTasksApi::fake();
    }

    #[Override]
    protected function tearDown(): void
    {
        parent::tearDown();

        CloudTasksQueue::forgetWorkerOptionsCallback();

        // Clean up env vars
        putenv('CLOUD_TASKS_PAYLOAD');
        putenv('CLOUD_TASKS_TASK_NAME');
        putenv('CLOUD_TASKS_PAYLOAD_PATH');
        putenv('CLOUD_RUN_TASK_ATTEMPT');
    }

    /**
     * Create a base64-encoded job payload for testing.
     */
    private function createPayload(object $job): string
    {
        // Dispatch the job to get the payload format
        $payload = null;

        Event::listen(\Stackkit\LaravelGoogleCloudTasksQueue\Events\TaskCreated::class, function ($event) use (&$payload) {
            $request = $event->task->getHttpRequest() ?? $event->task->getAppEngineHttpRequest();
            $payload = $request->getBody();
        });

        dispatch($job);

        return base64_encode((string) $payload);
    }

    /**
     * Set environment variables for testing the command.
     */
    private function setEnvVars(string $payload, string $taskName): void
    {
        putenv('CLOUD_TASKS_PAYLOAD='.$payload);
        putenv('CLOUD_TASKS_TASK_NAME='.$taskName);
    }

    // ========================================
    // Command Execution Tests
    // ========================================

    #[Test]
    public function it_can_run_a_job_via_the_command(): void
    {
        // Arrange
        Event::fake(JobOutput::class);
        $payload = $this->createPayload(new SimpleJob);
        $this->setEnvVars($payload, 'test-task-name');

        // Act
        $this->artisan('cloud-tasks:work-job')->assertSuccessful();

        // Assert
        Event::assertDispatched(fn (JobOutput $event) => $event->output === 'SimpleJob:success');
    }

    #[Test]
    public function it_extracts_connection_from_payload(): void
    {
        // Arrange
        Event::fake(JobOutput::class);

        // Create a job with a specific connection
        $job = new SimpleJob;
        $job->connection = 'my-cloudtasks-connection';
        $payload = $this->createPayload($job);
        $this->setEnvVars($payload, 'test-task-name');

        // Act - no --connection needed, it extracts from payload
        $this->artisan('cloud-tasks:work-job')->assertSuccessful();

        // Assert
        Event::assertDispatched(fn (JobOutput $event) => $event->output === 'SimpleJob:success');
    }

    #[Test]
    public function it_fails_without_payload(): void
    {
        // Arrange
        putenv('CLOUD_TASKS_TASK_NAME=test-task-name');

        // Act & Assert
        $this->artisan('cloud-tasks:work-job')->assertFailed();
    }

    #[Test]
    public function it_fails_without_task_name(): void
    {
        // Arrange
        $payload = $this->createPayload(new SimpleJob);
        putenv('CLOUD_TASKS_PAYLOAD='.$payload);

        // Act & Assert
        $this->artisan('cloud-tasks:work-job')->assertFailed();
    }

    #[Test]
    public function it_fails_with_invalid_payload(): void
    {
        // Arrange
        $this->setEnvVars('not-valid-base64!!!', 'test-task-name');

        // Act & Assert
        $this->artisan('cloud-tasks:work-job')->assertFailed();
    }

    #[Test]
    public function it_handles_failing_jobs(): void
    {
        // Arrange
        Event::fake(JobOutput::class);
        $payload = $this->createPayload(new FailingJob);
        $this->setEnvVars($payload, 'test-task-name');

        // Act & Assert - The command should always return success, just like the HTTP handler.
        // Retries are managed by Laravel via $job->release(), not by Cloud Run Jobs retry mechanism.
        $this->artisan('cloud-tasks:work-job')->assertSuccessful();

        Event::assertDispatched(JobOutput::class);
    }

    #[Test]
    public function it_can_handle_encrypted_jobs(): void
    {
        // Arrange
        Event::fake(JobOutput::class);
        $payload = $this->createPayload(new EncryptedJob);
        $this->setEnvVars($payload, 'test-task-name');

        // Act
        $this->artisan('cloud-tasks:work-job')->assertSuccessful();

        // Assert
        Event::assertDispatched(fn (JobOutput $event) => $event->output === 'EncryptedJob:success');
    }

    #[Test]
    public function after_max_exceptions_it_will_log_to_failed_table(): void
    {
        // Arrange
        Event::fake(JobOutput::class);
        $this->createPayload(new FailingJobWithMaxExceptions);

        // Act
        $this->workLastTask();
        $this->workLastTask();
        $this->workLastTask();

        // Assert
        Event::assertDispatched(JobOutput::class, 4);
        $this->assertDatabaseCount('failed_jobs', 1);
    }

    private function workLastTask(): void
    {
        $body = end($this->createdTasks)->getHttpRequest()->getBody();
        $this->setEnvVars(base64_encode($body), 'test-task-name');

        $this->artisan('cloud-tasks:work-job')->assertSuccessful();
    }

    #[Test]
    public function uses_worker_options_callback(): void
    {
        // Arrange
        Event::fake(JobOutput::class);
        CloudTasksQueue::configureWorkerOptionsUsing(function (IncomingTask $task) {
            return new WorkerOptions(maxTries: 10);
        });

        $payload = $this->createPayload(new SimpleJob);
        $this->setEnvVars($payload, 'test-task-name');

        // Act
        $this->artisan('cloud-tasks:work-job')->assertSuccessful();

        // Assert
        Event::assertDispatched(fn (JobOutput $event) => $event->output === 'SimpleJob:success');
    }

    // ========================================
    // Cloud Run Job Dispatch Tests
    // ========================================

    #[Test]
    public function cloud_run_job_target_creates_http_request_to_run_api(): void
    {
        // Arrange
        CloudTasksApi::fake();
        $this->setConfigValue('cloud_run_job', true);
        $this->setConfigValue('cloud_run_job_name', 'my-worker-job');
        $this->setConfigValue('cloud_run_job_region', 'europe-west1');

        // Act
        $this->dispatch(new SimpleJob);

        // Assert
        CloudTasksApi::assertTaskCreated(function (Task $task): bool {
            $url = $task->getHttpRequest()->getUrl();

            return $url === 'https://run.googleapis.com/v2/projects/my-test-project/locations/europe-west1/jobs/my-worker-job:run';
        });
    }

    #[Test]
    public function cloud_run_job_target_uses_location_as_default_region(): void
    {
        // Arrange
        CloudTasksApi::fake();
        $this->setConfigValue('cloud_run_job', true);
        $this->setConfigValue('cloud_run_job_name', 'my-worker-job');
        // Not setting cloud_run_job_region - should default to location

        // Act
        $this->dispatch(new SimpleJob);

        // Assert
        CloudTasksApi::assertTaskCreated(function (Task $task): bool {
            $url = $task->getHttpRequest()->getUrl();

            // Should use 'europe-west6' from location config
            return str_contains($url, 'europe-west6');
        });
    }

    #[Test]
    public function cloud_run_job_target_posts_with_post_method(): void
    {
        // Arrange
        CloudTasksApi::fake();
        $this->setConfigValue('cloud_run_job', true);
        $this->setConfigValue('cloud_run_job_name', 'my-worker-job');

        // Act
        $this->dispatch(new SimpleJob);

        // Assert
        CloudTasksApi::assertTaskCreated(function (Task $task): bool {
            return $task->getHttpRequest()->getHttpMethod() === HttpMethod::POST;
        });
    }

    #[Test]
    public function cloud_run_job_target_includes_container_overrides_with_env_vars(): void
    {
        // Arrange
        CloudTasksApi::fake();
        $this->setConfigValue('cloud_run_job', true);
        $this->setConfigValue('cloud_run_job_name', 'my-worker-job');

        // Act
        $this->dispatch(new SimpleJob);

        // Assert
        CloudTasksApi::assertTaskCreated(function (Task $task): bool {
            $body = json_decode($task->getHttpRequest()->getBody(), true);

            // Check that overrides with containerOverrides.env exists
            return isset($body['overrides']['containerOverrides'][0]['env']);
        });
    }

    #[Test]
    public function cloud_run_job_target_includes_base64_encoded_payload_in_env(): void
    {
        // Arrange
        CloudTasksApi::fake();
        $this->setConfigValue('cloud_run_job', true);
        $this->setConfigValue('cloud_run_job_name', 'my-worker-job');

        // Act
        $this->dispatch(new SimpleJob);

        // Assert
        CloudTasksApi::assertTaskCreated(function (Task $task): bool {
            $body = json_decode($task->getHttpRequest()->getBody(), true);
            $envVars = $body['overrides']['containerOverrides'][0]['env'] ?? [];

            // Find the payload env var
            foreach ($envVars as $env) {
                if ($env['name'] === 'CLOUD_TASKS_PAYLOAD') {
                    $decoded = base64_decode($env['value']);

                    return $decoded !== false && json_decode($decoded, true) !== null;
                }
            }

            return false;
        });
    }

    #[Test]
    public function cloud_run_job_target_includes_task_name_in_env(): void
    {
        // Arrange
        CloudTasksApi::fake();
        $this->setConfigValue('cloud_run_job', true);
        $this->setConfigValue('cloud_run_job_name', 'my-worker-job');

        // Act
        $this->dispatch(new SimpleJob);

        // Assert
        CloudTasksApi::assertTaskCreated(function (Task $task): bool {
            $body = json_decode($task->getHttpRequest()->getBody(), true);
            $envVars = $body['overrides']['containerOverrides'][0]['env'] ?? [];

            // Find the task name env var
            foreach ($envVars as $env) {
                if ($env['name'] === 'CLOUD_TASKS_TASK_NAME') {
                    return ! empty($env['value']);
                }
            }

            return false;
        });
    }

    #[Test]
    public function cloud_run_job_target_sets_oauth_token_with_correct_scope(): void
    {
        // Arrange
        CloudTasksApi::fake();
        $this->setConfigValue('cloud_run_job', true);
        $this->setConfigValue('cloud_run_job_name', 'my-worker-job');

        // Act
        $this->dispatch(new SimpleJob);

        // Assert
        CloudTasksApi::assertTaskCreated(function (Task $task): bool {
            $oauthToken = $task->getHttpRequest()->getOAuthToken();

            return $oauthToken->getScope() === 'https://www.googleapis.com/auth/cloud-platform';
        });
    }

    #[Test]
    public function cloud_run_job_target_respects_dispatch_deadline(): void
    {
        // Arrange
        CloudTasksApi::fake();
        $this->setConfigValue('cloud_run_job', true);
        $this->setConfigValue('cloud_run_job_name', 'my-worker-job');
        $this->setConfigValue('dispatch_deadline', 1800);

        // Act
        $this->dispatch(new SimpleJob);

        // Assert
        CloudTasksApi::assertTaskCreated(function (Task $task): bool {
            return $task->getDispatchDeadline()->getSeconds() === 1800;
        });
    }

    // ========================================
    // IncomingTask Tests for CLI Context
    // ========================================

    #[Test]
    public function incoming_task_returns_task_name_from_constructor(): void
    {
        // Arrange
        $payload = json_encode([
            'displayName' => 'SimpleJob',
            'job' => 'Illuminate\\Queue\\CallQueuedHandler@call',
            'data' => [
                'command' => serialize(new SimpleJob),
            ],
            'internal' => [
                'attempts' => 0,
            ],
        ]);

        // Act
        $task = IncomingTask::fromJson($payload, 'my-custom-task-name');

        // Assert
        $this->assertEquals('my-custom-task-name', $task->shortTaskName());
    }

    #[Test]
    public function incoming_task_extracts_connection_from_payload(): void
    {
        // Arrange
        $job = new SimpleJob;
        $job->connection = 'my-cloudtasks-connection';

        $payload = json_encode([
            'displayName' => 'SimpleJob',
            'job' => 'Illuminate\\Queue\\CallQueuedHandler@call',
            'data' => [
                'command' => serialize($job),
            ],
            'internal' => [
                'attempts' => 0,
            ],
        ]);

        // Act
        $task = IncomingTask::fromJson($payload, 'test-task');

        // Assert
        $this->assertEquals('my-cloudtasks-connection', $task->connection());
    }

    // ========================================
    // GCS Payload Storage Tests
    // ========================================

    #[Test]
    public function payload_below_threshold_is_passed_directly_in_env(): void
    {
        // Arrange
        CloudTasksApi::fake();
        $this->setConfigValue('cloud_run_job', true);
        $this->setConfigValue('cloud_run_job_name', 'my-worker-job');
        $this->setConfigValue('payload_disk', 'local');
        $this->setConfigValue('payload_threshold', 100000); // 100KB threshold

        // Act
        $this->dispatch(new SimpleJob);

        // Assert - should use CLOUD_TASKS_PAYLOAD directly since payload is below threshold
        CloudTasksApi::assertTaskCreated(function (Task $task): bool {
            $body = json_decode($task->getHttpRequest()->getBody(), true);
            $envVars = $body['overrides']['containerOverrides'][0]['env'] ?? [];

            foreach ($envVars as $env) {
                if ($env['name'] === 'CLOUD_TASKS_PAYLOAD') {
                    return true;
                }
            }

            return false;
        });
    }

    #[Test]
    public function payload_above_threshold_is_stored_in_disk(): void
    {
        // Arrange
        CloudTasksApi::fake();
        Storage::fake('local');
        $this->setConfigValue('cloud_run_job', true);
        $this->setConfigValue('cloud_run_job_name', 'my-worker-job');
        $this->setConfigValue('payload_disk', 'local');
        $this->setConfigValue('payload_prefix', 'payloads');
        $this->setConfigValue('payload_threshold', 1); // 1 byte threshold

        // Act
        $this->dispatch(new SimpleJob);

        // Assert - should use CLOUD_TASKS_PAYLOAD_PATH since payload exceeds threshold
        CloudTasksApi::assertTaskCreated(function (Task $task): bool {
            $body = json_decode($task->getHttpRequest()->getBody(), true);
            $envVars = $body['overrides']['containerOverrides'][0]['env'] ?? [];

            foreach ($envVars as $env) {
                if ($env['name'] === 'CLOUD_TASKS_PAYLOAD_PATH') {
                    return true;
                }
            }

            return false;
        });

        // Assert file was created in payloads directory
        $files = Storage::disk('local')->files('payloads');
        $this->assertNotEmpty($files, 'Payload file was not created in storage');
    }

    #[Test]
    public function worker_can_process_job_from_payload_path(): void
    {
        // Arrange
        Event::fake(JobOutput::class);
        Storage::fake('local');
        $payload = $this->createPayload(new SimpleJob);
        $path = 'cloud-tasks-payloads/test-task.json';

        // Store payload in fake storage
        Storage::disk('local')->put($path, $payload);

        // Set env vars for path-based payload
        putenv('CLOUD_TASKS_TASK_NAME=test-task-name');
        putenv('CLOUD_TASKS_PAYLOAD_PATH=local:'.$path);

        // Act
        $this->artisan('cloud-tasks:work-job')->assertSuccessful();

        // Assert
        Event::assertDispatched(fn (JobOutput $event) => $event->output === 'SimpleJob:success');

        // Assert file was cleaned up
        Storage::disk('local')->assertMissing($path);
    }

    #[Test]
    public function worker_fails_with_invalid_payload_path_format(): void
    {
        // Arrange
        putenv('CLOUD_TASKS_TASK_NAME=test-task-name');
        putenv('CLOUD_TASKS_PAYLOAD_PATH=invalid-format-no-colon');

        // Act & Assert
        $this->artisan('cloud-tasks:work-job')->assertFailed();
    }

    #[Test]
    public function worker_fails_when_payload_file_not_found(): void
    {
        // Arrange
        Storage::fake('local');
        putenv('CLOUD_TASKS_TASK_NAME=test-task-name');
        putenv('CLOUD_TASKS_PAYLOAD_PATH=local:non-existent-file.json');

        // Act & Assert
        $this->artisan('cloud-tasks:work-job')->assertFailed();
    }

    #[Test]
    public function payload_file_stays_while_the_job_runs(): void
    {
        // Arrange
        $this->storePayloadsOnDisk();
        $this->dispatch(new SimpleJob);
        $filesWhileRunning = null;
        Event::listen(JobProcessing::class, function () use (&$filesWhileRunning) {
            $filesWhileRunning = $this->payloadFiles();
        });

        // Act
        $this->runLastTask();

        // Assert
        $this->assertCount(1, $filesWhileRunning);
    }

    #[Test]
    public function payload_file_is_deleted_after_the_job_succeeds(): void
    {
        // Arrange
        Event::fake(JobOutput::class);
        $this->storePayloadsOnDisk();
        $this->dispatch(new SimpleJob);

        // Act
        $this->runLastTask();

        // Assert
        Event::assertDispatched(fn (JobOutput $event) => $event->output === 'SimpleJob:success');
        $this->assertSame([], $this->payloadFiles());
    }

    #[Test]
    public function payload_file_is_deleted_after_the_job_failed(): void
    {
        // Arrange
        Event::fake(JobOutput::class);
        $this->storePayloadsOnDisk();
        $this->dispatch(new FailingJob);

        // Act
        $this->runLastTask(retry: 3);

        // Assert
        Event::assertDispatched(fn (JobOutput $event) => $event->output === 'FailingJob:failed');
        $this->assertSame([], $this->payloadFiles());
    }

    #[Test]
    public function payload_file_is_deleted_when_the_job_times_out(): void
    {
        // Arrange
        $this->storePayloadsOnDisk();
        $this->dispatch(new JobThatSignalsATimeout);
        $filesAfterTimeout = null;
        Event::listen(JobProcessed::class, function () use (&$filesAfterTimeout) {
            $filesAfterTimeout = $this->payloadFiles();
        });

        // Act
        $this->runLastTask();

        // Assert
        $this->assertSame([], $filesAfterTimeout);
    }

    #[Test]
    public function payload_file_of_a_job_that_crashes_php_is_replaced_by_the_new_one(): void
    {
        // Arrange
        $this->workerThatStaysAlive();
        $this->storePayloadsOnDisk();
        $this->dispatch(new JobThatCrashes);
        $filesAfterCrash = null;
        Event::listen(JobProcessed::class, function () use (&$filesAfterCrash) {
            $filesAfterCrash = $this->payloadFiles();
        });

        // Act
        $this->runLastTask();

        // Assert
        $this->assertCount(1, $filesAfterCrash);
        $this->assertSame('local:'.$filesAfterCrash[0], $this->lastTaskEnv()['CLOUD_TASKS_PAYLOAD_PATH']);
    }

    #[Test]
    public function a_broken_worker_options_callback_keeps_the_payload_file_for_the_retry(): void
    {
        // Arrange
        Event::fake(JobOutput::class);
        Exceptions::fake();
        $this->storePayloadsOnDisk();
        $this->dispatch(new SimpleJob);
        $file = $this->payloadFiles();
        CloudTasksQueue::configureWorkerOptionsUsing(fn () => throw new RuntimeException('no options'));

        // Act
        $broken = $this->exitOfLastTask();
        $filesForTheRetry = $this->payloadFiles();
        CloudTasksQueue::forgetWorkerOptionsCallback();
        $this->runLastTask(retry: 1);

        // Assert
        $this->assertSame('threw: no options', $broken);
        $this->assertSame($file, $filesForTheRetry);
        Exceptions::assertNothingReported();
        Event::assertDispatchedTimes(JobOutput::class, 1);
    }

    #[Test]
    public function payload_file_of_a_released_job_is_replaced_by_the_new_one(): void
    {
        // Arrange
        $this->storePayloadsOnDisk();
        $this->dispatch(new JobThatWillBeReleased);
        $firstFile = $this->payloadFiles();

        // Act
        $this->runLastTask();

        // Assert
        $this->assertCount(1, $this->payloadFiles());
        $this->assertNotEquals($firstFile, $this->payloadFiles());
        $this->assertSame($this->payloadFiles()[0], str($this->lastTaskEnv()['CLOUD_TASKS_PAYLOAD_PATH'])->after(':')->toString());
    }

    #[Test]
    public function payload_file_is_deleted_when_creating_the_task_fails_on_dispatch(): void
    {
        // Arrange
        $this->storePayloadsOnDisk();
        $this->failCreatingTasksAfter(0);

        // Act
        rescue(fn () => Queue::push(new SimpleJob), report: false);

        // Assert
        $this->assertSame([], $this->payloadFiles());
    }

    #[Test]
    public function payload_file_is_deleted_when_creating_the_task_fails_on_delayed_dispatch(): void
    {
        // Arrange
        $this->storePayloadsOnDisk();
        $this->failCreatingTasksAfter(0);

        // Act
        rescue(fn () => Queue::later(60, new SimpleJob), report: false);

        // Assert
        $this->assertSame([], $this->payloadFiles());
    }

    #[Test]
    public function payload_file_is_deleted_when_creating_the_task_fails_on_release(): void
    {
        // Arrange
        $this->storePayloadsOnDisk();
        $this->failCreatingTasksAfter(1);
        $this->dispatch(new JobThatWillBeReleased);

        // Act
        $this->runLastTask();

        // Assert
        $this->assertSame([], $this->payloadFiles());
    }

    #[Test]
    public function the_exception_of_creating_the_task_reaches_the_dispatcher(): void
    {
        // Arrange
        $this->storePayloadsOnDisk();
        $this->failCreatingTasksAfter(0);

        // Assert
        $this->expectExceptionMessage('createTask failed');

        // Act
        dispatch(new SimpleJob);
    }

    #[Test]
    public function the_command_exits_successfully_when_the_payload_file_cannot_be_deleted(): void
    {
        // Arrange
        Event::fake(JobOutput::class);
        Exceptions::fake();
        $this->storePayloadsOnDisk();
        $this->dispatch(new SimpleJob);
        $this->refuseToDeletePayloadFiles();

        // Act
        $exit = $this->exitOfLastTask();

        // Assert
        $this->assertSame([1, 0], [Event::dispatched(JobOutput::class)->count(), $exit]);
        $this->assertDeleteErrorReported();
    }

    #[Test]
    public function the_timeout_listener_does_not_throw_when_the_payload_file_cannot_be_deleted(): void
    {
        // Arrange
        Exceptions::fake();
        $this->storePayloadsOnDisk();
        $this->dispatch(new JobThatSignalsATimeout);
        $this->refuseToDeletePayloadFiles();

        // Act
        $exit = $this->exitOfLastTask();

        // Assert
        $this->assertSame([0, 0], [$exit, DB::table('failed_jobs')->count()]);
        $this->assertDeleteErrorReported();
    }

    #[Test]
    public function a_cloud_run_retry_counts_as_an_attempt(): void
    {
        // Arrange
        $this->runOnCloudRun();
        $this->dispatch(new FailingJob);
        $attempts = null;
        Event::listen(JobProcessing::class, function (JobProcessing $event) use (&$attempts) {
            $attempts = $event->job->attempts();
        });

        // Act
        $this->runLastTask(retry: 1);

        // Assert
        $this->assertSame(2, $attempts);
        $this->assertSame(2, $this->lastTaskPayload()['internal']['attempts']);
    }

    #[Test]
    public function a_cloud_run_retry_after_a_released_attempt_adds_up(): void
    {
        // Arrange
        $this->runOnCloudRun();
        $this->dispatch(new FailingJob);
        $this->runLastTask();
        $attempts = null;
        Event::listen(JobProcessing::class, function (JobProcessing $event) use (&$attempts) {
            $attempts = $event->job->attempts();
        });

        // Act
        $this->runLastTask(retry: 1);

        // Assert
        $this->assertSame(3, $attempts);
    }

    #[Test]
    public function a_cloud_run_retry_past_the_max_tries_fails_the_job(): void
    {
        // Arrange
        Event::fake(JobOutput::class);
        $this->runOnCloudRun();
        $this->dispatch(new FailingJob);

        // Act
        $this->runLastTask(retry: 3);

        // Assert
        Event::assertNotDispatched(fn (JobOutput $event) => $event->output === 'FailingJob:running');
        Event::assertDispatched(fn (JobOutput $event) => $event->output === 'FailingJob:failed');
        $this->assertSame(1, DB::table('failed_jobs')->count());
        $this->assertCount(1, $this->createdTasks);
    }

    #[Test]
    public function the_first_cloud_run_attempt_runs_the_job(): void
    {
        // Arrange
        Event::fake(JobOutput::class);
        $this->runOnCloudRun();
        $this->dispatch(new SimpleJob);

        // Act
        $this->runLastTask(retry: 0);

        // Assert
        Event::assertDispatched(fn (JobOutput $event) => $event->output === 'SimpleJob:success');
    }

    #[Test]
    public function large_payload_goes_to_the_payload_disk(): void
    {
        // Arrange
        $this->storePayloadsOnDisk();
        $this->setConfigValue('payload_threshold', 10240);

        // Act
        $this->dispatchLargeJob();

        // Assert
        $this->assertCount(1, $this->payloadFiles());
        $this->assertArrayHasKey('CLOUD_TASKS_PAYLOAD_PATH', $this->lastTaskEnv());
    }

    #[Test]
    public function payload_over_32768_bytes_without_a_disk_is_sent_inline(): void
    {
        // Arrange
        $this->runOnCloudRun();

        // Act
        $this->dispatchLargeJob();

        // Assert
        $this->assertGreaterThan(32768, strlen($this->lastTaskEnv()['CLOUD_TASKS_PAYLOAD']));
    }

    private function runOnCloudRun(): void
    {
        $this->setConfigValue('cloud_run_job', true);
        $this->setConfigValue('cloud_run_job_name', 'my-worker-job');
    }

    private function storePayloadsOnDisk(): void
    {
        $this->runOnCloudRun();
        Storage::fake('local');
        $this->setConfigValue('payload_disk', 'local');
        $this->setConfigValue('payload_prefix', 'payloads');
        $this->setConfigValue('payload_threshold', 1);
    }

    private function dispatchLargeJob(): void
    {
        $data = str_repeat('x', 25_000);

        dispatch(fn () => strlen($data));
    }

    private function refuseToDeletePayloadFiles(): void
    {
        $disk = Mockery::mock(Storage::disk('local'))->makePartial();
        $disk->shouldReceive('delete')->andThrow(new RuntimeException('storage.objects.delete denied'));

        Storage::set('local', $disk);
    }

    private function assertDeleteErrorReported(): void
    {
        Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'storage.objects.delete denied');
    }

    private function failCreatingTasksAfter(int $calls): void
    {
        CloudTasksApi::swap(new class($calls) extends CloudTasksApiFake
        {
            public function __construct(private int $calls) {}

            #[Override]
            public function createTask(string $queueName, Task $task): Task
            {
                if ($this->calls-- <= 0) {
                    throw new RuntimeException('createTask failed');
                }

                return parent::createTask($queueName, $task);
            }
        });
    }

    private function runLastTask(int $retry = 0): void
    {
        $this->setEnvVarsOf($this->lastTaskEnv());
        putenv('CLOUD_RUN_TASK_ATTEMPT='.$retry);

        $this->artisan('cloud-tasks:work-job')->run();
    }

    private function exitOfLastTask(): int|string
    {
        $this->setEnvVarsOf($this->lastTaskEnv());
        putenv('CLOUD_RUN_TASK_ATTEMPT=0');

        return rescue(fn () => Artisan::call('cloud-tasks:work-job'), fn ($e) => 'threw: '.$e->getMessage(), false);
    }

    /**
     * @param  array<string, string>  $env
     */
    private function setEnvVarsOf(array $env): void
    {
        putenv('CLOUD_TASKS_PAYLOAD');
        putenv('CLOUD_TASKS_PAYLOAD_PATH');

        foreach ($env as $name => $value) {
            putenv($name.'='.$value);
        }
    }

    /**
     * @return array<string, string>
     */
    private function lastTaskEnv(): array
    {
        $body = json_decode(end($this->createdTasks)->getHttpRequest()->getBody(), true);

        return collect($body['overrides']['containerOverrides'][0]['env'])->pluck('value', 'name')->all();
    }

    private function lastTaskPayload(): array
    {
        return json_decode(base64_decode($this->lastTaskEnv()['CLOUD_TASKS_PAYLOAD']), true);
    }

    private function payloadFiles(): array
    {
        return Storage::disk('local')->files('payloads');
    }
}

<?php

declare(strict_types=1);

namespace Tests;

use Override;
use Exception;
use RuntimeException;
use Tests\Support\User;
use Tests\Support\JobOutput;
use Tests\Support\SimpleJob;
use Illuminate\Http\Response;
use Tests\Support\EncryptedJob;
use Tests\Support\DispatchedJob;
use Illuminate\Support\Facades\DB;
use Tests\Support\EncryptedUserJob;
use Tests\Support\StringJobHandler;
use Illuminate\Testing\TestResponse;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Test;
use Illuminate\Log\Events\MessageLogged;
use PHPUnit\Framework\Attributes\TestWith;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Auth\Access\AuthorizationException;
use Stackkit\LaravelGoogleCloudTasksQueue\IncomingTask;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Stackkit\LaravelGoogleCloudTasksQueue\CloudTasksApi;
use Stackkit\LaravelGoogleCloudTasksQueue\Events\TaskIncoming;

class ErrorsWhileReadingTaskTest extends TestCase
{
    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        CloudTasksApi::fake();
        Event::fake(JobOutput::class);
    }

    #[Override]
    protected function tearDown(): void
    {
        parent::tearDown();

        putenv('CLOUD_TASKS_PAYLOAD');
        putenv('CLOUD_TASKS_TASK_NAME');
    }

    #[Test]
    #[TestWith([false], 'current')]
    #[TestWith([true], 'legacy')]
    public function an_encrypted_job_that_cannot_be_decrypted_fails_and_is_not_retried_by_cloud_tasks(bool $legacy): void
    {
        // Arrange
        $job = $this->sent($this->dispatch(new EncryptedJob), $legacy);
        $this->rotateAppKey();

        // Act
        $response = $this->handleTask($job);

        // Assert
        $response->assertOk();
        Event::assertNotDispatched(JobOutput::class);
        $this->assertDatabaseCount('failed_jobs', 1);
        $this->assertStringContainsString('DecryptException', DB::table('failed_jobs')->value('exception'));
    }

    #[Test]
    #[TestWith([false], 'current')]
    #[TestWith([true], 'legacy')]
    public function a_string_job_is_handled(bool $legacy): void
    {
        // Arrange
        $job = $this->sent($this->pushStringJob(), $legacy);

        // Act
        $response = $this->handleTask($job);

        // Assert
        $response->assertOk();
        Event::assertDispatched(fn (JobOutput $event) => $event->output === 'StringJobHandler:john');
        $this->assertDatabaseCount('failed_jobs', 0);
    }

    #[Test]
    #[TestWith([false], 'current')]
    #[TestWith([true], 'legacy')]
    public function an_encrypted_job_with_a_deleted_model_is_handled_like_a_plain_job(bool $legacy): void
    {
        // Arrange
        $user = $this->createUser();
        $job = $this->sent($this->dispatch(new EncryptedUserJob($user)), $legacy);
        $user->delete();

        // Act
        $response = $this->handleTask($job);

        // Assert
        $response->assertOk();
        Event::assertNotDispatched(JobOutput::class);
        $this->assertDatabaseCount('failed_jobs', 0);
    }

    #[Test]
    #[TestWith([false], 'current')]
    #[TestWith([true], 'legacy')]
    public function an_encrypted_job_loads_its_models_once(bool $legacy): void
    {
        // Arrange
        $job = $this->sent($this->dispatch(new EncryptedUserJob($this->createUser())), $legacy);
        $users = DB::getQueryGrammar()->wrapTable('users');
        $queries = 0;
        DB::listen(function ($query) use ($users, &$queries) {
            $queries += (int) str_contains($query->sql, 'from '.$users);
        });

        // Act
        $response = $this->handleTask($job);

        // Assert
        $response->assertOk();
        Event::assertDispatched(fn (JobOutput $event) => $event->output === 'EncryptedUserJob:john');
        $this->assertSame(1, $queries);
    }

    #[Test]
    public function reading_the_command_of_an_encrypted_job_does_not_restore_models(): void
    {
        // Arrange
        $job = $this->dispatch(new EncryptedUserJob($this->createUser()));

        // Act
        $command = IncomingTask::fromJson($job->payload)->command();

        // Assert
        $this->assertEmpty(array_filter($command, fn ($value) => $value instanceof User));
    }

    #[Test]
    #[TestWith([new RuntimeException('listener failed')], 'an error Laravel reports')]
    #[TestWith([new ModelNotFoundException], 'an error Laravel never reports')]
    public function a_throwing_task_incoming_listener_does_not_lose_the_job(Exception $error): void
    {
        // Arrange
        $job = $this->dispatch(new SimpleJob);
        $logged = [];
        Event::listen(function (MessageLogged $event) use (&$logged) {
            $logged[] = $event->context['exception'] ?? null;
        });
        Event::listen(TaskIncoming::class, fn () => throw $error);

        // Act
        $response = $this->handleTask($job);

        // Assert
        $response->assertOk();
        Event::assertDispatched(fn (JobOutput $event) => $event->output === 'SimpleJob:success');
        $this->assertSame([$error], $logged);
    }

    #[Test]
    #[TestWith([403], 'with a status')]
    #[TestWith([new Response('no', 403)], 'with a response')]
    public function a_task_incoming_listener_can_still_reject_the_task(int|Response $answer): void
    {
        // Arrange
        $job = $this->dispatch(new SimpleJob);
        Event::listen(TaskIncoming::class, fn () => abort($answer));

        // Act
        $response = $this->handleTask($job);

        // Assert
        $response->assertForbidden();
        Event::assertNotDispatched(JobOutput::class);
    }

    #[Test]
    public function a_task_incoming_listener_can_reject_the_task_with_an_authorization_error(): void
    {
        // Arrange
        $job = $this->dispatch(new SimpleJob);
        Event::listen(TaskIncoming::class, fn () => throw new AuthorizationException);

        // Act
        $response = $this->handleTask($job);

        // Assert
        $response->assertForbidden();
        Event::assertNotDispatched(JobOutput::class);
    }

    #[Test]
    public function a_task_incoming_listener_can_reject_the_task_with_an_authentication_error(): void
    {
        // Arrange
        $job = $this->dispatch(new SimpleJob);
        Event::listen(TaskIncoming::class, fn () => throw new AuthenticationException);

        // Act
        $response = $this->handleTask($job);

        // Assert
        $response->assertUnauthorized();
        Event::assertNotDispatched(JobOutput::class);
    }

    #[Test]
    public function a_request_without_task_name_is_not_found(): void
    {
        // Arrange
        $job = $this->dispatch(new SimpleJob);

        // Act
        $response = $this->send($job->payload, []);

        // Assert
        $response->assertNotFound();
        Event::assertNotDispatched(JobOutput::class);
    }

    #[Test]
    public function a_task_name_with_a_slash_is_not_found(): void
    {
        // Arrange
        $job = $this->dispatch(new SimpleJob);

        // Act
        $response = $this->send($job->payload, ['HTTP_X_CLOUDTASKS_TASKNAME' => 'a/b']);

        // Assert
        $response->assertNotFound();
        Event::assertNotDispatched(JobOutput::class);
    }

    #[Test]
    public function a_payload_without_data_does_not_escape_the_handler(): void
    {
        // Arrange
        $job = $this->dispatch(new SimpleJob);
        $payload = (string) json_encode(['uuid' => 'x', 'job' => StringJobHandler::class.'@run']);

        // Act
        $response = $this->handleTask($job, $payload);

        // Assert
        $response->assertOk();
        Event::assertNotDispatched(JobOutput::class);
    }

    #[Test]
    #[TestWith([false], 'current')]
    #[TestWith([true], 'legacy')]
    public function on_cloud_run_job_an_encrypted_job_that_cannot_be_decrypted_fails(bool $legacy): void
    {
        // Arrange
        $job = $this->sent($this->dispatch(new EncryptedJob), $legacy);
        $this->rotateAppKey();
        $this->setEnvVars($job->payload);

        // Act
        $this->artisan('cloud-tasks:work-job')->assertSuccessful();

        // Assert
        Event::assertNotDispatched(JobOutput::class);
        $this->assertDatabaseCount('failed_jobs', 1);
        $this->assertStringContainsString('DecryptException', DB::table('failed_jobs')->value('exception'));
    }

    #[Test]
    #[TestWith([false], 'current')]
    #[TestWith([true], 'legacy')]
    public function on_cloud_run_job_a_string_job_is_handled(bool $legacy): void
    {
        // Arrange
        $this->setEnvVars($this->sent($this->pushStringJob(), $legacy)->payload);

        // Act
        $this->artisan('cloud-tasks:work-job')->assertSuccessful();

        // Assert
        Event::assertDispatched(fn (JobOutput $event) => $event->output === 'StringJobHandler:john');
        $this->assertDatabaseCount('failed_jobs', 0);
    }

    #[Test]
    #[TestWith([false], 'current')]
    #[TestWith([true], 'legacy')]
    public function on_cloud_run_job_an_encrypted_job_with_a_deleted_model_is_handled_like_a_plain_job(bool $legacy): void
    {
        // Arrange
        $user = $this->createUser();
        $job = $this->sent($this->dispatch(new EncryptedUserJob($user)), $legacy);
        $user->delete();
        $this->setEnvVars($job->payload);

        // Act
        $this->artisan('cloud-tasks:work-job')->assertSuccessful();

        // Assert
        Event::assertNotDispatched(JobOutput::class);
        $this->assertDatabaseCount('failed_jobs', 0);
    }

    #[Test]
    public function on_cloud_run_job_a_payload_without_data_does_not_escape_the_command(): void
    {
        // Arrange
        $this->setEnvVars((string) json_encode(['uuid' => 'x', 'job' => StringJobHandler::class.'@run']));

        // Act
        $this->artisan('cloud-tasks:work-job')->assertSuccessful();

        // Assert
        Event::assertNotDispatched(JobOutput::class);
    }

    private function handleTask(DispatchedJob $job, ?string $payload = null): TestResponse
    {
        $taskName = (string) str($job->task->getName())->after('/tasks/');

        return $this->send($payload ?? $job->payload, ['HTTP_X_CLOUDTASKS_TASKNAME' => $taskName]);
    }

    private function send(string $payload, array $server): TestResponse
    {
        return $this->call('POST', route('cloud-tasks.handle-task'), server: $server, content: $payload);
    }

    private function sent(DispatchedJob $job, bool $legacy): DispatchedJob
    {
        if (! $legacy) {
            return $job;
        }

        $payload = json_decode($job->payload, true);
        unset($payload['internal']['queue'], $payload['internal']['connection']);

        return new DispatchedJob((string) json_encode($payload), $job->task, $this);
    }

    private function pushStringJob(): DispatchedJob
    {
        Queue::push(StringJobHandler::class.'@run', ['name' => 'john']);

        $task = end($this->createdTasks);

        return new DispatchedJob($task->getHttpRequest()->getBody(), $task, $this);
    }

    private function createUser(): User
    {
        return User::create(['name' => 'john', 'email' => 'john@example.com', 'password' => 'secret']);
    }

    private function rotateAppKey(): void
    {
        $this->app['config']->set('app.key', 'base64:'.base64_encode(random_bytes(32)));
        $this->app->forgetInstance('encrypter');
    }

    private function setEnvVars(string $payload): void
    {
        putenv('CLOUD_TASKS_PAYLOAD='.base64_encode($payload));
        putenv('CLOUD_TASKS_TASK_NAME=task-name');
    }
}

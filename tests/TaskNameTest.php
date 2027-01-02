<?php

declare(strict_types=1);

namespace Tests;

use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use Tests\Support\JobOutput;
use Tests\Support\SimpleJob;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Promise\Create;
use Illuminate\Testing\TestResponse;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\RequestInterface;
use GuzzleHttp\Promise\PromiseInterface;
use PHPUnit\Framework\Attributes\TestWith;
use Google\Auth\HttpHandler\Guzzle7HttpHandler;
use Google\Auth\Credentials\InsecureCredentials;

class TaskNameTest extends TestCase
{
    private const QUEUE_PATH = '/v2/projects/my-test-project/locations/europe-west6/queues/default';

    private const EXISTING_TASK_PATH = self::QUEUE_PATH.'/tasks/existing-task';

    private array $requestedPaths = [];

    protected function setUp(): void
    {
        parent::setUp();

        Event::fake(JobOutput::class);

        $this->fakeGoogle();
    }

    #[Test]
    #[TestWith(['default?', 'missing-task'])]
    #[TestWith(['default#', 'missing-task'])]
    #[TestWith(['default%3F', 'missing-task'])]
    #[TestWith(['..', 'missing-task'])]
    #[TestWith(["default\n", 'missing-task'])]
    #[TestWith(['défault', 'missing-task'])]
    #[TestWith(['default', 'existing-task?'])]
    #[TestWith(['default', 'existing-task#'])]
    #[TestWith(['default', 'existing-task%3F'])]
    #[TestWith(['default', '..'])]
    #[TestWith(['default', 'éxisting-task'])]
    public function it_only_accepts_well_formed_names(string $queue, string $task): void
    {
        // Act
        $malformed = $this->handleTask($queue, $task);
        $wellFormed = $this->handleTask('default', 'existing-task');

        // Assert
        $malformed->assertUnprocessable();
        $wellFormed->assertOk();
        $this->assertSame([self::EXISTING_TASK_PATH], $this->requestedPaths);
        Event::assertDispatchedTimes(JobOutput::class, 1);
    }

    #[Test]
    #[TestWith(['X-CloudTasks-QueueName', 'default?'])]
    #[TestWith(['X-CloudTasks-QueueName', 'default/tasks/existing-task?'])]
    #[TestWith(['X-CloudTasks-QueueName', '..'])]
    #[TestWith(['X-CloudTasks-QueueName', ''])]
    #[TestWith(['X-AppEngine-QueueName', 'default?'])]
    #[TestWith(['X-AppEngine-QueueName', 'default/tasks/existing-task?'])]
    public function it_only_accepts_a_well_formed_queue_name_from_a_header(string $header, string $queue): void
    {
        // Act
        $malformed = $this->handleTask(null, 'existing-task', [$header => $queue]);
        $unknown = $this->handleTask(null, 'existing-task', [$header => 'other']);
        $wellFormed = $this->handleTask(null, 'existing-task', [$header => 'default']);

        // Assert
        $malformed->assertUnprocessable();
        $unknown->assertNotFound();
        $wellFormed->assertOk();
        Event::assertDispatchedTimes(JobOutput::class, 1);
    }

    #[Test]
    public function the_queue_in_the_payload_wins_over_the_header(): void
    {
        // Act
        $response = $this->handleTask('default', 'existing-task', ['X-CloudTasks-QueueName' => 'other']);

        // Assert
        $response->assertOk();
        $this->assertSame([self::EXISTING_TASK_PATH], $this->requestedPaths);
    }

    #[Test]
    public function it_does_not_run_a_task_that_google_does_not_know(): void
    {
        // Act
        $response = $this->handleTask('default', 'missing-task');

        // Assert
        $response->assertNotFound();
        $this->assertSame([self::QUEUE_PATH.'/tasks/missing-task'], $this->requestedPaths);
        Event::assertNotDispatched(JobOutput::class);
    }

    private function handleTask(?string $queue, string $task, array $headers = []): TestResponse
    {
        $job = (new SimpleJob)->onQueue($queue);

        $payload = [
            'uuid' => 'task-uuid',
            'job' => 'Illuminate\Queue\CallQueuedHandler@call',
            'data' => [
                'commandName' => SimpleJob::class,
                'command' => serialize($job),
            ],
            'internal' => ['attempts' => 0, 'queue' => $queue],
        ];

        return $this->postJson(
            route('cloud-tasks.handle-task'),
            $payload,
            ['X-CloudTasks-TaskName' => $task, ...$headers],
        );
    }

    private function fakeGoogle(): void
    {
        $stack = HandlerStack::create($this->respondAsGoogle(...));
        $http = new Guzzle7HttpHandler(new Client(['handler' => $stack]));

        config()->set('cloud-tasks.client_options', [
            'credentials' => new InsecureCredentials,
            'transport' => 'rest',
            'transportConfig' => [
                'rest' => ['httpHandler' => $http->async(...)],
            ],
        ]);
    }

    private function respondAsGoogle(RequestInterface $request): PromiseInterface
    {
        $path = $request->getUri()->getPath();
        $this->requestedPaths[] = $path;

        if (in_array($path, [self::QUEUE_PATH, self::EXISTING_TASK_PATH], true)) {
            return Create::promiseFor(new Response(200, [], '{}'));
        }

        $error = '{"error":{"code":404,"message":"Not found.","status":"NOT_FOUND"}}';

        return Create::promiseFor(new Response(404, [], $error));
    }
}

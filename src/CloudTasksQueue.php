<?php

declare(strict_types=1);

namespace Stackkit\LaravelGoogleCloudTasksQueue;

use Error;
use Closure;
use UnitEnum;
use Exception;
use Throwable;
use Illuminate\Support\Str;

use function Safe\parse_url;

use Google\Protobuf\Duration;

use function Safe\json_decode;
use function Safe\json_encode;

use Google\Protobuf\Timestamp;
use Google\Cloud\Tasks\V2\Task;
use Illuminate\Queue\WorkerOptions;
use Google\Cloud\Tasks\V2\OidcToken;
use Google\Cloud\Tasks\V2\HttpMethod;
use Google\Cloud\Tasks\V2\OAuthToken;
use Illuminate\Support\Facades\Route;
use Google\Cloud\Tasks\V2\HttpRequest;
use Illuminate\Support\Facades\Storage;

use function Illuminate\Support\enum_value;

use Google\Cloud\Tasks\V2\AppEngineRouting;
use Illuminate\Queue\Queue as LaravelQueue;
use Illuminate\Contracts\Encryption\Encrypter;
use Google\Cloud\Tasks\V2\AppEngineHttpRequest;
use Google\Cloud\Tasks\V2\Client\CloudTasksClient;
use Illuminate\Contracts\Queue\Queue as QueueContract;
use Illuminate\Routing\Exceptions\UrlGenerationException;
use Stackkit\LaravelGoogleCloudTasksQueue\Events\TaskCreated;

/**
 * @phpstan-import-type QueueConfig from CloudTasksConnector
 * @phpstan-import-type JobShape from CloudTasksJob
 * @phpstan-import-type JobBeforeDispatch from CloudTasksJob
 *
 * @phpstan-type JobOptions array{
 *     job?: Closure|string|object,
 *     delay?: ?int
 * }
 */
class CloudTasksQueue extends LaravelQueue implements QueueContract
{
    private const TASK_NAME_PREFIX_LENGTH = 32;

    protected static ?Closure $handlerUrlCallback = null;

    protected static ?Closure $taskHeadersCallback = null;

    /** @var (Closure(IncomingTask): WorkerOptions)|null */
    protected static ?Closure $workerOptionsCallback = null;

    /**
     * @param  QueueConfig  $config
     */
    public function __construct(
        protected $config,
        public CloudTasksClient $client,
        // @phpstan-ignore-next-line
        public $dispatchAfterCommit = false,
    ) {
        //
    }

    public static function configureHandlerUrlUsing(Closure $callback): void
    {
        static::$handlerUrlCallback = $callback;
    }

    public static function forgetHandlerUrlCallback(): void
    {
        self::$handlerUrlCallback = null;
    }

    public static function setTaskHeadersUsing(Closure $callback): void
    {
        static::$taskHeadersCallback = $callback;
    }

    public static function forgetTaskHeadersCallback(): void
    {
        self::$taskHeadersCallback = null;
    }

    /**
     * @param  Closure(IncomingTask): WorkerOptions  $callback
     */
    public static function configureWorkerOptionsUsing(Closure $callback): void
    {
        static::$workerOptionsCallback = $callback;
    }

    /**
     * @return (Closure(IncomingTask): WorkerOptions)|null
     */
    public static function getWorkerOptionsCallback(): ?Closure
    {
        return self::$workerOptionsCallback;
    }

    public static function forgetWorkerOptionsCallback(): void
    {
        self::$workerOptionsCallback = null;
    }

    /**
     * Get the size of the queue.
     *
     * @param  string|null  $queue
     */
    public function size($queue = null): int
    {
        // It is not possible to know the number of tasks in the queue.
        return 0;
    }

    /**
     * Push a new job onto the queue.
     *
     * @param  string|Closure|JobBeforeDispatch  $job
     * @param  mixed  $data
     * @param  UnitEnum|string|null  $queue
     * @return mixed
     */
    public function push($job, $data = '', $queue = null)
    {
        $queue = $this->queueName($queue);

        if (! $queue) {
            $queue = $this->getQueueForJob($job);
        }

        if (is_object($job) && ! $job instanceof Closure) {
            $this->setQueueOnJob($job, $queue);
        }

        return $this->enqueueUsing(
            $job,
            $this->createPayload($job, $queue, $data),
            $queue,
            null,
            function ($payload, $queue) use ($job) {
                $options = ['job' => $job];

                if (is_object($job) && property_exists($job, 'delay') && $job->delay !== null) {
                    $options['delay'] = $job->delay;
                }

                return $this->pushRaw($payload, $queue, $options);
            }
        );
    }

    /**
     * Push a raw payload onto the queue.
     *
     * @param  string  $payload
     * @param  UnitEnum|string|null  $queue
     * @param  JobOptions  $options
     * @return string
     */
    public function pushRaw($payload, $queue = null, array $options = [])
    {
        $delay = ! empty($options['delay']) ? $options['delay'] : 0;
        $job = $options['job'] ?? null;

        return $this->pushToCloudTasks($queue, $payload, $delay, $job);
    }

    /**
     * Push a new job onto the queue after a delay.
     *
     * @param  \DateTimeInterface|\DateInterval|int  $delay
     * @param  Closure|string|JobBeforeDispatch  $job
     * @param  mixed  $data
     * @param  UnitEnum|string|null  $queue
     * @return mixed
     */
    public function later($delay, $job, $data = '', $queue = null)
    {
        $queue = $this->queueName($queue);

        // Laravel pls fix your typehints
        if (! $queue) {
            $queue = $this->getQueueForJob($job);
        }

        return $this->enqueueUsing(
            $job,
            $this->createPayload($job, $queue, $data),
            $queue,
            $delay,
            function ($payload, $queue, $delay) use ($job) {
                return $this->pushToCloudTasks($queue, $payload, $delay, $job);
            }
        );
    }

    /**
     * Push a job to Cloud Tasks.
     *
     * @param  UnitEnum|string|null  $queue
     * @param  string  $payload
     * @param  \DateTimeInterface|\DateInterval|int  $delay
     * @param  Closure|string|object|null  $job
     * @return string
     */
    protected function pushToCloudTasks($queue, $payload, $delay, mixed $job)
    {
        $queue = $this->queueName($queue) ?: $this->config['queue'];

        $payload = (array) json_decode($payload, true);

        /** @var JobShape $payload */
        $task = tap(new Task)->setName($this->taskName($queue, $payload['displayName']));

        $payload = $this->enrichPayloadWithInternals($payload, $queue);

        $this->addPayloadToTask($payload, $task, $job);

        $availableAt = $this->availableAt($delay);
        if ($availableAt > time()) {
            $task->setScheduleTime(new Timestamp(['seconds' => $availableAt]));
        }

        $queueName = $this->client->queueName($this->config['project'], $this->config['location'], $queue);
        $this->createTask($queueName, $task);

        event(new TaskCreated($queue, $task));

        return $payload['uuid'];
    }

    private function taskName(string $queueName, string $displayName): string
    {
        return CloudTasksClient::taskName(
            $this->config['project'],
            $this->config['location'],
            $queueName,
            str($displayName)
                ->afterLast('\\')
                ->ascii()
                ->replaceMatches('![^A-Za-z0-9]+!', '-')
                ->prepend(Str::random(self::TASK_NAME_PREFIX_LENGTH), '-')
                ->take(500)
                ->toString(),
        );
    }

    /**
     * @param  JobShape  $payload
     * @return JobShape
     */
    private function enrichPayloadWithInternals(array $payload, string $queue): array
    {
        $payload['internal'] = [
            'attempts' => $payload['internal']['attempts'] ?? 0,
            'exceptions' => $payload['internal']['exceptions'] ?? 0,
            'queue' => $queue,
            'connection' => $this->getConnectionName(),
        ];

        return $payload;
    }

    /**
     * @param  Closure|string|object|null  $job
     * @param  JobShape  $payload
     */
    public function addPayloadToTask(array $payload, Task $task, $job): Task
    {
        $headers = $this->headers($payload);

        if (! empty($this->config['app_engine'])) {
            $appEngineRequest = new AppEngineHttpRequest;
            $appEngineRequest->setRelativeUri($this->appEngineUri());
            $appEngineRequest->setHttpMethod(HttpMethod::POST);
            $appEngineRequest->setBody(json_encode($payload));
            $appEngineRequest->setHeaders($headers);

            if (! empty($this->config['app_engine_service'])) {
                $routing = new AppEngineRouting;
                $routing->setService($this->config['app_engine_service']);
                $appEngineRequest->setAppEngineRouting($routing);
            }

            $task->setAppEngineHttpRequest($appEngineRequest);
        } elseif (! empty($this->config['cloud_run_job'])) {
            // Cloud Run Job target - call the Cloud Run Jobs execution API
            $httpRequest = new HttpRequest;
            $httpRequest->setUrl($this->getCloudRunJobExecutionUrl());
            $httpRequest->setHttpMethod(HttpMethod::POST);
            $httpRequest->setHeaders(array_merge($headers, [
                'Content-Type' => 'application/json',
            ]));

            // Build the execution request body with container overrides
            // The job payload is passed as environment variables
            $taskNameShort = str($task->getName())->afterLast('/')->toString();
            $encodedPayload = base64_encode(json_encode($payload));

            // Build env vars for the container using fixed env var names
            // These map to config keys: cloud_run_job_payload, cloud_run_job_task_name, cloud_run_job_payload_path
            $envVars = $this->getCloudRunJobEnvVars($encodedPayload, $taskNameShort);

            $executionBody = [
                'overrides' => [
                    'containerOverrides' => [
                        [
                            'env' => $envVars,
                        ],
                    ],
                ],
            ];

            $httpRequest->setBody(json_encode($executionBody));

            $token = new OAuthToken;
            $token->setServiceAccountEmail($this->config['service_account_email'] ?? '');
            $token->setScope('https://www.googleapis.com/auth/cloud-platform');
            $httpRequest->setOAuthToken($token);
            $task->setHttpRequest($httpRequest);
        } else {
            $httpRequest = new HttpRequest;
            $httpRequest->setUrl($this->getHandler($job ?? $this->commandIn($payload)));
            $httpRequest->setBody(json_encode($payload));
            $httpRequest->setHttpMethod(HttpMethod::POST);
            $httpRequest->setHeaders($headers);

            $token = new OidcToken;
            $token->setServiceAccountEmail($this->config['service_account_email'] ?? '');
            $httpRequest->setOidcToken($token);
            $task->setHttpRequest($httpRequest);
        }

        return $this->withDispatchDeadline($task);
    }

    private function appEngineUri(): string
    {
        return $this->handlerRoutePath()
            ?? '/'.ltrim(config()->string('cloud-tasks.uri'), '/');
    }

    private function handlerRoutePath(): ?string
    {
        // An app can have its own route for the handler, or run in a folder such as
        // example.com/shop. App Engine wants only the path and not the full URL,
        // so we ask Laravel for the URL of the route and cut the path from it.
        if (! Route::has('cloud-tasks.handle-task')) {
            return null;
        }

        try {
            $url = route('cloud-tasks.handle-task');
        } catch (UrlGenerationException) {
            // A route such as tasks/{tenant} needs a value that we do not have
            // here, so Laravel cannot build its URL. We give back null, and
            // then appEngineUri() will use the path from CLOUD_TASKS_URI.
            return null;
        }

        $path = parse_url($url, PHP_URL_PATH);

        return is_string($path) ? $path : '/';
    }

    private function withDispatchDeadline(Task $task): Task
    {
        if (empty($this->config['dispatch_deadline'])) {
            return $task;
        }

        return $task->setDispatchDeadline((new Duration)->setSeconds($this->config['dispatch_deadline']));
    }

    public function pop($queue = null)
    {
        // It is not possible to pop a job from the queue.
        return null;
    }

    public function delete(CloudTasksJob $job): void
    {
        // Job deletion will be handled by Cloud Tasks.
    }

    // Apps may override this method with an int delay, so we keep the int here.
    // The job turns any delay Laravel allows into seconds before it calls us,
    // which means a wider type would only break those apps on an update.
    public function release(CloudTasksJob $job, int $delay = 0): void
    {
        $this->pushRaw(
            payload: $job->getRawBody(),
            queue: $job->getQueue(),
            options: ['delay' => $delay],
        );
    }

    /**
     * @param  Closure|string|object|null  $job
     */
    public function getHandler(mixed $job): string
    {
        if (static::$handlerUrlCallback) {
            return (static::$handlerUrlCallback)($job);
        }

        if (empty($this->config['handler'])) {
            $this->config['handler'] = request()->getSchemeAndHttpHost();
        }

        $handler = rtrim($this->config['handler'], '/');

        // CLOUD_TASKS_URI can be handle-task, /handle-task or handle-task/. We cut
        // the slashes off first, because a URL such as example.com//handle-task
        // has two slashes in a row, and Laravel answers a 404 for such a URL.
        $uri = trim(config()->string('cloud-tasks.uri'), '/');

        if (str_ends_with($handler, '/'.$uri)) {
            return $handler;
        }

        return $handler.'/'.$uri;
    }

    /**
     * @param  JobShape  $payload
     */
    private function commandIn(array $payload): ?object
    {
        $command = data_get($payload, 'data.command');

        if (! static::$handlerUrlCallback || ! is_string($command)) {
            return null;
        }

        // Restoring the job reloads its models, which throws when one was deleted
        // while the job ran. We pass null instead, so the release goes through
        // and the next attempt can drop the job via deleteWhenMissingModels.
        return rescue(fn () => $this->jobFrom($command), report: false);
    }

    private function jobFrom(string $command): ?object
    {
        $serialized = str_starts_with($command, 'O:') ? $command : app(Encrypter::class)->decrypt($command);
        $job = is_string($serialized) ? unserialize($serialized) : null;

        return is_object($job) ? $job : null;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function headers(mixed $payload): array
    {
        if (! static::$taskHeadersCallback) {
            return [];
        }

        return (static::$taskHeadersCallback)($payload);
    }

    private function setQueueOnJob(object $job, string $queue): void
    {
        // PHP does not let us change the queue on a readonly job, or on a job with a
        // private $queue property. We ignore that error, because the task has its
        // own copy of the queue name and the handler reads the name from there.
        try {
            // @phpstan-ignore property.notFound
            $job->queue = $queue;
        } catch (Error) {
            return;
        }
    }

    /**
     * @param  Closure|string|JobBeforeDispatch  $job
     */
    private function getQueueForJob(mixed $job): string
    {
        if (is_object($job) && ! $job instanceof Closure) {
            /** @var JobBeforeDispatch $job */
            $queue = $this->queueName($job->queue ?? null);

            if ($queue) {
                return $queue;
            }
        }

        return $this->config['queue'];
    }

    private function queueName(mixed $queue): string
    {
        // Laravel allows you to use an enum as the name of a queue, but Google
        // only takes text. We use the value of the enum, such as 'high' for
        // Queue::High, or the name of the case if the enum has no values.
        /** @var string|int|false|null $name */
        $name = enum_value($queue);

        return (string) $name;
    }

    /**
     * Get the Cloud Run Jobs execution API URL.
     */
    private function getCloudRunJobExecutionUrl(): string
    {
        $project = $this->config['project'];
        $region = $this->config['cloud_run_job_region'] ?? $this->config['location'];
        $jobName = $this->config['cloud_run_job_name'] ?? throw new Exception('cloud_run_job_name is required when using Cloud Run Jobs.');

        return sprintf(
            'https://run.googleapis.com/v2/projects/%s/locations/%s/jobs/%s:run',
            $project,
            $region,
            $jobName
        );
    }

    /**
     * Get the environment variables for Cloud Run Job dispatch.
     *
     * If the payload exceeds the configured threshold, it will be stored
     * in the configured disk and the path will be returned instead.
     *
     * Env vars set map to config keys in the queue connection:
     * - CLOUD_TASKS_TASK_NAME -> cloud_run_job_task_name
     * - CLOUD_TASKS_PAYLOAD -> cloud_run_job_payload
     * - CLOUD_TASKS_PAYLOAD_PATH -> cloud_run_job_payload_path
     *
     * @return array<int, array{name: string, value: string}>
     */
    private function getCloudRunJobEnvVars(string $encodedPayload, string $taskName): array
    {
        return [
            ['name' => 'CLOUD_TASKS_TASK_NAME', 'value' => $taskName],
            $this->payloadEnvVar($encodedPayload, $taskName),
        ];
    }

    /**
     * @return array{name: string, value: string}
     */
    private function payloadEnvVar(string $encodedPayload, string $taskName): array
    {
        $disk = $this->config['payload_disk'] ?? null;

        if ($disk !== null && strlen($encodedPayload) > ($this->config['payload_threshold'] ?? 10240)) {
            return ['name' => 'CLOUD_TASKS_PAYLOAD_PATH', 'value' => $this->storePayload($disk, $encodedPayload, $taskName)];
        }

        // We send the payload inline whatever its size, since Google does not
        // say its limit applies to a Cloud Run Job override. If Google ever
        // rejects a large payload, the error shows when it is dispatched.
        return ['name' => 'CLOUD_TASKS_PAYLOAD', 'value' => $encodedPayload];
    }

    private function storePayload(string $disk, string $encodedPayload, string $taskName): string
    {
        $prefix = $this->config['payload_prefix'] ?? 'cloud-tasks-payloads';
        $path = sprintf('%s/%s_%s.json', $prefix, now()->format('Y-m-d_H:i:s.v'), $taskName);

        Storage::disk($disk)->put($path, $encodedPayload);

        return $disk.':'.$path;
    }

    private function createTask(string $queueName, Task $task): void
    {
        try {
            CloudTasksApi::createTask($queueName, $task);
        } catch (Throwable $e) {
            $this->forgetPayloadFileOf($task);

            throw $e;
        }
    }

    private function forgetPayloadFileOf(Task $task): void
    {
        $location = $this->payloadLocationOf($task);

        if ($location === null) {
            return;
        }

        [$disk, $path] = explode(':', $location, 2);

        Storage::disk($disk)->delete($path);
    }

    private function payloadLocationOf(Task $task): ?string
    {
        if (empty($this->config['cloud_run_job'])) {
            return null;
        }

        /** @var array{overrides: array{containerOverrides: array<int, array{env: array<int, array{name: string, value: string}>}>}} $body */
        $body = json_decode($task->getHttpRequest()?->getBody() ?? '', true);

        return collect($body['overrides']['containerOverrides'][0]['env'])
            ->firstWhere('name', 'CLOUD_TASKS_PAYLOAD_PATH')['value'] ?? null;
    }

    public function pause(string $queue): void
    {
        $queueName = CloudTasksClient::queueName($this->config['project'], $this->config['location'], $queue);

        CloudTasksApi::pause($queueName);
    }

    public function resume(string $queue): void
    {
        $queueName = CloudTasksClient::queueName($this->config['project'], $this->config['location'], $queue);

        CloudTasksApi::resume($queueName);
    }

    /**
     * Get the number of pending jobs.
     *
     * @param  string|null  $queue
     * @return int
     */
    public function pendingSize($queue = null)
    {
        return 0;
    }

    /**
     * Get the number of delayed jobs.
     *
     * @param  string|null  $queue
     * @return int
     */
    public function delayedSize($queue = null)
    {
        return 0;
    }

    /**
     * Get the number of reserved jobs.
     *
     * @param  string|null  $queue
     * @return int
     */
    public function reservedSize($queue = null)
    {
        return 0;
    }

    /**
     * Get the creation timestamp of the oldest pending job, excluding delayed jobs.
     *
     * @param  string|null  $queue
     * @return int|null
     */
    public function creationTimeOfOldestPendingJob($queue = null)
    {
        return null;
    }
}

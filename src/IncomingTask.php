<?php

declare(strict_types=1);

namespace Stackkit\LaravelGoogleCloudTasksQueue;

use Error;
use Exception;

use function Safe\json_decode;

use Safe\Exceptions\JsonException;
use Illuminate\Contracts\Encryption\Encrypter;
use Google\Cloud\Tasks\V2\Client\CloudTasksClient;

/**
 * @phpstan-import-type JobShape from CloudTasksJob
 * @phpstan-import-type QueueConfig from CloudTasksConnector
 *
 * @phpstan-type JobCommand array{
 *     queue?: ?string,
 *     connection?: ?string
 * }
 */
class IncomingTask
{
    private ?string $connection = null;

    /** @var list<string> */
    private array $reported = [];

    /**
     * @param  JobShape  $task
     */
    private function __construct(
        private readonly array $task,
        private readonly ?string $taskName = null
    ) {
        //
    }

    public static function fromJson(string $payload, ?string $taskName = null): self
    {
        try {
            $decode = json_decode($payload, true);

            if (! is_array($decode)) {
                throw new Exception('Invalid task payload.');
            }

            /** @var JobShape $decode */
            return new self($decode, $taskName);
        } catch (JsonException) {
            throw new Exception('Invalid task payload.');
        }
    }

    public function connection(): string
    {
        return $this->connection ??= $this->configured($this->task['internal']['connection'] ?? null)
            ?? $this->configured($this->command()['connection'] ?? null)
            ?? config()->string('queue.default');
    }

    private function configured(?string $connection): ?string
    {
        if ($connection === null) {
            return null;
        }

        if (is_array(config('queue.connections.'.$connection))) {
            return $connection;
        }

        // The payload and the command usually name the very same connection.
        // We keep each name we have reported, so one name is reported once
        // per task, while two different names are each still reported.
        if (in_array($connection, $this->reported, true)) {
            return null;
        }

        $this->reported[] = $connection;

        report(new ConnectionNotConfigured($connection));

        return null;
    }

    public function queue(): string
    {
        return $this->task['internal']['queue']
            ?? $this->command()['queue']
            ?? config()->string('queue.connections.'.$this->connection().'.queue');
    }

    public function shortTaskName(): string
    {
        // When running via CLI (Cloud Run Job), use the task name passed to constructor
        if ($this->taskName !== null) {
            return $this->taskName;
        }

        // When running via HTTP, extract from headers
        return request()->header('X-CloudTasks-TaskName')
            ?? request()->header('X-AppEngine-TaskName')
            ?? throw new Error('Unable to extract taskname from header');
    }

    public function fullyQualifiedTaskName(): string
    {
        /** @var QueueConfig $config */
        $config = config('queue.connections.'.$this->connection());

        return CloudTasksClient::taskName(
            project: $config['project'],
            location: $config['location'],
            queue: $this->queue(),
            task: $this->shortTaskName(),
        );
    }

    /**
     * @return JobCommand
     */
    public function command(): array
    {
        $command = $this->task['data']['command'];

        if (str_starts_with($command, 'O:')) {
            // @phpstan-ignore-next-line
            return (array) unserialize($command, ['allowed_classes' => false]);
        }

        if (app()->bound(Encrypter::class)) {
            // @phpstan-ignore-next-line
            return (array) unserialize(app(Encrypter::class)->decrypt($command));
        }

        return [];
    }

    /**
     * @return JobShape
     */
    public function toArray(): array
    {
        return $this->task;
    }
}

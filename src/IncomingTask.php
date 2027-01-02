<?php

declare(strict_types=1);

namespace Stackkit\LaravelGoogleCloudTasksQueue;

use Error;
use Exception;
use Throwable;

use function Safe\preg_match;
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
     * @var ?JobCommand
     */
    private ?array $command = null;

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
            ?? $this->queueFromRequest()
            ?? $this->command()['queue']
            ?? config()->string('queue.connections.'.$this->connection().'.queue');
    }

    private function queueFromRequest(): ?string
    {
        // A delayed task from v6.0.2 does not hold the name of its queue in the payload.
        // Google sends that name in a header, so we read it there. Without it we look
        // for the task on the default queue, do not find it there and answer a 404.
        return request()->header('X-CloudTasks-QueueName')
            ?? request()->header('X-AppEngine-QueueName');
    }

    public function shortTaskName(): string
    {
        return $this->taskName
            ?? $this->taskNameFromRequest()
            ?? throw new Error('Unable to extract taskname from header');
    }

    public function hasValidTaskName(): bool
    {
        $name = $this->taskName ?? $this->taskNameFromRequest();

        return filled($name) && ! str_contains($name, '/');
    }

    private function taskNameFromRequest(): ?string
    {
        return request()->header('X-CloudTasks-TaskName')
            ?? request()->header('X-AppEngine-TaskName');
    }

    public function fullyQualifiedTaskName(): string
    {
        $queue = $this->queue();
        $task = $this->shortTaskName();

        $this->ensureValidName($queue);
        $this->ensureValidName($task);

        /** @var QueueConfig $config */
        $config = config('queue.connections.'.$this->connection());

        return CloudTasksClient::taskName(
            project: $config['project'],
            location: $config['location'],
            queue: $queue,
            task: $task,
        );
    }

    /**
     * @return JobCommand
     */
    public function command(): array
    {
        return $this->command ??= $this->readCommand();
    }

    /**
     * @return JobCommand
     */
    private function readCommand(): array
    {
        try {
            return $this->unserializedCommand();
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * @return JobCommand
     */
    private function unserializedCommand(): array
    {
        $command = data_get($this->task, 'data.command');

        return match (true) {
            ! is_string($command) => [],
            str_starts_with($command, 'O:') => $this->unserialized($command),
            default => $this->decrypted($command),
        };
    }

    /**
     * @return JobCommand
     */
    private function decrypted(string $command): array
    {
        if (! app()->bound(Encrypter::class)) {
            return [];
        }

        return $this->unserialized(app(Encrypter::class)->decrypt($command));
    }

    /**
     * @return JobCommand
     */
    private function unserialized(mixed $command): array
    {
        if (! is_string($command)) {
            return [];
        }

        // @phpstan-ignore-next-line
        return (array) unserialize($command, ['allowed_classes' => false]);
    }

    /**
     * @return JobShape
     */
    public function toArray(): array
    {
        return $this->task;
    }

    private function ensureValidName(string $name): void
    {
        abort_unless(preg_match('/^[A-Za-z0-9_-]+$/D', $name) === 1, 422);
    }
}

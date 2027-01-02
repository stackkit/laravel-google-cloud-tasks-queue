<?php

declare(strict_types=1);

namespace Stackkit\LaravelGoogleCloudTasksQueue;

use UnitEnum;
use Exception;
use Throwable;

use function Safe\json_encode;

use Safe\Exceptions\JsonException;
use Illuminate\Container\Container;
use Illuminate\Queue\Jobs\Job as LaravelJob;
use Illuminate\Contracts\Queue\Job as JobContract;
use Stackkit\LaravelGoogleCloudTasksQueue\Events\JobReleased;

/**
 * @phpstan-type JobShape array{
 *      uuid: string,
 *      displayName: string,
 *      job: string,
 *      maxTries: int,
 *      maxExceptions: int|null,
 *      failOnTimeout: bool,
 *      backoff: int|null,
 *      timeout: int|null,
 *      retryUntil: int|null,
 *      data: array{
 *          commandName: string,
 *          command: string
 *      },
 *      internal?: array{
 *          attempts: int,
 *          exceptions?: int,
 *          errored?: bool,
 *          queue?: string,
 *          connection?: ?string
 *      }
 *  }
 * @phpstan-type JobBeforeDispatch object{
 *     queue: UnitEnum|string|null
 * }&\stdClass
 */
class CloudTasksJob extends LaravelJob implements JobContract
{
    protected $container;

    private CloudTasksQueue $driver;

    /**
     * @var JobShape
     */
    public array $job;

    protected $connectionName;

    protected $queue;

    private bool $throwsWhenReleaseFails = false;

    /**
     * @param  JobShape  $job
     */
    public function __construct(
        Container $container,
        CloudTasksQueue $driver,
        array $job,
        string $connectionName,
        string $queue)
    {
        $this->container = $container;
        $this->driver = $driver;
        $this->job = $job;
        $this->connectionName = $connectionName;
        $this->queue = $queue;
    }

    public function getJobId(): string
    {
        return $this->uuid() ?? throw new Exception;
    }

    /**
     * @throws JsonException
     */
    public function getRawBody(): string
    {
        return json_encode($this->job);
    }

    public function attempts(): int
    {
        return $this->job['internal']['attempts'] ?? 0;
    }

    public function setAttempts(int $attempts): void
    {
        $this->job['internal']['attempts'] = $attempts;
    }

    public function exceptions(): int
    {
        return $this->job['internal']['exceptions'] ?? 0;
    }

    public function setExceptions(int $exceptions): void
    {
        $this->job['internal']['exceptions'] = $exceptions;
    }

    public function release($delay = 0): void
    {
        $delay = $this->secondsUntil($delay);

        parent::release($delay);

        $this->releaseOnDriver($delay);

        if ($this->hasFailed()) {
            return;
        }

        if (! data_get($this->job, 'internal.errored')) {
            event(new JobReleased($this->getConnectionName(), $this, $delay));
        }
    }

    public function throwWhenReleaseFails(bool $throws = true): void
    {
        $this->throwsWhenReleaseFails = $throws;
    }

    private function releaseOnDriver(int $delay): void
    {
        try {
            $this->driver->release($this, $delay);
        } catch (Throwable $e) {
            $this->fail($failure = CouldNotReleaseJob::because($e));

            throw_if($this->throwsWhenReleaseFails, $failure);
        }
    }
}

<?php

declare(strict_types=1);

namespace Stackkit\LaravelGoogleCloudTasksQueue;

use Closure;
use Throwable;
use Illuminate\Support\Traits\ForwardsCalls;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Symfony\Component\ErrorHandler\Error\FatalError;

/**
 * @internal
 */
class FatalErrorHandler implements ExceptionHandler
{
    use ForwardsCalls;

    /**
     * @param  Closure(FatalError): mixed  $onFatalError
     */
    public function __construct(
        private readonly ExceptionHandler $handler,
        private readonly Closure $onFatalError,
    ) {
        //
    }

    public function report(Throwable $e)
    {
        // The error report of the app can throw, or the app can stop it. We ignore the outcome and
        // always handle the crash ourselves below, because a crashed job still has to be failed
        // or released. Or else Google sends the job again forever and never counts the tries.
        rescue(fn () => $this->handler->report($e), report: false);

        if ($e instanceof FatalError) {
            ($this->onFatalError)($e);
        }
    }

    public function shouldReport(Throwable $e)
    {
        return $this->handler->shouldReport($e);
    }

    public function render($request, Throwable $e)
    {
        // Google sends a task again when it gets an error status. The job is already failed
        // or released by now, and a released job already has its own new task. We answer
        // with an empty 204, because with an error Google will run the same job again.
        return response()->noContent();
    }

    public function renderForConsole($output, Throwable $e)
    {
        // We reported this crash, and the job is failed or released. Without
        // this check, Laravel prints the crash too, and the logs of Cloud
        // Run show a crashed command for a job that we already handled.
        if ($e instanceof FatalError) {
            return;
        }

        $this->handler->renderForConsole($output, $e);
    }

    /**
     * @param  string  $method
     * @param  array<int, mixed>  $parameters
     */
    public function __call($method, $parameters): mixed
    {
        return $this->forwardCallTo($this->handler, $method, $parameters);
    }
}

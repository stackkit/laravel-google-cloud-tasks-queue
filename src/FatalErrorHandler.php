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
        if (! $e instanceof FatalError) {
            $this->handler->report($e);

            return;
        }

        rescue(fn () => $this->handler->report($e), report: false);

        ($this->onFatalError)($e);
    }

    public function shouldReport(Throwable $e)
    {
        return $this->handler->shouldReport($e);
    }

    public function render($request, Throwable $e)
    {
        return $this->handler->render($request, $e);
    }

    public function renderForConsole($output, Throwable $e)
    {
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

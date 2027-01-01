<?php

declare(strict_types=1);

namespace Tests\Support;

use Throwable;
use Illuminate\Http\Response;
use Illuminate\Contracts\Debug\ExceptionHandler;

class CustomExceptionHandler implements ExceptionHandler
{
    public function report(Throwable $e): void
    {
        //
    }

    public function shouldReport(Throwable $e): bool
    {
        return true;
    }

    public function render($request, Throwable $e): Response
    {
        return new Response($e->getMessage(), 500);
    }

    public function renderForConsole($output, Throwable $e): void
    {
        $output->writeln($e->getMessage());
    }
}

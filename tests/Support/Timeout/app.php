<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Illuminate\Queue\Events\JobTimedOut;
use Tests\Support\CustomExceptionHandler;
use Orchestra\Testbench\Foundation\Application;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Symfony\Component\ErrorHandler\Error\FatalError;
use Stackkit\LaravelGoogleCloudTasksQueue\CloudTasksApi;
use Stackkit\LaravelGoogleCloudTasksQueue\CloudTasksApiFake;
use Stackkit\LaravelGoogleCloudTasksQueue\CloudTasksServiceProvider;

require __DIR__.'/../../../vendor/autoload.php';

$app = Application::create(options: ['extra' => ['providers' => [CloudTasksServiceProvider::class]]]);

config([
    'database.default' => 'testbench',
    'database.connections.testbench' => require __DIR__.'/../database.php',
    'queue.failed.driver' => 'database-uuids',
    'queue.failed.database' => 'testbench',
    'queue.default' => 'my-cloudtasks-connection',
    'queue.connections.my-cloudtasks-connection' => [
        'driver' => 'cloudtasks',
        'queue' => 'barbequeue',
        'project' => 'my-test-project',
        'location' => 'europe-west6',
        'handler' => 'https://docker.for.mac.localhost:8080',
        'service_account_email' => 'info@stackkit.io',
    ],
]);

CloudTasksApi::swap(new class extends CloudTasksApiFake
{
    public function exists(string $taskName): bool
    {
        return true;
    }
});

if (getenv('TIMEOUT_LOG')) {
    Event::listen(JobTimedOut::class, fn () => file_put_contents(getenv('TIMEOUT_LOG'), 'JobTimedOut', FILE_APPEND));
}

match (getenv('ERROR_REPORTS')) {
    'stopped' => $app->make(ExceptionHandler::class)->reportable(fn (Throwable $e) => false),
    'ignored' => $app->make(ExceptionHandler::class)->ignore(FatalError::class),
    'broken' => $app->make(ExceptionHandler::class)->reportable(fn (Throwable $e) => throw new RuntimeException('The report is broken')),
    'custom' => $app->instance(ExceptionHandler::class, new CustomExceptionHandler),
    default => null,
};

return $app;

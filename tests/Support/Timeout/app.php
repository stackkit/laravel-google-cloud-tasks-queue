<?php

declare(strict_types=1);

use Orchestra\Testbench\Foundation\Application;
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

return $app;

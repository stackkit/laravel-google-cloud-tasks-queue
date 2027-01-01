# From 6.0 to 6.1

## `TaskIncoming` listeners (Impact: medium)

A `TaskIncoming` listener can stop a job. Only these errors still do that:

- an HTTP error, such as `abort(403)`
- an `AuthorizationException`, such as from `Gate::authorize()`
- an `AuthenticationException`

With any other exception, the package now reports the error and runs the job. Before, every exception stopped it.

Does your listener guard the task handler with another exception? Use `abort()` instead:

```php
Event::listen(TaskIncoming::class, function () {
    $tenant = Tenant::find(request()->header('X-Tenant'));

    // Before
    throw_unless($tenant, new UnknownTenant);

    // After
    abort_unless($tenant, 403);
});
```

`findOrFail()` and `validate()` also throw another exception, so they do not stop the job any more.

# From 4.x to 5.x

The package drops support for Laravel 10 and adds support for Laravel 12.

## Configuration type strictness (Impact: low)

The package now uses `config()->string()` and `config()->array()` to enforce receiving the correct types from the Laravel configuration file.

This should not give any problems but you should verify the configuration settings.

There are no other breaking changes.

# From 3.x to 4.x

## Renamed environment names (Impact: high)

The following environment variables have been shortened:
- `STACKKIT_CLOUD_TASKS_PROJECT` → `CLOUD_TASKS_PROJECT`
- `STACKKIT_CLOUD_TASKS_LOCATION` → `CLOUD_TASKS_LOCATION`
- `STACKKIT_CLOUD_TASKS_QUEUE` → `CLOUD_TASKS_QUEUE`
- `STACKKIT_CLOUD_TASKS_HANDLER` → `CLOUD_TASKS_HANDLER`
- `STACKKIT_CLOUD_TASKS_SERVICE_EMAIL` → `CLOUD_TASKS_SERVICE_EMAIL`

The following environment variables have been renamed to be more consistent:

- `STACKKIT_APP_ENGINE_TASK` → `CLOUD_TASKS_APP_ENGINE_TASK`
- `STACKKIT_APP_ENGINE_SERVICE` → `CLOUD_TASKS_APP_ENGINE_SERVICE`

The following environment variable has been removed:
- `STACKKIT_CLOUD_TASKS_SIGNED_AUDIENCE`

## Removed dashboard (Impact: high)

The dashboard has been removed to keep the package minimal. A separate composer package might be created with an updated version of the dashboard.

## New configuration file (Impact: medium)

The configuration file has been updated to reflect the removed dashboard and to add new configurable options.

Please publish the new configuration file:

```shell
php artisan vendor:publish --tag=cloud-tasks --force
```

## Dispatch deadline (Impact: medium)

The `dispatch_deadline` has been removed from the task configuration. You may now use Laravel's timeout configuration to control the maximum execution time of a task.


# From 2.x to 3.x

PHP 7.2 and 7.3, and Laravel 5.x are no longer supported.

## Update handler URL (Impact: high)

The handler URL environment has been simplified. Please change it like this:

```dotenv
# Before
STACKKIT_CLOUD_TASKS_HANDLER=https://my-app/handle-task
# After
STACKKIT_CLOUD_TASKS_HANDLER=https://my-app
```

It's also allowed to remove this variable entirely in 3.x: The package will automatically use the application URL if the `STACKKIT_CLOUD_TASKS_HANDLER`
environment is not present. If you omit it, please ensure the [trusted proxy](https://laravel.com/docs/9.x/requests#configuring-trusted-proxies) have been configured
in your application. Otherwise, you might run into weird issues. :-)

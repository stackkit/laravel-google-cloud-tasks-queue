# Decisions

These rules are decided. Do not change them in a fix.

## For agents

- A fix that breaks a rule here is not a fix. Stop and ask.
- A bug needs a test that fails on `master`. A user must agree the test
  expects the right thing. Without such a test, the change is a choice. Add
  it to **Open questions** and stop.
- One PR fixes one issue. Found something else? Write a new issue draft. Do
  not add a commit for it.

## Rules

### 1. The package owns retries

A retry is a new task that `release()` creates. The handler always answers
200. The `cloud-tasks:work-job` command always exits 0.

Why: a 5xx or a failing exit makes Cloud Tasks or Cloud Run run the same
task again. The job then runs twice.

Source: comment in `TaskHandler::handle()` and in `WorkCloudRunJob`.

### 2. The package never deletes a task after success

Cloud Tasks deletes the task when the handler answers 200.

Source: comment in `CloudTasksJob::delete()`.

### 3. Attempts live in the payload

`internal.attempts` in the payload is the count. Sometimes the platform runs a
task again without being asked to, after a crash or when PHP runs out of
memory. That run counts as an attempt too.

Why: otherwise a job that keeps crashing never reaches its tries. It
disappears without `failed()` or a row in `failed_jobs`.

Source: PR #226 reads `CLOUD_RUN_TASK_ATTEMPT`. Over HTTP the handler reads
`X-CloudTasks-TaskRetryCount`, or `X-AppEngine-TaskRetryCount` on App Engine.

This is not rule 4. In rule 4 the release fails, but the package still runs.
It fails the job and answers 200. Here PHP dies before the package can do
anything.

A crash is handled in one of two ways, on purpose:

- A timeout leaves enough memory to handle the job. The fatal error handler
  in `Worker` fails or releases it, and the request answers 2xx (PR #228).
- Out of memory leaves only Laravel's 32 KB reserve, too little for a call to
  the API. The request answers 500, and the retry count does the counting.

Do not merge the two into one way.

Proof over HTTP, on commit `6ce3174`. A job with `$tries = 3` that runs out
of memory was sent twice to a real HTTP server. Both runs answered 500, and
both saw `attempts() = 1`. No row went into `failed_jobs`.

### 4. A failed release fails the job

If `release()` cannot create the new task, the job fails. `failed()` runs and
a row goes into `failed_jobs`. The task does not retry.

Why: a retry would break rule 1.

Accepted cost: a short error from Google, such as a quota error, sends the job
to `failed_jobs`. `queue:retry` brings it back.

A release more than 30 days ahead is a failed release too. Google refuses it,
and the job fails. The package does not cap the delay, so a job never runs
earlier than asked.

Listeners hear only that the job failed. `JobReleasedAfterException` does not
fire, because the job was never released. Laravel's own drivers do the same
(rule 5).

Source: PR #231, commit `30eaaed`. The maintainer confirmed it after PR #231
first answered 5xx in `eeb7360`.

### 5. Do what Laravel does

Laravel's own queue drivers are the reference, at the version in `vendor/`.
If Laravel does it, the package does it too, unless Cloud Tasks makes it
impossible.

### 6. Tasks already in a queue keep working

After an upgrade, a task created by the old version must still run. A new
payload key is optional. Without it, fall back to the old behaviour.

Source: PR #225.

### 7. Timeouts use `set_time_limit`, not `pcntl`

The handler runs inside an HTTP request, where `pcntl` alarms do not work.

Source: docblock on `Worker`.

### 8. An API error in the exists check answers 500

When `exists()` gets any API error except `NOT_FOUND`, the package reports
the error once and the handler answers 500. The job does not run. A task that
is really gone answers 404.

Why: the package could not check the task, and that is not the same as a gone
task. Cloud Tasks retries a 500 like any other answer that is not 2xx, so the
job behaves the same as after a 404. Only the status that Google sees is
different, and alerts on 5xx answers fire. Rule 10 allows it, because the
worker does not have the job yet.

Source: PR #230, commit `6396730`, `throw_unless` in
`CloudTasksApiConcrete::exists()`. The maintainer changed it from the 404 on
`master`.

### 9. Every platform retry counts as an attempt

A retry by Cloud Tasks or Cloud Run counts as an attempt, whatever caused
it. That includes a retry after an answer the package gave itself before the
job ran. These answers are the 404 or 500 of rule 8, a 422, and the HTTP or
auth error of a `TaskIncoming` listener (rule 16).

Why: Laravel counts every delivery, before the job runs (rule 5). The
`database` driver counts on pop in `DatabaseQueue::markJobAsReserved()`.
`redis` counts in its pop script, and SQS uses `ApproximateReceiveCount`.

This widens rule 3. Rule 3 counts a crash, and this rule counts every retry.

Source: PR #231, commit `e7c1084`, `TaskHandler::cloudTasksRetries()`. PR
#226 reads `CLOUD_RUN_TASK_ATTEMPT`.

### 10. Rule 1 starts when the worker has the job

Once the worker has the job, the handler answers 2xx, so 204 is allowed too.
The command exits 0. Before that, any status or exit code is allowed:

- 422 for a payload that is not JSON
- 404 for a gone task, and 500 when the check fails (rule 8)
- exit 1 without a task name or a readable payload

Why: before the worker has the job, the job has not run, so a platform retry
cannot run it twice. Rule 9 counts that retry as an attempt.

Source: `TaskHandler::handle()` and `WorkCloudRunJob::handle()` on `master`.
PR #228 answers 204 after a timeout.

### 11. The handler URL callback always gets the user's job

On push, release and `queue:retry`, the `configureHandlerUrlUsing` callback
gets the user's job. On release and `queue:retry` the package restores it
from `data.command`, decrypted when needed, with its models. It gets `null`
only when the payload has no command or the job cannot be restored.

Why: the README shows a typed callback, `fn (MyJob $job)`. That callback
throws when it gets a `CloudTasksJob` or `null`, and the job is lost.

This is the one place where the package loads models. PR #229 reads commands
with `allowed_classes => false`, and that stays for `IncomingTask`.

Source: PR #231, commit `27d4a44`, `CloudTasksQueue::commandIn()`.

### 12. The package names every task, with a random ID

Every push gets a new random task name, and so do release and
`queue:retry`. A job cannot choose its own Cloud Tasks task ID.

Why: Cloud Tasks rejects an ID it ran recently. A release with the same ID
would be rejected, and under rule 4 the job would fail.

Source: `CloudTasksQueue::taskName()` on `master`, and the test
`TaskHandlerTest::retried_jobs_get_a_new_name`. PR #163 lets a job set
`cloudTaskId`, so it breaks this rule.

### 13. An unknown connection falls back, and is reported

When the payload or the command names a connection that is not in
`queue.connections`, the package uses the next one, in this order:

1. the connection in the payload
2. the connection in the command
3. `queue.default`

It reports each unknown name once per task.

Why: a handler service may name its connection differently, or a connection
may be renamed while tasks wait (rule 6). The report keeps a wrong config
visible.

Source: PR #225, commit `1d5db10`, `IncomingTask::configured()` and
`ConnectionNotConfigured`.

### 14. `delete()` marks the job as deleted, and nothing more

`CloudTasksJob::delete()` sets Laravel's deleted flag. It does not call the
Cloud Tasks API, so rule 2 still holds.

Why: without the flag, three things go wrong. A job that deletes itself and
then throws is released. `failed()` runs twice on a timeout with
`$failOnTimeout`. A job deleted before it starts still runs, because
`Worker::process()` checks `isDeleted()`. Laravel's own drivers do none of
this (rule 5).

Source: PR #228, commit `7260ac8`. It removes the comment that rule 2 cites,
and the rule stands without it.

### 15. The `$maxExceptions` count lives in the payload

The package keeps the number of exceptions a job had in the payload, as
`internal.exceptions` next to `internal.attempts`. It does not use a cache.

Why: each attempt is a new request or a new container, maybe on another
server. A cache on one server, such as `array` or `file`, would start the
count at 0 again. Laravel uses the cache here. Rule 5 allows the difference,
because Cloud Tasks has no worker that keeps the cache between attempts.

Source: PR #227, commit `cdd68b5`, `Worker::markJobAsFailedIfWillExceedMaxExceptions()`.
Rule 3 keeps the attempt count in the payload the same way.

### 16. A `TaskIncoming` listener stops the job only with an HTTP or auth error

When a `TaskIncoming` listener throws an HTTP exception, such as
`abort(403)`, or Laravel's `AuthorizationException` or
`AuthenticationException`, the job does not run. The handler answers that
error's status: the HTTP status, 403 or 401. Any other exception is reported,
and the job runs.

Why: a listener that guards the endpoint with `Gate::authorize()` must still
stop the job. A listener that crashes for another reason must not block every
job.

Source: PR #229, `TaskHandler::announce()`. The maintainer added the auth
errors.

### 17. The package does not limit the size of an inline Cloud Run payload

Without `payload_disk`, the package sends the payload inline, whatever its
size. If Google rejects it, the error shows at dispatch.

Why: Google's docs do not say that the 32 KB limit for an environment
variable applies to a Cloud Run Job override, and no one saw Google reject
one. A check in the package could break dispatches that work today.

Source: issue #218. PR #226 first threw above 32768 bytes. The maintainer
dropped that check.

### 18. A pause that ends by itself fires `QueueResumed`

When a `pauseFor()` ends, the scheduler resumes the Cloud Tasks queue and
fires `QueueResumed`, the same as a resume by hand.

Why: the package resumes a real queue at Google, so listeners hear about it.
Laravel fires nothing when a pause ends, because it has no queue elsewhere to
resume. Rule 5 allows the difference.

Source: PR #227, `ExpiringPauses`.

## Open questions

None.

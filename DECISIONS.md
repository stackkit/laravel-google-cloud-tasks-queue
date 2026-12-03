# Decisions

These rules are decided. Do not change them in a fix.

## For agents

- A fix that breaks a rule here is not a fix. Stop and ask.
- A bug needs a test that fails on `master`. A user must agree the test
  expects the right thing. No such test? Then it is a choice: add it to
  **Open questions** and stop.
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

`internal.attempts` in the payload is the count. If the platform runs a task
again without being asked to (a crash, out of memory), that run counts as an
attempt too.

Why: otherwise a job that keeps crashing never reaches its tries. It
disappears without `failed()` or a row in `failed_jobs`.

Source: PR #226 reads `CLOUD_RUN_TASK_ATTEMPT`. Over HTTP the handler reads
`X-CloudTasks-TaskRetryCount` (or `X-AppEngine-TaskRetryCount`).

This is not rule 4. Rule 4 is a failed release: the package still runs, fails
the job and answers 200. Here PHP dies before the package can do anything.

Two crashes, two ways, on purpose:

- A timeout leaves enough memory to handle the job. The fatal error handler
  in `Worker` fails or releases it, and the request answers 2xx (PR #228).
- Out of memory leaves only Laravel's 32 KB reserve, too little for a call to
  the API. The request answers 500, and the retry count does the counting.

Do not merge the two into one way.

Proof over HTTP: a job with `$tries = 3` that runs out of memory, sent twice
to a real HTTP server on `master` (6ce3174). Both runs answered 500, and both
saw `attempts() = 1`. No row in `failed_jobs`.

### 4. A failed release fails the job

If `release()` cannot create the new task, the job fails: `failed()` runs and
a row goes into `failed_jobs`. The task does not retry.

Why: a retry would break rule 1.

Accepted cost: a short error from Google, such as a quota error, sends the job
to `failed_jobs`. `queue:retry` brings it back.

Source: PR #231, commit `30eaaed`. Confirmed by the maintainer, after PR #231
first answered 5xx (`eeb7360`).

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

When `exists()` gets any API error except `NOT_FOUND`, the error is reported
once and the handler answers 500. The job does not run. A task that is really
gone (`NOT_FOUND`) answers 404.

Why: the package could not check the task, which is not the same as a gone
task. Cloud Tasks retries a 500 like any non-2xx answer, so the behaviour is
the same as a 404; only the status Google sees differs, and 5xx alerts fire.
Rule 10 allows it, because the worker does not have the job yet.

Source: PR #230 (`6396730`, `throw_unless` in
`CloudTasksApiConcrete::exists()`). Changed by the maintainer from the 404 on
`master`.

### 9. Every platform retry counts as an attempt

A retry by Cloud Tasks or Cloud Run counts as an attempt, whatever caused
it. That includes a retry after an answer the package gave itself before the
job ran: the 404 or 500 of rule 8, a 422, or a 500 from a `TaskIncoming` listener.

Why: Laravel counts every delivery, before the job runs (rule 5). The
`database` driver counts on pop (`DatabaseQueue::markJobAsReserved()`),
`redis` in its pop script, and SQS uses `ApproximateReceiveCount`.

This widens rule 3: rule 3 counts a crash, this rule counts every retry.

Source: PR #231 (`e7c1084`, `TaskHandler::cloudTasksRetries()`) and PR #226
(`CLOUD_RUN_TASK_ATTEMPT`).

### 10. Rule 1 starts when the worker has the job

Once the worker has the job, the handler answers 2xx (not only 200) and the
command exits 0. Before that, any status or exit code is allowed: 422 for a
payload that is not JSON, 404 for a gone task and 500 when the check fails
(rule 8), an exit 1 without a
task name or a readable payload.

Why: before the worker has the job, the job has not run, so a platform retry
cannot run it twice. Rule 9 counts that retry as an attempt.

Source: `TaskHandler::handle()` and `WorkCloudRunJob::handle()` on `master`.
PR #228 answers 204 after a timeout.

### 11. The handler URL callback always gets the user's job

On push, release and `queue:retry`, the `configureHandlerUrlUsing` callback
gets the user's job. On release and `queue:retry` the package restores it
from `data.command`, decrypted when needed, with its models. It gets `null`
only when the payload has no command or the job cannot be restored.

Why: the README shows a typed callback, `fn (MyJob $job)`. It throws when it
gets a `CloudTasksJob` or `null`, and the job is lost (finding #2).

This is the one place where the package loads models. PR #229 reads commands
with `allowed_classes => false`; that stays for `IncomingTask`.

Source: PR #231 (`CloudTasksQueue::commandIn()`, `27d4a44`).

### 12. The package names every task, with a random ID

Every push gets a new random task name, release and `queue:retry` too. A job
cannot choose its own Cloud Tasks task ID.

Why: Cloud Tasks rejects an ID it ran recently. A release with the same ID
would be rejected, and under rule 4 the job would fail.

Source: `CloudTasksQueue::taskName()` on `master`, test
`TaskHandlerTest::retried_jobs_get_a_new_name`. PR #163 lets a job set
`cloudTaskId`: it breaks this rule.

### 13. An unknown connection falls back, and is reported

When the payload or the command names a connection that is not in
`queue.connections`, the package uses the next one: the payload, then the
command, then `queue.default`. It reports the unknown name.

Why: a handler service may name its connection differently, or a connection
may be renamed while tasks wait (rule 6). The report keeps a wrong config
visible.

Source: PR #225 (`0c9dc1e`, `IncomingTask::configured()`) falls back without
a report: it needs the report. PR #229's description says such a name
"still gives an error": that text is wrong under this rule.

### 14. `delete()` marks the job as deleted, and nothing more

`CloudTasksJob::delete()` sets Laravel's deleted flag. It does not call the
Cloud Tasks API, so rule 2 still holds.

Why: without the flag, a job that deletes itself and then throws is
released (finding #10), `failed()` runs twice on a timeout with
`$failOnTimeout` (finding #4), and a job deleted before it starts still runs
(`Worker::process()` checks `isDeleted()`). Laravel's own drivers do none of
this (rule 5).

Source: PR #228 (`7260ac8`). It removes the comment that rule 2 cites; the
rule stands without it.

### 15. The `$maxExceptions` count lives in the payload

The number of exceptions a job had is kept in the payload, next to
`internal.attempts`, not in a cache.

Why: each attempt is a new request or a new container, maybe on another
server. A per-server cache (`array`, `file`) would start the count at 0
again. This differs from Laravel, which uses the cache: rule 5 allows that,
because Cloud Tasks has no worker that keeps the cache between attempts.

Source: rule 3 keeps the attempt count in the payload the same way. PR #227
(`661a3e5`) uses the default cache store: it breaks this rule.

## Open questions

None.

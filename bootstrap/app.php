<?php

use App\Exceptions\ApiCodeException;
use App\Exceptions\Auth\AccountLockedException;
use App\Exceptions\Auth\FollowUpEndedException;
use App\Http\Middleware\EnforceMinimumAppVersion;
use App\Http\Middleware\EnsureConsentAccepted;
use App\Http\Middleware\EnsureEmailVerified;
use App\Http\Middleware\EnsureFollowUpActive;
use App\Http\Middleware\JwtAuthenticate;
use App\Http\Middleware\RunOverdueScheduledTasks;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Sentry\Laravel\Integration;
use Spatie\Permission\Middleware\PermissionMiddleware;
use Spatie\Permission\Middleware\RoleMiddleware;
use Spatie\Permission\Middleware\RoleOrPermissionMiddleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withSchedule(function (Schedule $schedule): void {
        // The bulk jobs (those that notify or check every patient) never run twice at once. The lock
        // expires after this many minutes on its own: without an expiry a run that was killed (a
        // deploy, a container restart) would leave its lock behind for 24 hours and skip tomorrow's run.
        $bulkLockMinutes = 30;

        // S5-01 / FR-20. First scheduled job in this project — Taqat
        // (production) needs its own cron entry running
        // `php artisan schedule:run` every minute for this to actually
        // fire; Laravel's scheduler does nothing on its own without one.
        $schedule->command('alerts:evaluate')->dailyAt('06:00')->timezone(config('scheduling.timezone'))->withoutOverlapping($bulkLockMinutes);

        // S5-06 / FR-22. 20:00 is a placeholder, not a documented time —
        // late enough that most of a client's day is behind them (so
        // "hasn't logged today" is a meaningful signal, not a nag at
        // breakfast), early enough to still leave time to log before
        // midnight resets the "today" the reminder is about.
        // X-01: every 15 minutes; the command picks the patients whose own clock just passed 20:00.
        $schedule->command('notifications:send-log-reminders')->everyFifteenMinutes()->withoutOverlapping($bulkLockMinutes);

        // S5-04 / FR-21. Monday morning, summarising the week that just
        // closed (Mon-Sun) so every log for it has already landed.
        $schedule->command('ai-summaries:generate-weekly')->weeklyOn(1, '07:00')->timezone(config('scheduling.timezone'))->withoutOverlapping($bulkLockMinutes);

        // Phase 1, B4. 09:00 clinic time: measurement reminders on the due date
        // and the 3-days-overdue alert.
        // X-01: every 15 minutes; from 09:00 on each patient's own clock.
        $schedule->command('measurements:remind')->everyFifteenMinutes()->withoutOverlapping($bulkLockMinutes);

        // Phase 2, A4. 09:00 clinic time: opens due periodic check-ins and expires old ones.
        $schedule->command('checkins:open')->everyFifteenMinutes()->withoutOverlapping($bulkLockMinutes);

        // Daily: AI usage rows older than 13 months.
        $schedule->command('ai-usage:prune')->dailyAt('04:00')->timezone(config('scheduling.timezone'));

        // Encrypted off-site database backup to Telegram. Not one of SelfScheduler's request-driven
        // catch-up tasks: a dump must not start inside an API request, so it needs the real cron.
        $schedule->command('db:backup')->dailyAt('03:15')->timezone('Asia/Hebron')->withoutOverlapping(60)->onOneServer();

        // Phase 4, A5. Daily: removes the files of reports deleted more than 30 days ago.
        $schedule->command('reports:purge')->dailyAt('03:30')->timezone(config('scheduling.timezone'));

        // BE-06. After the database backup: each medical report file not yet sent, encrypted with BACKUP_PASSPHRASE.
        $schedule->command('reports:backup')->dailyAt('03:45')->timezone('Asia/Hebron')->withoutOverlapping(60)->onOneServer();

        // Phase 3, B3. 07:30 clinic time: the morning push for patients with an active plan.
        // X-01: every 15 minutes; the command picks the patients whose own clock just passed 07:30.
        $schedule->command('morning:send')->everyFifteenMinutes()->withoutOverlapping($bulkLockMinutes);

        // LAST on purpose: `schedule:run` runs the due jobs in the order they are defined, so the pushes that
        // this minute's jobs above just queued are sent in the same run.
        //
        // Sends the queued push fan-outs (App\Jobs\SendPushNotifications) and any other queued job. Run from
        // this cron instead of a separate worker process: Dokku runs only the web process. In the
        // foreground, not runInBackground(): Dokku runs each cron entry in a one-off container that is
        // removed when `schedule:run` exits, which would kill a background worker and leave its lock
        // behind. It stops by itself when the queue is empty or after 50 s; the lock expiry heals a run
        // that was killed anyway.
        $schedule->command('queue:work database --stop-when-empty --max-time=50 --tries=3')
            ->everyMinute()
            ->withoutOverlapping(10);

        // The dated jobs above (not the queue worker) also run without this cron at all — any API
        // request that finds one overdue runs it after its response (see
        // RunOverdueScheduledTasks / SelfScheduler). The cron just makes
        // them fire exactly on time instead of on the next request.
    })
    ->withMiddleware(function (Middleware $middleware): void {
        // Wires the 'api' RateLimiter defined in AppServiceProvider::boot()
        // into every routes/api.php route — without this call, defining
        // the limiter alone has no effect (Laravel's api middleware group
        // has no throttle unless this is called; see that provider for why).
        $middleware->throttleApi();

        // MO-06: refuse a patient app older than the configured minimum. First
        // in the group so it runs before authentication.
        $middleware->api(prepend: [EnforceMinimumAppVersion::class]);

        // B1: which X-Forwarded-* headers to take from a trusted proxy (the
        // proxy list itself is config('trustedproxy.proxies'), from
        // TRUSTED_PROXIES). No AWS-ELB or prefix headers: Taqat sends neither.
        $middleware->trustProxies(headers: Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_HOST | Request::HEADER_X_FORWARDED_PORT | Request::HEADER_X_FORWARDED_PROTO);

        // Global, not the `api` group: route middleware is priority-sorted,
        // so on the api group this sat behind `jwt` and never ran for a
        // request that failed auth. Global also covers `/up` and anything
        // else that reaches the app.
        $middleware->append(RunOverdueScheduledTasks::class);

        $middleware->alias([
            'jwt' => JwtAuthenticate::class,
            'follow-up' => EnsureFollowUpActive::class,
            'email.verified' => EnsureEmailVerified::class,
            'consent' => EnsureConsentAccepted::class,
            // Not auto-registered by spatie/laravel-permission on this
            // Laravel version's array-config middleware system — see
            // Sprint 1's own custom `jwt` guard for why: there's no
            // "default auth middleware stack" for the package to hook
            // into automatically.
            'role' => RoleMiddleware::class,
            'permission' => PermissionMiddleware::class,
            'role_or_permission' => RoleOrPermissionMiddleware::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Reports to Sentry only when SENTRY_LARAVEL_DSN is set (a no-op otherwise).
        Integration::handles($exceptions);

        // Expected business answers (a 409, a locked account, an ended follow-up) are not errors: they
        // are not reported, so they neither flood Sentry nor carry anything about the patient.
        $exceptions->dontReport([ApiCodeException::class, AccountLockedException::class, FollowUpEndedException::class]);

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        $exceptions->render(function (AccountLockedException $e, Request $request) {
            return response()->json([
                'message' => $e->getMessage(),
                'locked_until' => $e->lockedUntil->toIso8601String(),
            ], 423);
        });

        $exceptions->render(function (ApiCodeException $e, Request $request) {
            return response()->json(
                ['message' => $e->getMessage(), 'code' => $e->errorCode, ...$e->extra] + ($e->errors ? ['errors' => $e->errors] : []),
                $e->status,
            );
        });

        $exceptions->render(function (FollowUpEndedException $e, Request $request) {
            return response()->json(['message' => $e->getMessage(), 'code' => 'follow_up_ended', ...$e->details], 403);
        });
    })->create();

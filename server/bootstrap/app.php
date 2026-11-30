<?php

use App\Http\Middleware\AuthenticateAgent;
use App\Http\Middleware\EnsureSetupComplete;
use App\Http\Middleware\InternalToken;
use App\Http\Middleware\RequireRole;
use App\Lms\Http\Middleware\EnsureStudentAttempt;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

$app = Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withBroadcasting(__DIR__.'/../routes/channels.php', ['middleware' => ['web', 'auth']])
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'agent' => AuthenticateAgent::class,
            'internal' => InternalToken::class,
            'lms.student' => EnsureStudentAttempt::class,
            'role' => RequireRole::class,
        ]);
        // Runs before route middleware (auth), so a fresh install always lands on the wizard.
        $middleware->appendToGroup('web', EnsureSetupComplete::class);
        $middleware->prependToPriorityList(AuthenticatesRequests::class,
            EnsureSetupComplete::class);
        // nginx (same Docker network) terminates TLS and forwards the client address.
        $middleware->trustProxies(at: ['127.0.0.1', '172.16.0.0/12', '10.0.0.0/8'], headers: Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PROTO);
        $middleware->redirectGuestsTo(fn () => route('login'));
        // LMS program text: leading indentation and trailing newlines are part of the value.
        // Editor events carry whitespace-only inserts and an empty document as they are: no trim, no '' -> null.
        $editorEvents = fn (Request $request) => $request->is('lms/attempts/*/events');
        $middleware->trimStrings(except: ['starter_code', 'stdin', 'expected_stdout', 'code',
            'test_cases.*.stdin', 'test_cases.*.expected_stdout', $editorEvents]);
        $middleware->convertEmptyStringsToNull(except: [$editorEvents]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();

// Native Windows CCC: WinSW has no env file, so services name the data folder that holds `.env` (DECISIONS #34).
if (is_string($dir = getenv('XG_ENV_DIR')) && $dir !== '') {
    $app->useEnvironmentPath($dir);
}

return $app;

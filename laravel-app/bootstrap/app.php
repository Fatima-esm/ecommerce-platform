<?php

use App\Http\Middleware\EnsureUserIsAdmin;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use App\Http\Middleware\PrometheusMetricsMiddleware;
use Illuminate\Http\Request;
use App\Http\Middleware\AddRequestId;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->statefulApi();
        $middleware->append(SecurityHeaders::class);
        $middleware->redirectGuestsTo(fn () => null);
        $middleware->alias(['admin' => EnsureUserIsAdmin::class,]);
        $middleware->append(PrometheusMetricsMiddleware::class);
        $middleware->append(AddRequestId::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(fn ($request, $e)  => $request->is('api/*') || $request->expectsJson());
        $exceptions->render(fn (Throwable $e, $request) => \App\Support\ApiErrors::fromThrowable($e));
    })->create();
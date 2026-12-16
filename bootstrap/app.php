<?php

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Modules\Core\Http\Middleware\EnsureActive;
use Modules\Core\Http\Middleware\LeavingUserLimits;
use Modules\Core\Http\Middleware\RequireTwoStep;
use Modules\Core\Security\TurnstileNotConfigured;
use Modules\Core\Settings\MissingPolicySetting;
use Modules\Register\Http\Middleware\WelcomeFirst;
use Modules\WorkHours\Obligations\NoPeriodBefore;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->appendToGroup('web', EnsureActive::class);
        $middleware->appendToGroup('web', RequireTwoStep::class);
        $middleware->appendToGroup('web', LeavingUserLimits::class);
        $middleware->appendToGroup('web', WelcomeFirst::class);
        //
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
        // A failed query's message holds its values, which may be a person's data (a removal, a name being
        // saved). The log gets the query without them, so a removed person does not live on in it (#76).
        $exceptions->report(function (QueryException $e) {
            Log::error('A database query failed', [
                'class' => $e::class,
                'code' => $e->getCode(),
                'sql' => $e->getSql(),
                'at' => $e->getFile().':'.$e->getLine(),
            ]);

            return false;
        });
        $exceptions->render(fn (MissingPolicySetting $e) => response()->view('core::errors.missing-setting', ['message' => $e->getMessage(), 'policyHint' => true], 503));
        $exceptions->render(fn (TurnstileNotConfigured $e) => response()->view('core::errors.missing-setting', ['message' => $e->getMessage(), 'heading' => 'Log-in is switched off'], 503));
        $exceptions->render(fn (NoPeriodBefore $e) => response()->view('core::errors.missing-setting', ['message' => $e->getMessage(), 'heading' => 'There is no work-hours period yet'], 503));
    })->create();

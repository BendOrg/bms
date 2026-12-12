<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Modules\Core\Http\Middleware\AuditorReadsOnly;
use Modules\Core\Http\Middleware\EnsureActive;
use Modules\Core\Http\Middleware\FormerResidentLimits;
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
        $middleware->appendToGroup('web', FormerResidentLimits::class);
        $middleware->appendToGroup('web', WelcomeFirst::class);
        $middleware->appendToGroup('web', AuditorReadsOnly::class);
        //
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
        $exceptions->render(fn (MissingPolicySetting $e) => response()->view('core::errors.missing-setting', ['message' => $e->getMessage(), 'policyHint' => true], 503));
        $exceptions->render(fn (TurnstileNotConfigured $e) => response()->view('core::errors.missing-setting', ['message' => $e->getMessage(), 'heading' => 'Log-in is switched off'], 503));
        $exceptions->render(fn (NoPeriodBefore $e) => response()->view('core::errors.missing-setting', ['message' => $e->getMessage(), 'heading' => 'There is no work-hours period yet'], 503));
    })->create();

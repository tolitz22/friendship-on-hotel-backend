<?php

use App\Http\Middleware\EnsureHotelMember;
use App\Http\Middleware\TrackApiRequest;
use App\Http\Middleware\EnsureActiveUser;
use App\Http\Middleware\EnsureHotelAdmin;
use App\Http\Middleware\EnsureHotelPermission;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Stateful API middleware applies only to trusted Sanctum first-party origins.
        // Existing bearer-token clients remain supported.
        $middleware->prepend(TrackApiRequest::class);
        $middleware->statefulApi();
        $middleware->alias([
            'hotel.member' => EnsureHotelMember::class,
            'active.user' => EnsureActiveUser::class,
            'hotel.admin' => EnsureHotelAdmin::class,
            'hotel.permission' => EnsureHotelPermission::class,
            'cashier.enabled' => \App\Http\Middleware\EnsureCashierShiftsEnabled::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Laravel's default JSON exception responses apply to API requests.
    })
    ->create();

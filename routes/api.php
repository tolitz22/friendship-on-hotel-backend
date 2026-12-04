<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;

// API v1 composition root. Domain files inherit the surrounding middleware and prefixes.
Route::prefix('v1')->group(function (): void {
    require __DIR__.'/api/health-integrations.php';
    require __DIR__.'/api/auth/public.php';

    // Guest-facing endpoints are deliberately separate from the staff API.
    Route::prefix('public')->group(function (): void {
        require __DIR__.'/api/public-booking.php';
    });

    Route::middleware(['auth:sanctum', \App\Http\Middleware\EnforceImpersonation::class, 'active.user'])->group(function (): void {
        require __DIR__.'/api/platform/impersonation.php';
        require __DIR__.'/api/auth/session.php';
        require __DIR__.'/api/platform/management.php';
        require __DIR__.'/api/auth/account.php';

        Route::prefix('hotels/{hotel}')->middleware('hotel.member')->group(function (): void {
            require __DIR__.'/api/hotel/push.php';
            require __DIR__.'/api/hotel/messaging.php';
            require __DIR__.'/api/hotel/catalog.php';
            require __DIR__.'/api/hotel/inventory-rates.php';
            require __DIR__.'/api/hotel/reports.php';
            require __DIR__.'/api/hotel/settings.php';
            require __DIR__.'/api/hotel/reservations.php';
            require __DIR__.'/api/hotel/finance.php';
            require __DIR__.'/api/hotel/reservation-policies.php';
            require __DIR__.'/api/hotel/housekeeping-maintenance.php';
            require __DIR__.'/api/hotel/guests.php';
            require __DIR__.'/api/hotel/readiness.php';
            require __DIR__.'/api/hotel/booking-operations.php';
            require __DIR__.'/api/hotel/approvals.php';
            require __DIR__.'/api/hotel/expenses-cashier.php';
            require __DIR__.'/api/hotel/occupancy-keycards.php';

            Route::middleware('hotel.admin')->group(function (): void {
                require __DIR__.'/api/hotel/admin/finance-close.php';
                require __DIR__.'/api/hotel/admin/occupancy.php';
                require __DIR__.'/api/hotel/admin/approvals-cashier.php';
                require __DIR__.'/api/hotel/admin/property-staff.php';
                require __DIR__.'/api/hotel/admin/public-profile.php';
                require __DIR__.'/api/hotel/admin/public-room-types.php';
                require __DIR__.'/api/hotel/admin/online-booking-settings.php';
                require __DIR__.'/api/hotel/admin/online-booking-preview.php';
                require __DIR__.'/api/hotel/admin/online-booking-requests.php';
                require __DIR__.'/api/hotel/admin/online-booking-payments.php';
                require __DIR__.'/api/hotel/admin/booking-channel-analytics.php';
                require __DIR__.'/api/hotel/admin/inventory-rates.php';
                require __DIR__.'/api/hotel/admin/finance-payments.php';
                require __DIR__.'/api/hotel/admin/reservation-corrections.php';
                require __DIR__.'/api/hotel/admin/catalog-readiness.php';
            });
        });
    });
});

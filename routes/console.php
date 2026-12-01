<?php

use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function (): void {
    $this->comment('Friendship On Hotel PMS');
})->purpose('Show the application name');

// A shared-database heartbeat runs even if push delivery is disabled.
\Illuminate\Support\Facades\Schedule::call(static function (): void {
    app(\App\Logging\PlatformHeartbeat::class)->record('scheduler', 'observed');
})->name('pms-platform-heartbeat')->everyMinute();

\Illuminate\Support\Facades\Schedule::command('pms:push-deliver')->everyMinute()->withoutOverlapping(10);

\Illuminate\Support\Facades\Schedule::command('pms:push-prune')->dailyAt('03:20')->withoutOverlapping(10);

Artisan::command('pms:online-holds-expire', function (): void {
    $count = app(\App\Domain\Reservations\OnlineBookingHoldService::class)->expire();
    $this->info('Expired online booking holds: '.$count);
})->purpose('Mark expired website holds for audit; inventory is released by time independently');

\Illuminate\Support\Facades\Schedule::command('pms:online-holds-expire')->everyMinute()->withoutOverlapping(10);

Artisan::command('pms:online-payments-reconcile', function (): void {
    $this->info('Reconciled sandbox sessions: '.app(\App\Domain\Reservations\OnlineBookingPaymentService::class)->sweep());
})->purpose('Reconcile and expire website sandbox payment sessions');
\Illuminate\Support\Facades\Schedule::command('pms:online-payments-reconcile')->everyMinute()->withoutOverlapping(10);

Artisan::command('pms:online-live-payments-reconcile', function (): void {
    $this->info('Live sessions reconciled: '.app(\App\Domain\Reservations\LiveGatewayPaymentService::class)->sweep());
})->purpose('Retrieve known live merchant sessions and preserve verified receipts');
\Illuminate\Support\Facades\Schedule::command('pms:online-live-payments-reconcile')->everyMinute()->withoutOverlapping(10);

Artisan::command('pms:online-live-events-process', function (): void {
    $this->info('Live event attempts: '.app(\App\Domain\Reservations\LiveGatewayWebhookService::class)->sweep());
})->purpose('Process authenticated live gateway notifications without posting journals');
\Illuminate\Support\Facades\Schedule::command('pms:online-live-events-process')->everyMinute()->withoutOverlapping(10);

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
Artisan::command('pms:multi-room-expire', function (): void {
    $this->info('Expired multi-room checkouts: '.app(\App\Domain\Reservations\WebsiteMultiRoomService::class)->expire());
})->purpose('Expire multi-room website holds and purge pending guest payload');
\Illuminate\Support\Facades\Schedule::command('pms:multi-room-expire')->everyMinute()->withoutOverlapping(10);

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

Artisan::command('pms:online-payment-readiness {--hotel=} {--json}', function (): int {
    $id=(string)$this->option('hotel');
    if(!preg_match('/^[1-9][0-9]*$/D',$id)||($hotel=\App\Models\Hotel::find($id))===null){$this->error('Supply an existing hotel ID with --hotel.');return 2;}
    $result=app(\App\Services\Finance\OnlinePaymentReleaseReadiness::class)->inspect($hotel);
    if($this->option('json'))$this->line(json_encode($result,JSON_THROW_ON_ERROR));
    else{
        $this->table(['Local check','Result'],array_map(fn($c)=>[$c['check'],$c['passed']?'PASS':'BLOCKED'],$result['checks']));
        $this->warn('Local checks only. This command does not verify provider acceptance or authorize production.');
    }
    return $result['localPreflightPassed']?0:1;
})->purpose('Read-only hotel-scoped online payment release preflight');

Artisan::command('pms:online-booking-emails', function (): void {
    $this->info('Confirmation email attempts: '.app(\App\Domain\Reservations\GuestConfirmationEmailService::class)->sweep());
})->purpose('Deliver queued guest booking confirmations and prune expired payloads');
\Illuminate\Support\Facades\Schedule::command('pms:online-booking-emails')->everyMinute()->withoutOverlapping(10);

Artisan::command('pms:guest-booking-lookup-codes',function():void {
    $this->info('Guest lookup mail attempts: '.app(\App\Domain\Reservations\GuestBookingLookupService::class)->sweep());
})->purpose('Deliver short-lived guest verification codes and prune expired challenges');
\Illuminate\Support\Facades\Schedule::command('pms:guest-booking-lookup-codes')->everyMinute()->withoutOverlapping(5);

Artisan::command('pms:online-analytics-prune', function (): void {
    $this->info('Pruned analytics sessions: '.app(\App\Domain\Reservations\OnlineBookingAnalyticsService::class)->prune());
})->purpose('Remove expired website analytics sessions and attribution links');
\Illuminate\Support\Facades\Schedule::command('pms:online-analytics-prune')->dailyAt('03:40')->withoutOverlapping(10);

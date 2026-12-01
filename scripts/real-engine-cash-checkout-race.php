<?php

declare(strict_types=1);

use App\Domain\Reservations\CashierShiftService;
use App\Domain\Reservations\ReservationStayLifecycleService;
use App\Models\Hotel;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

require dirname(__DIR__).'/vendor/autoload.php';
$app = require dirname(__DIR__).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$engine = DB::getDriverName();
if (! app()->environment('testing') || ! in_array($engine, ['mysql', 'pgsql'], true)
    || DB::connection()->getDatabaseName() !== 'friendship_on_hotel_test'
    || ! in_array(DB::connection()->getConfig('host'), ['127.0.0.1', 'localhost'], true)) {
    throw new RuntimeException('This probe requires the disposable loopback CI database.');
}
config([
    'financial_accounting.simplified_cashier_mode' => true,
    'financial_accounting.enable_verified_settlement' => true,
    'financial_accounting.enable_live_folio_tax' => false,
]);

if (($argv[1] ?? null) === 'worker') {
    [, , $operation, $hotelId, $actorId, $bookingId, $shiftId] = $argv;
    $hotel = Hotel::findOrFail((int) $hotelId);
    fwrite(STDOUT, "ready\n");
    fflush(STDOUT);
    if (trim((string) fgets(STDIN)) !== 'go') {
        exit(2);
    }
    try {
        $result = match ($operation) {
            'payment' => app(CashierShiftService::class)->receive($hotel, (int) $actorId, (int) $shiftId, (int) $bookingId, [
                'requestKey' => 'qa-checkout-race-cash', 'reference' => 'QA-CHECKOUT-RACE-CASH',
                'amountMinor' => 112000, 'cashTenderedMinor' => 120000, 'changeGivenMinor' => 8000,
            ])['replayed'] ? 'replayed' : 'posted',
            'checkout' => app(ReservationStayLifecycleService::class)->transition(
                $hotel, (int) $actorId, (int) $bookingId, 'check_out',
            )['status'],
        };
        fwrite(STDOUT, $result."\n");
    } catch (HttpExceptionInterface $error) {
        fwrite(STDOUT, 'http_'.$error->getStatusCode()."\n");
    }
    exit;
}

function runRace(string $operation, int $hotel, int $actor, int $booking, int $shift): array
{
    $workers = [];
    try {
        for ($index = 0; $index < 2; $index++) {
            $pipes = [];
            $command = [PHP_BINARY, __FILE__, 'worker', $operation, (string) $hotel, (string) $actor, (string) $booking, (string) $shift];
            $worker = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => STDERR], $pipes);
            if (! is_resource($worker)) {
                throw new RuntimeException('Could not start a race worker.');
            }
            $workers[] = [$worker, $pipes];
        }
        foreach ($workers as [, $pipes]) {
            if (trim((string) fgets($pipes[1])) !== 'ready') {
                throw new RuntimeException('A worker did not reach the start barrier.');
            }
        }
        foreach ($workers as [, $pipes]) {
            fwrite($pipes[0], "go\n");
            fflush($pipes[0]);
        }
        $outcomes = [];
        foreach ($workers as $index => [$worker, $pipes]) {
            fclose($pipes[0]);
            $outcome = trim((string) stream_get_contents($pipes[1]));
            fclose($pipes[1]);
            $exit = proc_close($worker);
            unset($workers[$index]);
            if ($exit !== 0 || $outcome === '') {
                throw new RuntimeException('A race worker failed to report an outcome, exit '.$exit.'.');
            }
            $outcomes[] = $outcome;
        }
        sort($outcomes);

        return $outcomes;
    } finally {
        foreach ($workers as [$worker, $pipes]) {
            foreach ($pipes as $pipe) {
                fclose($pipe);
            }
            proc_terminate($worker);
            proc_close($worker);
        }
    }
}

$hotel = Hotel::create(['name' => 'QA cash checkout race', 'timezone' => 'Asia/Manila', 'currency' => 'PHP']);
$actor = User::create(['name' => 'QA cashier', 'email' => 'qa-race-'.bin2hex(random_bytes(8)).'@example.test',
    'password' => bin2hex(random_bytes(24))]);
$hotel->memberships()->create(['user_id' => $actor->id, 'role' => 'front_desk']);
$type = $hotel->roomTypes()->create(['name' => 'QA Standard', 'max_occupancy' => 2]);
$room = $hotel->rooms()->create(['room_type_id' => $type->id, 'number' => 'QA-101']);
$arrival = now('Asia/Manila')->subDay()->toDateString();
$booking = DB::table('reservation_records')->insertGetId([
    'hotel_id' => $hotel->id, 'room_type_id' => $type->id, 'assigned_room_id' => $room->id,
    'reference' => 'QA-RACE-STAY', 'lifecycle_state' => 'checked_in',
    'check_in' => $arrival, 'check_out' => now('Asia/Manila')->toDateString(),
]);
$folio = DB::table('reservation_folios')->insertGetId([
    'hotel_id' => $hotel->id, 'reservation_record_id' => $booking, 'created_by' => $actor->id, 'currency' => 'PHP',
]);
DB::table('folio_entries')->insert([
    'hotel_id' => $hotel->id, 'folio_id' => $folio, 'entry_type' => 'room_night', 'description' => 'QA night',
    'stay_date' => $arrival, 'amount_minor' => 112000, 'actor_id' => $actor->id,
]);
$shift = (int) app(CashierShiftService::class)->open($hotel, $actor->id, 50000)['id'];

$payments = runRace('payment', $hotel->id, $actor->id, $booking, $shift);
$checkouts = runRace('checkout', $hotel->id, $actor->id, $booking, $shift);
$paymentRows = DB::table('folio_payment_records')->where('hotel_id', $hotel->id)->where('folio_id', $folio);
$receipts = DB::table('cashier_shift_receipts')->where('hotel_id', $hotel->id)->where('shift_id', $shift);
$turnover = DB::table('reservation_turnover_links')->where('hotel_id', $hotel->id)->where('reservation_record_id', $booking);
if ($payments !== ['posted', 'replayed'] || $checkouts !== ['checked_out', 'http_409']
    || $paymentRows->count() !== 1 || (int) $paymentRows->sum('amount_minor') !== 112000
    || $receipts->count() !== 1 || (int) $receipts->sum('amount_minor') !== 112000 || $turnover->count() !== 1
    || DB::table('simplified_cash_checkout_audits')->where('hotel_id', $hotel->id)->where('reservation_record_id', $booking)->count() !== 1
    || DB::table('reservation_records')->where('hotel_id', $hotel->id)->where('id', $booking)->value('lifecycle_state') !== 'checked_out') {
    throw new RuntimeException('Unexpected payment or checkout race outcomes: '.json_encode([$payments, $checkouts]));
}
echo "$engine: one cash payment, one replay, one checkout, one conflict, one linked turnover task.\n";

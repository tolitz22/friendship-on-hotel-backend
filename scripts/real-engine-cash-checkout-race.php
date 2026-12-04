<?php

declare(strict_types=1);

use App\Domain\Reservations\CashierShiftService;
use App\Domain\Reservations\NightAuditReviewService;
use App\Domain\Reservations\ReadinessEnforcementPolicyService;
use App\Domain\Reservations\ReservationStayLifecycleService;
use App\Domain\Reservations\RoomInventoryService;
use App\Domain\Reservations\RoomReadinessService;
use App\Http\Controllers\Api\FinancialBusinessDayController;
use App\Http\Controllers\Api\HousekeepingTaskController;
use App\Http\Controllers\Api\MaintenanceWorkOrderController;
use App\Http\Controllers\Api\NightAuditReviewController;
use App\Models\Hotel;
use App\Models\User;
use App\Services\Finance\FinancialBusinessDayCloseService;
use App\Services\Finance\FinancialJournalPostingService;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\TransientToken;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

require __DIR__.'/support/real-engine-race-bootstrap.php';

$engine = DB::getDriverName();
if (! app()->environment('testing') || ! in_array($engine, ['mysql', 'pgsql'], true)
    || DB::connection()->getDatabaseName() !== 'friendship_on_hotel_test'
    || ! in_array(DB::connection()->getConfig('host'), ['127.0.0.1', 'localhost'], true)) {
    throw new RuntimeException('This probe requires the disposable loopback CI database.');
}
config([
    'financial_accounting.cashier_shifts_enabled' => true,
    'financial_accounting.simplified_cashier_mode' => true,
    'financial_accounting.enable_verified_settlement' => true,
    'financial_accounting.enable_live_folio_tax' => false,
]);

if (($argv[1] ?? null) === 'worker') {
    [, , $operation, $hotelId, $actorId, $recordId, $parameter] = $argv;
    $hotel = Hotel::findOrFail((int) $hotelId);
    fwrite(STDOUT, "ready\n");
    fflush(STDOUT);
    if (trim((string) fgets(STDIN)) !== 'go') {
        exit(2);
    }
    $expectLockTimeout = str_starts_with($operation, 'blocked-');
    if ($expectLockTimeout) {
        $operation = substr($operation, strlen('blocked-'));
        DB::statement($engine === 'mysql' ? 'SET SESSION innodb_lock_wait_timeout = 1' : "SET lock_timeout TO '1000ms'");
    }
    try {
        $result = match ($operation) {
            'payment' => app(CashierShiftService::class)->receive($hotel, (int) $actorId, (int) $parameter, (int) $recordId, [
                'requestKey' => 'qa-checkout-race-cash-'.$recordId,
                'reference' => 'QA-CHECKOUT-RACE-CASH-'.$recordId,
                'amountMinor' => 112000, 'cashTenderedMinor' => 120000, 'changeGivenMinor' => 8000,
            ])['replayed'] ? 'replayed' : 'posted',
            'checkout' => app(ReservationStayLifecycleService::class)->transition(
                $hotel, (int) $actorId, (int) $recordId, 'check_out',
            )['status'],
            'checkin' => app(ReservationStayLifecycleService::class)->transition(
                $hotel, (int) $actorId, (int) $recordId, 'check_in',
            )['status'],
            'room-inspection' => recordRoomInspection($hotel, (int) $actorId, (int) $recordId)['inspection']['status'],
            'maintenance' => 'http_'.recordMaintenance($hotel, (int) $actorId, (int) $parameter),
            'cleaning', 'inspection' => raceHousekeeping($operation, $hotel, (int) $actorId, $recordId, (int) $parameter),
            'daily-close' => 'http_'.closeBusinessDate($hotel, (int) $actorId, $recordId),
        };
        fwrite(STDOUT, $result."\n");
    } catch (HttpExceptionInterface $error) {
        fwrite(STDOUT, 'http_'.$error->getStatusCode()."\n");
    } catch (ValidationException $error) {
        if ($operation !== 'daily-close' || ! isset($error->errors()['business_date'])) {
            throw $error;
        }
        fwrite(STDOUT, "http_422\n");
    } catch (QueryException $error) {
        $lockTimeout = $engine === 'pgsql' ? ($error->errorInfo[0] ?? null) === '55P03'
            : (int) ($error->errorInfo[1] ?? 0) === 1205;
        if (! $expectLockTimeout || ! $lockTimeout
            || ! preg_match('/\bhotels\b.*\bfor update\b/i', $error->getSql())) {
            throw $error;
        }
        fwrite(STDOUT, "lock_timeout\n");
    }
    exit;
}

function recordMaintenance(Hotel $hotel, int $actor, int $room): int
{
    return app(MaintenanceWorkOrderController::class)->store(staffRequest(User::findOrFail($actor), [
        'roomId' => $room, 'title' => 'Synthetic safety restriction',
        'description' => 'Room requires maintenance before its next arrival.',
        'priority' => 'urgent', 'affectsRoom' => true,
    ]), $hotel)->getStatusCode();
}

function recordRoomInspection(Hotel $hotel, int $actor, int $room): array
{
    return app(RoomReadinessService::class)->inspect($hotel, $room, $actor, [
        'cleaningVerified' => true, 'safetyVerified' => true, 'amenitiesVerified' => true,
        'note' => 'Synthetic room inspection completed.',
    ]);
}

function staffRequest(User $user, array $payload): Request
{
    $request = Request::create('/', 'PATCH', $payload);
    $request->setUserResolver(static fn (): User => $user->withAccessToken(new TransientToken()));

    return $request;
}

function closeBusinessDate(Hotel $hotel, int $actor, string $compactDate): int
{
    $date = DateTimeImmutable::createFromFormat('!Ymd', $compactDate)->format('Y-m-d');
    return app(FinancialBusinessDayController::class)->close(
        staffRequest(User::findOrFail($actor), ['businessDate' => $date, 'acknowledged' => true]),
        $hotel,
        app(FinancialBusinessDayCloseService::class),
    )->getStatusCode();
}

function raceHousekeeping(string $operation, Hotel $hotel, int $actor, string $task, int $revision): string
{
    $controller = app(HousekeepingTaskController::class);
    $user = User::findOrFail($actor);
    if ($operation === 'inspection') {
        $response = $controller->inspect(staffRequest($user, [
            'expectedRevision' => $revision, 'cleaningVerified' => true,
            'safetyVerified' => true, 'amenitiesVerified' => true,
            'note' => 'Synthetic physical checks confirmed.',
        ]), $hotel, $task);
    } else {
        $checklist = $controller->show($hotel, $task)->getData(true)['data']['checklist'];
        $response = $controller->update(staffRequest($user, [
            'expectedRevision' => $revision, 'status' => 'done', 'checkedItems' => array_column($checklist, 'key'),
        ]), $hotel, $task);
    }

    return 'http_'.$response->getStatusCode();
}

function runRace(array $operations, int $hotel, int $actor, int $record, int $parameter, ?int $secondActor = null): array
{
    $workers = [];
    try {
        foreach ($operations as $index => $operation) {
            $pipes = [];
            $workerActor = $index === 0 ? $actor : ($secondActor ?? $actor);
            $command = [PHP_BINARY, __FILE__, 'worker', $operation, (string) $hotel, (string) $workerActor, (string) $record, (string) $parameter];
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

function createCheckedInStay(Hotel $hotel, int $actor, int $type, string $number): array
{
    $room = $hotel->rooms()->create(['room_type_id' => $type, 'number' => $number]);
    $today = now($hotel->timezone);
    $arrival = $today->copy()->subDay()->toDateString();
    $booking = DB::table('reservation_records')->insertGetId([
        'hotel_id' => $hotel->id, 'room_type_id' => $type, 'assigned_room_id' => $room->id,
        'reference' => 'QA-RACE-STAY-'.$number, 'lifecycle_state' => 'checked_in',
        'check_in' => $arrival, 'check_out' => $today->toDateString(),
    ]);
    $folio = DB::table('reservation_folios')->insertGetId([
        'hotel_id' => $hotel->id, 'reservation_record_id' => $booking, 'created_by' => $actor, 'currency' => 'PHP',
    ]);
    DB::table('folio_entries')->insert([
        'hotel_id' => $hotel->id, 'folio_id' => $folio, 'entry_type' => 'room_night', 'description' => 'QA night',
        'stay_date' => $arrival, 'amount_minor' => 112000, 'actor_id' => $actor,
    ]);

    return [$room->id, $booking, $folio];
}

function createArrival(Hotel $hotel, int $type, int $room): int
{
    $today = now($hotel->timezone);
    return DB::table('reservation_records')->insertGetId([
        'hotel_id' => $hotel->id, 'room_type_id' => $type, 'assigned_room_id' => $room,
        'reference' => 'QA-RACE-ARRIVAL-'.$room, 'lifecycle_state' => 'confirmed',
        'check_in' => $today->toDateString(), 'check_out' => $today->copy()->addDay()->toDateString(),
    ]);
}

function checkInEvents(Hotel $hotel, int $arrival): \Illuminate\Database\Query\Builder
{
    return DB::table('reservation_booking_events')->where('hotel_id', $hotel->id)
        ->where('reservation_record_id', $arrival)->where('event_type', 'check_in');
}

function expectHeldReadinessChange(Hotel $hotel, int $actor, string $operation, int $record, callable $change): void
{
    DB::transaction(static function () use ($hotel, $actor, $operation, $record, $change): void {
        $change();
        if (runRace(['blocked-'.$operation], $hotel->id, $actor, $record, 0) !== ['lock_timeout']) {
            throw new RuntimeException('The '.$operation.' worker did not wait for the uncommitted readiness change.');
        }
    });
    if (runRace([$operation], $hotel->id, $actor, $record, 0) !== ['http_409']) {
        throw new RuntimeException('The '.$operation.' worker did not reject the committed readiness blocker.');
    }
}

function checkHeldReadinessChange(Hotel $hotel, int $actor, int $arrival, callable $change): void
{
    expectHeldReadinessChange($hotel, $actor, 'checkin', $arrival, $change);
    $state = DB::table('reservation_records')->where('hotel_id', $hotel->id)->where('id', $arrival)->value('lifecycle_state');
    if ($state !== 'confirmed' || checkInEvents($hotel, $arrival)->exists()) {
        throw new RuntimeException('A blocked check-in must leave the booking confirmed without a lifecycle event.');
    }
}

$hotel = Hotel::create(['name' => 'QA cash checkout race', 'timezone' => 'Asia/Manila', 'currency' => 'PHP']);
$actor = User::create(['name' => 'QA cashier', 'email' => 'qa-race-'.bin2hex(random_bytes(8)).'@example.test',
    'password' => bin2hex(random_bytes(24))]);
$hotel->memberships()->create(['user_id' => $actor->id, 'role' => 'front_desk']);
$type = $hotel->roomTypes()->create(['name' => 'QA Standard', 'max_occupancy' => 2]);
[$room, $booking, $folio] = createCheckedInStay($hotel, $actor->id, $type->id, 'QA-101');
$shift = (int) app(CashierShiftService::class)->open($hotel, $actor->id, 50000)['id'];

$payments = runRace(['payment', 'payment'], $hotel->id, $actor->id, $booking, $shift);
$checkouts = runRace(['checkout', 'checkout'], $hotel->id, $actor->id, $booking, $shift);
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

[, $overlapBooking, $overlapFolio] = createCheckedInStay($hotel, $actor->id, $type->id, 'QA-102');
$overlap = runRace(['payment', 'checkout'], $hotel->id, $actor->id, $overlapBooking, $shift);
$overlapPayment = DB::table('folio_payment_records')->where('hotel_id', $hotel->id)->where('folio_id', $overlapFolio);
$overlapReceipt = (clone $receipts)->where('reservation_record_id', $overlapBooking)->sole();
$overlapAudit = DB::table('simplified_cash_checkout_audits')->where('hotel_id', $hotel->id)
    ->where('reservation_record_id', $overlapBooking);
$overlapTurnover = DB::table('reservation_turnover_links')->where('hotel_id', $hotel->id)
    ->where('reservation_record_id', $overlapBooking);
$overlapState = DB::table('reservation_records')->where('hotel_id', $hotel->id)->where('id', $overlapBooking);
if ($overlap === ['http_409', 'posted']) {
    if ($overlapAudit->exists() || $overlapTurnover->exists() || $overlapState->value('lifecycle_state') !== 'checked_in') {
        throw new RuntimeException('Checkout before payment left partial records.');
    }
    app(ReservationStayLifecycleService::class)->transition($hotel, $actor->id, $overlapBooking, 'check_out');
} elseif ($overlap !== ['checked_out', 'posted']) {
    throw new RuntimeException('Unexpected concurrent payment and checkout outcomes: '.json_encode($overlap));
}
$audit = $overlapAudit->sole();
$payment = $overlapPayment->sole();
$snapshot = json_decode($audit->receipt_snapshot, true, flags: JSON_THROW_ON_ERROR);
if ($overlapTurnover->count() !== 1 || $overlapState->value('lifecycle_state') !== 'checked_out'
    || (int) $payment->amount_minor !== 112000 || (int) $overlapReceipt->net_receipt_minor !== 112000
    || (int) $overlapReceipt->payment_id !== (int) $payment->id
    || (int) $audit->recorded_charges_minor !== 112000 || (int) $audit->net_cash_minor !== 112000
    || (int) $audit->receipt_count !== 1 || array_column($snapshot['receipts'], 'paymentId') !== [(string) $payment->id]
    || $receipts->count() !== 2 || (int) $receipts->sum('amount_minor') !== 224000) {
    throw new RuntimeException('Concurrent payment and checkout did not reconcile to one audited receipt per stay.');
}
echo "$engine: overlapping payment and checkout produced ".implode(', ', $overlap).", one audited receipt and one turnover task.\n";

$cleaner = User::create(['name' => 'QA housekeeper', 'email' => 'qa-race-'.bin2hex(random_bytes(8)).'@example.test',
    'password' => bin2hex(random_bytes(24))]);
$hotel->memberships()->create(['user_id' => $cleaner->id, 'role' => 'housekeeping']);
$task = (string) $turnover->value('housekeeping_task_id');
$housekeeping = app(HousekeepingTaskController::class);
$claimed = $housekeeping->claim(staffRequest($cleaner, ['expectedRevision' => 1]), $hotel, $task)->getData(true)['data'];
$started = $housekeeping->update(staffRequest($cleaner, [
    'expectedRevision' => $claimed['revision'], 'status' => 'in_progress',
]), $hotel, $task)->getData(true)['data'];
$competing = ['http_200', 'http_409'];
$cleaning = runRace(['cleaning', 'cleaning'], $hotel->id, $cleaner->id, (int) $task, $started['revision']);
$finished = $housekeeping->show($hotel, $task)->getData(true)['data'];
$readiness = app(RoomReadinessService::class);
if ($cleaning !== $competing || $finished['revision'] !== $started['revision'] + 1
    || $finished['status'] !== 'done' || ! $finished['pendingInspection']
    || $finished['completedBy'] !== (string) $cleaner->id || $readiness->show($hotel, $room)['advisoryReady']) {
    throw new RuntimeException('Unexpected cleaning race outcomes: '.json_encode($cleaning));
}
$inspections = runRace(['inspection', 'inspection'], $hotel->id, $cleaner->id, (int) $task, $finished['revision']);
$inspected = $housekeeping->show($hotel, $task)->getData(true)['data'];
if ($inspections !== $competing || $inspected['revision'] !== $finished['revision'] + 1 || $inspected['pendingInspection']
    || ! $readiness->show($hotel, $room)['advisoryReady']
    || DB::table('room_readiness_inspections')->where('hotel_id', $hotel->id)->where('room_id', $room)->count() !== 1) {
    throw new RuntimeException('Unexpected inspection race outcomes: '.json_encode($inspections));
}
echo "$engine: one cleaning completion, one conflict, one room inspection, one conflict.\n";

$manager = User::create(['name' => 'QA manager', 'email' => 'qa-race-'.bin2hex(random_bytes(8)).'@example.test',
    'password' => bin2hex(random_bytes(24))]);
$hotel->memberships()->create(['user_id' => $manager->id, 'role' => 'admin']);
app(ReadinessEnforcementPolicyService::class)->change($hotel, $manager->id, [
    'expectedRevision' => 0, 'enforceAtCheckIn' => true,
    'reason' => 'Enable readiness for this disposable race fixture only.',
]);
$arrival = createArrival($hotel, $type->id, $room);
$arrivalRace = runRace(['maintenance', 'checkin'], $hotel->id, $manager->id, $arrival, $room, $actor->id);
$workOrder = DB::table('maintenance_work_orders')->where('hotel_id', $hotel->id)->where('room_id', $room)->sole();
$expectedState = match ($arrivalRace) {
    ['checked_in', 'http_201'] => 'checked_in',
    ['http_201', 'http_409'] => 'confirmed',
    default => throw new RuntimeException('Unexpected check-in and maintenance results: '.json_encode($arrivalRace)),
};
$arrivalState = DB::table('reservation_records')->where('hotel_id', $hotel->id)->where('id', $arrival)->value('lifecycle_state');
$checkinEvents = checkInEvents($hotel, $arrival);
$roomStatus = $readiness->show($hotel, $room);
if ($arrivalState !== $expectedState || $checkinEvents->count() !== (int) ($expectedState === 'checked_in')
    || ($expectedState === 'checked_in' && (int) $checkinEvents->value('actor_id') !== $actor->id)
    || $workOrder->status !== 'open' || ! (bool) $workOrder->affects_room || (int) $workOrder->created_by !== $manager->id
    || ! $roomStatus['enforcedAtCheckIn'] || $roomStatus['advisoryReady']) {
    throw new RuntimeException('Check-in and maintenance results did not match the committed state.');
}
echo "$engine: competing check-in and room-impact maintenance produced ".implode(', ', $arrivalRace)."; state is $arrivalState.\n";

$maintainedRoom = $hotel->rooms()->create(['room_type_id' => $type->id, 'number' => 'QA-103']);
$ready = recordRoomInspection($hotel, $manager->id, $maintainedRoom->id);
if (! $ready['advisoryReady']) {
    throw new RuntimeException('The maintenance-first probe requires a ready room.');
}
$maintainedArrival = createArrival($hotel, $type->id, $maintainedRoom->id);
checkHeldReadinessChange($hotel, $actor->id, $maintainedArrival, static function () use ($hotel, $manager, $maintainedRoom): void {
    if (recordMaintenance($hotel, $manager->id, $maintainedRoom->id) !== 201) {
        throw new RuntimeException('The maintenance-first probe could not open the work order.');
    }
});
echo "$engine: holding new maintenance blocked concurrent check-in; a fresh attempt saw the restriction.\n";

$policy = app(ReadinessEnforcementPolicyService::class);
$policy->change($hotel, $manager->id, ['expectedRevision' => 1, 'enforceAtCheckIn' => false,
    'reason' => 'Start the synthetic opt-in contention scenario.']);
$uninspectedRoom = $hotel->rooms()->create(['room_type_id' => $type->id, 'number' => 'QA-104']);
$uninspectedArrival = createArrival($hotel, $type->id, $uninspectedRoom->id);
checkHeldReadinessChange($hotel, $actor->id, $uninspectedArrival, static function () use ($hotel, $manager, $policy): void {
    $policy->change($hotel, $manager->id, ['expectedRevision' => 2, 'enforceAtCheckIn' => true,
        'reason' => 'Test a concurrent synthetic readiness opt-in.']);
});
echo "$engine: holding readiness opt-in blocked concurrent check-in; a fresh attempt enforced the policy.\n";

$cleaningRoom = $hotel->rooms()->create(['room_type_id' => $type->id, 'number' => 'QA-105']);
if (! recordRoomInspection($hotel, $manager->id, $cleaningRoom->id)['advisoryReady']) {
    throw new RuntimeException('The housekeeping-first probe requires a ready room.');
}
$cleaningArrival = createArrival($hotel, $type->id, $cleaningRoom->id);
checkHeldReadinessChange($hotel, $actor->id, $cleaningArrival, static function () use ($hotel, $manager, $cleaningRoom): void {
    $posted = app(HousekeepingTaskController::class)->store(staffRequest($manager, [
        'roomId' => $cleaningRoom->id, 'type' => 'checkout_clean', 'note' => 'Synthetic cleaning was requested.',
    ]), $hotel);
    if ($posted->getStatusCode() !== 201) {
        throw new RuntimeException('Could not create the new housekeeping task.');
    }
});
echo "$engine: holding a new housekeeping task blocked check-in; the committed task invalidated prior readiness.\n";

$blockedRoom = $hotel->rooms()->create(['room_type_id' => $type->id, 'number' => 'QA-106']);
expectHeldReadinessChange($hotel, $cleaner->id, 'room-inspection', $blockedRoom->id,
    static function () use ($hotel, $manager, $blockedRoom): void {
        $today = now($hotel->timezone);
        app(RoomInventoryService::class)->block($hotel, $manager->id, [
            'roomId' => $blockedRoom->id, 'checkIn' => $today->toDateString(), 'checkOut' => $today->copy()->addDay()->toDateString(),
            'reason' => 'Synthetic dated repair restriction.',
        ]);
    });
if ($readiness->show($hotel, $blockedRoom->id)['inspection'] !== null) {
    throw new RuntimeException('The blocked room inspection must leave no approval.');
}
echo "$engine: holding a dated inventory block prevented a concurrent inspection and its retry.\n";

[$departingRoom, $departingBooking] = createCheckedInStay($hotel, $actor->id, $type->id, 'QA-107');
if (runRace(['payment'], $hotel->id, $actor->id, $departingBooking, $shift) !== ['posted']) {
    throw new RuntimeException('Could not fund the synthetic departure.');
}
expectHeldReadinessChange($hotel, $cleaner->id, 'room-inspection', $departingRoom,
    static function () use ($hotel, $actor, $departingBooking): void {
        app(ReservationStayLifecycleService::class)->transition($hotel, $actor->id, $departingBooking, 'check_out');
    });
if ($readiness->show($hotel, $departingRoom)['inspection'] !== null
    || DB::table('reservation_turnover_links')->where('hotel_id', $hotel->id)->where('reservation_record_id', $departingBooking)->count() !== 1) {
    throw new RuntimeException('The departure must retain exactly one turnover link and no new approval.');
}
echo "$engine: a checkout holding its turnover transaction blocked inspection; the committed unfinished task kept the room unready.\n";

$closingHotel = Hotel::create(['name' => 'QA concurrent Daily Closing', 'timezone' => 'Asia/Manila']);
$secondManager = User::create(['name' => 'QA close reviewer', 'email' => 'qa-close-'.bin2hex(random_bytes(8)).'@example.test',
    'password' => bin2hex(random_bytes(24))]);
foreach ([$manager, $secondManager] as $administrator) {
    $closingHotel->memberships()->create(['user_id' => $administrator->id, 'role' => 'admin']);
}
$closingDay = now($closingHotel->timezone)->subDay();
$closingDate = $closingDay->toDateString();
$initialized = app(FinancialBusinessDayController::class)->initialize(
    staffRequest($manager, ['businessDate' => $closingDate]), $closingHotel,
);
$reviewed = app(NightAuditReviewController::class)->store(staffRequest($manager, [
    'date' => $closingDate, 'decision' => 'clear', 'acknowledged' => true,
    'note' => 'Synthetic managers reviewed the prior date before racing the close.',
]), $closingHotel, app(NightAuditReviewService::class));
if ($initialized->getStatusCode() !== 201 || $reviewed->getStatusCode() !== 201) {
    throw new RuntimeException('Could not initialize and review the synthetic date for closing.');
}
app(FinancialJournalPostingService::class)->post(
    $closingHotel->id, 'qa-race-close-expense', 'expense', 'qa-race-close-expense', 'Synthetic close control',
    [
        ['account_code' => 'operating_expense', 'debit_minor' => 5000, 'credit_minor' => 0],
        ['account_code' => 'hotel_bank', 'debit_minor' => 0, 'credit_minor' => 5000],
    ],
    $manager->id,
);
$closeResults = runRace(['daily-close', 'daily-close'], $closingHotel->id, $manager->id,
    (int) $closingDay->format('Ymd'), 0, $secondManager->id);
$clock = DB::table('financial_business_clocks')->where('hotel_id', $closingHotel->id)->sole();
$close = DB::table('financial_day_closes')->where('hotel_id', $closingHotel->id)->sole();
$snapshot = json_decode($close->reconciliation_snapshot, true, flags: JSON_THROW_ON_ERROR);
if ($closeResults !== ['http_200', 'http_422'] || (int) $clock->version !== 1
    || $clock->business_date !== $closingDay->copy()->addDay()->toDateString()
    || $close->business_date !== $closingDate || $close->status !== 'completed'
    || ! in_array((int) $close->closed_by, [$manager->id, $secondManager->id], true)
    || $snapshot['journal_count'] !== 1 || $snapshot['line_count'] !== 2
    || $snapshot['debits_minor'] !== 5000 || $snapshot['credits_minor'] !== 5000
    || DB::table('financial_posting_journals')->where('hotel_id', $closingHotel->id)->count() !== 1) {
    throw new RuntimeException('Concurrent financial close did not preserve one exact close and balanced journal.');
}
echo "$engine: two managers raced Daily Closing; one close, one stale date, one version advance and one balanced journal.\n";

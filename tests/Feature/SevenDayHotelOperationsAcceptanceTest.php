<?php

declare(strict_types=1);

use App\Models\Hotel;
use App\Models\HotelMembership;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

it('closes seven consecutive synthetic Client Demo business dates through actual operational APIs', function (): void {
    // This is a disposable test database fixture, never a deployed Client Demo tenant.
    $first = CarbonImmutable::parse('2026-11-21 09:00:00', 'Asia/Manila');
    $this->travelTo($first);
    config([
        'financial_accounting.enable_verified_settlement' => true,
        'financial_accounting.enable_live_folio_tax' => true,
        'financial_accounting.simplified_cashier_mode' => false,
        'financial_accounting.enable_cash_variance_disposition' => true,
        'financial_accounting.enable_supplier_billing' => true,
        'financial_accounting.enable_employee_reimbursements' => true,
        'financial_accounting.enable_expense_posting' => true,
    ]);
    $hotel = Hotel::create(['name' => 'Client Demo - isolated seven-day acceptance', 'timezone' => 'Asia/Manila', 'currency' => 'PHP']);
    $other = Hotel::create(['name' => 'Tenant isolation sentinel', 'timezone' => 'Asia/Manila', 'currency' => 'PHP']);
    DB::table('hotels')->where('id', $hotel->id)->update(['require_independent_payment_review' => true]);
    $makeStaff = function (string $label, string $role) use ($hotel): User {
        $user = User::create(['name' => $label, 'email' => uniqid('week-', true).'@example.test', 'password' => 'SyntheticPassword123!']);
        HotelMembership::create(['hotel_id' => $hotel->id, 'user_id' => $user->id, 'role' => $role, 'is_active' => true]);
        return $user;
    };
    $admin = $makeStaff('Manager', 'admin');
    $reviewer = $makeStaff('Independent reviewer', 'admin');
    $desk = $makeStaff('Reception and cashier', 'front_desk');
    $cleaner = $makeStaff('Room attendant', 'housekeeping');
    $maintenance = $makeStaff('Maintenance', 'maintenance');
    $signIn = static function (User $user, array $abilities = ['hotel:read', 'hotel:write', 'booking:write']): void {
        Sanctum::actingAs($user, $abilities);
    };
    $signIn($admin);
    $base = '/api/v1/hotels/'.$hotel->id;
    $clock = $base.'/finance/business-day';
    $type = RoomType::create(['hotel_id' => $hotel->id, 'name' => 'Standard', 'max_occupancy' => 2]);
    $rooms = [];
    for ($i = 1; $i <= 8; $i++) {
        $rooms[$i] = Room::create(['hotel_id' => $hotel->id, 'room_type_id' => $type->id, 'number' => (string) (100 + $i)]);
    }
    $this->postJson($clock.'/initialize', ['businessDate' => $first->toDateString()])->assertCreated();
    $rate = $this->postJson($base.'/rate-plans', ['roomTypeId' => $type->id, 'name' => 'Week VAT inclusive', 'nightlyMinor' => 112000])
        ->assertCreated()->json('data.id');
    $policy = DB::table('financial_tax_policies')->insertGetId([
        'hotel_id' => $hotel->id, 'classification' => 'vat_standard', 'price_mode' => 'inclusive',
        'rate_bps' => 1200, 'effective_from' => $first->toDateString(), 'status' => 'approved',
        'approved_by' => $reviewer->id, 'approved_at' => now(),
    ]);
    $inspection = ['cleaningVerified' => true, 'safetyVerified' => true, 'amenitiesVerified' => true, 'note' => 'Synthetic physical readiness checks completed.'];
    $this->patchJson($base.'/readiness/enforcement-policy', ['expectedRevision' => 0, 'enforceAtCheckIn' => true, 'reason' => 'Seven day mandatory room readiness'])->assertOk();

    $guest = function (string $label) use ($signIn, $desk, $base): string {
        $signIn($desk, ['hotel:read','booking:write']);
        return $this->postJson($base.'/guests', ['firstName' => $label, 'lastName' => 'Synthetic'])->assertCreated()->json('data.id');
    };
    $arrive = function (string $id, Room $room, bool $checkIn = true) use ($signIn, $admin, $desk, $base, $inspection): void {
        $signIn($admin);
        $this->postJson($base.'/rooms/'.$room->id.'/readiness/inspections', $inspection)->assertCreated();
        $signIn($desk, ['hotel:read','booking:write']);
        $this->patchJson($base.'/bookings/'.$id.'/assign-room', ['roomId' => $room->id])->assertOk();
        if ($checkIn) {
            $this->postJson($base.'/bookings/'.$id.'/check-in')->assertOk()->assertJsonPath('data.status', 'checked_in');
        }
    };
    $booking = function (string $guestId, string $in, string $out, string $key) use ($base, $type, $rate): string {
        return $this->postJson($base.'/bookings', ['idempotencyKey' => $key, 'guestId' => $guestId, 'roomTypeId' => $type->id,
            'ratePlanId' => $rate, 'checkIn' => $in, 'checkOut' => $out])->assertCreated()->json('data.id');
    };
    $clean = function (string $task, Room $room) use ($signIn, $admin, $base, $inspection): void {
        $signIn($admin);
        $this->patchJson($base.'/housekeeping-tasks/'.$task, ['expectedRevision' => 1, 'status' => 'in_progress', 'note' => 'Synthetic cleaning started.'])->assertOk();
        $this->patchJson($base.'/housekeeping-tasks/'.$task, ['expectedRevision' => 2, 'status' => 'done', 'note' => 'Synthetic cleaning completed.'])->assertOk();
        $this->postJson($base.'/rooms/'.$room->id.'/readiness/inspections', $inspection)->assertCreated();
    };
    $settle = function (string $id, string $guestId) use ($signIn, $admin, $reviewer, $base, $hotel): void {
        $signIn($admin);
        $path = $base.'/bookings/'.$id;
        $folio = DB::table('reservation_folios')->where('hotel_id', $hotel->id)->where('reservation_record_id', $id)->first();
        $entries = DB::table('folio_entries')->where('hotel_id', $hotel->id)->where('folio_id', $folio->id)->where('entry_type', 'room_night')->orderBy('id')->get();
        $payment = $this->postJson($path.'/payment-records', ['requestKey' => 'week-bank-'.$id, 'method' => 'bank_transfer',
            'reference' => 'WEEK-BANK-'.$id, 'amountMinor' => (int) $entries->sum('amount_minor')])->assertCreated()->json('data.id');
        $review = ['decision' => 'confirm', 'note' => 'Synthetic bank deposit independently matched.'];
        $this->postJson($path.'/payment-records/'.$payment.'/review', $review)->assertForbidden();
        $signIn($reviewer);
        $this->postJson($path.'/payment-records/'.$payment.'/review', $review)->assertOk();
        $signIn($admin);
        $verification = $this->postJson($path.'/payment-records/'.$payment.'/verification', ['evidenceKind' => 'bank_statement',
            'evidenceReference' => 'WEEK-STMT-'.$id])->assertCreated()->json('data.id');
        $signIn($reviewer);
        $this->postJson($path.'/settlement-verifications/'.$verification.'/review', ['decision' => 'verify',
            'note' => 'Independently reviewed synthetic bank statement.'])->assertOk();
        foreach ($entries as $entry) {
            $allocation = ['requestKey' => 'week-allocation-'.$entry->id, 'payerKind' => 'guest', 'payerReference' => 'guest-'.$guestId,
                'folioEntryId' => $entry->id, 'amountMinor' => (int) $entry->amount_minor];
            $this->postJson($path.'/payment-records/'.$payment.'/allocations', $allocation)->assertCreated();
            $this->postJson($path.'/payment-records/'.$payment.'/allocations', $allocation)->assertOk()->assertJsonPath('data.replayed', true);
        }
        $this->getJson($path.'/settlement-statement')->assertOk()->assertJsonPath('data.remainingMinor', 0);
    };
    $depart = function (string $id, Room $room, bool $checkOut = true) use ($signIn, $admin, $base, $clean): void {
        $signIn($admin);
        $path = $base.'/bookings/'.$id;
        if ($checkOut) {
            $this->postJson($path.'/check-out')->assertOk()->assertJsonPath('data.status', 'checked_out');
        } else {
            $this->assertDatabaseHas('reservation_records', ['id' => $id, 'lifecycle_state' => 'checked_out']);
        }
        $this->postJson($path.'/settlement-signoff', ['acknowledged' => true])->assertOk();
        $this->getJson($path.'/settlement-statement')->assertOk()->assertJsonPath('data.signedSnapshotIntegrity', true);
        $task = $this->getJson($path.'/turnover')->assertOk()->assertJsonPath('data.task.roomId', (string) $room->id)->json('data.task.id');
        $clean($task, $room);
    };
    $mainGuest = $guest('Walk-in');
    $stay = $booking($mainGuest, '2026-11-21', '2026-11-23', 'week-walk-in-001');
    $arrive($stay, $rooms[1]);
    $departures = [];
    $group = null;
    $groupStays = [];
    $supplierBill = null;
    $claim = null;

    for ($day = 0; $day < 7; $day++) {
        $current = $first->addDays($day);
        $date = $current->toDateString();
        $this->travelTo($current);
        $signIn($admin);
        $this->getJson($clock)->assertOk()->assertJsonPath('data.businessDate', $date);

        if ($day === 1) {
            $this->postJson($base.'/rooms/'.$rooms[2]->id.'/readiness/inspections', $inspection)->assertCreated();
            $signIn($desk, ['hotel:read','booking:write']);
            $path = $base.'/bookings/'.$stay;
            $move = ['fromRoomId' => $rooms[1]->id, 'roomId' => $rooms[2]->id, 'guestMoved' => true, 'reason' => 'Synthetic air conditioner problem'];
            $task = $this->postJson($path.'/transfer-room', $move)->assertOk()->json('data.housekeepingTaskId');
            $this->postJson($path.'/transfer-room', $move)->assertStatus(409);
            $clean($task, $rooms[1]);
            $departures[] = [$stay, $rooms[2], $mainGuest];
        }
        if ($day === 2) {
            $a = $guest('Conference A');
            $b = $guest('Conference B');
            $groupPayload = ['idempotencyKey' => 'week-group-001', 'name' => 'Synthetic conference', 'contactName' => 'QA organizer',
                'checkIn' => $date, 'checkOut' => $current->addDay()->toDateString(), 'rooms' => [
                    ['guestId' => $a,'roomTypeId' => $type->id,'ratePlanId' => $rate],
                    ['guestId' => $b,'roomTypeId' => $type->id,'ratePlanId' => $rate],
                ]];
            $created = $this->postJson($base.'/group-reservations', $groupPayload)->assertCreated()->json('data');
            $group = $created['id'];
            $this->postJson($base.'/group-reservations', $groupPayload)->assertOk()->assertJsonPath('data.idempotentReplay', true);
            foreach ([$a, $b] as $index => $guestId) {
                $id = $created['rooms'][$index]['bookingId'];
                $room = $rooms[3 + $index];
                $arrive($id, $room, false);
                $groupStays[] = $id;
                $departures[] = [$id, $room, $guestId];
                if ($index === 0) {
                    $this->postJson($base.'/bookings/'.$id.'/check-in')->assertConflict();
                    $this->assertDatabaseHas('reservation_records', ['id' => $id, 'lifecycle_state' => 'confirmed']);
                }
            }
            $this->postJson($base.'/bookings/'.$groupStays[0].'/check-in')->assertOk();
            foreach ($groupStays as $id) {
                $this->assertDatabaseHas('reservation_records', ['id' => $id, 'lifecycle_state' => 'checked_in']);
            }
        }
        if ($day === 3) {
            $expense = ['requestKey' => 'week-direct-expense','payee' => 'Synthetic utility provider',
                'description' => 'Electricity','department' => 'utilities','category' => 'utilities',
                'serviceDate' => $date,'amountMinor' => 35000,'paymentSource' => 'hotel_bank','paymentReference' => 'WEEK-UTILITY-01'];
            $this->postJson($base.'/expenses', $expense)->assertCreated();
            $this->postJson($base.'/expenses', $expense)->assertOk()->assertJsonPath('data.replayed', true);
            $supplier = $this->postJson($base.'/suppliers', ['name' => 'Synthetic laundry', 'paymentTermsDays' => 0, 'isActive' => true])->assertCreated()->json('data.id');
            $invoice = ['requestKey' => 'week-supplier-invoice','supplierId' => $supplier,'invoiceReference' => 'WEEK-INV-01',
                'description' => 'Laundry services','department' => 'rooms','category' => 'laundry',
                'invoiceDate' => $date,'serviceDate' => $date,'dueDate' => $date,'amountMinor' => 480000];
            $supplierBill = $this->postJson($base.'/supplier-bills', $invoice)->assertCreated()->json('data.billId');
            $this->getJson($base.'/supplier-bills/aging')->assertOk()->assertJsonPath('data.outstandingMinor', 480000);
            $signIn($cleaner, ['hotel:read','reimbursement:submit']);
            $claim = $this->postJson($base.'/employee-reimbursements', [
                'requestKey' => 'week-employee-claim','merchant' => 'Supply shop','description' => 'Cleaning supplies',
                'department' => 'rooms','category' => 'supplies','receiptReference' => 'WEEK-RCPT-01',
                'serviceDate' => $date,'amountMinor' => 12000,
            ])->assertCreated()->json('data.claimId');
            $signIn($maintenance, ['hotel:read','reimbursement:submit']);
            $this->getJson($base.'/employee-reimbursements/'.$claim)->assertNotFound();
            $signIn($admin);
            $this->postJson($base.'/employee-reimbursements/'.$claim.'/decision', ['requestKey' => 'week-claim-approval',
                'decision' => 'approve','note' => 'Synthetic receipt checked'])->assertCreated();
        }
        if ($day === 4) {
            $shift = $this->postJson($base.'/cashier-shifts', ['openingFloatMinor' => 500000])->assertCreated()->json('data.id');
            $supplierPayment = ['requestKey' => 'week-supplier-pay','amountMinor' => 480000,'paymentSource' => 'hotel_bank','evidenceReference' => 'WEEK-SUPPLIER-BANK'];
            $this->postJson($base.'/supplier-bills/'.$supplierBill.'/payments', $supplierPayment)->assertCreated()->assertJsonPath('data.outstandingMinor', 0);
            $this->postJson($base.'/supplier-bills/'.$supplierBill.'/payments', $supplierPayment)->assertOk()->assertJsonPath('data.replayed', true);
            $this->postJson($base.'/employee-reimbursements/'.$claim.'/payments', ['requestKey' => 'week-claim-payment',
                'amountMinor' => 12000,'paymentSource' => 'cashier_drawer','shiftId' => $shift,'evidenceReference' => 'WEEK-EMP-DRAWER'])->assertCreated();
            $this->postJson($base.'/cashier-shifts/'.$shift.'/close', ['countedCashMinor' => 488000])->assertOk()
                ->assertJsonPath('data.expectedCashMinor', 488000)->assertJsonPath('data.status', 'reconciled');
            $this->getJson($base.'/supplier-bills/aging')->assertOk()->assertJsonPath('data.outstandingMinor', 0)->assertJsonPath('data.reconciled', true);
            expect(app(\App\Services\Finance\EmployeePayableReport::class)->report($hotel->id, $date)['outstandingMinor'])->toBe(0);
        }
        if ($day >= 5) {
            $signIn($admin);
            $count = $day === 5 ? 47500 : 51200;
            $treatment = $day === 5 ? 'shortage_expense' : 'overage_income';
            $shift = $this->postJson($base.'/cashier-shifts', ['openingFloatMinor' => 50000])->assertCreated()->json('data.id');
            $path = $base.'/cashier-shifts/'.$shift;
            $this->postJson($path.'/close', ['countedCashMinor' => $count])->assertOk()->assertJsonPath('data.status', 'submitted');
            $signIn($reviewer);
            $this->postJson($path.'/reconcile', ['decision' => 'flag', 'note' => 'Investigate synthetic physical variance'])->assertOk();
            $this->getJson($clock)->assertOk()->assertJsonPath('data.canClose', false);
            expect(app(\App\Services\Finance\FinancialBusinessDayCloseService::class)->pendingReviewBlockers($hotel->id))->toHaveKey('cashier_shifts');
            $signIn($admin);
            $recount = $this->postJson($path.'/recount', ['countedCashMinor' => $count,
                'evidenceReference' => 'WEEK-COUNT-'.$day, 'note' => 'Physical recount confirms synthetic difference'])->assertOk()->json('data.latestRecount.id');
            $input = ['recountId' => $recount, 'treatment' => $treatment, 'confirmed' => true, 'note' => 'Independent review confirms genuine physical count and accounting treatment.'];
            $this->postJson($path.'/approve-variance', $input)->assertForbidden();
            $signIn($reviewer);
            $this->postJson($path.'/approve-variance', $input)->assertOk()->assertJsonPath('data.status','reconciled')->assertJsonPath('data.varianceMinor', $count - 50000);
        }

        // Assess and recognize exactly the room-night charges earned on this business date.
        $entries = DB::table('folio_entries as e')->join('reservation_folios as f', 'f.id', '=', 'e.folio_id')
            ->where('e.hotel_id', $hotel->id)->where('f.hotel_id', $hotel->id)->where('e.entry_type', 'room_night')->whereDate('e.stay_date', $date)
            ->get(['e.id', 'f.reservation_record_id']);
        foreach ($entries as $entry) {
            $signIn($admin);
            $path = $base.'/bookings/'.$entry->reservation_record_id.'/folio-night-assessments';
            $id = $this->postJson($path, ['folioEntryId' => $entry->id,'taxPolicyId' => $policy,'benefitKind' => 'none','eligibleGrossMinor' => 0])
                ->assertCreated()->assertJsonPath('data.vatMinor', 12000)->json('data.id');
            $signIn($reviewer);
            $this->postJson($path.'/'.$id.'/approve', ['acknowledged' => true])->assertOk();
            $this->postJson($path.'/'.$id.'/recognize', ['acknowledged' => true])->assertOk();
        }
        foreach ($departures as [$id, $room, $guestId]) {
            $settle($id, $guestId);
        }
        $this->travelTo($current->addDay());
        $signIn($admin);
        $this->postJson($base.'/night-audit/review', ['date' => $date, 'decision' => 'clear','acknowledged' => true,
            'note' => 'Reviewed the synthetic room nights, drawer counts and evidence for this date.'])->assertCreated()->assertJsonPath('data.status','reviewed');
        $this->getJson($clock)->assertOk()->assertJsonPath('data.canClose', true);
        $close = ['businessDate' => $date,'acknowledged' => true];
        $this->postJson($clock.'/close', $close)->assertOk()->assertJsonPath('data.nextBusinessDate', $current->addDay()->toDateString());
        $this->postJson($clock.'/close', $close)->assertUnprocessable();
        foreach ($departures as [$id, $room, $guestId]) {
            $depart($id, $room, !in_array($id, array_slice($groupStays, 1), true));
        }
        $departures = [];
    }

    $signIn($admin);
    $this->getJson($clock)->assertOk()->assertJsonPath('data.businessDate', '2026-11-28')->assertJsonPath('data.version', 7);
    $this->assertDatabaseCount('financial_day_closes', 7);
    $this->assertDatabaseCount('reservation_room_transfers', 1);
    $this->assertDatabaseCount('folio_settlement_signoffs', 3);
    $this->assertDatabaseCount('financial_room_revenue_recognitions', 4);
    $this->assertDatabaseCount('reservation_turnover_links', 3);
    $this->getJson($base.'/group-reservations/'.$group)->assertOk()->assertJsonPath('data.operations.checkedOutCount', 2)
        ->assertJsonPath('data.rooms.0.status', 'checked_out')->assertJsonPath('data.rooms.1.status', 'checked_out');
    $this->assertDatabaseMissing('financial_business_clocks', ['hotel_id' => $other->id]);
    $this->assertDatabaseMissing('financial_posting_journals', ['hotel_id' => $other->id]);
    $lines = DB::table('financial_posting_lines')->whereIn('journal_id', DB::table('financial_posting_journals')->where('hotel_id', $hotel->id)->select('id'));
    expect((int) (clone $lines)->sum('debit_minor'))->toBe((int) (clone $lines)->sum('credit_minor'));
    expect((int) (clone $lines)->where('account_code', 'ROOM_REV')->sum('credit_minor'))->toBe(400000);
    expect(app(\App\Services\Finance\FinancialIntegrityDiagnostics::class)->report($hotel)['integrityValid'])->toBeTrue();
});

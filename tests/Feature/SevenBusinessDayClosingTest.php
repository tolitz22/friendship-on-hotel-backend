<?php

declare(strict_types=1);

use App\Models\Hotel;
use App\Models\HotelMembership;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

it('carries a paid stay, future reservation and drawer variances through seven consecutive API closes', function (): void {
    $restartOverHttp = getenv('FOH_QA_WEEK_HTTP_RECOVERY') === '1';
    if ($restartOverHttp) {
        expect(getenv('FOH_QA_LOCAL_WRITES'))->toBe('isolated-fixture')
            ->and(DB::connection()->getDatabaseName())->toBe('foh_qa_week_restart')
            ->and(DB::connection()->getConfig('host'))->toBe('127.0.0.1');
    }
    config([
        'booking.priced_amendments_enabled' => true,
        'booking.no_show_adjustments_enabled' => true,
        'financial_accounting.enable_cash_variance_disposition' => true,
        'financial_accounting.enable_live_folio_tax' => false,
        'financial_accounting.cashier_shifts_enabled' => true,
        'financial_accounting.simplified_cashier_mode' => true,
        'financial_accounting.enable_verified_settlement' => true,
        'financial_accounting.enable_expense_posting' => true,
        'financial_accounting.enable_expense_corrections' => true,
        'financial_accounting.enable_supplier_billing' => true,
        'financial_accounting.enable_employee_reimbursements' => true,
        'financial_accounting.enable_guest_deposit_posting' => true,
        'financial_accounting.enable_no_show_allocation_posting' => true,
        'financial_accounting.enable_no_show_refund_posting' => true,
        'financial_accounting.enable_no_show_closing_integrity' => true,
    ]);
    $start = new DateTimeImmutable('2026-12-01T10:00:00+08:00');
    $this->travelTo($start);
    $hotel = Hotel::create(['name' => 'Synthetic seven-day closing', 'timezone' => 'Asia/Manila']);
    DB::table('hotels')->where('id', $hotel->id)->update(['require_independent_payment_review' => true]);
    config(['booking.no_show_adjustments_hotel_ids' => (string) $hotel->id]);
    $staff = static function (string $role, string $account) use ($hotel): User {
        $user = User::create([
            'name' => 'Synthetic '.$role,
            'email' => 'seven-day-'.$account.'@example.test',
            'password' => 'unused-test-password',
        ]);
        HotelMembership::create(['hotel_id' => $hotel->id, 'user_id' => $user->id, 'role' => $role]);

        return $user;
    };
    $cashier = $staff('front_desk', 'cashier');
    $manager = $staff('admin', 'manager');
    $reviewer = $staff('admin', 'reviewer');
    $housekeeper = $staff('housekeeping', 'housekeeper');
    $base = '/api/v1/hotels/'.$hotel->id;
    $clock = $base.'/finance/business-day';
    $managerAbilities = ['hotel:read', 'hotel:write'];
    $cashierAbilities = ['hotel:read', 'booking:write'];
    $verifyDeposit = function (string $booking, string $reference, int $amount) use ($manager, $reviewer, $managerAbilities): string {
        Sanctum::actingAs($manager, $managerAbilities);
        $records = $booking.'/payment-records';
        $input = ['requestKey' => 'qa-seven-day-'.$reference, 'method' => 'bank_transfer',
            'reference' => $reference, 'amountMinor' => $amount];
        $payment = $this->postJson($records, $input)->assertCreated()->assertJsonPath('data.status', 'pending_review')->json('data.id');
        $this->postJson($records, $input)->assertOk()->assertJsonPath('data.replayed', true);
        $record = $records.'/'.$payment;
        Sanctum::actingAs($reviewer, $managerAbilities);
        $this->postJson($record.'/review', ['decision' => 'confirm', 'note' => 'Synthetic receipt reviewed.'])
            ->assertOk()->assertJsonPath('data.status', 'staff_confirmed');
        Sanctum::actingAs($manager, $managerAbilities);
        $verification = $this->postJson($record.'/verification', ['evidenceKind' => 'bank_statement', 'evidenceReference' => $reference])
            ->assertCreated()->assertJsonPath('data.status', 'pending')->json('data.id');
        Sanctum::actingAs($reviewer, $managerAbilities);
        $this->postJson($booking.'/settlement-verifications/'.$verification.'/review', [
            'decision' => 'verify', 'note' => 'Matched amount and reference on the synthetic bank statement.',
        ])->assertOk()->assertJsonPath('data.status', 'verified');
        Sanctum::actingAs($manager, $managerAbilities);

        return $payment;
    };

    Sanctum::actingAs($manager, $managerAbilities);
    $this->postJson($clock.'/initialize', ['businessDate' => '2026-12-01'])->assertCreated();
    $roomType = $this->postJson($base.'/room-types', ['name' => 'QA standard', 'maxOccupancy' => 2])
        ->assertCreated()->json('data.id');
    $room = $this->postJson($base.'/rooms', ['roomTypeId' => $roomType, 'number' => 'QA-101'])
        ->assertCreated()->json('data.id');
    $transferRoom = $this->postJson($base.'/rooms', ['roomTypeId' => $roomType, 'number' => 'QA-102'])
        ->assertCreated()->json('data.id');
    $groupRooms = [];
    foreach (['QA-103', 'QA-104'] as $number) {
        $groupRooms[] = $this->postJson($base.'/rooms', ['roomTypeId' => $roomType, 'number' => $number])
            ->assertCreated()->json('data.id');
    }
    $earlyRoom = $this->postJson($base.'/rooms', ['roomTypeId' => $roomType, 'number' => 'QA-105'])
        ->assertCreated()->json('data.id');
    $midStayRoom = $this->postJson($base.'/rooms', ['roomTypeId' => $roomType, 'number' => 'QA-106'])
        ->assertCreated()->json('data.id');
    $individualRoom = $this->postJson($base.'/rooms', ['roomTypeId' => $roomType, 'number' => 'QA-107'])
        ->assertCreated()->json('data.id');
    $physicalChecks = ['cleaningVerified' => true, 'safetyVerified' => true, 'amenitiesVerified' => true];
    $rate = $this->postJson($base.'/rate-plans', [
        'roomTypeId' => $roomType, 'nightlyMinor' => 112000, 'name' => 'QA nightly rate',
    ])->assertCreated()->json('data.id');
    $guest = $this->postJson($base.'/guests', ['firstName' => 'Synthetic', 'lastName' => 'Carry Forward'])
        ->assertCreated()->json('data.id');
    $pricing = ['guestId' => $guest, 'roomTypeId' => $roomType, 'ratePlanId' => $rate];
    $walkIn = $this->postJson($base.'/bookings', $pricing + [
        'idempotencyKey' => 'qa-seven-day-walk-in', 'checkIn' => '2026-12-01', 'checkOut' => '2026-12-02',
    ])->assertCreated()->json('data.id');
    $future = $this->postJson($base.'/bookings', $pricing + [
        'idempotencyKey' => 'qa-seven-day-future', 'checkIn' => '2026-12-09', 'checkOut' => '2026-12-11',
    ])->assertCreated()->json('data.id');
    $futureBooking = $base.'/bookings/'.$future;
    $futureDeposit = $verifyDeposit($futureBooking, 'QA-FUTURE-BANK', 80000);
    $this->postJson($futureBooking.'/cancel-priced-unpaid')->assertConflict();
    $noShow = $this->postJson($base.'/bookings', $pricing + [
        'idempotencyKey' => 'qa-seven-day-no-show', 'checkIn' => '2026-12-03', 'checkOut' => '2026-12-05',
    ])->assertCreated()->json('data.id');
    $stay = $base.'/bookings/'.$walkIn;
    $this->patchJson($stay.'/assign-room', ['roomId' => $room])->assertOk();
    $this->postJson($stay.'/check-in')->assertOk()->assertJsonPath('data.status', 'checked_in');
    $bills = $base.'/supplier-bills';
    $claims = $base.'/employee-reimbursements';
    $this->putJson($base.'/expenses/policy', ['routineLimitMinor' => 10000, 'reason' => 'Synthetic small expense limit.'])
        ->assertOk();

    $expectedDates = [];
    $individualBooking = null;
    $extendedBooking = null;
    $group = null;
    $groupBookings = [];
    $earlyBooking = null;
    $expenseId = null;
    foreach ([0, 0, 0, 0, -2500, 1200, 0] as $offset => $variance) {
        $day = $start->modify("+{$offset} days");
        $next = $day->modify('+1 day');
        $date = $day->format('Y-m-d');
        $expectedDates[] = $date;
        $this->travelTo($day);

        Sanctum::actingAs($cashier, $cashierAbilities);
        $shiftId = $this->postJson($base.'/cashier-shifts', ['openingFloatMinor' => 50000])
            ->assertCreated()->json('data.id');
        $shift = $base.'/cashier-shifts/'.$shiftId;
        $expectedCash = 50000;
        if ($offset === 1) {
            $this->postJson($stay.'/check-out')->assertConflict();
            $receipt = $shift.'/bookings/'.$walkIn.'/cash-receipts';
            $firstPayment = [
                'requestKey' => 'qa-seven-day-cash-partial', 'reference' => 'QA-CASH-PARTIAL',
                'amountMinor' => 40000, 'cashTenderedMinor' => 50000, 'changeGivenMinor' => 10000,
            ];
            $this->postJson($receipt, $firstPayment)->assertCreated()->assertJsonPath('data.status', 'staff_confirmed');
            $this->postJson($receipt, $firstPayment)->assertOk()->assertJsonPath('data.replayed', true);
            $this->postJson($stay.'/check-out')->assertConflict();
            $this->postJson($receipt, [
                'requestKey' => 'qa-seven-day-cash-remainder', 'reference' => 'QA-CASH-REMAINDER',
                'amountMinor' => 72000, 'cashTenderedMinor' => 75000, 'changeGivenMinor' => 3000,
            ])->assertCreated();
            $this->postJson($stay.'/check-out')->assertOk()->assertJsonPath('data.status', 'checked_out');
            $this->postJson($stay.'/check-out')->assertConflict();
            $turnover = $this->getJson($stay.'/turnover')->assertOk()
                ->assertJsonPath('data.task.roomId', $room)->json('data.task');
            $task = $base.'/housekeeping-tasks/'.$turnover['id'];
            Sanctum::actingAs($housekeeper, ['hotel:read']);
            $claimed = $this->postJson($task.'/claim', ['expectedRevision' => $turnover['revision']])
                ->assertOk()->json('data');
            $items = array_column($claimed['checklist'], 'key');
            $progress = $this->patchJson($task, [
                'expectedRevision' => $claimed['revision'], 'status' => 'in_progress', 'checkedItems' => [$items[0]],
            ])->assertOk()->json('data');
            $this->getJson($task)->assertOk()->assertJsonPath('data.checklist.0.checkedBy', (string) $housekeeper->id);
            $cleaned = $this->patchJson($task, [
                'expectedRevision' => $progress['revision'], 'status' => 'done', 'checkedItems' => $items,
            ])->assertOk()->json('data');
            $readiness = $base.'/rooms/'.$room.'/readiness';
            $this->getJson($readiness)->assertOk()->assertJsonPath('data.advisoryReady', false);
            $this->postJson($task.'/final-inspection', $physicalChecks + [
                'expectedRevision' => $cleaned['revision'],
                'note' => 'All three physical inspection checks confirmed by the submitting employee.',
            ])
                ->assertOk()->assertJsonPath('data.pendingInspection', false);
            $this->getJson($readiness)->assertOk()->assertJsonPath('data.advisoryReady', true);
            Sanctum::actingAs($cashier, $cashierAbilities);
            $individualGuest = $this->postJson($base.'/guests', ['firstName' => 'Synthetic', 'lastName' => 'Individual Arrival'])
                ->assertCreated()->json('data.id');
            $individualBooking = $this->postJson($base.'/bookings', array_replace($pricing, [
                'guestId' => $individualGuest, 'idempotencyKey' => 'qa-seven-day-individual-arrival',
                'checkIn' => $date, 'checkOut' => $next->format('Y-m-d'),
            ]))->assertCreated()->json('data.id');
            $individualStay = $base.'/bookings/'.$individualBooking;
            $manifest = $base.'/front-desk/manifest?date='.$date;
            $this->getJson($manifest.'&kind=arrivals')->assertOk()->assertJsonCount(1, 'data')
                ->assertJsonPath('data.0.id', $individualBooking)->assertJsonPath('data.0.status', 'confirmed');
            $this->patchJson($individualStay.'/assign-room', ['roomId' => $individualRoom])->assertOk();
            $this->postJson($individualStay.'/check-in')->assertOk()->assertJsonPath('data.status', 'checked_in');
            $this->getJson($manifest.'&kind=in_house')->assertOk()->assertJsonCount(1, 'data')
                ->assertJsonPath('data.0.id', $individualBooking)->assertJsonPath('data.0.assignedRoomId', $individualRoom);
            $expectedCash += 112000;
        }
        if ($offset === 2) {
            $individualStay = $base.'/bookings/'.$individualBooking;
            $this->getJson($base.'/front-desk/manifest?date='.$date.'&kind=departures')
                ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $individualBooking);
            $this->postJson($shift.'/bookings/'.$individualBooking.'/cash-receipts', [
                'requestKey' => 'qa-seven-day-individual-payment', 'reference' => 'QA-INDIVIDUAL-CASH',
                'amountMinor' => 112000, 'cashTenderedMinor' => 112000, 'changeGivenMinor' => 0,
            ])->assertCreated();
            $this->postJson($individualStay.'/check-out')->assertOk()->assertJsonPath('data.status', 'checked_out');
            $this->getJson($individualStay.'/turnover')->assertOk()->assertJsonPath('data.task.roomId', $individualRoom);
            $expectedCash += 112000;

            $extendedBooking = $this->postJson($base.'/bookings', $pricing + [
                'idempotencyKey' => 'qa-seven-day-extension-booking', 'checkIn' => $date, 'checkOut' => '2026-12-06',
            ])->assertCreated()->json('data.id');
            $extendedStay = $base.'/bookings/'.$extendedBooking;
            $this->patchJson($extendedStay.'/assign-room', ['roomId' => $room])->assertOk();
            $this->postJson($extendedStay.'/check-in')->assertOk();
            $extension = ['expectedCheckOut' => '2026-12-06', 'checkOut' => '2026-12-07'];
            $this->postJson($extendedStay.'/extend-stay', $extension)->assertOk()
                ->assertJsonPath('data.subtotalMinor', 112000)->assertJsonPath('data.saved', false);
            $this->postJson($extendedStay.'/extend-stay', $extension + ['expectedNightlyMinor' => 112000])
                ->assertOk()->assertJsonPath('data.saved', true);
            Sanctum::actingAs($manager, $managerAbilities);
            $this->postJson($base.'/rooms/'.$midStayRoom.'/readiness/inspections', $physicalChecks)->assertCreated();
            $dayThreeMove = [
                'fromRoomId' => $room, 'roomId' => $midStayRoom, 'guestMoved' => true,
                'reason' => 'Synthetic guest requested a room change after extending.',
            ];
            $moved = $this->postJson($extendedStay.'/transfer-room', $dayThreeMove)->assertOk()
                ->assertJsonPath('data.previousRoomId', $room)->assertJsonPath('data.roomId', $midStayRoom)->json('data');
            $this->postJson($extendedStay.'/transfer-room', $dayThreeMove)->assertConflict();
            $this->assertDatabaseHas('housekeeping_tasks', [
                'id' => $moved['housekeepingTaskId'], 'room_id' => $room, 'type' => 'checkout_clean',
            ]);
            Sanctum::actingAs($cashier, $cashierAbilities);
            $incidental = [
                'requestKey' => 'qa-seven-day-incidental', 'category' => 'Minibar',
                'description' => 'Synthetic minibar purchase', 'amountMinor' => 5000,
            ];
            $this->postJson($extendedStay.'/incidental-charges', $incidental)->assertCreated();
            $this->postJson($extendedStay.'/incidental-charges', $incidental)
                ->assertOk()->assertJsonPath('data.replayed', true);

            $partner = $this->postJson($base.'/guests', ['firstName' => 'Synthetic', 'lastName' => 'Group Guest'])
                ->assertCreated()->json('data.id');
            $groupInput = [
                'idempotencyKey' => 'qa-seven-day-group', 'name' => 'Synthetic group', 'contactName' => 'QA Group',
                'checkIn' => $date, 'checkOut' => '2026-12-07',
                'rooms' => [$pricing, array_replace($pricing, ['guestId' => $partner])],
            ];
            $groups = $base.'/group-reservations';
            $group = $this->postJson($groups, $groupInput)->assertCreated()
                ->assertJsonPath('data.roomCount', 2)->json('data.id');
            $this->postJson($groups, $groupInput)->assertOk()->assertJsonPath('data.id', $group)
                ->assertJsonPath('data.idempotentReplay', true);
            $groupBookings = array_column($this->getJson($groups.'/'.$group)->assertOk()->json('data.rooms'), 'bookingId');
            foreach ($groupBookings as $position => $booking) {
                $this->patchJson($base.'/bookings/'.$booking.'/assign-room', ['roomId' => $groupRooms[$position]])->assertOk();
            }
            $this->postJson($base.'/bookings/'.$groupBookings[0].'/check-in')->assertOk();
            $this->getJson($groups.'?status=fully_checked_in')->assertOk()->assertJsonPath('data.0.id', $group);
            foreach ($groupBookings as $booking) {
                $this->assertDatabaseHas('reservation_records', ['id' => $booking, 'lifecycle_state' => 'checked_in']);
            }

            $earlyGuest = $this->postJson($base.'/guests', ['firstName' => 'Synthetic', 'lastName' => 'Early Guest'])
                ->assertCreated()->json('data.id');
            $earlyBooking = $this->postJson($base.'/bookings', array_replace($pricing, [
                'guestId' => $earlyGuest, 'idempotencyKey' => 'qa-seven-day-early-arrival',
                'checkIn' => '2026-12-04', 'checkOut' => '2026-12-05',
            ]))->assertCreated()->json('data.id');
            $earlyStay = $base.'/bookings/'.$earlyBooking;
            $this->patchJson($earlyStay.'/assign-room', ['roomId' => $earlyRoom])->assertOk();
            $this->postJson($earlyStay.'/check-in')->assertConflict();
            $this->postJson($earlyStay.'/approval-requests', [
                'idempotencyKey' => 'qa-seven-day-early-request', 'action' => 'early_check_in',
                'reason' => 'Synthetic guest arrived one day early.',
            ])->assertConflict();
            Sanctum::actingAs($manager, $managerAbilities);
            $dates = ['checkIn' => $date, 'checkOut' => '2026-12-05'];
            $review = $this->postJson($earlyStay.'/dates/preview', $dates)->assertOk()
                ->assertJsonPath('data.originalRoomSubtotalMinor', 112000)
                ->assertJsonPath('data.proposedRoomSubtotalMinor', 224000)
                ->assertJsonPath('data.pricedSaveAvailable', true)->json('data.reviewFingerprint');
            $this->patchJson($earlyStay.'/dates', $dates + ['reviewFingerprint' => $review])
                ->assertOk()->assertJsonPath('data.saved', true);
            Sanctum::actingAs($cashier, $cashierAbilities);
            $this->postJson($earlyStay.'/check-in')->assertOk()->assertJsonPath('data.status', 'checked_in');
        }
        if ($offset === 3) {
            $this->postJson($base.'/bookings/'.$groupBookings[1].'/check-in')->assertConflict();
            $this->getJson($base.'/group-reservations?status=fully_checked_in')->assertOk()->assertJsonPath('data.0.id', $group);
            $credit = ['requestKey' => 'qa-seven-day-goodwill-credit', 'kind' => 'credit',
                'amountMinor' => 10000, 'reason' => 'Manager-approved synthetic goodwill discount.'];
            $this->postJson($futureBooking.'/folio-adjustments', $credit)->assertForbidden();
            Sanctum::actingAs($manager, $managerAbilities);
            $this->postJson($futureBooking.'/folio-adjustments', $credit)->assertCreated();
            $this->postJson($futureBooking.'/folio-adjustments', $credit)->assertOk()->assertJsonPath('data.replayed', true);
            $mistake = $this->postJson($futureBooking.'/payment-records', [
                'requestKey' => 'qa-seven-day-incorrect-deposit', 'method' => 'bank_transfer',
                'reference' => 'QA-REFERENCE-ENTERED-IN-ERROR', 'amountMinor' => 50000,
            ])->assertCreated()->json('data.id');
            $void = ['requestKey' => 'qa-seven-day-void-mistake', 'reason' => 'The synthetic bank reference was entered against the wrong reservation.'];
            $voidPath = $futureBooking.'/payment-records/'.$mistake.'/void';
            $this->postJson($voidPath, $void)->assertForbidden();
            Sanctum::actingAs($reviewer, $managerAbilities);
            $this->postJson($voidPath, $void)->assertCreated()->assertJsonPath('data.status', 'voided');
            $this->postJson($voidPath, $void)->assertOk()->assertJsonPath('data.replayed', true);
            $this->assertDatabaseHas('folio_payment_voids', [
                'hotel_id' => $hotel->id, 'payment_record_id' => $mistake,
                'voided_by' => $reviewer->id, 'original_status' => 'pending_review',
            ]);
            $ledger = $futureBooking.'/folio-ledger';
            $this->getJson($ledger)->assertOk()->assertJsonPath('data.summary.provisionalDifferenceMinor', 134000)
                ->assertJsonPath('data.summary.pendingReviewPaymentsMinor', 0)
                ->assertJsonPath('data.summary.staffConfirmedPaymentsMinor', 80000)
                ->assertJsonPath('data.summary.isSettled', false);

            $cancelled = $this->postJson($base.'/bookings', $pricing + [
                'idempotencyKey' => 'qa-seven-day-cancelled', 'checkIn' => '2026-12-09', 'checkOut' => '2026-12-10',
            ])->assertCreated()->json('data.id');
            $cancelPath = $base.'/bookings/'.$cancelled.'/cancel-priced-unpaid';
            $this->postJson($cancelPath)->assertOk()->assertJsonPath('data.status', 'cancelled')
                ->assertJsonPath('data.roomChargesReversedMinor', 112000)->assertJsonPath('data.refundIssued', false);
            $this->postJson($cancelPath)->assertConflict();
            $cancelledFolio = DB::table('reservation_folios')->where('hotel_id', $hotel->id)
                ->where('reservation_record_id', $cancelled)->value('id');
            expect((int) DB::table('folio_adjustments')->where('hotel_id', $hotel->id)
                ->where('folio_id', $cancelledFolio)->where('kind', 'credit')->sum('amount_minor'))->toBe(112000);
            $this->assertDatabaseMissing('folio_payment_records', ['hotel_id' => $hotel->id, 'folio_id' => $cancelledFolio]);

            $absentStay = $base.'/bookings/'.$noShow;
            $deposit = $verifyDeposit($absentStay, 'QA-NO-SHOW-BANK', 160000);
            $this->postJson($absentStay.'/cancel-priced-unpaid')->assertConflict();
            Sanctum::actingAs($cashier, $cashierAbilities);
            $this->postJson($absentStay.'/no-show')->assertOk()->assertJsonPath('data.status', 'no_show');
            Sanctum::actingAs($manager, $managerAbilities);
            $this->getJson($clock)->assertOk()->assertJsonPath('data.noShowIntegrity.integrityValid', false);
            $fee = $absentStay.'/no-show-financial-review';
            $fingerprint = $this->getJson($fee)->assertOk()->json('data.reviewFingerprint');
            $reviewId = $this->postJson($fee, [
                'reviewFingerprint' => $fingerprint, 'manualFeeMinor' => 100000,
                'reason' => 'Applied the fee documented in the synthetic booking agreement.',
            ])->assertCreated()->json('data.reviewId');
            $approval = ['taxClassification' => 'non_vat', 'taxBasis' => 'Synthetic non-VAT hotel for this accounting fixture.'];
            $this->postJson($fee.'/'.$reviewId.'/approve', $approval)->assertConflict();
            Sanctum::actingAs($reviewer, $managerAbilities);
            $this->postJson($fee.'/'.$reviewId.'/approve', $approval)->assertCreated();
            $recognize = $absentStay.'/no-show-deposits/'.$deposit.'/recognize';
            $journal = $this->postJson($recognize, ['acknowledged' => true])->assertOk()->json('data.journalId');
            $this->postJson($recognize, ['acknowledged' => true])->assertOk()->assertJsonPath('data.journalId', $journal);
            $this->postJson($absentStay.'/no-show-allocations/'.$deposit, [
                'requestKey' => 'qa-seven-day-no-show-retain', 'payerKind' => 'guest',
                'payerReference' => 'Synthetic Carry Forward', 'amountMinor' => 100000, 'acknowledged' => true,
            ])->assertCreated();
            Sanctum::actingAs($manager, $managerAbilities);
            $refund = $this->postJson($absentStay.'/refund-requests', [
                'requestKey' => 'qa-seven-day-no-show-refund', 'paymentRecordId' => $deposit,
                'amountMinor' => 60000, 'reason' => 'Return the excess synthetic deposit after fee allocation.',
            ])->assertCreated()->json('data.id');
            Sanctum::actingAs($reviewer, $managerAbilities);
            $refundPath = $absentStay.'/refund-requests/'.$refund;
            $this->postJson($refundPath.'/review', ['decision' => 'approve', 'note' => 'Independently reviewed the excess deposit.'])->assertOk();
            $evidence = $this->postJson($refundPath.'/disbursement-evidence', ['externalReference' => 'QA-SEVEN-DAY-REFUND'])
                ->assertCreated()->assertJsonPath('data.fundsSentByPms', false)->json('data.id');
            Sanctum::actingAs($manager, $managerAbilities);
            $this->postJson($absentStay.'/refund-disbursements/'.$evidence.'/review', [
                'decision' => 'verify', 'note' => 'Reviewed the synthetic bank refund reference.',
            ])->assertOk();
            $this->getJson($absentStay.'/no-show-ledger-reconciliation')->assertOk()
                ->assertJsonPath('data.reconciled', true)->assertJsonPath('data.settled', true)
                ->assertJsonPath('data.expectedBalances.receivableMinor', 0)
                ->assertJsonPath('data.expectedBalances.depositLiabilityMinor', 0);
            $this->getJson($clock)->assertOk()->assertJsonPath('data.noShowIntegrity.integrityValid', true);
            Sanctum::actingAs($cashier, $cashierAbilities);
        }
        if ($offset === 4) {
            $this->postJson($shift.'/bookings/'.$earlyBooking.'/cash-receipts', [
                'requestKey' => 'qa-seven-day-early-payment', 'reference' => 'QA-EARLY-CASH',
                'amountMinor' => 224000, 'cashTenderedMinor' => 224000, 'changeGivenMinor' => 0,
            ])->assertCreated();
            $this->postJson($base.'/bookings/'.$earlyBooking.'/check-out')->assertOk()->assertJsonPath('data.status', 'checked_out');
            $expectedCash += 224000;
            $expense = [
                'requestKey' => 'qa-seven-day-expense', 'payee' => 'QA supplies',
                'description' => 'Synthetic cleaning supplies', 'department' => 'rooms',
                'category' => 'cleaning_supplies', 'serviceDate' => $date, 'amountMinor' => 5000,
            ];
            $expenseId = $this->postJson($shift.'/expense-payouts', $expense)->assertCreated()->json('data.expenseId');
            $this->postJson($shift.'/expense-payouts', $expense)->assertOk()->assertJsonPath('data.replayed', true);
            $expectedCash -= 5000;

            Sanctum::actingAs($housekeeper, ['hotel:read', 'reimbursement:submit']);
            $claim = $this->postJson($claims, [
                'requestKey' => 'qa-seven-day-claim', 'merchant' => 'QA supplies',
                'description' => 'Synthetic employee cleaning supplies', 'department' => 'rooms',
                'category' => 'supplies', 'receiptReference' => 'QA-CLAIM-RECEIPT',
                'serviceDate' => $date, 'amountMinor' => 12000,
            ])->assertCreated()->json('data.claimId');

            Sanctum::actingAs($manager, $managerAbilities);
            $this->postJson($claims.'/'.$claim.'/decision', [
                'requestKey' => 'qa-seven-day-claim-approval', 'decision' => 'approve', 'note' => 'Checked synthetic receipt.',
            ])->assertCreated();
            $this->postJson($claims.'/'.$claim.'/payments', [
                'requestKey' => 'qa-seven-day-claim-payment', 'paymentSource' => 'hotel_bank',
                'evidenceReference' => 'QA-CLAIM-PAYMENT', 'amountMinor' => 7000,
            ])->assertCreated();
            $supplier = $this->postJson($base.'/suppliers', ['name' => 'QA laundry', 'paymentTermsDays' => 7, 'isActive' => true])
                ->assertCreated()->json('data.id');
            $bill = $this->postJson($bills, [
                'requestKey' => 'qa-seven-day-bill', 'supplierId' => $supplier, 'invoiceReference' => 'QA-LAUNDRY',
                'description' => 'Synthetic laundry', 'department' => 'rooms', 'category' => 'laundry',
                'invoiceDate' => $date, 'serviceDate' => $date, 'dueDate' => '2026-12-12', 'amountMinor' => 20000,
            ])->assertCreated()->json('data.billId');
            $this->postJson($bills.'/'.$bill.'/payments', [
                'requestKey' => 'qa-seven-day-bill-payment', 'paymentSource' => 'hotel_bank',
                'evidenceReference' => 'QA-SUPPLIER-PAYMENT', 'amountMinor' => 8000,
            ])->assertCreated()->assertJsonPath('data.outstandingMinor', 12000);
            Sanctum::actingAs($cashier, $cashierAbilities);
        }
        if ($offset === 5) {
            Sanctum::actingAs($manager, $managerAbilities);
            $correctionPath = $base.'/expenses/'.$expenseId.'/corrections';
            $correction = ['requestKey' => 'qa-seven-day-expense-correction', 'kind' => 'amount_correction',
                'correctedAmountMinor' => 3500, 'reason' => 'Synthetic supplier corrected an overstated charge after closing.'];
            $correctionId = $this->postJson($correctionPath, $correction)->assertCreated()->json('data.correctionId');
            $this->postJson($correctionPath, $correction)->assertOk()->assertJsonPath('data.replayed', true);
            $decision = ['decision' => 'approve', 'note' => 'Independent review of the synthetic supplier correction.'];
            $reviewPath = $base.'/expense-corrections/'.$correctionId.'/decision';
            $this->postJson($reviewPath, $decision)->assertForbidden();
            Sanctum::actingAs($reviewer, $managerAbilities);
            $this->postJson($reviewPath, $decision)->assertOk()->assertJsonPath('data.decision', 'approve');
            $this->postJson($reviewPath, $decision)->assertOk()->assertJsonPath('data.replayed', true);
            $this->assertDatabaseHas('hotel_expenses', ['hotel_id' => $hotel->id, 'id' => $expenseId, 'amount_minor' => 5000]);

            Sanctum::actingAs($cashier, $cashierAbilities);
            $returnPath = $shift.'/expenses/'.$expenseId.'/cash-returns';
            $return = ['requestKey' => 'qa-seven-day-expense-cash-return', 'correctionId' => $correctionId,
                'amountMinor' => 1500, 'evidenceReference' => 'QA-SUPPLIER-RETURN', 'reason' => 'Supplier returned the excess cash.'];
            $this->postJson($returnPath, array_replace($return, ['amountMinor' => 1501]))->assertConflict();
            $cashReturn = $this->postJson($returnPath, $return)->assertCreated()->json('data.cashReturnId');
            $this->postJson($returnPath, $return)->assertOk()->assertJsonPath('data.replayed', true);
            $expectedCash += 1500;

            Sanctum::actingAs($reviewer, $managerAbilities);
            $this->postJson($base.'/expense-cash-returns/'.$cashReturn.'/review', [
                'decision' => 'approve', 'note' => 'Independent review of the synthetic cash return.',
            ])->assertOk()->assertJsonPath('data.decision', 'approve');
            Sanctum::actingAs($manager, $managerAbilities);
            $block = $this->postJson($base.'/inventory-blocks', [
                'roomId' => $transferRoom, 'checkIn' => $date, 'checkOut' => '2026-12-07',
                'reason' => 'Synthetic maintenance room restriction',
            ])->assertCreated()->json('data.id');
            $transfer = $base.'/bookings/'.$extendedBooking.'/transfer-room';
            $move = [
                'fromRoomId' => $midStayRoom, 'roomId' => $transferRoom, 'guestMoved' => true,
                'reason' => 'Synthetic transfer after inspection and block release',
            ];
            $this->postJson($transfer, $move)->assertConflict();
            $this->postJson($base.'/inventory-blocks/'.$block.'/release')->assertOk();
            $this->postJson($base.'/rooms/'.$transferRoom.'/readiness/inspections', $physicalChecks)->assertCreated();
            $transferTask = $this->postJson($transfer, $move)->assertOk()
                ->assertJsonPath('data.roomId', $transferRoom)->json('data.housekeepingTaskId');
            $this->postJson($transfer, $move)->assertConflict();
            $this->assertDatabaseHas('housekeeping_tasks', ['id' => $transferTask, 'room_id' => $midStayRoom, 'type' => 'checkout_clean']);
            $partials = $shift.'/bookings/'.$extendedBooking.'/cash-receipts';
            $installment = ['requestKey' => 'qa-seven-day-recovered-installment', 'reference' => 'QA-PARTIAL-CASH',
                'amountMinor' => 23000, 'cashTenderedMinor' => 25000, 'changeGivenMinor' => 2000];
            $expiring = $cashier->createToken('qa-impending-expiry', $cashierAbilities, now()->addMinute());
            if ($restartOverHttp) {
                expect(DB::transactionLevel())->toBe(1);
                // The real worker must see the same fixture after `RefreshDatabase` releases it.
                DB::commit();
                $worker = proc_open(['node', 'scripts/qa-week-http-recovery.mjs'], [
                    ['pipe', 'r'], ['pipe', 'w'], ['redirect', 1],
                ], $pipes, base_path());
                expect(is_resource($worker))->toBeTrue();
                fwrite($pipes[0], json_encode([
                    'path' => $partials,
                    'payment' => $installment,
                    'oldToken' => $expiring->plainTextToken,
                    'credentials' => ['email' => $cashier->email, 'password' => 'unused-test-password'],
                    'php' => PHP_BINARY,
                ], JSON_THROW_ON_ERROR));
                fclose($pipes[0]);
                $output = stream_get_contents($pipes[1]);
                fclose($pipes[1]);
                $this->assertSame(0, proc_close($worker), $output);
                $recovery = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
                expect($recovery['statuses'])->toBe([201, 401, 200, 200, 200, 401])
                    ->and($recovery['oldPid'])->not->toBe($recovery['newPid']);
                $this->assertDatabaseHas('cashier_shift_receipts', [
                    'hotel_id' => $hotel->id, 'shift_id' => $shiftId, 'payment_id' => $recovery['paymentId'],
                    'reservation_record_id' => $extendedBooking, 'amount_minor' => 23000,
                ]);
                $this->travelTo($day->modify('+2 minutes'));
            } else {
                $oldSession = ['Authorization' => 'Bearer '.$expiring->plainTextToken];
                auth()->forgetGuards();
                $paymentId = $this->postJson($partials, $installment, $oldSession)->assertCreated()->json('data.paymentId');
                $this->travelTo($day->modify('+2 minutes'));
                auth()->forgetGuards();
                $this->postJson($partials, $installment, $oldSession)->assertUnauthorized();
                $fresh = $cashier->createToken('qa-recovered-session', $cashierAbilities);
                $newSession = ['Authorization' => 'Bearer '.$fresh->plainTextToken];
                auth()->forgetGuards();
                $this->postJson($partials, $installment, $newSession)->assertOk()
                    ->assertJsonPath('data.paymentId', $paymentId)->assertJsonPath('data.replayed', true);
                auth()->forgetGuards();
                $this->postJson('/api/v1/auth/logout', [], $newSession)->assertOk();
            }
            $expectedCash += 23000;
            Sanctum::actingAs($cashier, $cashierAbilities);
        }
        if ($offset === 6) {
            $extendedStay = $base.'/bookings/'.$extendedBooking;
            $this->postJson($extendedStay.'/check-out')->assertConflict();
            $payment = [
                'requestKey' => 'qa-seven-day-extension-payment', 'reference' => 'QA-EXTENSION-CASH',
                'amountMinor' => 430000, 'cashTenderedMinor' => 437000, 'changeGivenMinor' => 7000,
            ];
            $receipt = $shift.'/bookings/'.$extendedBooking.'/cash-receipts';
            $this->postJson($receipt, $payment)->assertCreated();
            $this->postJson($receipt, $payment)->assertOk()->assertJsonPath('data.replayed', true);
            $this->postJson($extendedStay.'/check-out')->assertOk()->assertJsonPath('data.status', 'checked_out');
            $this->getJson($extendedStay.'/turnover')->assertOk()->assertJsonPath('data.task.roomId', $transferRoom);
            $expectedCash += 430000;

            foreach ($groupBookings as $position => $booking) {
                $child = $base.'/bookings/'.$booking;
                $this->postJson($shift.'/bookings/'.$booking.'/cash-receipts', [
                    'requestKey' => 'qa-seven-day-group-payment-'.$position,
                    'reference' => 'QA-GROUP-CASH-'.$position,
                    'amountMinor' => 448000, 'cashTenderedMinor' => 448000, 'changeGivenMinor' => 0,
                ])->assertCreated();
                $expectedCash += 448000;
                if ($position === 0) {
                    $this->postJson($child.'/check-out')->assertConflict();
                    foreach ($groupBookings as $member) {
                        $this->assertDatabaseHas('reservation_records', ['id' => $member, 'lifecycle_state' => 'checked_in']);
                        $this->assertDatabaseMissing('reservation_turnover_links', ['reservation_record_id' => $member]);
                    }
                }
            }
            // Both legacy drawer receipts are now fully paid, but the shift
            // has not closed and independent settlement review is still required.
            foreach ($groupBookings as $booking) {
                $this->getJson($base.'/bookings/'.$booking.'/settlement-statement')
                    ->assertOk()
                    ->assertJsonPath('data.requiresIndependentPaymentReview', true)
                    ->assertJsonPath('data.routineCashCheckoutEligible', true);
            }
            $response = $this->postJson($base.'/bookings/'.$groupBookings[0].'/check-out');
            $this->assertSame(200, $response->status(), $response->getContent());
            $response->assertJsonPath('data.status', 'checked_out');
            foreach ($groupBookings as $position => $booking) {
                $this->assertDatabaseHas('reservation_records', ['id' => $booking, 'lifecycle_state' => 'checked_out']);
                $this->getJson($base.'/bookings/'.$booking.'/turnover')->assertOk()->assertJsonPath('data.task.roomId', $groupRooms[$position]);
            }
            $this->getJson($base.'/group-reservations?status=checked_out')->assertOk()->assertJsonPath('data.0.id', $group);
        }
        $count = $expectedCash + $variance;
        $this->postJson($shift.'/close', ['countedCashMinor' => $count])
            ->assertOk()->assertJsonPath('data.status', 'submitted')
            ->assertJsonPath('data.expectedCashMinor', $expectedCash)->assertJsonPath('data.varianceMinor', $variance);

        Sanctum::actingAs($manager, $managerAbilities);
        if ($variance === 0) {
            $this->postJson($shift.'/reconcile', ['decision' => 'reconcile', 'note' => 'Independent synthetic cash count review.'])
                ->assertOk()->assertJsonPath('data.status', 'reconciled');
        } else {
            $this->postJson($shift.'/reconcile', ['decision' => 'flag', 'note' => 'Synthetic drawer discrepancy requires recount.'])
                ->assertOk();
            Sanctum::actingAs($cashier, $cashierAbilities);
            $recount = $this->postJson($shift.'/recount', [
                'countedCashMinor' => $count,
                'evidenceReference' => 'QA-COUNT-'.$date,
                'note' => 'Synthetic recount confirms original variance.',
            ])->assertOk()->json('data.latestRecount.id');

            Sanctum::actingAs($manager, $managerAbilities);
            $this->postJson($shift.'/approve-variance', [
                'recountId' => $recount,
                'treatment' => $variance < 0 ? 'shortage_expense' : 'overage_income',
                'note' => 'Independent synthetic recount and variance review.',
                'confirmed' => true,
            ])->assertOk()->assertJsonPath('data.status', 'reconciled')
                ->assertJsonPath('data.varianceMinor', $variance);
        }

        $this->travelTo($next);
        $this->postJson($base.'/night-audit/review', [
            'date' => $date, 'decision' => 'clear', 'acknowledged' => true,
            'note' => 'Reviewed synthetic cash custody and reconciled drawer.',
        ])->assertCreated();
        $closeRequest = ['businessDate' => $date, 'acknowledged' => true];
        $this->postJson($clock.'/close', $closeRequest)->assertOk()
            ->assertJsonPath('data.nextBusinessDate', $next->format('Y-m-d'));
        $this->postJson($clock.'/close', $closeRequest)->assertUnprocessable();
        $this->getJson($clock)->assertOk()->assertJsonPath('data.version', $offset + 1);

        $lines = DB::table('financial_posting_lines as line')
            ->join('financial_posting_journals as journal', 'journal.id', '=', 'line.journal_id')
            ->where('journal.hotel_id', $hotel->id)->where('journal.business_date', $date)
            ->get(['line.journal_id', 'line.account_code', 'line.debit_minor', 'line.credit_minor']);
        $expectedJournalTotal = match ($offset) {
            3 => 420000,
            4 => 54500,
            5 => 4200,
            default => 0,
        };
        expect((int) $lines->sum('debit_minor'))->toBe($expectedJournalTotal)
            ->and((int) $lines->sum('credit_minor'))->toBe($expectedJournalTotal);
        foreach ($lines->groupBy('journal_id') as $journalLines) {
            expect($journalLines)->toHaveCount(2)
                ->and((int) $journalLines->sum('debit_minor'))->toBe((int) $journalLines->sum('credit_minor'));
        }
        if ($offset === 3) {
            $byAccount = $lines->groupBy('account_code')->map(
                fn ($account): int => (int) $account->sum('debit_minor') - (int) $account->sum('credit_minor'),
            );
            expect($byAccount->all())->toMatchArray([
                'hotel_bank' => 100000, 'guest_deposit_liability' => 0, 'AR' => 0, 'NO_SHOW_REV' => -100000,
            ]);
        }
        if ($variance !== 0) {
            $cash = $lines->where('account_code', 'cashier_cash');
            $expectedCashMovement = $offset === 4 ? -7500 : 2700;
            expect((int) $cash->sum('debit_minor') - (int) $cash->sum('credit_minor'))->toBe($expectedCashMovement);
        }
    }

    $this->assertDatabaseHas('financial_business_clocks', [
        'hotel_id' => $hotel->id, 'business_date' => '2026-12-08', 'version' => 7,
    ]);
    $this->assertDatabaseCount('cashier_shifts', 7);
    $this->assertDatabaseCount('financial_posting_journals', 13);
    $this->assertDatabaseCount('folio_payment_voids', 1);
    $this->assertDatabaseCount('expense_cash_returns', 1);
    $this->assertDatabaseCount('reservation_turnover_links', 6);
    $this->assertDatabaseCount('reservation_room_transfers', 2);
    $this->assertDatabaseCount('cashier_shift_receipts', 8);
    $receipts = DB::table('cashier_shift_receipts')->where('hotel_id', $hotel->id);
    expect((int) $receipts->sum('net_receipt_minor'))->toBe(1797000)
        ->and((int) $receipts->sum('cash_tendered_minor') - (int) $receipts->sum('change_given_minor'))->toBe(1797000);
    $drawers = DB::table('cashier_shifts')->where('hotel_id', $hotel->id)->where('status', 'reconciled');
    expect($drawers->count())->toBe(7)
        ->and((int) $drawers->sum('expected_cash_minor'))->toBe(2143500)
        ->and((int) $drawers->sum('counted_cash_minor'))->toBe(2142200)
        ->and((int) $drawers->sum('variance_minor'))->toBe(-1300);
    $this->assertDatabaseHas('reservation_pricing_revisions', [
        'hotel_id' => $hotel->id, 'reservation_record_id' => $earlyBooking,
        'original_subtotal_minor' => 112000, 'replacement_subtotal_minor' => 224000,
    ]);
    $extendedFolio = DB::table('reservation_folios')->where('hotel_id', $hotel->id)
        ->where('reservation_record_id', $extendedBooking)->value('id');
    $extendedEntries = DB::table('folio_entries')->where('hotel_id', $hotel->id)->where('folio_id', $extendedFolio);
    expect($extendedEntries->count())->toBe(4)->and((int) $extendedEntries->sum('amount_minor'))->toBe(448000);
    $this->assertDatabaseHas('folio_adjustments', ['hotel_id' => $hotel->id, 'folio_id' => $extendedFolio, 'amount_minor' => 5000]);
    $this->assertDatabaseHas('reservation_records', [
        'hotel_id' => $hotel->id, 'id' => $future, 'lifecycle_state' => 'confirmed',
    ]);
    $futureFolio = DB::table('reservation_folios')->where('hotel_id', $hotel->id)
        ->where('reservation_record_id', $future)->value('id');
    $futureEntries = DB::table('folio_entries')->where('hotel_id', $hotel->id)->where('folio_id', $futureFolio);
    expect($futureEntries->count())->toBe(2)->and((int) $futureEntries->sum('amount_minor'))->toBe(224000);
    $this->assertDatabaseHas('folio_payment_records', ['id' => $futureDeposit, 'folio_id' => $futureFolio,
        'hotel_id' => $hotel->id, 'amount_minor' => 80000, 'method' => 'bank_transfer', 'status' => 'staff_confirmed']);
    $this->assertDatabaseHas('folio_settlement_verifications', ['payment_record_id' => $futureDeposit,
        'folio_id' => $futureFolio, 'hotel_id' => $hotel->id, 'status' => 'verified', 'reviewed_by' => $reviewer->id]);
    $this->assertDatabaseMissing('financial_posting_journals', [
        'hotel_id' => $hotel->id, 'source_reference' => 'folio-payment-'.$futureDeposit,
    ]);
    $this->getJson($bills.'/aging')->assertOk()->assertJsonPath('data.outstandingMinor', 12000)
        ->assertJsonPath('data.ledgerBalanceMinor', 12000)->assertJsonPath('data.reconciled', true);
    $employeePayable = app(\App\Services\Finance\EmployeePayableReport::class)->report($hotel->id, '2026-12-08');
    expect($employeePayable['outstandingMinor'])->toBe(5000)
        ->and($employeePayable['ledgerBalanceMinor'])->toBe(5000)
        ->and($employeePayable['reconciled'])->toBeTrue();
    $weekLines = DB::table('financial_posting_lines as line')
        ->join('financial_posting_journals as journal', 'journal.id', '=', 'line.journal_id')
        ->where('journal.hotel_id', $hotel->id)->get(['line.account_code', 'line.debit_minor', 'line.credit_minor']);
    expect((int) $weekLines->sum('debit_minor'))->toBe(478700)
        ->and((int) $weekLines->sum('credit_minor'))->toBe(478700);
    $weekBalances = $weekLines->groupBy('account_code')->map(
        fn ($lines): int => (int) $lines->sum('debit_minor') - (int) $lines->sum('credit_minor'),
    );
    expect($weekBalances->all())->toMatchArray([
        'hotel_bank' => 85000, 'cashier_cash' => -4800, 'operating_expense' => 35500,
        'AR' => 0, 'guest_deposit_liability' => 0, 'expense_correction_clearing' => 0,
        'accounts_payable' => -12000, 'employee_payable' => -5000,
    ]);
    $reports = $base.'/finance/night-audit-reconciliation?date=';
    $days = [
        [50000, 0, 0, 0], [162000, 0, 0, 0], [162000, 0, 0, 0], [50000, 0, 4, 420000],
        [266500, -2500, 6, 54500], [75700, 1200, 3, 4200], [1376000, 0, 0, 0],
    ];
    foreach ($days as $offset => [$drawer, $variance, $journals, $total]) {
        $expectedExpense = match ($offset) {
            4 => 37000,
            5 => -1500,
            default => 0,
        };
        $this->getJson($reports.$expectedDates[$offset])->assertOk()
            ->assertJsonPath('data.businessDate', $expectedDates[$offset])
            ->assertJsonPath('data.financialJournalReconciled', true)
            ->assertJsonPath('data.financialClose.status', 'completed')
            ->assertJsonPath('data.financialClose.journalCount', $journals)
            ->assertJsonPath('data.financialClose.debitsMinor', $total)
            ->assertJsonPath('data.financialClose.creditsMinor', $total)
            ->assertJsonPath('data.cashier.reconciledCountedCashMinor', $drawer)
            ->assertJsonPath('data.cashier.varianceMinor', $variance)
            ->assertJsonPath('data.kpis.recognizedRoomRevenueMinor', 0)
            ->assertJsonPath('data.kpis.occupancyPercent', null)
            ->assertJsonPath('data.kpis.adrMinor', null)
            ->assertJsonPath('data.kpis.revparMinor', null)
            ->assertJsonPath('data.noShow.recognizedRevenueMinor', $offset === 3 ? 100000 : 0)
            ->assertJsonPath('data.expenses.netExpenseMinor', $expectedExpense)
            ->assertJsonPath('data.expenses.physicalCashReturnMinor', $offset === 5 ? 1500 : 0)
            ->assertJsonPath('data.expenses.clearingBalanceMinor', 0);
    }
    $this->getJson($reports.'2026-12-08')->assertOk()
        ->assertJsonPath('data.financialClose.status', 'missing')
        ->assertJsonPath('data.kpis.recognizedRoomRevenueMinor', null);
    expect(DB::table('financial_day_closes')->where('hotel_id', $hotel->id)
        ->orderBy('business_date')->pluck('business_date')->all())->toBe($expectedDates);
});

<?php

declare(strict_types=1);

use App\Models\Hotel;
use App\Models\HotelMembership;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

it('carries a paid stay, future reservation and drawer variances through seven consecutive API closes', function (): void {
    config([
        'financial_accounting.enable_cash_variance_disposition' => true,
        'financial_accounting.enable_live_folio_tax' => false,
        'financial_accounting.simplified_cashier_mode' => true,
        'financial_accounting.enable_verified_settlement' => true,
        'financial_accounting.enable_expense_posting' => true,
        'financial_accounting.enable_supplier_billing' => true,
        'financial_accounting.enable_employee_reimbursements' => true,
    ]);
    $start = new DateTimeImmutable('2026-12-01T10:00:00+08:00');
    $this->travelTo($start);
    $hotel = Hotel::create(['name' => 'Synthetic seven-day closing', 'timezone' => 'Asia/Manila']);
    $staff = static function (string $role) use ($hotel): User {
        $user = User::create([
            'name' => 'Synthetic '.$role,
            'email' => 'seven-day-'.$role.'@example.test',
            'password' => 'unused-test-password',
        ]);
        HotelMembership::create(['hotel_id' => $hotel->id, 'user_id' => $user->id, 'role' => $role]);

        return $user;
    };
    $cashier = $staff('front_desk');
    $manager = $staff('admin');
    $housekeeper = $staff('housekeeping');
    $base = '/api/v1/hotels/'.$hotel->id;
    $clock = $base.'/finance/business-day';
    $managerAbilities = ['hotel:read', 'hotel:write'];
    $cashierAbilities = ['hotel:read', 'booking:write'];

    Sanctum::actingAs($manager, $managerAbilities);
    $this->postJson($clock.'/initialize', ['businessDate' => '2026-12-01'])->assertCreated();
    $roomType = $this->postJson($base.'/room-types', ['name' => 'QA standard', 'maxOccupancy' => 2])
        ->assertCreated()->json('data.id');
    $room = $this->postJson($base.'/rooms', ['roomTypeId' => $roomType, 'number' => 'QA-101'])
        ->assertCreated()->json('data.id');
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
    $stay = $base.'/bookings/'.$walkIn;
    $this->patchJson($stay.'/assign-room', ['roomId' => $room])->assertOk();
    $this->postJson($stay.'/check-in')->assertOk()->assertJsonPath('data.status', 'checked_in');
    $bills = $base.'/supplier-bills';
    $claims = $base.'/employee-reimbursements';
    $this->putJson($base.'/expenses/policy', ['routineLimitMinor' => 10000, 'reason' => 'Synthetic small expense limit.'])
        ->assertOk();

    $expectedDates = [];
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
            $this->getJson($stay.'/turnover')->assertOk();
            $this->assertDatabaseHas('housekeeping_tasks', ['hotel_id' => $hotel->id, 'room_id' => $room, 'type' => 'checkout_clean']);
            $expectedCash += 112000;
        }
        if ($offset === 4) {
            $expense = [
                'requestKey' => 'qa-seven-day-expense', 'payee' => 'QA supplies',
                'description' => 'Synthetic cleaning supplies', 'department' => 'rooms',
                'category' => 'cleaning_supplies', 'serviceDate' => $date, 'amountMinor' => 5000,
            ];
            $this->postJson($shift.'/expense-payouts', $expense)->assertCreated();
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
            4 => 54500,
            5 => 1200,
            default => 0,
        };
        expect((int) $lines->sum('debit_minor'))->toBe($expectedJournalTotal)
            ->and((int) $lines->sum('credit_minor'))->toBe($expectedJournalTotal);
        foreach ($lines->groupBy('journal_id') as $journalLines) {
            expect($journalLines)->toHaveCount(2)
                ->and((int) $journalLines->sum('debit_minor'))->toBe((int) $journalLines->sum('credit_minor'));
        }
        if ($variance !== 0) {
            $cash = $lines->where('account_code', 'cashier_cash');
            $expectedCashMovement = $offset === 4 ? -7500 : 1200;
            expect((int) $cash->sum('debit_minor') - (int) $cash->sum('credit_minor'))->toBe($expectedCashMovement);
        }
    }

    $this->assertDatabaseHas('financial_business_clocks', [
        'hotel_id' => $hotel->id, 'business_date' => '2026-12-08', 'version' => 7,
    ]);
    $this->assertDatabaseCount('cashier_shifts', 7);
    $this->assertDatabaseCount('financial_posting_journals', 7);
    $this->assertDatabaseCount('reservation_turnover_links', 1);
    $this->assertDatabaseCount('cashier_shift_receipts', 2);
    expect((int) DB::table('cashier_shift_receipts')->where('hotel_id', $hotel->id)->sum('amount_minor'))->toBe(112000);
    $this->assertDatabaseHas('reservation_records', [
        'hotel_id' => $hotel->id, 'id' => $future, 'lifecycle_state' => 'confirmed',
    ]);
    $futureFolio = DB::table('reservation_folios')->where('hotel_id', $hotel->id)
        ->where('reservation_record_id', $future)->value('id');
    $futureEntries = DB::table('folio_entries')->where('hotel_id', $hotel->id)->where('folio_id', $futureFolio);
    expect($futureEntries->count())->toBe(2)->and((int) $futureEntries->sum('amount_minor'))->toBe(224000);
    $this->getJson($bills.'/aging')->assertOk()->assertJsonPath('data.outstandingMinor', 12000)
        ->assertJsonPath('data.ledgerBalanceMinor', 12000)->assertJsonPath('data.reconciled', true);
    $employeePayable = app(\App\Services\Finance\EmployeePayableReport::class)->report($hotel->id, '2026-12-08');
    expect($employeePayable['outstandingMinor'])->toBe(5000)
        ->and($employeePayable['ledgerBalanceMinor'])->toBe(5000)
        ->and($employeePayable['reconciled'])->toBeTrue();
    $payableLines = DB::table('financial_posting_lines as line')
        ->join('financial_posting_journals as journal', 'journal.id', '=', 'line.journal_id')
        ->where('journal.hotel_id', $hotel->id)->whereIn('line.account_code', ['accounts_payable', 'employee_payable'])
        ->get(['line.account_code', 'line.debit_minor', 'line.credit_minor'])->groupBy('account_code');
    foreach (['accounts_payable' => 12000, 'employee_payable' => 5000] as $account => $expectedLiability) {
        expect((int) $payableLines[$account]->sum('credit_minor') - (int) $payableLines[$account]->sum('debit_minor'))
            ->toBe($expectedLiability);
    }
    expect(DB::table('financial_day_closes')->where('hotel_id', $hotel->id)
        ->orderBy('business_date')->pluck('business_date')->all())->toBe($expectedDates);
});

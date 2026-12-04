<?php

declare(strict_types=1);

use App\Models\Hotel;
use App\Models\HotelMembership;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

function cashier52User(Hotel $hotel, string $role): User
{
    $user = User::create([
        'name' => 'Cashier Phase52 '.$role,
        'email' => uniqid('cashier52-', true).'@example.test',
        'password' => 'Password123456!',
    ]);
    HotelMembership::create([
        'hotel_id' => $hotel->id, 'user_id' => $user->id,
        'role' => $role, 'is_active' => true,
    ]);
    return $user;
}

function cashier52Hotel(): array
{
    config(['financial_accounting.cashier_shifts_enabled' => true]);
    $hotel = Hotel::create(['name' => 'Phase52 Hotel', 'currency' => 'PHP']);
    DB::table('hotels')->where('id', $hotel->id)->update(['require_independent_payment_review' => true]);
    $type = RoomType::create(['hotel_id' => $hotel->id, 'name' => 'Standard', 'max_occupancy' => 2]);
    Room::create(['hotel_id' => $hotel->id, 'room_type_id' => $type->id, 'number' => 'P52-101']);
    $guest = $hotel->guests()->create(['first_name' => 'Cash', 'last_name' => 'Guest']);
    $manager = cashier52User($hotel, 'admin');
    $cashier = cashier52User($hotel, 'front_desk');
    return compact('hotel','type','guest','manager','cashier');
}

it('opens a cashier shift, forbids duplicate open shifts, and disallows foreign cash drawers', function (): void {
    $fx = cashier52Hotel();
    $hotel = $fx['hotel'];
    $base = '/api/v1/hotels/'.$hotel->id;
    Sanctum::actingAs($fx['cashier'], ['hotel:read','booking:write']);
    $id = $this->postJson($base.'/cashier-shifts', ['openingFloatMinor' => 10000])
        ->assertCreated()->assertJsonPath('data.status', 'open')->json('data.id');
    $this->postJson($base.'/cashier-shifts', ['openingFloatMinor' => 10000])->assertStatus(409);
    $this->getJson($base.'/cashier-shifts')->assertOk()->assertJsonCount(1, 'data');
    $this->getJson($base.'/cashier-shifts/'.$id)->assertOk()
        ->assertJsonPath('data.expectedCashMinor', null);

    $other = cashier52User($hotel, 'front_desk');
    Sanctum::actingAs($other, ['hotel:read','booking:write']);
    $this->getJson($base.'/cashier-shifts/'.$id)->assertNotFound();
    $this->postJson($base.'/cashier-shifts/'.$id.'/close', ['countedCashMinor' => 10000])
        ->assertStatus(409);

    $cleaner = cashier52User($hotel, 'housekeeping');
    Sanctum::actingAs($cleaner, ['hotel:read']);
    $this->getJson($base.'/cashier-shifts')->assertForbidden();
    $this->postJson($base.'/cashier-shifts', ['openingFloatMinor' => 0])->assertForbidden();
    $this->getJson($base.'/cashier-shifts/'.$id.'/history')->assertForbidden();
});

it('blocks unlinked cash writes and enforces paid folio linkage with idempotent shift receipts', function (): void {
    $fx = cashier52Hotel();
    $hotel = $fx['hotel'];
    $base = '/api/v1/hotels/'.$hotel->id;
    $cashier = $fx['cashier'];
    Sanctum::actingAs($cashier, ['hotel:read','booking:write']);
    $shift = $this->postJson($base.'/cashier-shifts', ['openingFloatMinor' => 5000])
        ->assertCreated()->json('data.id');
    // An unpriced booking cannot receive an invented cash receipt.
    $this->postJson($base.'/cashier-shifts/'.$shift.'/bookings/999999/cash-receipts', [
        'requestKey' => 'phase52-missing-booking', 'reference' => 'CASH-52-MISSING', 'amountMinor' => 10000,
    ])->assertNotFound();

    Sanctum::actingAs($fx['manager'], ['hotel:read','hotel:write']);
    $this->postJson($base.'/bookings/999999/payment-records', [
        'requestKey' => 'phase52-legacy-123', 'method' => 'cash',
        'reference' => 'CASH-52-LEGACY', 'amountMinor' => 10000,
    ])->assertStatus(409);

    $otherHotel = Hotel::create(['name' => 'Phase52 Cross', 'currency' => 'PHP']);
    Sanctum::actingAs($cashier, ['hotel:read','booking:write']);
    $this->getJson('/api/v1/hotels/'.$otherHotel->id.'/cashier-shifts')->assertNotFound();

    expect(DB::table('cashier_shift_receipts')->where('hotel_id', $hotel->id)->count())->toBe(0);
});

it('requires independent manager review and flags shortages without mutating recorded cash', function (): void {
    $fx = cashier52Hotel();
    $hotel = $fx['hotel'];
    $base = '/api/v1/hotels/'.$hotel->id;
    Sanctum::actingAs($fx['cashier'], ['hotel:read','booking:write']);
    $shift = $this->postJson($base.'/cashier-shifts', ['openingFloatMinor' => 20000])
        ->assertCreated()->json('data.id');
    $this->postJson($base.'/cashier-shifts/'.$shift.'/close', [
        'countedCashMinor' => 19500, 'note' => 'Counted at the counter',
    ])->assertOk()->assertJsonPath('data.varianceMinor', -500)
        ->assertJsonPath('data.status', 'submitted');
    $this->postJson($base.'/cashier-shifts/'.$shift.'/close', [
        'countedCashMinor' => 19500,
    ])->assertStatus(409);
    $this->postJson($base.'/cashier-shifts/'.$shift.'/reconcile', [
        'decision' => 'flag', 'note' => 'Short cash',
    ])->assertForbidden();

    Sanctum::actingAs($fx['manager'], ['hotel:read','hotel:write']);
    $this->postJson($base.'/cashier-shifts/'.$shift.'/reconcile', [
        'decision' => 'reconcile', 'note' => 'Manager validated cash drawer',
    ])->assertStatus(409);
    $this->postJson($base.'/cashier-shifts/'.$shift.'/reconcile', [
        'decision' => 'flag', 'note' => 'Cash shortage requires investigation.',
    ])->assertOk()->assertJsonPath('data.status', 'flagged');
    $this->postJson($base.'/cashier-shifts/'.$shift.'/reconcile', [
        'decision' => 'flag', 'note' => 'Duplicate review',
    ])->assertStatus(409);

    expect(DB::table('cashier_shift_events')->where('shift_id', $shift)
        ->orderBy('id')->pluck('event')->all())->toBe(['opened','submitted','flagged']);
});

it('automatically reconciles a balanced admin shift once and records that review was not independent', function (): void {
    $fx = cashier52Hotel();
    $hotel = $fx['hotel'];
    $base = '/api/v1/hotels/'.$hotel->id;
    $admin = $fx['manager'];
    Sanctum::actingAs($admin, ['hotel:read','hotel:write']);
    $shift = $this->postJson($base.'/cashier-shifts', ['openingFloatMinor' => 10000])
        ->assertCreated()->json('data.id');
    $this->postJson($base.'/cashier-shifts/'.$shift.'/close', [
        'countedCashMinor' => 10000,
    ])->assertOk()->assertJsonPath('data.status', 'reconciled')
        ->assertJsonPath('data.expectedCashMinor', 10000)
        ->assertJsonPath('data.countedCashMinor', 10000)
        ->assertJsonPath('data.varianceMinor', 0)
        ->assertJsonPath('data.reviewedBy', (string) $admin->id);
    $this->assertDatabaseHas('cashier_shifts', [
        'id' => $shift, 'hotel_id' => $hotel->id, 'status' => 'reconciled',
        'reviewed_by' => $admin->id, 'variance_minor' => 0,
    ]);
    $this->postJson($base.'/cashier-shifts/'.$shift.'/close', [
        'countedCashMinor' => 10000,
    ])->assertStatus(409);
    $this->postJson($base.'/cashier-shifts/'.$shift.'/reconcile', [
        'decision' => 'reconcile', 'note' => 'Duplicate self review',
    ])->assertStatus(409);
    $manager2 = cashier52User($hotel, 'admin');
    Sanctum::actingAs($manager2, ['hotel:read','hotel:write']);
    $this->postJson($base.'/cashier-shifts/'.$shift.'/reconcile', [
        'decision' => 'reconcile', 'note' => 'Duplicate independent review',
    ])->assertStatus(409);
    $events = DB::table('cashier_shift_events')->where('hotel_id', $hotel->id)
        ->where('shift_id', $shift)->orderBy('id')->get();
    expect($events->pluck('event')->all())->toBe(['opened','submitted','reconciled']);
    $details = json_decode($events->last()->details, true, 512, JSON_THROW_ON_ERROR);
    expect($details['automatic'])->toBeTrue()
        ->and($details['independentReview'])->toBeFalse();
    expect((int) $events->last()->actor_id)->toBe((int) $admin->id);
});

it('keeps an admin shift with a cash discrepancy submitted for independent investigation', function (int $count): void {
    $fx = cashier52Hotel();
    $hotel = $fx['hotel'];
    $base = '/api/v1/hotels/'.$hotel->id;
    $admin = $fx['manager'];
    Sanctum::actingAs($admin, ['hotel:read','hotel:write']);
    $shift = $this->postJson($base.'/cashier-shifts', ['openingFloatMinor' => 10000])
        ->assertCreated()->json('data.id');
    $this->postJson($base.'/cashier-shifts/'.$shift.'/close', [
        'countedCashMinor' => $count,
    ])->assertOk()->assertJsonPath('data.status', 'submitted')
        ->assertJsonPath('data.varianceMinor', $count - 10000)
        ->assertJsonPath('data.reviewedBy', null);
    $this->postJson($base.'/cashier-shifts/'.$shift.'/reconcile', [
        'decision' => 'flag', 'note' => 'Self review prohibited',
    ])->assertForbidden();
    $manager2 = cashier52User($hotel, 'admin');
    Sanctum::actingAs($manager2, ['hotel:read','hotel:write']);
    $this->postJson($base.'/cashier-shifts/'.$shift.'/reconcile', [
        'decision' => 'reconcile', 'note' => 'Cannot approve a discrepancy',
    ])->assertStatus(409);
    $this->postJson($base.'/cashier-shifts/'.$shift.'/reconcile', [
        'decision' => 'flag', 'note' => 'Investigate cash discrepancy',
    ])->assertOk()->assertJsonPath('data.status', 'flagged')
        ->assertJsonPath('data.reviewedBy', (string) $manager2->id)
        ->assertJsonPath('data.varianceMinor', $count - 10000);
    expect(DB::table('cashier_shift_events')->where('shift_id', $shift)
        ->orderBy('id')->pluck('event')->all())->toBe(['opened','submitted','flagged']);
})->with(['shortage' => 9500, 'overage' => 10500]);

it('still requires independent approval for a balanced front desk shift', function (): void {
    $fx = cashier52Hotel();
    $base = '/api/v1/hotels/'.$fx['hotel']->id;
    Sanctum::actingAs($fx['cashier'], ['hotel:read','booking:write']);
    $shift = $this->postJson($base.'/cashier-shifts', ['openingFloatMinor' => 10000])
        ->assertCreated()->json('data.id');
    $this->postJson($base.'/cashier-shifts/'.$shift.'/close', [
        'countedCashMinor' => 10000,
    ])->assertOk()->assertJsonPath('data.status', 'submitted')
        ->assertJsonPath('data.reviewedBy', null);
    $this->postJson($base.'/cashier-shifts/'.$shift.'/reconcile', [
        'decision' => 'reconcile', 'note' => 'Self review prohibited',
    ])->assertForbidden();
    Sanctum::actingAs($fx['manager'], ['hotel:read','hotel:write']);
    $this->postJson($base.'/cashier-shifts/'.$shift.'/reconcile', [
        'decision' => 'reconcile', 'note' => 'Independent count verified',
    ])->assertOk()->assertJsonPath('data.status', 'reconciled')
        ->assertJsonPath('data.reviewedBy', (string) $fx['manager']->id);
});

it('links an actual priced folio cash payment once and requires review before balanced reconciliation', function (string $cashierRole): void {
    $fx = cashier52Hotel();
    $hotel = $fx['hotel'];
    $base = '/api/v1/hotels/'.$hotel->id;
    $manager = $fx['manager'];
    $cashier = $cashierRole === 'admin' ? cashier52User($hotel, 'admin') : $fx['cashier'];
    Sanctum::actingAs($manager, ['hotel:read','hotel:write']);
    $rateId = $this->postJson($base.'/rate-plans', [
        'roomTypeId' => $fx['type']->id,
        'name' => 'Phase 52 Nightly',
        'nightlyMinor' => 100000,
    ])->assertCreated()->json('data.id');
    $booking = $this->postJson($base.'/bookings', [
        'idempotencyKey' => 'phase52-priced-'.uniqid(),
        'guestId' => $fx['guest']->id,
        'roomTypeId' => $fx['type']->id,
        'ratePlanId' => $rateId,
        'checkIn' => now()->addDays(10)->toDateString(),
        'checkOut' => now()->addDays(11)->toDateString(),
    ])->assertCreated()->json('data.id');

    Sanctum::actingAs($cashier, $cashierRole === 'admin' ? ['hotel:read','hotel:write','booking:write'] : ['hotel:read','booking:write']);
    $shift = $this->postJson($base.'/cashier-shifts', ['openingFloatMinor' => 5000])
        ->assertCreated()->json('data.id');
    $endpoint = $base.'/cashier-shifts/'.$shift.'/bookings/'.$booking.'/cash-receipts';
    $body = [
        'requestKey' => 'phase52-actual-'.uniqid(),
        'reference' => 'CASH-P52-'.uniqid(),
        'amountMinor' => 10000,
    ];
    $payment = $this->postJson($endpoint, $body)->assertCreated()
        ->assertJsonPath('data.status', 'pending_review')->json('data.paymentId');
    $this->postJson($endpoint, $body)->assertOk()
        ->assertJsonPath('data.replayed', true);
    $this->postJson($endpoint, array_merge($body, ['amountMinor' => 20000]))
        ->assertStatus(409);
    expect(DB::table('cashier_shift_receipts')->where('shift_id', $shift)->count())->toBe(1);
    $this->getJson($base.'/cashier-shifts/'.$shift)->assertOk()
        ->assertJsonPath('data.receiptCount', 1)
        ->assertJsonPath('data.expectedCashMinor', null);

    $this->postJson($base.'/cashier-shifts/'.$shift.'/close', [
        'countedCashMinor' => 15000,
    ])->assertOk()->assertJsonPath('data.varianceMinor', 0)
        ->assertJsonPath('data.status', 'submitted')
        ->assertJsonPath('data.unconfirmedReceiptCount', 1)
        ->assertJsonPath('data.reviewedBy', null);
    if ($cashierRole === 'admin') {
        $this->postJson($base.'/cashier-shifts/'.$shift.'/reconcile', [
            'decision' => 'reconcile', 'note' => 'Cannot self approve unreviewed receipts',
        ])->assertForbidden();
    }

    Sanctum::actingAs($manager, ['hotel:read','hotel:write']);
    $this->postJson($base.'/cashier-shifts/'.$shift.'/reconcile', [
        'decision' => 'reconcile', 'note' => 'Cash physically counted.',
    ])->assertStatus(409);
    $this->postJson($base.'/bookings/'.$booking.'/payment-records/'.$payment.'/review', [
        'decision' => 'confirm', 'note' => 'Verified counted cash evidence.',
    ])->assertOk();
    $this->postJson($base.'/cashier-shifts/'.$shift.'/reconcile', [
        'decision' => 'reconcile', 'note' => 'Balanced drawer verified independently.',
    ])->assertOk()->assertJsonPath('data.status', 'reconciled')
        ->assertJsonPath('data.expectedCashMinor', 15000);

    expect(DB::table('folio_payment_records')->where('id', $payment)->value('method'))
        ->toBe('cash');
    expect(DB::table('cashier_shift_events')->where('shift_id', $shift)
        ->orderBy('id')->pluck('event')->all())
        ->toBe(['opened','cash_received','submitted','reconciled']);
 })->with(['front desk cashier' => 'front_desk', 'admin cashier' => 'admin']);

it('shows only the signed-in cashier\'s open shift even when a manager can list every employee', function (): void {
    $fx = cashier52Hotel();
    $base = '/api/v1/hotels/'.$fx['hotel']->id;
    Sanctum::actingAs($fx['cashier'], ['hotel:read', 'booking:write']);
    $cashierShift = $this->postJson($base.'/cashier-shifts', [
        'openingFloatMinor' => 7500,
    ])->assertCreated()->json('data.id');
    $this->getJson($base.'/cashier-shifts/current')->assertOk()
        ->assertJsonPath('data.id', $cashierShift)
        ->assertJsonPath('data.cashierId', (string) $fx['cashier']->id);

    Sanctum::actingAs($fx['manager'], ['hotel:read', 'hotel:write']);
    $this->getJson($base.'/cashier-shifts')->assertOk()->assertJsonCount(1, 'data');
    $this->getJson($base.'/cashier-shifts/current')->assertOk()
        ->assertJsonPath('data', null);
    $managerShift = $this->postJson($base.'/cashier-shifts', [
        'openingFloatMinor' => 3000,
    ])->assertCreated()->json('data.id');
    $this->getJson($base.'/cashier-shifts/current')->assertOk()
        ->assertJsonPath('data.id', $managerShift)
        ->assertJsonPath('data.cashierId', (string) $fx['manager']->id);
    $this->getJson($base.'/cashier-shifts')->assertOk()->assertJsonCount(2, 'data');

    Sanctum::actingAs($fx['cashier'], ['hotel:read', 'booking:write']);
    $this->getJson($base.'/cashier-shifts/current')->assertOk()
        ->assertJsonPath('data.id', $cashierShift);
    $this->getJson($base.'/cashier-shifts/'.$managerShift)->assertNotFound();

    $housekeeper = cashier52User($fx['hotel'], 'housekeeping');
    Sanctum::actingAs($housekeeper, ['hotel:read']);
    $this->getJson($base.'/cashier-shifts/current')->assertForbidden();
});


it('resolves a flagged drawer only after a balanced recount and independent approval', function (): void {
    $fx = cashier52Hotel();
    $hotel = $fx['hotel'];
    $base = '/api/v1/hotels/'.$hotel->id.'/cashier-shifts';
    Sanctum::actingAs($fx['manager'], ['hotel:read','hotel:write']);
    $shift = $this->postJson($base, ['openingFloatMinor' => 50000])->assertCreated()->json('data.id');
    $path = $base.'/'.$shift;
    $this->postJson($path.'/close', ['countedCashMinor' => 47500])->assertOk()->assertJsonPath('data.status', 'submitted');
    $reviewer = cashier52User($hotel, 'admin');
    Sanctum::actingAs($reviewer, ['hotel:read','hotel:write']);
    $this->postJson($path.'/reconcile', ['decision' => 'flag', 'note' => 'Investigate shortage'])->assertOk();
    $input = ['countedCashMinor' => 47500, 'evidenceReference' => 'COUNT-01', 'note' => 'Recounted physical drawer'];
    $this->postJson($path.'/recount', $input)->assertForbidden();
    Sanctum::actingAs($fx['manager'], ['hotel:read','hotel:write']);
    $first = $this->postJson($path.'/recount', $input)->assertOk()->json('data.latestRecount.id');
    $this->postJson($path.'/approve-recount', ['recountId' => $first, 'note' => 'Reviewed drawer evidence'])->assertForbidden();
    Sanctum::actingAs($reviewer, ['hotel:read','hotel:write']);
    $this->postJson($path.'/approve-recount', ['recountId' => $first, 'note' => 'Reviewed drawer evidence'])->assertStatus(409);
    Sanctum::actingAs($fx['manager'], ['hotel:read','hotel:write']);
    $second = $this->postJson($path.'/recount', array_replace($input, ['countedCashMinor' => 50000,
        'evidenceReference' => 'COUNT-02', 'note' => 'Found omitted cash envelope']))->assertOk()
        ->assertJsonPath('data.countedCashMinor', 47500)->assertJsonPath('data.varianceMinor', -2500)
        ->json('data.latestRecount.id');
    Sanctum::actingAs($reviewer, ['hotel:read','hotel:write']);
    $this->postJson($path.'/approve-recount', ['recountId' => $first, 'note' => 'Stale evidence review'])->assertStatus(409);
    $this->postJson($path.'/approve-recount', ['recountId' => $second, 'note' => 'Independently counted and verified envelope'])
        ->assertOk()->assertJsonPath('data.status', 'reconciled')->assertJsonPath('data.varianceMinor', 0);
    $this->postJson($path.'/approve-recount', ['recountId' => $second, 'note' => 'Duplicate approval'])->assertStatus(409);
    $events = DB::table('cashier_shift_events')->where('shift_id', $shift)->orderBy('id')->get();
    expect($events->pluck('event')->all())->toBe(['opened','submitted','flagged','recount_submitted','recount_submitted','reconciled']);
    $details = json_decode($events->last()->details, true, 512, JSON_THROW_ON_ERROR);
    expect($details['originalCountedCashMinor'])->toBe(47500)->and($details['originalVarianceMinor'])->toBe(-2500)
        ->and($details['resolution'])->toBe('verified_recount');
});


it('posts an independently approved genuine drawer variance once and retains the physical cash difference', function (int $count, string $treatment, string $account): void {
    $fx = cashier52Hotel();
    $hotel = $fx['hotel'];
    $base = '/api/v1/hotels/'.$hotel->id.'/cashier-shifts';
    DB::table('financial_business_clocks')->insert(['hotel_id' => $hotel->id, 'business_date' => '2026-11-27', 'status' => 'open']);
    DB::table('financial_accounting_periods')->insert(['hotel_id' => $hotel->id, 'starts_on' => '2026-11-01', 'ends_on' => '2026-11-30', 'status' => 'open']);
    config(['financial_accounting.enable_cash_variance_disposition' => false]);
    Sanctum::actingAs($fx['manager'], ['hotel:read','hotel:write']);
    $shift = $this->postJson($base, ['openingFloatMinor' => 50000])->assertCreated()->json('data.id');
    $path = $base.'/'.$shift;
    $this->postJson($path.'/close', ['countedCashMinor' => $count])->assertOk()->assertJsonPath('data.status', 'submitted');
    $reviewer = cashier52User($hotel, 'admin');
    Sanctum::actingAs($reviewer, ['hotel:read','hotel:write']);
    $this->postJson($path.'/reconcile', ['decision' => 'flag', 'note' => 'Investigate physical variance'])->assertOk();
    Sanctum::actingAs($fx['manager'], ['hotel:read','hotel:write']);
    $recount = $this->postJson($path.'/recount', ['countedCashMinor' => $count,
        'evidenceReference' => 'SIGNED-COUNT-27', 'note' => 'Physical recount confirms discrepancy'])->assertOk()->json('data.latestRecount.id');
    $input = ['recountId' => $recount, 'treatment' => $treatment, 'note' => 'Independently verified physical count and approved accounting treatment', 'confirmed' => true];
    Sanctum::actingAs($reviewer, ['hotel:read','hotel:write']);
    $this->postJson($path.'/approve-variance', $input)->assertStatus(409);
    config(['financial_accounting.enable_cash_variance_disposition' => true]);
    Sanctum::actingAs($fx['manager'], ['hotel:read','hotel:write']);
    $this->postJson($path.'/approve-variance', $input)->assertForbidden();
    Sanctum::actingAs($reviewer, ['hotel:read','hotel:write']);
    $this->postJson($path.'/approve-variance', array_replace($input, ['treatment' => $treatment === 'shortage_expense' ? 'overage_income' : 'shortage_expense']))->assertStatus(409);
    $this->postJson($path.'/approve-variance', array_replace($input, ['recountId' => '999999']))->assertStatus(409);
    expect(app(\App\Services\Finance\FinancialBusinessDayCloseService::class)->pendingReviewBlockers((int) $hotel->id))->toHaveKey('cashier_shifts');
    $journal = $this->postJson($path.'/approve-variance', $input)->assertOk()
        ->assertJsonPath('data.status', 'reconciled')->assertJsonPath('data.varianceMinor', $count - 50000)
        ->assertJsonPath('data.varianceDisposition.treatment', $treatment)->json('data.varianceDisposition.journalId');
    $this->postJson($path.'/approve-variance', $input)->assertStatus(409);
    $this->assertDatabaseHas('financial_posting_journals', ['id' => $journal, 'hotel_id' => $hotel->id,
        'source_type' => 'cashier_variance', 'source_reference' => $shift]);
    $amount = abs($count - 50000);
    $this->assertDatabaseHas('financial_posting_lines', ['journal_id' => $journal, 'account_code' => $account,
        'debit_minor' => $count < 50000 ? $amount : 0, 'credit_minor' => $count > 50000 ? $amount : 0]);
    $this->assertDatabaseHas('financial_posting_lines', ['journal_id' => $journal, 'account_code' => 'cashier_cash',
        'debit_minor' => $count > 50000 ? $amount : 0, 'credit_minor' => $count < 50000 ? $amount : 0]);
    expect(DB::table('financial_posting_journals')->where('hotel_id', $hotel->id)->count())->toBe(1);
    expect(app(\App\Services\Finance\FinancialBusinessDayCloseService::class)->pendingReviewBlockers((int) $hotel->id))->not->toHaveKey('cashier_shifts');
    $diagnostics = app(\App\Services\Finance\ExtendedFinancialIntegrityDiagnostics::class);
    expect($diagnostics->report($hotel, null, null)['issues'])->toBe([]);
    DB::table('financial_posting_lines')->where('journal_id', $journal)->where('account_code', $account)->update(['account_code' => 'wrong_account']);
    expect(array_column($diagnostics->report($hotel, null, null)['issues'], 'reason'))->toContain('invalid_cashier_reconciliation');
})->with([
    'shortage' => [47500, 'shortage_expense', 'cash_shortage_expense'],
    'overage' => [51200, 'overage_income', 'cash_overage_income'],
]);

it('preserves existing drawer history and rejects new drawer writes when cashier shifts are disabled', function (): void {
    $fx = cashier52Hotel();
    $hotel = $fx['hotel'];
    $base = '/api/v1/hotels/'.$hotel->id;
    Sanctum::actingAs($fx['cashier'], ['hotel:read', 'booking:write']);
    $id = $this->postJson($base.'/cashier-shifts', ['openingFloatMinor' => 10000])
        ->assertCreated()->json('data.id');
    config(['financial_accounting.cashier_shifts_enabled' => false]);
    $this->postJson($base.'/cashier-shifts', ['openingFloatMinor' => 0])->assertConflict();
    $this->postJson($base.'/cashier-shifts/'.$id.'/close', ['countedCashMinor' => 10000])->assertConflict();
    $this->getJson($base.'/cashier-shifts/'.$id)->assertOk()->assertJsonPath('data.status', 'open');
    $this->assertDatabaseCount('cashier_shifts', 1);
    config(['financial_accounting.cashier_shifts_enabled' => true]);
    $this->postJson($base.'/cashier-shifts/'.$id.'/close', ['countedCashMinor' => 10000])->assertOk();
});

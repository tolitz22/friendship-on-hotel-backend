<?php

declare(strict_types=1);

use App\Domain\Reservations\CashierShiftService;
use App\Domain\Reservations\FolioAccountingService;
use App\Domain\Reservations\ReservationStayLifecycleService;
use App\Domain\Reservations\SimplifiedCashCheckoutPolicy;
use App\Models\Hotel;
use App\Models\HotelMembership;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\User;
use Laravel\Sanctum\Sanctum;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

uses(RefreshDatabase::class);

function simplifiedCashFixture(): array
{
    $hotel = Hotel::create(['name' => 'Cashier Policy Test Hotel', 'timezone' => 'Asia/Manila']);
    $type = RoomType::create([
        'hotel_id' => $hotel->id, 'name' => 'Standard', 'max_occupancy' => 2,
    ]);
    $room = Room::create([
        'hotel_id' => $hotel->id, 'room_type_id' => $type->id, 'number' => '105',
    ]);
    $cashier = User::create([
        'name' => 'Cashier A', 'email' => 'simple-cashier@example.test',
        'password' => 'testing-only', 'is_active' => true,
    ]);
    $owner = User::create([
        'name' => 'Owner B', 'email' => 'simple-owner@example.test',
        'password' => 'testing-only', 'is_active' => true,
    ]);
    foreach ([[$cashier, 'front_desk'], [$owner, 'admin']] as [$user, $role]) {
        HotelMembership::create([
            'hotel_id' => $hotel->id, 'user_id' => $user->id,
            'role' => $role, 'is_active' => true,
        ]);
    }
    $booking = DB::table('reservation_records')->insertGetId([
        'hotel_id' => $hotel->id, 'room_type_id' => $type->id,
        'assigned_room_id' => $room->id,
        'reference' => 'SIMPLE-CASH-BOOKING-1',
        'check_in' => now('Asia/Manila')->subDay()->toDateString(),
        'check_out' => now('Asia/Manila')->toDateString(),
        'lifecycle_state' => 'checked_in', 'created_at' => now(), 'updated_at' => now(),
    ]);
    $folio = DB::table('reservation_folios')->insertGetId([
        'hotel_id' => $hotel->id, 'reservation_record_id' => $booking,
        'currency' => 'PHP', 'created_by' => $cashier->id,
        'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('folio_entries')->insert([
        'hotel_id' => $hotel->id, 'folio_id' => $folio,
        'entry_type' => 'room_night', 'description' => 'Nightly room charge',
        'stay_date' => now('Asia/Manila')->subDay()->toDateString(),
        'amount_minor' => 840000, 'actor_id' => $cashier->id,
        'created_at' => now(), 'updated_at' => now(),
    ]);
    return [$hotel, $booking, $folio, $cashier, $owner];
}

it('accepts ordinary cash without manager payment approval and permits cash-only checkout before drawer reconciliation', function (): void {
    config()->set('financial_accounting.simplified_cashier_mode', true);
    config()->set('financial_accounting.enable_verified_settlement', true);
    config()->set('financial_accounting.enable_live_folio_tax', false);
    [$hotel, $booking, $folio, $cashier, $owner] = simplifiedCashFixture();
    $shifts = app(CashierShiftService::class);
    $open = $shifts->open($hotel, $cashier->id, 200000);
    $receipt = $shifts->receive($hotel, $cashier->id, (int) $open['id'], $booking, [
        'requestKey' => 'simple-cash-tender-10000',
        'reference' => 'SIMPLE-RECEIPT-ONE',
        'amountMinor' => 840000, 'cashTenderedMinor' => 1000000,
        'changeGivenMinor' => 160000,
    ]);
    expect($receipt['status'])->toBe('staff_confirmed')
        ->and($shifts->details($hotel, $cashier->id, false, (int) $open['id'])['status'])->toBe('open')
        ->and(DB::table('folio_settlement_signoffs')->count())->toBe(0);
    $this->assertDatabaseHas('folio_payment_records', [
        'id' => $receipt['paymentId'], 'status' => 'staff_confirmed',
        'reviewed_by' => $cashier->id,
    ]);
    app(SimplifiedCashCheckoutPolicy::class)->requireEligible($hotel, $booking);
    $checkout = app(ReservationStayLifecycleService::class)->transition(
        $hotel, $cashier->id, $booking, 'check_out'
    );
    expect($checkout['status'])->toBe('checked_out')
        ->and(DB::table('folio_settlement_signoffs')->count())->toBe(0);
    expect(DB::table('housekeeping_tasks')->where('hotel_id', $hotel->id)
        ->where('type', 'checkout_clean')->count())->toBe(1);
    $audit = DB::table('simplified_cash_checkout_audits')->where('hotel_id', $hotel->id)
        ->where('reservation_record_id', $booking)->first();
    expect($audit)->not->toBeNull()
        ->and((int) $audit->recorded_charges_minor)->toBe(840000)
        ->and((int) $audit->net_cash_minor)->toBe(840000)
        ->and((int) $audit->receipt_count)->toBe(1)
        ->and((int) $audit->performed_by)->toBe($cashier->id)
        ->and(hash('sha256', $audit->receipt_snapshot))->toBe($audit->receipt_snapshot_sha256);
    $auditView = app(\App\Domain\Reservations\FolioSettlementService::class)
        ->statement($hotel, $booking)['routineCashCheckoutAudit'];
    expect($auditView['integrityValid'])->toBeTrue()
        ->and($auditView['performedByName'])->toBe('Cashier A')
        ->and($auditView['isIndependentFinancialSettlement'])->toBeFalse();

    // The shift remains independently reviewable after the guest departs.
    $shifts->close($hotel, $cashier->id, (int) $open['id'], 1040000,
        'Physical cash including opening float.');
    $reviewed = $shifts->reconcile($hotel, $owner->id, (int) $open['id'],
        'reconcile', 'Checked receipts against physically counted drawer cash.');
    expect($reviewed['status'])->toBe('reconciled');
});

it('refuses simplified checkout when guest payment is missing or a bank transfer is unverified', function (): void {
    config()->set('financial_accounting.simplified_cashier_mode', true);
    [$hotel, $booking, $folio, $cashier] = simplifiedCashFixture();
    $policy = app(SimplifiedCashCheckoutPolicy::class);
    try {
        $policy->requireEligible($hotel, $booking);
        test()->fail('No receipt cannot be treated as settled cash.');
    } catch (HttpException $e) {
        expect($e->getStatusCode())->toBe(409);
    }
    app(FolioAccountingService::class)->recordPayment($hotel, $booking, $cashier->id, [
        'requestKey' => 'unverified-bank-receipt',
        'method' => 'bank_transfer', 'reference' => 'BANK-NOT-VERIFIED',
        'amountMinor' => 840000,
    ]);
    try {
        $policy->requireEligible($hotel, $booking);
        test()->fail('Bank transfer cannot take cash-only fast checkout.');
    } catch (HttpException $e) {
        expect($e->getStatusCode())->toBe(409);
    }
});

it('blocks cash-only checkout when cash tender breakdown is missing or a correction exists', function (): void {
    config()->set('financial_accounting.simplified_cashier_mode', true);
    [$hotel, $booking, $folio, $cashier, $owner] = simplifiedCashFixture();
    DB::table('hotels')->where('id', $hotel->id)->update(['require_independent_payment_review' => true]);
    $shifts = app(CashierShiftService::class);
    $open = $shifts->open($hotel, $cashier->id, 0);
    $receipt = $shifts->receive($hotel, $cashier->id, (int) $open['id'], $booking, [
        'requestKey' => 'legacy-cash-no-breakdown',
        'reference' => 'LEGACY-CASH-SIMPLE', 'amountMinor' => 840000,
    ]);
    expect($receipt['status'])->toBe('pending_review');
    try {
        app(SimplifiedCashCheckoutPolicy::class)->requireEligible($hotel, $booking);
        test()->fail('Legacy cash evidence cannot bypass manager review.');
    } catch (HttpException $e) {
        expect($e->getStatusCode())->toBe(409);
    }
    app(FolioAccountingService::class)->review($hotel, $booking,
        (int) $receipt['paymentId'], $owner->id,
        ['decision' => 'confirm', 'note' => 'Cash receipt reviewed.']);
    try {
        app(SimplifiedCashCheckoutPolicy::class)->requireEligible($hotel, $booking);
        test()->fail('Missing tender/change remains ineligible despite confirmation.');
    } catch (HttpException $e) {
        expect($e->getStatusCode())->toBe(409);
    }
});

it('does not allow ordinary folio changes after simplified checkout', function (): void {
    config()->set('financial_accounting.simplified_cashier_mode', true);
    [$hotel, $booking, $folio, $cashier, $owner] = simplifiedCashFixture();
    DB::table('reservation_records')->where('id', $booking)->update([
        'lifecycle_state' => 'checked_out',
    ]);
    try {
        app(FolioAccountingService::class)->recordPayment($hotel, $booking, $cashier->id, [
            'requestKey' => 'late-cash-bank-mutation',
            'method' => 'bank_transfer', 'reference' => 'AFTER-CHECKOUT-PAYMENT',
            'amountMinor' => 1000,
        ]);
        test()->fail('Ordinary post-checkout payment writes should remain locked.');
    } catch (HttpException $e) {
        expect($e->getStatusCode())->toBe(409);
    }
});

it('blocks unsettled payment evidence when simplified mode is disabled', function (): void {
    config()->set('financial_accounting.simplified_cashier_mode', false);
    config()->set('financial_accounting.enable_verified_settlement', true);
    [$hotel, $booking, $folio, $cashier] = simplifiedCashFixture();
    DB::table('hotels')->where('id', $hotel->id)->update(['require_independent_payment_review' => true]);
    $shifts = app(CashierShiftService::class);
    $open = $shifts->open($hotel, $cashier->id, 0);
    $receipt = $shifts->receive($hotel, $cashier->id, (int) $open['id'], $booking, [
        'requestKey' => 'strict-mode-receipt-01', 'reference' => 'STRICT-CASH-PAYMENT',
        'amountMinor' => 840000, 'cashTenderedMinor' => 1000000,
        'changeGivenMinor' => 160000,
    ]);
    expect($receipt['status'])->toBe('pending_review');
    try {
        app(ReservationStayLifecycleService::class)->transition(
            $hotel, $cashier->id, $booking, 'check_out'
        );
        test()->fail('Unverified payments must not bypass reconciliation.');
    } catch (HttpException $e) {
        expect($e->getStatusCode())->toBe(409);
    }
});

it('allows a fully reconciled bank-transfer folio to check out without a manager signature', function (): void {
    config()->set('financial_accounting.simplified_cashier_mode', false);
    config()->set('financial_accounting.enable_verified_settlement', true);
    [$hotel, $booking, $folio, $cashier, $owner] = simplifiedCashFixture();
    DB::table('hotels')->where('id', $hotel->id)->update(['require_independent_payment_review' => true]);
    $reviewer = User::create([
        'name'=>'Independent reviewer',
        'email'=>'checkout-signature-reviewer@example.test',
        'password'=>'testing-only', 'is_active'=>true,
    ]);
    $accounting = app(FolioAccountingService::class);
    $settlement = app(\App\Domain\Reservations\FolioSettlementService::class);
    $payment = $accounting->recordPayment($hotel, $booking, $cashier->id, [
        'requestKey'=>'unsigned-checkout-bank-payment',
        'method'=>'bank_transfer', 'reference'=>'BANK-CHECKOUT-READY',
        'amountMinor'=>840000,
    ]);
    // A recorded but unverified bank transfer is not ready for checkout.
    try {
        app(ReservationStayLifecycleService::class)->transition(
            $hotel, $cashier->id, $booking, 'check_out');
        test()->fail('Unverified payment must block checkout.');
    } catch (HttpException $e) {
        expect($e->getStatusCode())->toBe(409);
    }
    $accounting->review($hotel, $booking, (int)$payment['id'], $owner->id, [
        'decision'=>'confirm', 'note'=>'Reviewed bank payment evidence.',
    ]);
    $verification = $settlement->prepareVerification($hotel, $booking,
        (int)$payment['id'], $owner->id, 'bank_statement', 'BANK-CHECKOUT-VERIFIED');
    $settlement->reviewVerification($hotel, $booking, (int)$verification['id'],
        $reviewer->id, 'verify', 'Independently checked bank record.');
    $settlement->allocate($hotel, $booking, (int)$payment['id'], $owner->id,
        'checkout-without-signature-allocation', 'guest', 'Guest bill', 840000, null);
    expect($settlement->statement($hotel, $booking)['canSignOff'])->toBeTrue()
        ->and(DB::table('folio_settlement_signoffs')->where('hotel_id',$hotel->id)->count())->toBe(0);
    Sanctum::actingAs($cashier, ['hotel:read','booking:write']);
    $this->postJson('/api/v1/hotels/'.$hotel->id.'/bookings/'.$booking.'/check-out')
        ->assertOk()->assertJsonPath('data.status','checked_out');
    expect(DB::table('folio_settlement_signoffs')->where('hotel_id',$hotel->id)->count())
        ->toBe(0);
});


it('allows a fully staff-confirmed bank payment to check out before final verification or allocation', function (): void {
    config()->set('financial_accounting.simplified_cashier_mode', false);
    config()->set('financial_accounting.enable_verified_settlement', true);
    config()->set('financial_accounting.enable_live_folio_tax', false);
    [$hotel, $booking, $folio, $cashier, $owner] = simplifiedCashFixture();
    DB::table('hotels')->where('id', $hotel->id)->update(['require_independent_payment_review' => true]);
    $accounting = app(FolioAccountingService::class);
    $payment = $accounting->recordPayment($hotel, $booking, $cashier->id, [
        'requestKey'=>'operational-checkout-confirmed-bank',
        'method'=>'bank_transfer', 'reference'=>'BANK-OPERATIONAL-READY',
        'amountMinor'=>840000,
    ]);
    $accounting->review($hotel, $booking, (int) $payment['id'], $owner->id, [
        'decision'=>'confirm', 'note'=>'Staff confirmed receipt of the guest payment.',
    ]);
    $settlement = app(\App\Domain\Reservations\FolioSettlementService::class);
    expect($settlement->statement($hotel, $booking)['canSignOff'])->toBeFalse();
    Sanctum::actingAs($cashier, ['hotel:read','booking:write']);
    $this->postJson('/api/v1/hotels/'.$hotel->id.'/bookings/'.$booking.'/check-out')
        ->assertOk()->assertJsonPath('data.status','checked_out');
    $after = $settlement->statement($hotel, $booking);
    expect($after['canSignOff'])->toBeFalse()
        ->and($after['verifiedPaymentsMinor'])->toBe(0)
        ->and($after['verifiedAllocatedMinor'])->toBe(0)
        ->and($after['signed'])->toBeFalse();
    expect(DB::table('reservation_turnover_links')->where('hotel_id',$hotel->id)
        ->where('reservation_record_id',$booking)->count())->toBe(1);
});

it('permits an authorized front desk checkout through the API without an independent manager payment signoff', function (): void {
    config()->set('financial_accounting.simplified_cashier_mode', true);
    config()->set('financial_accounting.enable_verified_settlement', true);
    [$hotel, $booking, $folio, $cashier, $owner] = simplifiedCashFixture();
    $shifts = app(CashierShiftService::class);
    $open = $shifts->open($hotel, $cashier->id, 0);
    $shifts->receive($hotel, $cashier->id, (int) $open['id'], $booking, [
        'requestKey' => 'front-desk-api-fast-checkout-01',
        'reference' => 'CASH-CHECKOUT-API', 'amountMinor' => 840000,
        'cashTenderedMinor' => 1000000, 'changeGivenMinor' => 160000,
    ]);
    Sanctum::actingAs($cashier, ['hotel:read', 'booking:write']);
    $this->postJson('/api/v1/hotels/'.$hotel->id.'/bookings/'.$booking.'/check-out')
        ->assertOk()->assertJsonPath('data.status', 'checked_out');
    expect(DB::table('cashier_shifts')->where('id', $open['id'])->value('status'))
        ->toBe('open');
    $this->assertDatabaseHas('reservation_records', [
        'id' => $booking, 'lifecycle_state' => 'checked_out',
    ]);
    expect(DB::table('folio_settlement_signoffs')->where('hotel_id', $hotel->id)->count())
        ->toBe(0);
});

it('detects out-of-band modification of an operational cash checkout snapshot', function (): void {
    config()->set('financial_accounting.simplified_cashier_mode', true);
    [$hotel, $booking, $folio, $cashier] = simplifiedCashFixture();
    $shift = app(CashierShiftService::class)->open($hotel, $cashier->id, 0);
    app(CashierShiftService::class)->receive($hotel, $cashier->id, (int) $shift['id'], $booking, [
        'requestKey' => 'audit-immutable-tampering',
        'reference' => 'SIMPLE-AUDIT-INTEGRITY', 'amountMinor' => 840000,
        'cashTenderedMinor' => 1000000, 'changeGivenMinor' => 160000,
    ]);
    app(ReservationStayLifecycleService::class)->transition($hotel, $cashier->id, $booking, 'check_out');
    DB::table('simplified_cash_checkout_audits')->where('hotel_id', $hotel->id)
        ->where('reservation_record_id', $booking)
        ->update(['receipt_snapshot' => '{"changed":true}']);
    $view = app(\App\Domain\Reservations\FolioSettlementService::class)
        ->statement($hotel, $booking)['routineCashCheckoutAudit'];
    expect($view['integrityValid'])->toBeFalse();
});

it('preserves a previously signed strict bank settlement without manufacturing a cash checkout audit', function (): void {
    config()->set('financial_accounting.simplified_cashier_mode', false);
    config()->set('financial_accounting.enable_verified_settlement', true);
    [$hotel, $booking, $folio, $cashier, $owner] = simplifiedCashFixture();
    DB::table('hotels')->where('id', $hotel->id)->update(['require_independent_payment_review' => true]);
    $secondReviewer = User::create([
        'name' => 'Independent finance reviewer',
        'email' => 'cash-strict-reviewer@example.test',
        'password' => 'testing-only', 'is_active' => true,
    ]);
    $accounting = app(FolioAccountingService::class);
    $settlement = app(\App\Domain\Reservations\FolioSettlementService::class);
    $payment = $accounting->recordPayment($hotel, $booking, $cashier->id, [
        'requestKey' => 'strict-signed-bank-payment',
        'method' => 'bank_transfer', 'reference' => 'BANK-STRICT-SIGN',
        'amountMinor' => 840000,
    ]);
    $accounting->review($hotel, $booking, (int) $payment['id'], $owner->id, [
        'decision' => 'confirm', 'note' => 'Bank statement reviewed.',
    ]);
    $verification = $settlement->prepareVerification($hotel, $booking,
        (int) $payment['id'], $owner->id, 'bank_statement', 'BANK-REF-STRICT-0001');
    $settlement->reviewVerification($hotel, $booking, (int) $verification['id'],
        $secondReviewer->id, 'verify', 'Independently compared bank statement details.');
    $settlement->allocate($hotel, $booking, (int) $payment['id'], $owner->id,
        'strict-cash-test-allocation', 'guest', 'Guest payment', 840000, null);
    expect($settlement->statement($hotel, $booking)['canSignOff'])->toBeTrue();
    $settlement->signoff($hotel, $booking, $owner->id);

    config()->set('financial_accounting.simplified_cashier_mode', true);
    app(ReservationStayLifecycleService::class)->transition(
        $hotel, $cashier->id, $booking, 'check_out'
    );
    expect(DB::table('simplified_cash_checkout_audits')->where('hotel_id', $hotel->id)->count())
        ->toBe(0);
    expect($settlement->statement($hotel, $booking)['signedSnapshotIntegrity'])->toBeTrue();
});

it('lets front desk add an incidental after a cash payment and checkout once the extra balance is received', function (): void {
    config()->set('financial_accounting.simplified_cashier_mode', true);
    config()->set('financial_accounting.enable_verified_settlement', true);
    [$hotel, $booking, $folio, $cashier] = simplifiedCashFixture();
    $shift = app(CashierShiftService::class)->open($hotel, $cashier->id, 0);
    app(CashierShiftService::class)->receive($hotel, $cashier->id, (int) $shift['id'], $booking, [
        'requestKey' => 'incident-room-payment-001',
        'reference' => 'ROOM-CASH-PAYMENT', 'amountMinor' => 840000,
        'cashTenderedMinor' => 1000000, 'changeGivenMinor' => 160000,
    ]);
    Sanctum::actingAs($cashier, ['hotel:read','booking:write']);
    $url = '/api/v1/hotels/'.$hotel->id.'/bookings/'.$booking.'/incidental-charges';
    $payload = [
        'requestKey' => 'incident-food-001', 'category' => 'Food and drinks',
        'description' => 'Bottled water and snacks', 'amountMinor' => 50000,
    ];
    $response = $this->postJson($url, $payload)->assertCreated();
    $this->postJson($url, $payload)->assertOk()
        ->assertJsonPath('data.id', $response->json('data.id'))
        ->assertJsonPath('data.replayed', true);
    $this->assertDatabaseHas('folio_adjustments', [
        'hotel_id' => $hotel->id, 'folio_id' => $folio,
        'amount_minor' => 50000, 'kind' => 'debit', 'is_routine_incidental' => 1,
    ]);
    expect(DB::table('folio_adjustments')->where('folio_id', $folio)->count())->toBe(1);
    $statement = app(\App\Domain\Reservations\FolioSettlementService::class)->statement($hotel, $booking);
    expect($statement['netRecordedChargesMinor'])->toBe(890000);
    expect($statement['routineCashCheckoutEligible'])->toBeFalse();
    app(CashierShiftService::class)->receive($hotel, $cashier->id, (int) $shift['id'], $booking, [
        'requestKey' => 'incident-extra-cash-002', 'reference' => 'EXTRA-CASH-PAYMENT',
        'amountMinor' => 50000, 'cashTenderedMinor' => 50000, 'changeGivenMinor' => 0,
    ]);
    expect(app(\App\Domain\Reservations\FolioSettlementService::class)
        ->statement($hotel, $booking)['routineCashCheckoutEligible'])->toBeTrue();
    $this->postJson('/api/v1/hotels/'.$hotel->id.'/bookings/'.$booking.'/check-out')
        ->assertOk()->assertJsonPath('data.status', 'checked_out');
    expect(DB::table('simplified_cash_checkout_audits')->where('hotel_id', $hotel->id)
        ->value('net_cash_minor'))->toBe(890000);
    $this->postJson($url, [
        'requestKey' => 'incident-after-checkout',
        'category' => 'Minibar', 'description' => 'Bottled water', 'amountMinor' => 1000,
    ])->assertStatus(409);
});

it('does not let incidental endpoint create discounts, arbitrary categories or damage penalties', function (): void {
    [$hotel, $booking, $folio, $cashier, $manager] = simplifiedCashFixture();
    Sanctum::actingAs($cashier, ['hotel:read','booking:write']);
    $url = '/api/v1/hotels/'.$hotel->id.'/bookings/'.$booking.'/incidental-charges';
    $base = [
        'requestKey' => 'incident-invalid-001', 'category' => 'Minibar',
        'description' => 'Small water bottle', 'amountMinor' => 5000,
    ];
    $this->postJson($url, [...$base, 'kind' => 'credit', 'category' => 'Damage fee'])
        ->assertUnprocessable();
    $this->postJson($url, [...$base, 'amountMinor' => -5000])
        ->assertUnprocessable();
    expect(DB::table('folio_adjustments')->count())->toBe(0);
});

it('keeps manager-only credits out of simplified cash checkout', function (): void {
    config()->set('financial_accounting.simplified_cashier_mode', true);
    [$hotel, $booking, $folio, $cashier, $manager] = simplifiedCashFixture();
    app(FolioAccountingService::class)->adjust($hotel, $booking, $manager->id, [
        'requestKey' => 'independent-manager-credit',
        'kind' => 'credit', 'amountMinor' => 10000,
        'reason' => 'Manager-approved correction',
    ]);
    $view = app(\App\Domain\Reservations\FolioSettlementService::class)
        ->statement($hotel, $booking);
    expect($view['routineCashCheckoutEligible'])->toBeFalse();
});

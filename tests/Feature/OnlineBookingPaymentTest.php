<?php

declare(strict_types=1);

use App\Domain\Reservations\OnlineBookingPolicyService;
use App\Models\Hotel;
use App\Models\HotelMembership;
use App\Models\RoomType;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

function sandboxPaymentFixture(): array
{
    $hotel = Hotel::create(['name' => 'Sandbox payments', 'currency' => 'PHP']);
    $room = RoomType::create(['hotel_id' => $hotel->id, 'name' => 'Deluxe', 'max_occupancy' => 2]);
    $user = User::create(['name' => 'Sandbox Admin', 'email' => uniqid().'@example.test', 'password' => 'TestPassword123!']);
    HotelMembership::create(['hotel_id' => $hotel->id, 'user_id' => $user->id, 'role' => 'admin', 'is_active' => true]);
    Sanctum::actingAs($user, ['hotel:read', 'hotel:write']);
    DB::table('hotel_public_profiles')->insert(['hotel_id' => $hotel->id, 'slug' => 'sandbox-payments', 'public_name' => 'Sandbox', 'publication_ready' => true]);
    DB::table('online_booking_policy_versions')->insert(['hotel_id' => $hotel->id, 'revision' => 1,
        'settings' => json_encode([...OnlineBookingPolicyService::DEFAULTS, 'activationRequested' => true]), 'created_by' => $user->id]);
    config(['booking.public_catalog_enabled' => true, 'booking.public_catalog_hotel_ids' => (string) $hotel->id,
        'booking.public_holds_enabled' => true, 'online_payments.sandbox_enabled' => true,
        'online_payments.secret_key' => 'sk_test_fixture', 'online_payments.hotel_id' => $hotel->id,
        'online_payments.return_url' => 'https://example.test/booking-return', 'online_payments.methods' => 'gcash,card',
        'paymongo_sandbox.enabled' => true, 'paymongo_sandbox.hotel_id' => $hotel->id,
        'paymongo_sandbox.webhook_secret' => str_repeat('x', 64)]);
    $id = (string) Str::uuid();
    $secret = bin2hex(random_bytes(32));
    DB::table('online_booking_holds')->insert(['id' => $id, 'hotel_id' => $hotel->id, 'room_type_id' => $room->id,
        'check_in' => now()->addDays(2)->toDateString(), 'check_out' => now()->addDays(3)->toDateString(),
        'status' => 'held', 'expires_at' => now()->addMinutes(15), 'checkout_secret_hash' => hash('sha256', $secret),
        'quote_token_hash' => hash('sha256', $id), 'quote_snapshot' => json_encode(['purpose' => 'public_quote',
            'hotelId' => (string) $hotel->id, 'quote' => ['paymentChoice' => 'online', 'currency' => 'PHP', 'advanceMinor' => 140000]])]);
    return [$hotel, $id, $secret];
}

it('creates a single hosted test checkout and verifies a paid event without financial writes', function (): void {
    [$hotel, $id, $secret] = sandboxPaymentFixture();
    $path = '/api/v1/public/hotels/sandbox-payments/payment-sessions';
    $reference = 'PMS-TEST-'.$id;
    Http::preventStrayRequests();
    Http::fake([
        'https://api.paymongo.com/v2/checkout_sessions' => Http::response(['data' => ['id' => 'cs_fixture', 'attributes' => ['checkout_url' => 'https://checkout.paymongo.com/cs_fixture']]]),
        'https://api.paymongo.com/v1/checkout_sessions/cs_fixture' => Http::response(['data' => ['id' => 'cs_fixture', 'attributes' => [
            'reference_number' => $reference, 'status' => 'active', 'payments' => [['id' => 'pay_fixture', 'attributes' => [
                'status' => 'paid', 'currency' => 'PHP', 'livemode' => false, 'amount' => 140000, 'fee' => 1000, 'net_amount' => 139000]]]]]]),
    ]);
    $input = ['holdId' => $id, 'checkoutSecret' => $secret, 'amountMinor' => 1];
    config(['online_payments.sandbox_enabled' => false]);
    $this->postJson($path, $input)->assertNotFound();
    config(['online_payments.sandbox_enabled' => true]);
    $this->postJson($path, $input)->assertOk()->assertJsonPath('data.amountMinor', 140000)->assertJsonPath('data.status', 'active');
    $this->postJson($path, $input)->assertOk()->assertJsonPath('data.status', 'active');
    Http::assertSentCount(1);
    Http::assertSent(fn ($request) => $request['data']['attributes']['line_items'][0]['amount'] === 140000);
    $this->postJson($path.'/'.$id.'/status', ['checkoutSecret' => bin2hex(random_bytes(32))])->assertNotFound();
    $event = ['data' => ['id' => 'evt_fixture_paid', 'attributes' => ['type' => 'checkout_session.payment.paid', 'livemode' => false,
        'data' => ['id' => 'cs_fixture', 'attributes' => ['reference_number' => $reference]]]]];
    $raw = json_encode($event, JSON_THROW_ON_ERROR);
    $time = (string) now()->timestamp;
    $sig = hash_hmac('sha256', $time.'.'.$raw, str_repeat('x', 64));
    $webhook = '/api/v1/integrations/paymongo/sandbox/events';
    $this->call('POST', $webhook, [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
        'HTTP_PAYMONGO_SIGNATURE' => 't='.$time.',te='.str_repeat('0',64).',li='], $raw)->assertUnauthorized();
    $headers = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_PAYMONGO_SIGNATURE' => 't='.$time.',te='.$sig.',li='];
    $this->call('POST', $webhook, [], [], [], $headers, $raw)->assertStatus(202);
    $this->call('POST', $webhook, [], [], [], $headers, $raw)->assertOk();
    Http::assertSentCount(2);
    $this->postJson($path.'/'.$id.'/status', ['checkoutSecret' => $secret])->assertOk()
        ->assertJsonPath('data.status', 'test_paid')->assertJsonPath('data.gatewayVerified', true)
        ->assertJsonPath('data.bookingConfirmed', false)->assertJsonPath('data.ledgerPosted', false)->assertJsonPath('data.checkoutUrl', null);
    $this->getJson('/api/v1/hotels/'.$hotel->id.'/online-booking-payments')->assertOk()->assertJsonPath('data.payments.0.netMinor', 139000);
    expect(DB::table('folio_payment_records')->count())->toBe(0);
    expect(DB::table('reservation_records')->count())->toBe(0);
    expect(DB::table('financial_posting_journals')->count())->toBe(0);
});

it('flags late sandbox payments without reviving an expired hold', function (): void {
    [$hotel, $id, $secret] = sandboxPaymentFixture();
    $reference = 'PMS-TEST-'.$id;
    Http::preventStrayRequests();
    Http::fake([
        'https://api.paymongo.com/v2/checkout_sessions' => Http::response(['data' => ['id' => 'cs_late', 'attributes' => ['checkout_url' => 'https://checkout.paymongo.com/cs_late']]]),
        'https://api.paymongo.com/v1/checkout_sessions/cs_late' => Http::response(['data' => ['id' => 'cs_late', 'attributes' => [
            'reference_number' => $reference, 'status' => 'active', 'payments' => [['id' => 'pay_late', 'attributes' => [
                'status' => 'paid', 'currency' => 'PHP', 'livemode' => false, 'amount' => 140000]]]]]]),
    ]);
    $this->postJson('/api/v1/public/hotels/sandbox-payments/payment-sessions', ['holdId' => $id, 'checkoutSecret' => $secret])->assertOk();
    DB::table('online_booking_holds')->where('id', $id)->update(['expires_at' => now()->subMinute(), 'status' => 'expired']);
    $this->postJson('/api/v1/hotels/'.$hotel->id.'/online-booking-payments/'.$id.'/reconcile')->assertOk()
        ->assertJsonPath('data.status', 'late_test_payment')->assertJsonPath('data.holdActive', false);
    expect(DB::table('online_booking_holds')->where('id', $id)->value('status'))->toBe('expired');
    expect(DB::table('folio_payment_records')->count())->toBe(0);
});

it('rehearses gateway payout matching without posting real journals or folio credits', function (): void {
    [$hotel, $hold, $secret] = sandboxPaymentFixture();
    DB::table('online_booking_holds')->where('id', $hold)->update(['quote_snapshot' => json_encode([
        'purpose' => 'public_quote', 'hotelId' => (string) $hotel->id,
        'quote' => ['paymentChoice' => 'online', 'currency' => 'PHP', 'advanceMinor' => 140000, 'roomTotalMinor' => 280000],
    ])]);
    DB::table('online_booking_payments')->insert(['hold_id' => $hold, 'hotel_id' => $hotel->id,
        'amount_minor' => 140000, 'currency' => 'PHP', 'reference' => 'PMS-TEST-'.$hold,
        'status' => 'test_paid', 'provider_session_id' => 'cs_accounting', 'provider_payment_id' => 'pay_accounting',
        'provider_fee_minor' => 3500, 'provider_net_minor' => 136500, 'observed_paid_at' => now()]);
    $path = '/api/v1/hotels/'.$hotel->id.'/online-booking-gateway-accounting';
    $this->getJson($path)->assertOk()->assertJsonPath('data.ledgerPosted', false)
        ->assertJsonPath('data.payments.0.allocationPreview.remainingRoomMinor', 140000)
        ->assertJsonPath('data.payments.0.receiptLines.0.accountCode', 'gateway_clearing');
    $input = ['holdIds' => [$hold], 'reference' => 'TEST-PAYOUT-001', 'evidenceReference' => 'TEST-STATEMENT-001', 'netMinor' => 136500];
    $this->postJson($path.'/payouts', [...$input, 'netMinor' => 136499])->assertUnprocessable();
    $id = $this->postJson($path.'/payouts', $input)->assertOk()->assertJsonPath('data.status', 'pending')->json('data.id');
    $this->postJson($path.'/payouts', $input)->assertOk()->assertJsonPath('data.id', $id);
    $this->postJson($path.'/payouts', [...$input, 'reference' => 'TEST-PAYOUT-002', 'evidenceReference' => 'TEST-STATEMENT-002'])->assertConflict();
    $this->postJson($path.'/payouts/'.$id.'/review', ['decision' => 'match', 'note' => 'Matched synthetic statement'])->assertForbidden();
    $reviewer = User::create(['name' => 'Second test admin', 'email' => uniqid().'@example.test', 'password' => 'TestPassword123!']);
    HotelMembership::create(['hotel_id' => $hotel->id, 'user_id' => $reviewer->id, 'role' => 'admin', 'is_active' => true]);
    Sanctum::actingAs($reviewer, ['hotel:read', 'hotel:write']);
    $this->postJson($path.'/payouts/'.$id.'/review', ['decision' => 'match', 'note' => 'Matched synthetic statement'])
        ->assertOk()->assertJsonPath('data.status', 'matched')->assertJsonPath('data.ledgerPosted', false);
    $this->postJson($path.'/payouts/'.$id.'/review', ['decision' => 'match', 'note' => 'Matched synthetic statement'])->assertOk();
    DB::table('online_booking_holds')->where('id', $hold)->update(['status' => 'expired', 'expires_at' => now()->subMinute()]);
    $this->getJson($path)->assertOk()->assertJsonPath('data.payments.0.requiresRefundReview', true)
        ->assertJsonPath('data.payments.0.allocationPreview', null);
    expect(DB::table('sandbox_gateway_payouts')->count())->toBe(1);
    expect(DB::table('sandbox_gateway_payout_items')->count())->toBe(1);
    expect(DB::table('reservation_records')->count())->toBe(0);
    expect(DB::table('folio_payment_records')->count())->toBe(0);
    expect(DB::table('financial_posting_journals')->count())->toBe(0);
});

it('retrieves only pinned live merchant evidence, without posting or reviving a hold', function (): void {
    [$hotel, $id, $secret] = sandboxPaymentFixture();
    $key = 'sk_live_fixture_only';
    config(['online_payments.live_retrieval_enabled' => true,
        'online_payments.live_checkout_enabled' => false,
        'online_payments.live_merchant_map' => $hotel->id.':merchant_fixture',
        'online_payments.live_credentials' => json_encode([(string) $hotel->id => [
            'merchantId' => 'merchant_fixture', 'secretKey' => $key,
            'returnUrl' => 'https://example.test/return', 'methods' => ['gcash'],
        ]])]);
    DB::table('online_booking_holds')->where('id', $id)->update(['created_at' => now()->subMinute()]);
    DB::table('online_booking_live_sessions')->insert(['hold_id' => $id, 'hotel_id' => $hotel->id,
        'merchant_id' => 'merchant_fixture', 'credential_fingerprint' => hash('sha256', $key),
        'reference' => 'PMS-LIVE-'.$id, 'amount_minor' => 140000, 'provider_session_id' => 'cs_livefixture',
        'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
    Http::preventStrayRequests();
    $payload = ['data' => ['id' => 'cs_livefixture', 'attributes' => [
        'reference_number' => 'PMS-LIVE-'.$id, 'livemode' => true, 'status' => 'active',
        'payments' => [['id' => 'pay_livefixture', 'attributes' => [
            'status' => 'paid', 'currency' => 'PHP', 'livemode' => true, 'amount' => 140000,
            'fee' => 3500, 'net_amount' => 136500, 'paid_at' => now()->timestamp]]]]]];
    Http::fake(['https://api.paymongo.com/v1/checkout_sessions/cs_livefixture' => Http::response($payload)]);
    $public = '/api/v1/public/hotels/sandbox-payments/live-payment-sessions';
    $path = '/api/v1/hotels/'.$hotel->id.'/online-booking-live-payments';
    $this->postJson($public, ['holdId' => $id, 'checkoutSecret' => $secret])->assertNotFound();
    $this->getJson($path)->assertOk()->assertJsonPath('data.merchantConfigured', true)
        ->assertJsonPath('data.checkoutEnabled', false)->assertJsonMissingPath('data.secretKey');
    DB::table('online_booking_live_sessions')->where('hold_id', $id)->update(['credential_fingerprint' => str_repeat('0',64)]);
    $this->postJson($path.'/'.$id.'/reconcile')->assertConflict();
    Http::assertNothingSent();
    DB::table('online_booking_live_sessions')->where('hold_id', $id)->update(['credential_fingerprint' => hash('sha256',$key)]);
    DB::table('online_booking_holds')->where('id',$id)->update(['status'=>'expired','expires_at'=>now()->subSecond()]);
    $this->postJson($path.'/'.$id.'/reconcile')->assertOk()->assertJsonPath('data.status','late_payment')
        ->assertJsonPath('data.verified',true)->assertJsonPath('data.bookingConfirmed',false);
    $this->postJson($path.'/'.$id.'/reconcile')->assertOk();
    Http::assertSentCount(1);
    Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Basic '.base64_encode($key.':')));
    $receipt=DB::table('online_booking_live_receipts')->where('hold_id',$id)->first();
    expect($receipt->mode)->toBe('live');
    expect((int)$receipt->net_minor)->toBe(136500);
    expect(DB::table('online_booking_holds')->where('id',$id)->value('status'))->toBe('expired');
    expect(DB::table('reservation_records')->count())->toBe(0);
    expect(DB::table('folio_payment_records')->count())->toBe(0);
    expect(DB::table('financial_posting_journals')->count())->toBe(0);
    $this->postJson($public.'/'.$id.'/status',['checkoutSecret'=>bin2hex(random_bytes(32))])->assertNotFound();
    $this->postJson($public.'/'.$id.'/status',['checkoutSecret'=>$secret])->assertOk()->assertJsonPath('data.checkoutUrl',null)
        ->assertJsonMissingPath('data.providerPaymentId');
});

it('imports live payout refund and dispute evidence once, without altering money or inventory', function (): void {
    [$hotel,$id,$secret]=sandboxPaymentFixture();
    $key='sk_live_fixture_only';
    config(['online_payments.live_retrieval_enabled'=>true,'online_payments.live_exception_import_enabled'=>false,
        'online_payments.live_merchant_map'=>$hotel->id.':merchant_fixture',
        'online_payments.live_credentials'=>json_encode([(string)$hotel->id=>['merchantId'=>'merchant_fixture',
            'secretKey'=>$key,'returnUrl'=>'https://example.test/return','methods'=>['gcash'],'payoutOrganizationId'=>'org_fixture']])]);
    DB::table('online_booking_holds')->where('id',$id)->update(['status'=>'expired','expires_at'=>now()->subMinute()]);
    DB::table('online_booking_live_receipts')->insert(['hold_id'=>$id,'hotel_id'=>$hotel->id,'merchant_id'=>'merchant_fixture',
        'provider_session_id'=>'cs_exceptionfixture','provider_payment_id'=>'pay_exceptionfixture','mode'=>'live','currency'=>'PHP',
        'gross_minor'=>140000,'fee_minor'=>3500,'net_minor'=>136500,'provider_paid_at'=>now()->subMinutes(2),
        'verified_at'=>now(),'evidence_sha256'=>str_repeat('a',64),'status'=>'verified']);
    $provider=['data'=>['id'=>'po_exception','type'=>'payout','attributes'=>['organization'=>['id'=>'org_fixture'],'currency'=>'PHP']]];
    $attrs=['payment_id'=>'pay_exceptionfixture','organization_id'=>'org_fixture','payout_id'=>'po_exception','livemode'=>true,'currency'=>'PHP','transaction_at'=>now()->timestamp];
    $tx=['pagination'=>['next_cursor'=>null],'data'=>[
        ['id'=>'ref_exception','type'=>'refund','attributes'=>[...$attrs,'balance_transaction_id'=>'bal_ref','amount'=>50000,'net_amount'=>50000]],
        ['id'=>'dp_exception','type'=>'dispute','attributes'=>[...$attrs,'balance_transaction_id'=>'bal_dp','amount'=>10000,'dispute_fee'=>2000,'net_amount'=>12000]],
    ]];
    Http::preventStrayRequests();
    Http::fake(['https://api.paymongo.com/v1/payouts/po_exception'=>Http::response($provider),
        'https://api.paymongo.com/v1/payouts/po_exception/transactions*'=>Http::response($tx)]);
    $path='/api/v1/hotels/'.$hotel->id.'/online-booking-live-exceptions';
    $this->postJson($path.'/import',['payoutId'=>'po_exception'])->assertConflict();
    Http::assertNothingSent();
    config(['online_payments.live_exception_import_enabled'=>true]);
    $this->postJson($path.'/import',['payoutId'=>'po_exception'])->assertOk()->assertJsonPath('data.imported',2)->assertJsonPath('data.ledgerPosted',false);
    $this->postJson($path.'/import',['payoutId'=>'po_exception'])->assertOk()->assertJsonPath('data.replayed',2)->assertJsonPath('data.imported',0);
    $this->getJson($path)->assertOk()->assertJsonCount(2,'data.exceptions')->assertJsonCount(1,'data.unappliedReceipts');
    $exception=DB::table('live_gateway_exceptions')->where('kind','refund')->first();
    $this->postJson($path.'/'.$exception->id.'/review',['note'=>'Reviewed the provider deduction','evidenceReviewed'=>true])->assertForbidden();
    $reviewer=User::create(['name'=>'Exception reviewer','email'=>uniqid().'@example.test','password'=>'TestPassword123!']);
    HotelMembership::create(['hotel_id'=>$hotel->id,'user_id'=>$reviewer->id,'role'=>'admin','is_active'=>true]);
    Sanctum::actingAs($reviewer,['hotel:read','hotel:write']);
    $this->postJson($path.'/'.$exception->id.'/review',['note'=>'Reviewed the provider deduction','evidenceReviewed'=>false])->assertUnprocessable();
    $this->postJson($path.'/'.$exception->id.'/review',['note'=>'Reviewed the provider deduction','evidenceReviewed'=>true])->assertOk()
        ->assertJsonPath('data.status','reviewed')->assertJsonPath('data.requiresFinancialReconciliation',true);
    expect(fn()=>\App\Services\Finance\LiveGatewayExceptionService::assertReceiptClear($hotel,'pay_exceptionfixture'))
        ->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class);
    expect(DB::table('live_gateway_exceptions')->count())->toBe(2);
    expect(DB::table('online_booking_holds')->where('id',$id)->value('status'))->toBe('expired');
    expect(DB::table('reservation_records')->count())->toBe(0);
    expect(DB::table('folio_payment_records')->count())->toBe(0);
    expect(DB::table('financial_posting_journals')->count())->toBe(0);
});

it('posts partial and full expired-hold refund deductions once without a booking or cash entry', function (): void {
    // This case intentionally replays many requests; production route throttles stay intact.
    $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
    [$hotel,$hold,$secret]=sandboxPaymentFixture();
    $key='sk_live_refundfixture';
    $date=now($hotel->timezone?:'Asia/Manila')->toDateString();
    config(['online_payments.live_retrieval_enabled'=>true,'online_payments.live_exception_import_enabled'=>true,
        'online_payments.live_refund_posting_enabled'=>false,'online_payments.live_merchant_map'=>$hotel->id.':merchant_fixture',
        'online_payments.live_credentials'=>json_encode([(string)$hotel->id=>['merchantId'=>'merchant_fixture',
            'secretKey'=>$key,'returnUrl'=>'https://example.test/return','methods'=>['gcash'],'payoutOrganizationId'=>'org_fixture']])]);
    DB::table('financial_business_clocks')->insert(['hotel_id'=>$hotel->id,'business_date'=>$date,'status'=>'open']);
    DB::table('financial_accounting_periods')->insert(['hotel_id'=>$hotel->id,'starts_on'=>$date,'ends_on'=>$date,'status'=>'open']);
    DB::table('online_booking_holds')->where('id',$hold)->update(['status'=>'expired','expires_at'=>now()->subMinute()]);
    DB::table('online_booking_live_receipts')->insert(['hold_id'=>$hold,'hotel_id'=>$hotel->id,'merchant_id'=>'merchant_fixture',
        'provider_session_id'=>'cs_refundfixture','provider_payment_id'=>'pay_refundfixture','mode'=>'live','currency'=>'PHP',
        'gross_minor'=>140000,'fee_minor'=>3500,'net_minor'=>136500,'provider_paid_at'=>now(),
        'verified_at'=>now(),'evidence_sha256'=>str_repeat('c',64),'status'=>'verified']);
    $provider=['data'=>['id'=>'po_refundfixture','type'=>'payout','attributes'=>['organization'=>['id'=>'org_fixture'],'currency'=>'PHP','status'=>'deposited']]];
    $attrs=['payment_id'=>'pay_refundfixture','organization_id'=>'org_fixture','payout_id'=>'po_refundfixture','livemode'=>true,'currency'=>'PHP','transaction_at'=>now()->timestamp,'fee'=>0];
    $transactions=['pagination'=>['next_cursor'=>null],'data'=>[
        ['id'=>'ref_partialfixture','type'=>'refund','attributes'=>[...$attrs,'balance_transaction_id'=>'bal_partial','amount'=>50000,'net_amount'=>50000]],
        ['id'=>'ref_finalfixture','type'=>'refund','attributes'=>[...$attrs,'balance_transaction_id'=>'bal_final','amount'=>90000,'net_amount'=>90000]],
    ]];
    Http::preventStrayRequests();
    Http::fake(['https://api.paymongo.com/v1/payouts/po_refundfixture'=>Http::response($provider),
        'https://api.paymongo.com/v1/payouts/po_refundfixture/transactions*'=>Http::response($transactions)]);
    $path='/api/v1/hotels/'.$hotel->id.'/online-booking-live-exceptions';
    $this->postJson($path.'/import',['payoutId'=>'po_refundfixture'])->assertOk()->assertJsonPath('data.imported',2);
    $partial=DB::table('live_gateway_exceptions')->where('provider_resource_id','ref_partialfixture')->value('id');
    $final=DB::table('live_gateway_exceptions')->where('provider_resource_id','ref_finalfixture')->value('id');
    $payload=['note'=>'Verified accounting of synthetic refund deduction','accountingReviewed'=>true];
    $this->postJson($path.'/'.$partial.'/post-refund',$payload)->assertConflict();
    config(['online_payments.live_refund_posting_enabled'=>true]);
    $reviewer=User::create(['name'=>'Refund posting reviewer','email'=>uniqid().'@example.test','password'=>'TestPassword123!']);
    HotelMembership::create(['hotel_id'=>$hotel->id,'user_id'=>$reviewer->id,'role'=>'admin','is_active'=>true]);
    Sanctum::actingAs($reviewer,['hotel:read','hotel:write']);
    foreach([$partial,$final] as $id)$this->postJson($path.'/'.$id.'/review',['note'=>'Reviewed synthetic provider deduction','evidenceReviewed'=>true])->assertOk();
    $this->postJson($path.'/'.$partial.'/post-refund',[...$payload,'accountingReviewed'=>false])->assertUnprocessable();
    $first=$this->postJson($path.'/'.$partial.'/post-refund',$payload)->assertOk()->assertJsonPath('data.status','posted')->json('data.refundJournalId');
    $this->postJson($path.'/'.$partial.'/post-refund',$payload)->assertOk()->assertJsonPath('data.refundJournalId',$first);
    expect(DB::table('financial_posting_journals')->count())->toBe(2);
    expect(DB::table('online_booking_live_receipts')->where('hold_id',$hold)->value('status'))->toBe('unapplied_posted');
    $close=app(\App\Services\Finance\FinancialBusinessDayCloseService::class);
    expect(array_key_exists('gateway_receipts',$close->pendingReviewBlockers((int)$hotel->id)))->toBeTrue();
    $this->postJson($path.'/'.$final.'/post-refund',$payload)->assertOk()->assertJsonPath('data.ledgerPosted',true);
    expect(DB::table('financial_posting_journals')->count())->toBe(3);
    expect(DB::table('online_booking_live_receipts')->where('hold_id',$hold)->value('status'))->toBe('refunded');
    expect(array_key_exists('gateway_receipts',$close->pendingReviewBlockers((int)$hotel->id)))->toBeFalse();
    expect(array_key_exists('gateway_exceptions',$close->pendingReviewBlockers((int)$hotel->id)))->toBeFalse();
    $payouts='/api/v1/hotels/'.$hotel->id.'/online-booking-live-payouts';
    $this->getJson($payouts)->assertOk()->assertJsonPath('data.metrics.refundDeductionMinor',140000)
        ->assertJsonPath('data.metrics.ledgerClearingMinor',-3500)->assertJsonPath('data.metrics.reconciled',true);
    expect(DB::table('financial_posting_lines')->where('account_code','cashier_cash')->exists())->toBeFalse();
    expect(DB::table('reservation_records')->count())->toBe(0);
    expect(DB::table('folio_payment_records')->count())->toBe(0);
    expect(DB::table('online_booking_holds')->where('id',$hold)->value('status'))->toBe('expired');
    DB::table('financial_posting_lines')->where('journal_id',$first)->where('account_code','gateway_clearing')->update(['credit_minor'=>49999]);
    $this->getJson($payouts)->assertOk()->assertJsonPath('data.metrics.reconciled',false);
    $this->postJson($path.'/'.$partial.'/post-refund',$payload)->assertConflict();
});

it('retrieves complete mixed payout evidence and rejects unsupported or unmatched offsets', function (): void {
    [$hotel,$hold,$secret]=sandboxPaymentFixture();
    $key='sk_live_mixedfixture';
    $bankHash=hash('sha256','bank_fixture:000123456789');
    config(['online_payments.live_merchant_map'=>$hotel->id.':merchant_fixture',
        'online_payments.live_mixed_payout_enabled'=>false,
        'online_payments.live_credentials'=>json_encode([(string)$hotel->id=>[
            'merchantId'=>'merchant_fixture','secretKey'=>$key,'returnUrl'=>'https://example.test/return',
            'methods'=>['gcash'],'payoutOrganizationId'=>'org_fixture','payoutBankDestinationSha256'=>$bankHash]])]);
    $a=['organization'=>['id'=>'org_fixture'],'currency'=>'PHP','status'=>'deposited',
        'bank_id'=>'bank_fixture','bank_account_number'=>'000123456789',
        'last_payout_transfer'=>['receiver_account_number'=>'000123456789','status'=>'deposited'],
        'amount'=>280000,'fee'=>7000,'refund_amount'=>50000,'net_amount'=>223000,
        'converted_net_amount'=>223000,'status_updated_at'=>now()->timestamp];
    $common=['organization_id'=>'org_fixture','payout_id'=>'po_mixedfixture','livemode'=>true,'currency'=>'PHP'];
    $first=['id'=>'pay_mixedone','type'=>'payment','attributes'=>[...$common,'balance_transaction_id'=>'bal_mixedone',
        'amount'=>140000,'fee'=>3500,'net_amount'=>136500]];
    $second=['id'=>'pay_mixedtwo','type'=>'payment','attributes'=>[...$common,'balance_transaction_id'=>'bal_mixedtwo',
        'amount'=>140000,'fee'=>3500,'net_amount'=>136500]];
    $time=now()->timestamp;
    $refund=['id'=>'ref_mixedfixture','type'=>'refund','attributes'=>[...$common,'balance_transaction_id'=>'bal_mixedrefund',
        'payment_id'=>'pay_mixedone','amount'=>50000,'net_amount'=>50000,'transaction_at'=>$time]];
    $body=['data'=>['id'=>'po_mixedfixture','type'=>'payout','attributes'=>$a]];
    $page=['pagination'=>['next_cursor'=>null],'data'=>[$first,$second,$refund]];
    Http::preventStrayRequests();
    Http::fake(function($request)use(&$body,&$page){
        return Http::response(str_contains($request->url(),'/transactions')?$page:$body);
    });
    $service=app(\App\Services\Finance\LiveGatewayPayoutEvidence::class);
    expect(fn()=>$service->retrieve($hotel,'po_mixedfixture'))->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class);
    config(['online_payments.live_mixed_payout_enabled'=>true]);
    $e=$service->retrieve($hotel,'po_mixedfixture');
    expect($e['gross_minor'])->toBe(280000);
    expect($e['fee_minor'])->toBe(7000);
    expect($e['refund_offset_minor'])->toBe(50000);
    expect($e['net_minor'])->toBe(223000);
    expect($e['items'])->toHaveCount(2);
    expect($e['refunds'])->toHaveCount(1);
    $proof=['merchant_id'=>'merchant_fixture','organization_id'=>'org_fixture','provider_payout_id'=>'po_mixedfixture',
        'provider_resource_id'=>'ref_mixedfixture','balance_transaction_id'=>'bal_mixedrefund','provider_payment_id'=>'pay_mixedone',
        'kind'=>'refund','amount_minor'=>50000,'fee_minor'=>0,'deduction_minor'=>50000,
        'provider_transaction_at'=>\Carbon\CarbonImmutable::createFromTimestamp($time,config('app.timezone','UTC'))->toDateTimeString()];
    expect($e['refunds'][0]['evidence_sha256'])->toBe(hash('sha256',json_encode($proof,JSON_THROW_ON_ERROR)));
    $page['data']=[$refund,$second,$first];
    expect($service->retrieve($hotel,'po_mixedfixture')['provider_evidence_sha256'])->toBe($e['provider_evidence_sha256']);
    $page['data']=[$first,$second,$refund,$refund];
    expect(fn()=>$service->retrieve($hotel,'po_mixedfixture'))->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class);
    $page['data']=[$first,$second,[...$refund,'type'=>'dispute']];
    expect(fn()=>$service->retrieve($hotel,'po_mixedfixture'))->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class);
    $page['data']=[$first,$second,$refund];
    $body['data']['attributes']['net_amount']=223001;
    $body['data']['attributes']['converted_net_amount']=223001;
    expect(fn()=>$service->retrieve($hotel,'po_mixedfixture'))->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class);
    expect(DB::table('live_gateway_payouts')->count())->toBe(0);
    expect(DB::table('financial_posting_journals')->count())->toBe(0);
});

it('keeps queued webhook notifications inert while processing is disabled', function (): void {
    [$hotel,$hold,$checkoutSecret]=sandboxPaymentFixture();
    config(['online_payments.live_webhook_enabled'=>false,'online_payments.live_webhook_worker_enabled'=>false]);
    $path='/api/v1/integrations/paymongo/live/'.$hotel->id.'/events';
    $this->postJson($path,[])->assertNotFound();
    $id=(string)Str::uuid();
    DB::table('live_gateway_events')->insert(['id'=>$id,'hotel_id'=>$hotel->id,'merchant_id'=>'merchant_fixture',
        'credential_fingerprint'=>str_repeat('a',64),'provider_event_id'=>'evt_fixture',
        'event_type'=>'payment.refund.updated','resource_id'=>'ref_fixture','payment_id'=>'pay_fixture',
        'payload_sha256'=>str_repeat('b',64),'status'=>'queued','next_attempt_at'=>now(),'created_at'=>now(),'updated_at'=>now()]);
    Http::fake();
    expect(app(\App\Domain\Reservations\LiveGatewayWebhookService::class)->sweep())->toBe(0);
    Http::assertNothingSent();
    $admin='/api/v1/hotels/'.$hotel->id.'/online-booking-live-events';
    $this->getJson($admin)->assertOk()->assertJsonPath('data.events.0.status','queued')->assertJsonPath('data.events.0.ledgerPosted',false);
    $this->postJson($admin.'/'.$id.'/retry')->assertConflict();
    expect(fn()=>\App\Domain\Reservations\LiveGatewayWebhookService::assertNoPendingRisk($hotel,'pay_fixture'))
        ->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class);
    expect(DB::table('financial_posting_journals')->count())->toBe(0);
    expect(DB::table('online_booking_live_receipts')->count())->toBe(0);
});

it('reverses a posted bank payout once only after provider and independent bank return review', function (): void {
    [$hotel,$hold,$unused]=sandboxPaymentFixture();
    $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
    $actor=(int)auth()->id();
    $date=now($hotel->timezone?:'Asia/Manila')->toDateString();
    $key='sk_live_returnfixture';$bankHash=hash('sha256','bank_fixture:000123456789');
    config(['online_payments.live_payout_enabled'=>true,'online_payments.live_retrieval_enabled'=>true,
        'online_payments.live_payout_return_enabled'=>false,'online_payments.live_merchant_map'=>$hotel->id.':merchant_fixture',
        'online_payments.live_credentials'=>json_encode([(string)$hotel->id=>['merchantId'=>'merchant_fixture',
            'secretKey'=>$key,'returnUrl'=>'https://example.test/return','methods'=>['gcash'],
            'payoutOrganizationId'=>'org_fixture','payoutBankDestinationSha256'=>$bankHash]])]);
    DB::table('financial_business_clocks')->insert(['hotel_id'=>$hotel->id,'business_date'=>$date,'status'=>'open']);
    DB::table('financial_accounting_periods')->insert(['hotel_id'=>$hotel->id,'starts_on'=>$date,'ends_on'=>$date,'status'=>'open']);
    DB::table('online_booking_live_receipts')->insert(['hold_id'=>$hold,'hotel_id'=>$hotel->id,'merchant_id'=>'merchant_fixture',
        'provider_session_id'=>'cs_returnfixture','provider_payment_id'=>'pay_returnfixture','mode'=>'live','currency'=>'PHP',
        'gross_minor'=>140000,'fee_minor'=>3500,'net_minor'=>136500,'provider_paid_at'=>now(),'verified_at'=>now(),
        'evidence_sha256'=>str_repeat('a',64),'status'=>'converted']);
    $journal=app(\App\Services\Finance\FinancialJournalPostingService::class);
    $journal->post((int)$hotel->id,'fixture-return-receipt','gateway_receipt','fixture-receipt','Synthetic receipt',[
        ['account_code'=>'gateway_clearing','debit_minor'=>136500,'credit_minor'=>0],
        ['account_code'=>'gateway_processing_fee_expense','debit_minor'=>3500,'credit_minor'=>0],
        ['account_code'=>'unapplied_gateway_receipts','debit_minor'=>0,'credit_minor'=>140000],
    ],$actor);
    $id=(string)Str::uuid();
    $original=$journal->post((int)$hotel->id,'gateway-payout-'.$id,'gateway_payout','po_returnfixture','Reviewed PayMongo bank payout',[
        ['account_code'=>'hotel_bank','debit_minor'=>136500,'credit_minor'=>0],
        ['account_code'=>'gateway_clearing','debit_minor'=>0,'credit_minor'=>136500],
    ],$actor);
    $reviewer=User::create(['name'=>'Return reviewer','email'=>uniqid().'@example.test','password'=>'TestPassword123!']);
    HotelMembership::create(['hotel_id'=>$hotel->id,'user_id'=>$reviewer->id,'role'=>'admin','is_active'=>true]);
    DB::table('live_gateway_payouts')->insert(['id'=>$id,'hotel_id'=>$hotel->id,'provider_payout_id'=>'po_returnfixture',
        'merchant_id'=>'merchant_fixture','organization_id'=>'org_fixture','credential_fingerprint'=>hash('sha256',$key),
        'bank_destination_sha256'=>$bankHash,'provider_evidence_sha256'=>str_repeat('b',64),'gross_minor'=>140000,
        'fee_minor'=>3500,'net_minor'=>136500,'refund_offset_minor'=>0,'provider_deposit_date'=>$date,'bank_deposit_date'=>$date,
        'bank_reference'=>'BANK-FIXTURE-001','statement_reference'=>'STATEMENT-FIXTURE-001','statement_sha256'=>str_repeat('c',64),
        'status'=>'posted','prepared_by'=>$actor,'reviewed_by'=>$reviewer->id,'journal_id'=>$original,'created_at'=>now(),'updated_at'=>now()]);
    DB::table('live_gateway_payout_items')->insert(['payout_id'=>$id,'hold_id'=>$hold,'provider_payment_id'=>'pay_returnfixture',
        'balance_transaction_id'=>'bal_returnfixture','gross_minor'=>140000,'fee_minor'=>3500,'net_minor'=>136500]);
    $resource=['data'=>['id'=>'po_returnfixture','type'=>'payout','attributes'=>[
        'organization'=>['id'=>'org_fixture'],'currency'=>'PHP','status'=>'returned','bank_id'=>'bank_fixture',
        'bank_account_number'=>'000123456789','last_payout_transfer'=>['id'=>'tr_returnfixture','receiver_account_number'=>'000123456789','status'=>'returned'],
        'amount'=>140000,'fee'=>3500,'net_amount'=>136500,'converted_net_amount'=>136500,'status_updated_at'=>now()->timestamp,
    ]]];
    Http::preventStrayRequests();
    Http::fake(['https://api.paymongo.com/v1/payouts/po_returnfixture'=>Http::response($resource)]);
    $path='/api/v1/hotels/'.$hotel->id.'/online-booking-live-payouts';
    $return=$path.'/'.$id.'/return';
    $input=['bankAmountMinor'=>136500,'bankReturnDate'=>$date,'bankReference'=>'BANK-RETURN-001',
        'statementReference'=>'STATEMENT-RETURN-001','statementSha256'=>str_repeat('d',64),'bankEvidenceReviewed'=>true];
    $this->postJson($return,$input)->assertConflict();
    config(['online_payments.live_payout_return_enabled'=>true]);
    $this->postJson($return,[...$input,'bankAmountMinor'=>136499])->assertUnprocessable();
    $this->postJson($return,$input)->assertOk()->assertJsonPath('data.status','pending');
    $this->postJson($return,$input)->assertOk()->assertJsonPath('data.status','pending');
    $review=['note'=>'Independently matched the actual synthetic bank debit','bankEvidenceReviewed'=>true];
    $this->postJson($return.'/review',$review)->assertForbidden();
    Sanctum::actingAs($reviewer,['hotel:read','hotel:write']);
    $this->postJson($return.'/review',[...$review,'bankEvidenceReviewed'=>false])->assertUnprocessable();
    $reversal=$this->postJson($return.'/review',$review)->assertOk()->assertJsonPath('data.status','posted')->json('data.journalId');
    $this->postJson($return.'/review',$review)->assertOk()->assertJsonPath('data.journalId',$reversal);
    expect((int)DB::table('financial_posting_journals')->where('id',$reversal)->value('reverses_journal_id'))->toBe($original);
    expect(DB::table('financial_posting_journals')->where('reverses_journal_id',$original)->count())->toBe(1);
    expect(DB::table('live_gateway_payout_items')->count())->toBe(1);
    $this->getJson($path)->assertOk()->assertJsonPath('data.metrics.returnedPayoutMinor',136500)
        ->assertJsonPath('data.metrics.expectedClearingMinor',136500)->assertJsonPath('data.metrics.ledgerClearingMinor',136500)
        ->assertJsonPath('data.metrics.reconciled',true);
    DB::table('financial_posting_lines')->where('journal_id',$reversal)->where('account_code','hotel_bank')->update(['credit_minor'=>136499]);
    $this->postJson($return.'/review',$review)->assertConflict();
    $this->getJson($path)->assertOk()->assertJsonPath('data.metrics.reconciled',false);
});

it('posts final lost chargeback on an expired unused receipt with independent outcome evidence', function (): void {
    [$hotel,$hold,$unused]=sandboxPaymentFixture();
    $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
    $date=now($hotel->timezone?:'Asia/Manila')->toDateString();
    $key='sk_live_chargebackfixture';
    config(['online_payments.live_retrieval_enabled'=>true,'online_payments.live_exception_import_enabled'=>true,
        'online_payments.live_chargeback_enabled'=>false,'online_payments.live_merchant_map'=>$hotel->id.':merchant_fixture',
        'online_payments.live_credentials'=>json_encode([(string)$hotel->id=>['merchantId'=>'merchant_fixture',
            'secretKey'=>$key,'returnUrl'=>'https://example.test/return','methods'=>['gcash'],'payoutOrganizationId'=>'org_fixture']])]);
    DB::table('financial_business_clocks')->insert(['hotel_id'=>$hotel->id,'business_date'=>$date,'status'=>'open']);
    DB::table('financial_accounting_periods')->insert(['hotel_id'=>$hotel->id,'starts_on'=>$date,'ends_on'=>$date,'status'=>'open']);
    DB::table('online_booking_holds')->where('id',$hold)->update(['status'=>'expired','expires_at'=>now()->subMinute()]);
    DB::table('online_booking_live_receipts')->insert(['hold_id'=>$hold,'hotel_id'=>$hotel->id,'merchant_id'=>'merchant_fixture',
        'provider_session_id'=>'cs_chargebackfixture','provider_payment_id'=>'pay_chargebackfixture','mode'=>'live','currency'=>'PHP',
        'gross_minor'=>140000,'fee_minor'=>3500,'net_minor'=>136500,'provider_paid_at'=>now(),
        'verified_at'=>now(),'evidence_sha256'=>str_repeat('c',64),'status'=>'verified']);
    $provider=['data'=>['id'=>'po_chargebackfixture','type'=>'payout','attributes'=>['organization'=>['id'=>'org_fixture'],'currency'=>'PHP','status'=>'deposited']]];
    $tx=['pagination'=>['next_cursor'=>null],'data'=>[['id'=>'dp_chargebackfixture','type'=>'dispute','attributes'=>[
        'payment_id'=>'pay_chargebackfixture','organization_id'=>'org_fixture','payout_id'=>'po_chargebackfixture',
        'livemode'=>true,'currency'=>'PHP','transaction_at'=>now()->timestamp,'balance_transaction_id'=>'bal_chargebackfixture',
        'amount'=>140000,'dispute_fee'=>2000,'net_amount'=>142000]]]];
    Http::preventStrayRequests();
    Http::fake(['https://api.paymongo.com/v1/payouts/po_chargebackfixture'=>Http::response($provider),
        'https://api.paymongo.com/v1/payouts/po_chargebackfixture/transactions*'=>Http::response($tx)]);
    $path='/api/v1/hotels/'.$hotel->id.'/online-booking-live-exceptions';
    $this->postJson($path.'/import',['payoutId'=>'po_chargebackfixture'])->assertOk()->assertJsonPath('data.imported',1);
    $id=DB::table('live_gateway_exceptions')->where('provider_resource_id','dp_chargebackfixture')->value('id');
    $post=['decisionReference'=>'DECISION-FIXTURE-001','decisionSha256'=>str_repeat('d',64),'decisionDate'=>$date,
        'note'=>'Independently verified synthetic final lost dispute','finalLossReviewed'=>true];
    $this->postJson($path.'/'.$id.'/post-chargeback',$post)->assertConflict();
    config(['online_payments.live_chargeback_enabled'=>true]);
    $this->postJson($path.'/'.$id.'/post-chargeback',$post)->assertConflict();
    $reviewer=User::create(['name'=>'Chargeback reviewer','email'=>uniqid().'@example.test','password'=>'TestPassword123!']);
    HotelMembership::create(['hotel_id'=>$hotel->id,'user_id'=>$reviewer->id,'role'=>'admin','is_active'=>true]);
    Sanctum::actingAs($reviewer,['hotel:read','hotel:write']);
    $this->postJson($path.'/'.$id.'/review',['note'=>'Reviewed synthetic deduction evidence','evidenceReviewed'=>true])->assertOk();
    $this->postJson($path.'/'.$id.'/post-chargeback',[...$post,'finalLossReviewed'=>false])->assertUnprocessable();
    $this->postJson($path.'/'.$id.'/post-chargeback',[...$post,'decisionDate'=>'2000-01-01'])->assertConflict();
    $priorDate=now($hotel->timezone?:'Asia/Manila')->subDay()->toDateString();
    DB::table('financial_accounting_periods')->where('hotel_id',$hotel->id)->update(['starts_on'=>$priorDate]);
    DB::table('online_booking_live_receipts')->where('hold_id',$hold)->update(['provider_paid_at'=>now()->subDay()]);
    $this->postJson($path.'/'.$id.'/post-chargeback',$post)->assertConflict();
    config(['online_payments.live_chargeback_history_enabled'=>true]);
    $this->postJson($path.'/'.$id.'/post-chargeback',$post)->assertConflict();
    $post=[...$post,'historicalCorrectionReviewed'=>true,'historicalReason'=>'Original payment and later deduction belong to this open accounting period.'];
    $journal=$this->postJson($path.'/'.$id.'/post-chargeback',$post)->assertOk()
        ->assertJsonPath('data.chargeback.outcome','lost')->assertJsonPath('data.chargeback.outcomeApiVerified',false)
        ->assertJsonPath('data.ledgerPosted',true)->json('data.chargeback.journalId');
    $this->postJson($path.'/'.$id.'/post-chargeback',$post)->assertOk()->assertJsonPath('data.chargeback.journalId',$journal);
    expect(DB::table('financial_posting_journals')->count())->toBe(2);
    expect(DB::table('online_booking_live_receipts')->where('hold_id',$hold)->value('status'))->toBe('charged_back');
    expect(DB::table('online_booking_holds')->where('id',$hold)->value('status'))->toBe('expired');
    expect(DB::table('reservation_records')->count())->toBe(0);
    expect(DB::table('folio_payment_records')->count())->toBe(0);
    $lines=DB::table('financial_posting_lines')->where('journal_id',$journal)->orderBy('line_number')->get();
    expect($lines->pluck('account_code')->all())->toBe(['unapplied_gateway_receipts','gateway_chargeback_fee_expense','gateway_clearing']);
    expect((int)$lines[0]->debit_minor)->toBe(140000);
    expect((int)$lines[1]->debit_minor)->toBe(2000);
    expect((int)$lines[2]->credit_minor)->toBe(142000);
    $payouts='/api/v1/hotels/'.$hotel->id.'/online-booking-live-payouts';
    $this->getJson($payouts)->assertOk()->assertJsonPath('data.metrics.chargebackDeductionMinor',142000)
        ->assertJsonPath('data.metrics.ledgerClearingMinor',-5500)->assertJsonPath('data.metrics.reconciled',true);
    $this->postJson($path.'/'.$id.'/post-chargeback',[...$post,'decisionReference'=>'DECISION-OTHER'])->assertConflict();
    $stored=DB::table('live_gateway_chargebacks')->where('exception_id',$id)->first();
    expect($stored->original_paid_date)->toBe($priorDate);
    expect($stored->posting_business_date)->toBe($date);
    expect(DB::table('financial_posting_journals')->where('id',$journal)->value('business_date'))->toBe($date);
    // A later standalone bank credit restores the unapplied liability, not revenue.
    $bankHash=hash('sha256','bank_fixture:000123456789');
    config(['online_payments.live_credentials'=>json_encode([(string)$hotel->id=>['merchantId'=>'merchant_fixture',
        'secretKey'=>$key,'returnUrl'=>'https://example.test/return','methods'=>['gcash'],'payoutOrganizationId'=>'org_fixture',
        'payoutBankDestinationSha256'=>$bankHash]]),'online_payments.live_dispute_recovery_enabled'=>false]);
    $resource=['data'=>['id'=>'po_recoveryfixture','type'=>'payout','attributes'=>[
        'organization'=>['id'=>'org_fixture'],'currency'=>'PHP','status'=>'deposited','bank_id'=>'bank_fixture',
        'bank_account_number'=>'000123456789','last_payout_transfer'=>['receiver_account_number'=>'000123456789'],
        'amount'=>0,'adjustment_amount'=>140000,'net_amount'=>140000,'converted_net_amount'=>140000,'status_updated_at'=>now()->timestamp]]];
    $adjustment=['pagination'=>['next_cursor'=>null],'data'=>[['id'=>'adj_recoveryfixture','type'=>'adjustment','attributes'=>[
        'amount'=>140000,'currency'=>'PHP','livemode'=>true,'organization_id'=>'org_fixture','payout_id'=>'po_recoveryfixture',
        'balance_transaction_id'=>'bal_recoveryfixture','transaction_at'=>now()->timestamp]]]];
    Http::fake(['https://api.paymongo.com/v1/payouts/po_recoveryfixture'=>Http::response($resource),
        'https://api.paymongo.com/v1/payouts/po_recoveryfixture/transactions*'=>Http::response($adjustment)]);
    $recovery=$path.'/'.$id.'/recovery';
    $input=['payoutId'=>'po_recoveryfixture','adjustmentId'=>'adj_recoveryfixture','bankAmountMinor'=>140000,'bankDate'=>$date,
        'bankReference'=>'BANK-RECOVERY-001','statementReference'=>'STATEMENT-RECOVERY-001','statementSha256'=>str_repeat('e',64),
        'decisionReference'=>'DECISION-RECOVERY-001','decisionSha256'=>str_repeat('f',64),'recoveryEvidenceReviewed'=>true];
    $this->postJson($recovery,$input)->assertConflict();
    config(['online_payments.live_dispute_recovery_enabled'=>true]);
    $this->postJson($recovery,[...$input,'bankAmountMinor'=>139999])->assertUnprocessable();
    $this->postJson($recovery,$input)->assertOk()->assertJsonPath('data.status','pending');
    $review=['note'=>'Independently matched the actual synthetic recovery bank credit and dispute decision','recoveryEvidenceReviewed'=>true];
    $this->postJson($recovery.'/review',$review)->assertForbidden();
    $importer=User::findOrFail(DB::table('live_gateway_exceptions')->where('id',$id)->value('imported_by'));
    Sanctum::actingAs($importer,['hotel:read','hotel:write']);
    $recoveryJournal=$this->postJson($recovery.'/review',$review)->assertOk()->assertJsonPath('data.requiresDisposition',true)->json('data.journalId');
    $this->postJson($recovery.'/review',$review)->assertOk()->assertJsonPath('data.journalId',$recoveryJournal);
    $lines=DB::table('financial_posting_lines')->where('journal_id',$recoveryJournal)->orderBy('line_number')->get();
    expect($lines->pluck('account_code')->all())->toBe(['hotel_bank','unapplied_gateway_receipts']);
    expect((int)$lines[0]->debit_minor)->toBe(140000);
    expect((int)$lines[1]->credit_minor)->toBe(140000);
    expect(DB::table('financial_posting_journals')->count())->toBe(3);
    $this->getJson($payouts)->assertOk()->assertJsonPath('data.metrics.ledgerClearingMinor',-5500)->assertJsonPath('data.metrics.reconciled',true);
    Sanctum::actingAs($reviewer,['hotel:read','hotel:write']);
    $disposition=$recovery.'/disposition';
    $debit=['bankAmountMinor'=>140000,'bankDate'=>$date,'bankReference'=>'BANK-DISPOSITION-001','statementReference'=>'STATEMENT-DISPOSITION-001',
        'statementSha256'=>str_repeat('a',64),'recipientEvidenceReference'=>'RECIPIENT-FIXTURE-001','recipientEvidenceSha256'=>str_repeat('b',64),'actualDisbursementReviewed'=>true];
    $this->postJson($disposition,$debit)->assertConflict();
    config(['online_payments.live_recovery_disposition_enabled'=>true]);
    $this->postJson($disposition,$debit)->assertOk()->assertJsonPath('data.status','pending');
    $reviewDebit=['note'=>'Independently verified completed bank debit and entitled recipient','actualDisbursementReviewed'=>true];
    $this->postJson($disposition.'/review',$reviewDebit)->assertForbidden();
    Sanctum::actingAs($importer,['hotel:read','hotel:write']);
    $dispositionJournal=$this->postJson($disposition.'/review',$reviewDebit)->assertOk()->assertJsonPath('data.fundsSentByPms',false)->json('data.journalId');
    $this->postJson($disposition.'/review',$reviewDebit)->assertOk()->assertJsonPath('data.journalId',$dispositionJournal);
    expect(DB::table('financial_posting_journals')->count())->toBe(4);
    expect(app(\App\Services\Finance\RecoveryDispositionService::class)->integrity($hotel))->toBe([]);
    Sanctum::actingAs($reviewer,['hotel:read','hotel:write']);
    DB::table('financial_posting_lines')->where('journal_id',$journal)->where('account_code','gateway_clearing')->update(['credit_minor'=>141999]);
    $this->postJson($path.'/'.$id.'/post-chargeback',$post)->assertConflict();
    $this->getJson($payouts)->assertOk()->assertJsonPath('data.metrics.reconciled',false);
});

it('reserves a full expired hold refund once and never repeats an ambiguous provider submission', function (): void {
    [$hotel,$hold,$unused]=sandboxPaymentFixture();
    $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
    $key='sk_live_refundsubmitfixture';
    config(['online_payments.live_retrieval_enabled'=>true,'online_payments.live_exception_import_enabled'=>true,
        'online_payments.live_refund_posting_enabled'=>true,'online_payments.live_refund_submission_enabled'=>false,
        'online_payments.live_merchant_map'=>$hotel->id.':merchant_fixture',
        'online_payments.live_credentials'=>json_encode([(string)$hotel->id=>['merchantId'=>'merchant_fixture','secretKey'=>$key,
            'returnUrl'=>'https://example.test/return','methods'=>['gcash']]])]);
    DB::table('online_booking_holds')->where('id',$hold)->update(['status'=>'expired','expires_at'=>now()->subMinute()]);
    DB::table('online_booking_live_receipts')->insert(['hold_id'=>$hold,'hotel_id'=>$hotel->id,'merchant_id'=>'merchant_fixture',
        'provider_session_id'=>'cs_submitfixture','provider_payment_id'=>'pay_submitfixture','mode'=>'live','currency'=>'PHP',
        'gross_minor'=>140000,'fee_minor'=>3500,'net_minor'=>136500,'provider_paid_at'=>now(),'verified_at'=>now(),
        'evidence_sha256'=>str_repeat('a',64),'status'=>'verified']);
    DB::table('online_booking_live_sessions')->insert(['hold_id'=>$hold,'hotel_id'=>$hotel->id,'merchant_id'=>'merchant_fixture',
        'credential_fingerprint'=>hash('sha256',$key),'reference'=>'PMS-LIVE-'.$hold,'amount_minor'=>140000,
        'provider_session_id'=>'cs_submitfixture','status'=>'late_payment','created_at'=>now(),'updated_at'=>now()]);
    $path='/api/v1/hotels/'.$hotel->id.'/online-booking-live-refunds/'.$hold;
    $reason=['reason'=>'Expired checkout hold with verified unused funds'];
    $approval=['note'=>'Independent authorization of the full unused payment','refundAuthorized'=>true];
    $this->postJson($path.'/prepare',$reason)->assertConflict();
    config(['online_payments.live_refund_submission_enabled'=>true]);
    $this->postJson($path.'/prepare',$reason)->assertConflict();
    config(['online_payments.live_refund_release_hotel_ids'=>(string)$hotel->id]);
    $id=$this->postJson($path.'/prepare',$reason)->assertOk()->assertJsonPath('data.amountMinor',140000)->json('data.requestId');
    $this->postJson($path.'/prepare',$reason)->assertOk()->assertJsonPath('data.requestId',$id);
    $this->postJson($path.'/submit',$approval)->assertForbidden();
    $reviewer=User::create(['name'=>'Refund authorizer','email'=>uniqid().'@example.test','password'=>'TestPassword123!']);
    HotelMembership::create(['hotel_id'=>$hotel->id,'user_id'=>$reviewer->id,'role'=>'admin','is_active'=>true]);
    Sanctum::actingAs($reviewer,['hotel:read','hotel:write']);
    $payment=['data'=>['id'=>'pay_submitfixture','type'=>'payment','attributes'=>['livemode'=>true,'currency'=>'PHP','status'=>'paid','amount'=>140000]]];
    $refund=['data'=>['id'=>'ref_submitfixture','type'=>'refund','attributes'=>['livemode'=>true,'currency'=>'PHP','status'=>'succeeded',
        'payment_id'=>'pay_submitfixture','amount'=>140000,'notes'=>'PMS refund '.$id]]];
    Http::preventStrayRequests();
    Http::fake(function($request)use(&$payment,$refund){
        if($request->method()==='POST')return Http::response([],503);
        return Http::response(str_contains($request->url(),'/payments/')?$payment:$refund);
    });
    $this->postJson($path.'/submit',$approval)->assertConflict(); // Missing explicit refund history.
    $payment['data']['attributes']['refunds']=[];
    $this->postJson($path.'/submit',$approval)->assertOk()->assertJsonPath('data.status','unknown');
    $this->postJson($path.'/submit',$approval)->assertOk()->assertJsonPath('data.status','unknown');
    Http::assertSentCount(3);
    config(['online_payments.live_refund_release_hotel_ids'=>'']);
    $this->postJson($path.'/submit',$approval)->assertConflict();
    $this->postJson($path.'/verify',['refundId'=>'ref_submitfixture'])->assertOk()->assertJsonPath('data.status','provider_succeeded')
        ->assertJsonPath('data.ledgerPosted',false);
    config(['online_payments.live_refund_release_hotel_ids'=>(string)$hotel->id]);
    $this->postJson($path.'/submit',$approval)->assertOk()->assertJsonPath('data.status','provider_succeeded');
    Http::assertSentCount(4);
    expect(app(\App\Services\Finance\LiveRefundRequestService::class)->unresolved((int)$hotel->id))->toBeTrue();
    expect(DB::table('financial_posting_journals')->count())->toBe(0);
    expect(DB::table('reservation_records')->count())->toBe(0);
});

it('authenticates live event intake and recovers missed late payment without reopening inventory', function (): void {
    [$hotel,$hold,$secret]=sandboxPaymentFixture();
    $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
    $key='sk_live_releasefixture';$signing='whsk_live_fixture_only_12345678901234567890';
    config(['online_payments.live_webhook_enabled'=>true,'online_payments.live_webhook_worker_enabled'=>false,
        'online_payments.live_retrieval_enabled'=>true,'online_payments.live_merchant_map'=>$hotel->id.':merchant_fixture',
        'online_payments.live_credentials'=>json_encode([(string)$hotel->id=>['merchantId'=>'merchant_fixture','secretKey'=>$key,
            'returnUrl'=>'https://example.test/return','methods'=>['gcash'],'webhookSecret'=>$signing]])]);
    DB::table('online_booking_holds')->where('id',$hold)->update(['status'=>'expired','created_at'=>now()->subMinutes(10),'expires_at'=>now()->subMinute()]);
    DB::table('online_booking_live_sessions')->insert(['hold_id'=>$hold,'hotel_id'=>$hotel->id,'merchant_id'=>'merchant_fixture',
        'credential_fingerprint'=>hash('sha256',$key),'reference'=>'PMS-LIVE-'.$hold,'amount_minor'=>140000,
        'provider_session_id'=>'cs_releasefixture','status'=>'expired','created_at'=>now(),'updated_at'=>now()]);
    $path='/api/v1/integrations/paymongo/live/'.$hotel->id.'/events';
    $admin='/api/v1/hotels/'.$hotel->id.'/online-booking-live-payments/'.$hold.'/reconcile';
    $body=['data'=>['id'=>'evt_releasefixture','type'=>'event','attributes'=>['livemode'=>true,'type'=>'checkout_session.payment.paid',
        'data'=>['id'=>'cs_releasefixture','type'=>'checkout_session','attributes'=>['billing'=>['email'=>'private@example.test']]]]]];
    $send=function(array $payload,?int $timestamp=null,bool $valid=true)use($path,$signing){
        $raw=json_encode($payload,JSON_THROW_ON_ERROR);$t=(string)($timestamp??now()->timestamp);
        $sig=$valid?hash_hmac('sha256',$t.'.'.$raw,$signing):str_repeat('0',64);
        return $this->call('POST',$path,[],[],[],['CONTENT_TYPE'=>'application/json','HTTP_ACCEPT'=>'application/json',
            'HTTP_PAYMONGO_SIGNATURE'=>'t='.$t.',te=,li='.$sig],$raw);
    };
    $resource=['data'=>['id'=>'cs_releasefixture','attributes'=>['livemode'=>true,
        'reference_number'=>'PMS-LIVE-'.$hold,'status'=>'expired','payments'=>[]]]];
    Http::preventStrayRequests();
    Http::fake(function($request)use(&$resource){
        if($request->method()!=='GET'||$request->url()!=='https://api.paymongo.com/v1/checkout_sessions/cs_releasefixture')
            throw new \RuntimeException('Unexpected provider request.');
        return Http::response($resource);
    });
    $send($body,null,false)->assertUnauthorized();
    $send($body,now()->subMinutes(6)->timestamp)->assertUnauthorized();
    $sandbox=$body;$sandbox['data']['attributes']['livemode']=false;
    $send($sandbox)->assertUnprocessable();
    $send($body)->assertAccepted()->assertJsonPath('data.status','queued');
    $send($body)->assertAccepted()->assertJsonPath('data.replayed',true);
    $changed=$body;$changed['data']['attributes']['data']['attributes']['billing']['email']='changed@example.test';
    $send($changed)->assertConflict();
    expect(DB::table('live_gateway_events')->count())->toBe(1);
    Http::assertNothingSent();
    $this->postJson($admin)->assertOk()->assertJsonPath('data.status','expired')->assertJsonPath('data.verified',false);
    $resource['data']['attributes']['payments']=[['id'=>'pay_releasefixture','attributes'=>['status'=>'paid','currency'=>'PHP',
        'livemode'=>true,'amount'=>140000,'fee'=>3500,'net_amount'=>136500,'paid_at'=>now()->subSeconds(30)->timestamp]]];
    $this->postJson($admin)->assertOk()->assertJsonPath('data.status','late_payment')->assertJsonPath('data.verified',true)
        ->assertJsonPath('data.bookingConfirmed',false);
    $this->postJson($admin)->assertOk()->assertJsonPath('data.status','late_payment');
    Http::assertSentCount(2);
    config(['online_payments.live_webhook_worker_enabled'=>true]);
    expect(app(\App\Domain\Reservations\LiveGatewayWebhookService::class)->sweep())->toBe(1);
    expect(DB::table('live_gateway_events')->where('provider_event_id','evt_releasefixture')->value('status'))->toBe('processed');
    Http::assertSentCount(2);
    expect(DB::table('online_booking_live_receipts')->where('hold_id',$hold)->count())->toBe(1);
    expect(DB::table('online_booking_holds')->where('id',$hold)->value('status'))->toBe('expired');
    expect(DB::table('reservation_records')->count())->toBe(0);
    expect(DB::table('folio_payment_records')->count())->toBe(0);
    expect(DB::table('financial_posting_journals')->count())->toBe(0);
});

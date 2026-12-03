<?php

declare(strict_types=1);

use App\Domain\Reservations\OnlineBookingPolicyService;
use App\Domain\Reservations\RoomInventoryService;
use App\Domain\Reservations\StayPeriod;
use App\Domain\Reservations\WebsiteInventoryService;
use App\Models\Hotel;
use App\Models\HotelMembership;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

it('holds and confirms all rooms atomically without accepting online money', function (): void {
    $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
    $hotel = Hotel::create(['name' => 'Multi fixture', 'currency' => 'PHP']);
    $other = Hotel::create(['name' => 'Other fixture']);
    $type = RoomType::create(['hotel_id' => $hotel->id, 'name' => 'Deluxe', 'max_occupancy' => 2]);
    $family = RoomType::create(['hotel_id' => $hotel->id, 'name' => 'Family', 'max_occupancy' => 4]);
    $foreign = RoomType::create(['hotel_id' => $other->id, 'name' => 'Foreign', 'max_occupancy' => 2]);
    Room::create(['hotel_id' => $hotel->id, 'room_type_id' => $type->id, 'number' => '101']);
    Room::create(['hotel_id' => $hotel->id, 'room_type_id' => $type->id, 'number' => '102']);
    Room::create(['hotel_id' => $hotel->id, 'room_type_id' => $family->id, 'number' => '201']);
    $user = User::create(['name' => 'Admin', 'email' => uniqid().'@example.test', 'password' => 'TestPassword123!']);
    HotelMembership::create(['hotel_id' => $hotel->id, 'user_id' => $user->id, 'role' => 'admin', 'is_active' => true]);
    Sanctum::actingAs($user, ['hotel:read', 'hotel:write']);
    $base = '/api/v1/hotels/'.$hotel->id;
    $public = '/api/v1/public/hotels/multi-fixture';
    $day = now('Asia/Manila')->toDateString();
    $arrival = now('Asia/Manila')->addDays(2)->toDateString();
    $departure = now('Asia/Manila')->addDays(3)->toDateString();
    DB::table('hotel_public_profiles')->insert(['hotel_id' => $hotel->id, 'slug' => 'multi-fixture', 'public_name' => 'Multi fixture', 'publication_ready' => true]);
    foreach ([[$type, 250000, 2], [$family, 300000, 4]] as [$roomType, $rate, $occupancy]) {
        $plan = DB::table('room_rate_plans')->insertGetId(['hotel_id' => $hotel->id, 'room_type_id' => $roomType->id,
            'name' => 'Website rate', 'nightly_minor' => $rate, 'currency' => 'PHP', 'created_by' => $user->id]);
        DB::table('room_type_public_profiles')->insert(['room_type_id' => $roomType->id, 'description' => 'Room',
            'bed_configuration' => 'Queen', 'max_adults' => $occupancy, 'max_children' => 0, 'visible' => true]);
        $this->putJson($base.'/online-booking-preview/room-types/'.$roomType->id.'/rate', ['ratePlanId' => $plan])->assertOk();
        $this->postJson($base.'/rate-plans/'.$plan.'/booking-policies', ['expectedVersion' => 0, 'depositKind' => 'none',
            'depositValue' => 0, 'freeCancelDays' => 2, 'lateCancelKind' => 'none', 'lateCancelValue' => 0,
            'noShowKind' => 'none', 'noShowValue' => 0, 'reason' => 'Multi room fixture'])->assertCreated();
    }
    DB::table('financial_tax_policies')->insert(['hotel_id' => $hotel->id, 'classification' => 'vat_standard',
        'price_mode' => 'exclusive', 'rate_bps' => 1200, 'effective_from' => $day, 'status' => 'approved']);
    DB::table('financial_business_clocks')->insert(['hotel_id' => $hotel->id, 'business_date' => $day, 'status' => 'open']);
    $this->putJson($base.'/online-booking-settings', [...OnlineBookingPolicyService::DEFAULTS, 'revision' => 0,
        'activationRequested' => true, 'securityDepositMinor' => 50000])->assertOk();
    config(['booking.public_catalog_enabled' => true, 'booking.public_catalog_hotel_ids' => (string) $hotel->id,
        'booking.public_holds_enabled' => true, 'booking.public_reservations_enabled' => true,
        'booking.dynamic_pricing_enabled' => true, 'booking.tax_charge_writes_enabled' => true,
        'booking.tax_charge_hotel_ids' => (string) $hotel->id, 'financial_accounting.enable_live_folio_tax' => true,
        'booking.multi_room_enabled' => false, 'booking.multi_room_hotel_ids' => (string) $hotel->id]);
    $room = ['roomTypeId' => $type->id, 'adults' => 2, 'children' => 0];
    $second = ['roomTypeId' => $family->id, 'adults' => 3, 'children' => 0];
    $input = ['checkIn' => $arrival, 'checkOut' => $departure, 'paymentChoice' => 'hotel', 'rooms' => [$room, $second]];
    $quotes = $public.'/multi-room/quotes';
    $holds = $public.'/multi-room/holds';
    $admin = $base.'/website-multi-room';
    $this->postJson($quotes, $input)->assertNotFound();
    config(['booking.multi_room_enabled' => true]);
    $this->postJson($quotes, [...$input, 'paymentChoice' => 'online'])->assertUnprocessable();
    $this->postJson($quotes, [...$input, 'rooms' => [$room,$room,$room]])->assertConflict();
    $this->postJson($quotes, [...$input, 'rooms' => [$room,[...$second,'roomTypeId'=>$foreign->id]]])->assertNotFound();
    $token = $this->postJson($quotes, $input)->assertOk()->assertJsonPath('data.roomTotalMinor', 616000)
        ->assertJsonPath('data.securityDepositMinor', 100000)->assertJsonPath('data.dueAtHotelMinor', 716000)
        ->assertJsonMissingPath('data.rooms.0.quoteToken')->json('data.quoteToken');
    $competing = $this->postJson($quotes, $input)->assertOk()->json('data.quoteToken');
    $this->postJson($public.'/booking-holds', ['quoteToken' => $token, 'checkoutSecret' => bin2hex(random_bytes(32))])->assertUnprocessable();
    $secret = bin2hex(random_bytes(32));
    $payload = ['quoteToken' => $token, 'checkoutSecret' => $secret];
    $id = $this->postJson($holds, $payload)->assertCreated()->json('data.id');
    $this->postJson($holds, $payload)->assertOk()->assertJsonPath('data.id', $id);
    $this->postJson($holds, ['quoteToken' => $competing, 'checkoutSecret' => bin2hex(random_bytes(32))])->assertConflict();
    $stay = new StayPeriod($arrival,$departure);
    expect(app(RoomInventoryService::class)->availability($hotel,$type->id,$stay)['nights'][0]['websiteHeld'])->toBe(1);
    expect(app(RoomInventoryService::class)->availability($hotel,$family->id,$stay)['canBook'])->toBeFalse();
    $this->postJson($holds.'/'.$id.'/status', ['checkoutSecret' => bin2hex(random_bytes(32))])->assertNotFound();
    $guest = ['firstName' => 'Lead', 'lastName' => 'Guest', 'email' => 'lead@example.test', 'phone' => '+639123456789',
        'occupants' => [['firstName' => 'Other', 'lastName' => 'Guest']]];
    $submission = ['checkoutSecret' => $secret,'acceptTerms' => true,'guest' => $guest];
    $this->postJson($holds.'/'.$id.'/submit',$submission)->assertStatus(202)->assertJsonPath('data.status','pending');
    $this->postJson($holds.'/'.$id.'/submit',$submission)->assertOk();
    expect(DB::table('reservation_records')->count())->toBe(0);
    $this->getJson('/api/v1/hotels/'.$other->id.'/website-multi-room')->assertNotFound();
    // Force a conflict on the second type after the cart is held.
    $restrictions = $base.'/website-inventory/room-types/'.$family->id;
    $restriction = ['from'=>$arrival,'to'=>$arrival,'expectedRevisions'=>[$arrival=>0],
        'rules'=>[...WebsiteInventoryService::DEFAULTS,'stopSell'=>true]];
    $this->putJson($restrictions,$restriction)->assertOk();
    $this->postJson($admin.'/'.$id.'/confirm')->assertConflict();
    expect(DB::table('group_reservations')->count())->toBe(0);
    expect(DB::table('reservation_records')->count())->toBe(0);
    expect(DB::table('folio_entries')->count())->toBe(0);
    expect(DB::table('website_multi_room_checkouts')->where('id',$id)->value('status'))->toBe('pending');
    $this->putJson($restrictions,[...$restriction,'expectedRevisions'=>[$arrival=>1],'rules'=>WebsiteInventoryService::DEFAULTS])->assertOk();
    $reference = $this->postJson($admin.'/'.$id.'/confirm')->assertOk()->assertJsonPath('data.status','confirmed')->json('data.groupReference');
    $this->postJson($admin.'/'.$id.'/confirm')->assertOk()->assertJsonPath('data.groupReference',$reference);
    expect(DB::table('group_reservations')->count())->toBe(1);
    expect(DB::table('group_reservation_members')->count())->toBe(2);
    expect(DB::table('reservation_records')->where('booking_source','website')->count())->toBe(2);
    expect((int)DB::table('folio_entries')->where('entry_type','room_night')->sum('amount_minor'))->toBe(616000);
    expect(DB::table('folio_payment_records')->count())->toBe(0);
    expect(DB::table('website_multi_room_checkouts')->where('id',$id)->value('guest_payload'))->toBeNull();
    // Expiry releases both rooms and scrubs contact data.
    $later = now('Asia/Manila')->addDays(4)->toDateString();
    $end = now('Asia/Manila')->addDays(5)->toDateString();
    $next = $this->postJson($quotes,[...$input,'checkIn'=>$later,'checkOut'=>$end])->assertOk()->json('data.quoteToken');
    $nextSecret = bin2hex(random_bytes(32));
    $nextId = $this->postJson($holds,['quoteToken'=>$next,'checkoutSecret'=>$nextSecret])->assertCreated()->json('data.id');
    $this->postJson($holds.'/'.$nextId.'/submit',[...$submission,'checkoutSecret'=>$nextSecret])->assertStatus(202);
    DB::table('website_multi_room_checkouts')->where('id',$nextId)->update(['expires_at'=>now()->subMinute()]);
    expect(app(RoomInventoryService::class)->availability($hotel,$family->id,new StayPeriod($later,$end))['canBook'])->toBeTrue();
    $this->artisan('pms:multi-room-expire')->assertExitCode(0);
    expect(DB::table('website_multi_room_checkouts')->where('id',$nextId)->value('guest_payload'))->toBeNull();
    $this->postJson($admin.'/'.$nextId.'/confirm')->assertConflict();
    // Payment preview is intentionally staff-only, quote-derived and nonposting.
    $this->putJson($base.'/online-booking-settings', [...OnlineBookingPolicyService::DEFAULTS, 'revision' => 1,
        'activationRequested' => true, 'securityDepositMinor' => 50000, 'paymentMode'=>'online_required',
        'advanceKind'=>'percent','advanceValue'=>5000])->assertOk();
    $previewInput=['checkIn'=>$later,'checkOut'=>$end,'rooms'=>[$room,$second],'simulatedFeeMinor'=>7700,
        'refunds'=>[['position'=>1,'refundMinor'=>50000,'previousRefundMinor'=>20000,'appliedMinor'=>30000]],
        'simulatedRefundFeeMinor'=>200];
    $counts=[];
    foreach(['website_multi_room_checkouts','reservation_records','folio_entries','folio_payment_records','financial_posting_journals','online_booking_live_receipts','online_booking_live_sessions'] as $table) {
        $counts[$table]=DB::table($table)->count();
    }
    $this->postJson($admin.'/payment-preview',$previewInput)->assertOk()
        ->assertJsonPath('data.plan.advanceMinor',308000)->assertJsonPath('data.plan.netMinor',300300)
        ->assertJsonPath('data.plan.allocations.0.advanceMinor',140000)->assertJsonPath('data.plan.allocations.1.advanceMinor',168000)
        ->assertJsonPath('data.plan.dueAtHotelMinor',408000)->assertJsonPath('data.refund.principalMinor',50000)
        ->assertJsonPath('data.refund.allocations.0.remainingDepositMinor',40000)
        ->assertJsonPath('data.paymentEnabled',false)->assertJsonPath('data.providerVerified',false)
        ->assertJsonPath('data.journalPosted',false)->assertJsonMissingPath('data.rooms.0.quoteToken');
    $this->postJson($admin.'/payment-preview',[...$previewInput,'simulatedFeeMinor'=>308001])->assertUnprocessable();
    $this->postJson($admin.'/payment-preview',[...$previewInput,'refunds'=>[[...$previewInput['refunds'][0],'refundMinor'=>90001]]])->assertUnprocessable();
    $this->postJson($public.'/multi-room/holds',['quoteToken'=>'not-a-payment-token','checkoutSecret'=>$nextSecret])->assertConflict();
    foreach($counts as $table=>$count) expect(DB::table($table)->count())->toBe($count);

    // The new registry uses only synthetic, independently retrieved test evidence.
    $registry=$admin.'/gateway-attempts';
    $attemptInput=['requestKey'=>'multi-test-attempt-01','checkIn'=>$later,'checkOut'=>$end,
        'rooms'=>[$room,$second],'acceptTestOnly'=>true];
    $this->postJson($registry,$attemptInput)->assertNotFound();
    config(['online_payments.multi_room_sandbox_enabled'=>true,'online_payments.sandbox_enabled'=>true,
        'online_payments.hotel_id'=>(string)$hotel->id,'online_payments.secret_key'=>'sk_test_fixture_only',
        'online_payments.return_url'=>'https://example.test/return','online_payments.methods'=>'card',
        'paymongo_sandbox.enabled'=>true,'paymongo_sandbox.hotel_id'=>(string)$hotel->id]);
    $sessionNumber=0;
    $refs=[];
    $paidMode=false;
    $wrongAmount=false;
    $duplicatePayment=false;
    $paidTimes=[];
    $liveRefs=[];
    $payoutReturned=false;$payoutMismatch=false;
    \Illuminate\Support\Facades\Http::preventStrayRequests();
    \Illuminate\Support\Facades\Http::fake(function (\Illuminate\Http\Client\Request $request) use (&$sessionNumber,&$refs,&$paidMode,&$wrongAmount,&$duplicatePayment,&$paidTimes,&$liveRefs,&$payoutReturned,&$payoutMismatch) {
        if ($request->method()==='POST' && $request->url()==='https://api.paymongo.com/v2/checkout_sessions') {
            $attrs=$request->data()['data']['attributes'];
            expect($attrs['line_items'][0]['amount'])->toBe(308000);
            $session='cs_multifixture'.(++$sessionNumber);
            $refs[$session]=$attrs['reference_number'];
            return \Illuminate\Support\Facades\Http::response(['data'=>['id'=>$session,'attributes'=>[
                'livemode'=>false,'reference_number'=>$refs[$session],'checkout_url'=>'https://checkout.paymongo.com/'.$session,
            ]]]);
        }
        if(str_contains($request->url(),'/v1/payouts/po_multifixture')){
            $payoutId=str_contains($request->url(),'/po_multifixture2')?'po_multifixture2':'po_multifixture';
            if(str_contains($request->url(),'/transactions')){
                $rows=[];
                foreach([1,2] as $n)$rows[]=['id'=>'pay_multilive'.$n,'type'=>'payment','attributes'=>[
                    'balance_transaction_id'=>'bal_multifixture'.$n,'organization_id'=>'org_multifixture',
                    'payout_id'=>$payoutId,'livemode'=>true,'currency'=>'PHP','amount'=>308000,'fee'=>$payoutMismatch?7600:7700,'net_amount'=>$payoutMismatch?300400:300300,
                ]];
                return \Illuminate\Support\Facades\Http::response(['data'=>$rows,'pagination'=>['next_cursor'=>null]]);
            }
            $status=$payoutReturned?'returned':'deposited';
            return \Illuminate\Support\Facades\Http::response(['data'=>['id'=>$payoutId,'type'=>'payout','attributes'=>[
                'organization'=>['id'=>'org_multifixture'],'currency'=>'PHP','status'=>$status,'bank_id'=>'bank_multi',
                'bank_account_number'=>'000123456789','last_payout_transfer'=>['id'=>'transfer_multi_fixture','receiver_account_number'=>'000123456789','status'=>$status],
                'amount'=>616000,'fee'=>$payoutMismatch?15200:15400,'net_amount'=>$payoutMismatch?600800:600600,'converted_net_amount'=>$payoutMismatch?600800:600600,
                'status_updated_at'=>now()->timestamp,
            ]]]);
        }
        $session=basename($request->url());
        if (isset($liveRefs[$session])) {
            $paidTimes[$session]??=now()->timestamp;
            return \Illuminate\Support\Facades\Http::response(['data'=>['id'=>$session,'attributes'=>[
                'livemode'=>true,'reference_number'=>$liveRefs[$session],'status'=>'active',
                'payments'=>[['id'=>str_replace('cs_','pay_',$session),'attributes'=>['status'=>'paid','livemode'=>true,'currency'=>'PHP',
                    'amount'=>308000,'fee'=>7700,'net_amount'=>300300,'paid_at'=>$paidTimes[$session]]]],
            ]]]);
        }
        $paidTimes[$session]??=now()->timestamp;
        $payment=$duplicatePayment?'pay_multifixture1':str_replace('cs_','pay_',$session);
        return \Illuminate\Support\Facades\Http::response(['data'=>['id'=>$session,'attributes'=>[
            'livemode'=>false,'reference_number'=>$refs[$session],'status'=>'active',
            'payments'=>$paidMode?[['id'=>$payment,'attributes'=>['status'=>'paid','livemode'=>false,'currency'=>'PHP',
                'amount'=>$wrongAmount?307999:308000,'fee'=>7700,'net_amount'=>300300,'paid_at'=>$paidTimes[$session]]]]:[],
        ]]]);
    });
    $first=$this->postJson($registry,$attemptInput)->assertCreated()->assertJsonPath('data.status','active')
        ->assertJsonPath('data.grossMinor',308000)->assertJsonPath('data.inventoryHeld',false)->json('data.id');
    $this->postJson($registry,$attemptInput)->assertOk()->assertJsonPath('data.id',$first)->assertJsonPath('data.idempotentReplay',true);
    expect($sessionNumber)->toBe(1);
    $this->postJson($registry,[...$attemptInput,'rooms'=>[$room,$room]])->assertConflict();
    $this->postJson($registry.'/'.$first.'/reconcile')->assertOk()->assertJsonPath('data.providerVerified',false);
    $paidMode=true;$wrongAmount=true;
    $this->postJson($registry.'/'.$first.'/reconcile')->assertConflict();
    expect(DB::table('multi_room_gateway_receipts')->count())->toBe(0);
    $wrongAmount=false;
    $this->postJson($registry.'/'.$first.'/reconcile')->assertOk()->assertJsonPath('data.status','test_verified')
        ->assertJsonPath('data.providerVerified',true)->assertJsonPath('data.allocationCount',2)
        ->assertJsonPath('data.netMinor',300300)->assertJsonPath('data.journalPosted',false);
    $this->postJson($registry.'/'.$first.'/reconcile')->assertOk()->assertJsonPath('data.idempotentReplay',true);
    expect(DB::table('multi_room_gateway_receipts')->count())->toBe(1);
    expect((int)DB::table('multi_room_gateway_allocations')->sum('advance_minor'))->toBe(308000);
    $secondAttempt=$this->postJson($registry,[...$attemptInput,'requestKey'=>'multi-test-attempt-02'])->assertCreated()->json('data.id');
    $duplicatePayment=true;
    $this->postJson($registry.'/'.$secondAttempt.'/reconcile')->assertConflict();
    expect(DB::table('multi_room_gateway_receipts')->count())->toBe(1);
    $duplicatePayment=false;
    DB::table('multi_room_gateway_attempts')->where('id',$secondAttempt)->update(['expires_at'=>now()->subMinute()]);
    $this->postJson($registry.'/'.$secondAttempt.'/reconcile')->assertOk()->assertJsonPath('data.status','late_test_payment')
        ->assertJsonPath('data.bookingCreated',false);
    $this->getJson($registry)->assertOk()->assertJsonCount(2,'data.attempts');
    $this->getJson('/api/v1/hotels/'.$other->id.'/website-multi-room/gateway-attempts')->assertNotFound();
    foreach($counts as $table=>$count) expect(DB::table($table)->count())->toBe($count);
    DB::table('multi_room_gateway_allocations')->where('attempt_id',$first)->where('position',1)->update(['advance_minor'=>1]);
    $this->postJson($registry.'/'.$first.'/reconcile')->assertConflict();
    DB::table('multi_room_gateway_allocations')->where('attempt_id',$first)->where('position',1)->update(['advance_minor'=>140000]);
    config(['online_payments.secret_key'=>'sk_live_fixture_only']);
    $this->postJson($registry,[...$attemptInput,'requestKey'=>'multi-test-attempt-03'])->assertNotFound();

    // OB-11.7C: only internal methods are exercised. All live provider evidence
    // is synthetic HTTP fake data, and the test database is isolated.
    $multi=app(\App\Domain\Reservations\WebsiteMultiRoomService::class);
    $live=app(\App\Services\Finance\MultiRoomLiveReceiptService::class);
    $liveInput=['checkIn'=>$later,'checkOut'=>$end,'rooms'=>[$room,$second]];
    $liveSecret=bin2hex(random_bytes(32));
    expect(fn()=>$multi->preparePrepaid($hotel,$liveInput,$guest,$liveSecret))->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class);
    config(['online_payments.multi_room_live_conversion_enabled'=>true,'online_payments.live_conversion_enabled'=>true,
        'online_payments.live_retrieval_enabled'=>true,'financial_accounting.enable_verified_settlement'=>true,
        'online_payments.live_release_hotel_ids'=>(string)$hotel->id,
        'online_payments.live_merchant_map'=>$hotel->id.':merchant_multifixture',
        'online_payments.live_credentials'=>json_encode([(string)$hotel->id=>[
            'merchantId'=>'merchant_multifixture','secretKey'=>'sk_live_fixture_only','returnUrl'=>'https://example.test/return','methods'=>['card'],
        ]])]);
    $prepared=$multi->preparePrepaid($hotel,$liveInput,$guest,$liveSecret);
    $liveId=$prepared['id'];
    expect($prepared['advanceMinor'])->toBe(308000)->and($prepared['inventoryHeld'])->toBeTrue();
    expect($multi->preparePrepaid($hotel,$liveInput,$guest,$liveSecret)['id'])->toBe($liveId);
    expect(app(RoomInventoryService::class)->availability($hotel,$family->id,new StayPeriod($later,$end))['canBook'])->toBeFalse();
    // Existing public pay-at-hotel routes cannot access or confirm this internal cart.
    $this->postJson($holds.'/'.$liveId.'/status',['checkoutSecret'=>$liveSecret])->assertNotFound();
    $this->postJson($admin.'/'.$liveId.'/confirm')->assertNotFound();
    expect(fn()=>$multi->decide($hotel,$user->id,$liveId,true,true))->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class);
    expect(fn()=>$live->retrieve($hotel,$liveId,'cs_multifixture1'))->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class);
    $liveRefs['cs_multilive1']=$prepared['paymentReference'];
    expect($live->retrieve($hotel,$liveId,'cs_multilive1')['status'])->toBe('verified');
    expect($live->retrieve($hotel,$liveId,'cs_multilive1')['idempotentReplay'])->toBeTrue();
    expect(DB::transaction(fn()=>\App\Domain\Reservations\GatewayProviderIdentity::claim(
        'payment','pay_multilive1','multi_test',$first,(int)$hotel->id)))->toBeFalse();
    // No open accounting period: receipt posting fails after group/member creation.
    // The whole conversion must roll back, including the group and folios.
    $before=[];
    foreach(['group_reservations','group_reservation_members','reservation_records','folio_entries','folio_payment_records',
        'financial_posting_journals','multi_room_live_allocations'] as $table) $before[$table]=DB::table($table)->count();
    expect(fn()=>$multi->decide($hotel,$user->id,$liveId,true,true))->toThrow(\Illuminate\Validation\ValidationException::class);
    foreach($before as $table=>$count) expect(DB::table($table)->count())->toBe($count);
    expect(DB::table('multi_room_live_receipts')->where('checkout_id',$liveId)->value('status'))->toBe('verified');
    expect(DB::table('website_multi_room_checkouts')->where('id',$liveId)->value('status'))->toBe('pending');
    DB::table('financial_accounting_periods')->insert(['hotel_id'=>$hotel->id,'starts_on'=>$day,'ends_on'=>$day,'status'=>'open']);
    $converted=$multi->decide($hotel,$user->id,$liveId,true,true);
    expect($converted['status'])->toBe('confirmed');
    expect($multi->decide($hotel,$user->id,$liveId,true,true)['groupReference'])->toBe($converted['groupReference']);
    expect(DB::table('group_reservations')->count())->toBe($before['group_reservations']+1);
    expect(DB::table('reservation_records')->count())->toBe($before['reservation_records']+2);
    expect(DB::table('folio_payment_records')->count())->toBe($before['folio_payment_records']+2);
    expect(DB::table('folio_payment_records')->where('method','paymongo')->distinct()->count('reference'))->toBe(2);
    expect(DB::table('financial_posting_journals')->count())->toBe($before['financial_posting_journals']+3);
    expect((int)DB::table('multi_room_live_allocations')->where('checkout_id',$liveId)->sum('advance_minor'))->toBe(308000);
    $receipt=DB::table('multi_room_live_receipts')->where('checkout_id',$liveId)->first();
    expect($receipt->status)->toBe('converted');
    $journalIds=DB::table('multi_room_live_allocations')->where('checkout_id',$liveId)->pluck('deposit_journal_id')->push($receipt->receipt_journal_id);
    foreach($journalIds as $journalId) {
        $lines=DB::table('financial_posting_lines')->where('journal_id',$journalId);
        expect((int)(clone $lines)->sum('debit_minor'))->toBe((int)(clone $lines)->sum('credit_minor'));
        expect((clone $lines)->where('account_code','cashier_cash')->exists())->toBeFalse();
    }
    // Late payment remains independent of booking and is recoverable as unapplied liability.
    $lateInput=[...$liveInput,'checkIn'=>now('Asia/Manila')->addDays(7)->toDateString(),'checkOut'=>now('Asia/Manila')->addDays(8)->toDateString()];
    $lateCart=$multi->preparePrepaid($hotel,$lateInput,$guest,bin2hex(random_bytes(32)));
    $lateId=$lateCart['id'];
    $liveRefs['cs_multilive2']=$lateCart['paymentReference'];
    DB::table('website_multi_room_checkouts')->where('id',$lateId)->update(['expires_at'=>now()->subMinute()]);
    expect($live->retrieve($hotel,$lateId,'cs_multilive2')['status'])->toBe('late_payment');
    expect(fn()=>$multi->decide($hotel,$user->id,$lateId,true,true))->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class);
    $recovery=$live->postUnapplied($hotel,$lateId,$user->id);
    expect($recovery['unappliedMinor'])->toBe(308000);
    expect(DB::table('multi_room_live_allocations')->where('checkout_id',$lateId)->count())->toBe(0);
    expect((int)DB::table('financial_posting_lines')->where('journal_id',$recovery['journalId'])->where('account_code','unapplied_gateway_receipts')->value('credit_minor'))->toBe(308000);
    expect($live->postUnapplied($hotel,$lateId,$user->id)['journalId'])->toBe($recovery['journalId']);
    expect(DB::table('reservation_records')->count())->toBe($before['reservation_records']+2);

    // OB-11.7D — receipt and room allocation integrity, then application to approved AR.
    $integrity=app(\App\Services\Finance\MultiRoomDepositIntegrity::class);
    $gateway=app(\App\Services\Finance\GatewayDepositApplicationService::class);
    $groupId=(int)DB::table('website_multi_room_checkouts')->where('id',$liveId)->value('group_reservation_id');
    $initial=$integrity->group($hotel,$groupId);
    expect($initial['integrityValid'])->toBeTrue()
        ->and($initial['grossMinor'])->toBe(308000)
        ->and($initial['appliedMinor'])->toBe(0)
        ->and($initial['remainingDepositMinor'])->toBe(308000);
    $groupPath=$base.'/group-reservations/'.$groupId.'/financial-summary';
    $this->getJson($groupPath)->assertOk()->assertJsonPath('data.multiRoomGatewayDeposit.remainingDepositMinor',308000);
    $closing=app(\App\Services\Finance\FinancialBusinessDayCloseService::class);
    expect($closing->pendingReviewBlockers((int)$hotel->id))->toHaveKey('multi_room_gateway_recovery');
    $clearing=app(\App\Services\Finance\LiveGatewayPayoutService::class)->integrity($hotel);
    expect($clearing['metrics']['multiRoomReceiptNetMinor'])->toBe(600600)
        ->and($clearing['metrics']['differenceMinor'])->toBe(0);
    $members=DB::table('multi_room_live_allocations')->where('checkout_id',$liveId)->orderBy('position')->get();
    $firstMember=$members[0]; $secondMember=$members[1];
    $applyUrl=fn($m)=>$base.'/bookings/'.$m->reservation_record_id.'/payment-records/'.$m->folio_payment_record_id.'/gateway-application';
    config(['online_payments.deposit_application_enabled'=>true,'online_payments.multi_room_deposit_application_enabled'=>false]);
    DB::table('reservation_records')->whereIn('id',$members->pluck('reservation_record_id'))->update(['lifecycle_state'=>'checked_in']);
    DB::table('financial_business_clocks')->where('hotel_id',$hotel->id)->update(['business_date'=>$later]);
    DB::table('financial_accounting_periods')->where('hotel_id',$hotel->id)->update(['ends_on'=>$later]);
    $this->postJson($applyUrl($firstMember))->assertConflict();
    config(['online_payments.multi_room_deposit_application_enabled'=>true]);
    $this->postJson($applyUrl($firstMember))->assertOk()->assertJsonPath('data.appliedMinor',0)->assertJsonPath('data.remainingDepositMinor',140000);
    $reviewer=User::create(['name'=>'Multi room reviewer','email'=>uniqid().'@example.test','password'=>'TestPassword123!']);
    HotelMembership::create(['hotel_id'=>$hotel->id,'user_id'=>$reviewer->id,'role'=>'admin','is_active'=>true]);
    $assessmentService=app(\App\Services\Finance\FolioNightAssessmentService::class);
    foreach($members as $member) {
        $folio=DB::table('reservation_folios')->where('reservation_record_id',$member->reservation_record_id)->first();
        $entry=DB::table('folio_entries')->where('folio_id',$folio->id)->where('entry_type','room_night')->first();
        $policy=DB::table('folio_night_tax_charge_evidence')->where('folio_entry_id',$entry->id)->value('tax_policy_id');
        $assessmentService->prepare((int)$hotel->id,(int)$entry->id,(int)$policy,(int)$user->id);
        $assessment=DB::table('financial_folio_night_assessments')->where('folio_entry_id',$entry->id)->first();
        $assessmentService->approve((int)$hotel->id,(int)$assessment->id,(int)$reviewer->id);
    }
    $beforeApplication=DB::table('financial_posting_journals')->count();
    $this->postJson($applyUrl($firstMember))->assertOk()->assertJsonPath('data.appliedMinor',140000)->assertJsonPath('data.remainingDepositMinor',0);
    $this->postJson($applyUrl($firstMember))->assertOk()->assertJsonPath('data.appliedMinor',0)->assertJsonPath('data.totalAppliedMinor',140000);
    expect($integrity->group($hotel,$groupId)['remainingDepositMinor'])->toBe(168000);
    $this->postJson($applyUrl($secondMember))->assertOk()->assertJsonPath('data.appliedMinor',168000)->assertJsonPath('data.remainingDepositMinor',0);
    expect(DB::table('financial_posting_journals')->count())->toBe($beforeApplication+2);
    expect(DB::table('multi_room_deposit_applications')->count())->toBe(2);
    expect(DB::table('gateway_deposit_applications')->count())->toBe(0);
    $this->getJson($groupPath)->assertOk()->assertJsonPath('data.multiRoomGatewayDeposit.appliedMinor',308000)
        ->assertJsonPath('data.multiRoomGatewayDeposit.remainingDepositMinor',0);
    $firstLink=DB::table('multi_room_deposit_applications')->where('room_allocation_id',$firstMember->id)->first();
    $lines=DB::table('financial_posting_lines')->where('journal_id',$firstLink->journal_id)->orderBy('line_number')->get();
    expect($lines->pluck('account_code')->all())->toBe(['guest_deposit_liability','AR']);
    expect((int)$lines[0]->debit_minor)->toBe(140000);
    expect((int)$lines[1]->credit_minor)->toBe(140000);
    $secondFolio=DB::table('reservation_folios')->where('reservation_record_id',$secondMember->reservation_record_id)->first();
    expect($gateway->findings($hotel,$secondFolio))->toBe([]);
    // Corrupt one room's application: the sibling and group are not trustworthy either.
    DB::table('financial_posting_lines')->where('journal_id',$firstLink->journal_id)->where('line_number',2)->update(['credit_minor'=>139999]);
    expect($gateway->findings($hotel,$secondFolio))->toContain('gateway_receipt_or_application_mismatch');
    $this->postJson($applyUrl($secondMember))->assertConflict();
    $this->getJson($groupPath)->assertOk()->assertJsonPath('data.multiRoomGatewayDeposit.integrityValid',false);
    expect($closing->pendingReviewBlockers((int)$hotel->id))->toHaveKey('multi_room_gateway_integrity');
    DB::table('financial_posting_lines')->where('journal_id',$firstLink->journal_id)->where('line_number',2)->update(['credit_minor'=>140000]);
    config(['online_payments.multi_room_deposit_application_enabled'=>false,'online_payments.multi_room_live_conversion_enabled'=>false]);
    expect($integrity->group($hotel,$groupId)['integrityValid'])->toBeTrue();
    expect($gateway->findings($hotel,$secondFolio))->toBe([]);

    // OB-11.7E: bank payout covers two original consolidated receipts,
    // not four rooms; return restores clearing without reversing deposits.
    DB::table('financial_business_clocks')->where('hotel_id',$hotel->id)->update(['business_date'=>$day]);
    $credentials=json_decode(config('online_payments.live_credentials'),true);
    $credentials[(string)$hotel->id]['payoutOrganizationId']='org_multifixture';
    $credentials[(string)$hotel->id]['payoutBankDestinationSha256']=hash('sha256','bank_multi:000123456789');
    config(['online_payments.live_credentials'=>json_encode($credentials),'online_payments.live_payout_enabled'=>true,
        'online_payments.live_payout_return_enabled'=>true,'online_payments.multi_room_payout_enabled'=>false]);
    $payoutPath=$base.'/online-booking-live-payouts';
    $bank=['providerPayoutId'=>'po_multifixture','bankNetMinor'=>600600,'bankDepositDate'=>$day,
        'bankReference'=>'BANK-MULTI-001','statementReference'=>'STMT-MULTI-001','statementSha256'=>str_repeat('d',64)];
    $this->postJson($payoutPath,$bank)->assertConflict();
    config(['online_payments.multi_room_payout_enabled'=>true]);
    $this->postJson($payoutPath,[...$bank,'bankNetMinor'=>600599])->assertUnprocessable();
    $payoutMismatch=true;
    $this->postJson($payoutPath,[...$bank,'bankNetMinor'=>600800])->assertConflict();
    $payoutMismatch=false;
    $payout=$this->postJson($payoutPath,$bank)->assertOk()->assertJsonPath('data.status','pending')
        ->assertJsonPath('data.paymentCount',2)->assertJsonPath('data.multiRoomPaymentCount',2)
        ->assertJsonPath('data.multiRoomNetMinor',600600)->json('data.id');
    $this->postJson($payoutPath,$bank)->assertOk()->assertJsonPath('data.id',$payout);
    $this->postJson($payoutPath,[...$bank,'providerPayoutId'=>'po_multifixture2','bankReference'=>'BANK-MULTI-002'])->assertConflict();
    expect(DB::table('live_gateway_payout_multi_items')->count())->toBe(2);
    expect(DB::table('gateway_payout_transaction_claims')->where('owner_id',$payout)->count())->toBe(2);
    $review=['decision'=>'post','note'=>'Independently matched synthetic consolidated statement','bankEvidenceReviewed'=>true];
    $this->postJson($payoutPath.'/'.$payout.'/review',$review)->assertForbidden();
    Sanctum::actingAs($reviewer,['hotel:read','hotel:write']);
    $journal=$this->postJson($payoutPath.'/'.$payout.'/review',$review)->assertOk()->assertJsonPath('data.status','posted')->json('data.journalId');
    $this->postJson($payoutPath.'/'.$payout.'/review',$review)->assertOk()->assertJsonPath('data.journalId',$journal);
    $this->getJson($payoutPath)->assertOk()->assertJsonPath('data.metrics.ledgerClearingMinor',0)->assertJsonPath('data.metrics.reconciled',true);
    $payoutLines=DB::table('financial_posting_lines')->where('journal_id',$journal)->orderBy('line_number')->get();
    expect($payoutLines->pluck('account_code')->all())->toBe(['hotel_bank','gateway_clearing']);
    expect((int)$payoutLines[0]->debit_minor)->toBe(600600);
    expect((int)$payoutLines[1]->credit_minor)->toBe(600600);
    // Detect a changed payout item without silently reassigning a transaction.
    DB::table('live_gateway_payout_multi_items')->where('checkout_id',$liveId)->update(['balance_transaction_id'=>'bal_corrupt']);
    expect($closing->pendingReviewBlockers((int)$hotel->id))->toHaveKey('multi_room_payout_integrity');
    $this->getJson($payoutPath)->assertOk()->assertJsonPath('data.metrics.reconciled',false);
    DB::table('live_gateway_payout_multi_items')->where('checkout_id',$liveId)->update(['balance_transaction_id'=>'bal_multifixture1']);
    $payoutReturned=true;
    Sanctum::actingAs($user,['hotel:read','hotel:write']);
    $return=['bankAmountMinor'=>600600,'bankReturnDate'=>$day,'bankReference'=>'RETURN-MULTI-001',
        'statementReference'=>'RETURN-STMT-MULTI','statementSha256'=>str_repeat('e',64),'bankEvidenceReviewed'=>true];
    $this->postJson($payoutPath.'/'.$payout.'/return',$return)->assertOk()->assertJsonPath('data.status','pending');
    $returnReview=['note'=>'Independently reviewed synthetic bank return','bankEvidenceReviewed'=>true];
    $this->postJson($payoutPath.'/'.$payout.'/return/review',$returnReview)->assertForbidden();
    Sanctum::actingAs($reviewer,['hotel:read','hotel:write']);
    $reversal=$this->postJson($payoutPath.'/'.$payout.'/return/review',$returnReview)->assertOk()->assertJsonPath('data.status','posted')->json('data.journalId');
    $this->postJson($payoutPath.'/'.$payout.'/return/review',$returnReview)->assertOk()->assertJsonPath('data.journalId',$reversal);
    $this->getJson($payoutPath)->assertOk()->assertJsonPath('data.metrics.ledgerClearingMinor',600600)
        ->assertJsonPath('data.metrics.returnedPayoutMinor',600600)->assertJsonPath('data.metrics.reconciled',true);
    expect($integrity->group($hotel,$groupId)['remainingDepositMinor'])->toBe(0);
    expect(DB::table('multi_room_deposit_applications')->count())->toBe(2);
    expect(DB::table('live_gateway_payout_multi_items')->count())->toBe(2);


});

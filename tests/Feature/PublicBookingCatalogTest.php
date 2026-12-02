<?php

declare(strict_types=1);

use App\Domain\Reservations\OnlineBookingPolicyService;
use App\Models\Hotel;
use App\Models\RoomType;
use App\Models\Room;
use App\Models\User;
use App\Models\HotelMembership;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

it('gates the public catalog and returns a scoped expiring tax-inclusive quote without holding stock', function (): void {
    // Exercise the state machine independently of per-IP request budgets.
    $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
    $hotel = Hotel::create(['name' => 'Private Name', 'currency' => 'PHP']);
    $other = Hotel::create(['name' => 'Other Hotel']);
    $type = RoomType::create(['hotel_id' => $hotel->id, 'name' => 'Deluxe', 'max_occupancy' => 3]);
    $foreign = RoomType::create(['hotel_id' => $other->id, 'name' => 'Private', 'max_occupancy' => 2]);
    Room::create(['hotel_id' => $hotel->id, 'room_type_id' => $type->id, 'number' => '101']);
    $user = User::create(['name' => 'Catalog Admin', 'email' => uniqid().'@example.test', 'password' => 'TestPassword123!']);
    HotelMembership::create(['hotel_id' => $hotel->id, 'user_id' => $user->id, 'role' => 'admin', 'is_active' => true]);
    Sanctum::actingAs($user, ['hotel:read', 'hotel:write']);
    $rate = DB::table('room_rate_plans')->insertGetId(['hotel_id' => $hotel->id, 'room_type_id' => $type->id, 'name' => 'Internal Rate', 'nightly_minor' => 250000, 'currency' => 'PHP', 'created_by' => $user->id]);
    DB::table('hotel_public_profiles')->insert(['hotel_id' => $hotel->id, 'slug' => 'demo-catalog', 'public_name' => 'Public Name', 'publication_ready' => true]);
    DB::table('room_type_public_profiles')->insert(['room_type_id' => $type->id, 'description' => 'Deluxe', 'bed_configuration' => 'Queen', 'max_adults' => 2, 'max_children' => 1, 'visible' => true]);
    $staff = '/api/v1/hotels/'.$hotel->id.'/online-booking-preview';
    $public = '/api/v1/public/hotels/demo-catalog';
    $this->getJson($public)->assertNotFound();
    $this->putJson($staff.'/room-types/'.$foreign->id.'/rate', ['ratePlanId' => $rate])->assertNotFound();
    $this->putJson($staff.'/room-types/'.$type->id.'/rate', ['ratePlanId' => $rate])->assertOk();
    $input = ['checkIn' => now($hotel->timezone ?: 'Asia/Manila')->addDays(2)->toDateString(),
        'checkOut' => now($hotel->timezone ?: 'Asia/Manila')->addDays(3)->toDateString(), 'adults' => 2, 'children' => 1];
    $this->getJson($staff.'/availability?'.http_build_query($input))->assertOk()->assertJsonPath('data.rooms.0.available', true);
    $quote = [...$input, 'roomTypeId' => $type->id, 'paymentChoice' => 'hotel'];
    $this->postJson($staff.'/quotes', $quote)->assertUnprocessable();
    $this->postJson('/api/v1/hotels/'.$hotel->id.'/rate-plans/'.$rate.'/booking-policies', [
        'expectedVersion' => 0, 'depositKind' => 'none', 'depositValue' => 0, 'freeCancelDays' => 2,
        'lateCancelKind' => 'none', 'lateCancelValue' => 0, 'noShowKind' => 'none', 'noShowValue' => 0, 'reason' => 'Website test',
    ])->assertCreated();
    $this->postJson($staff.'/quotes', $quote)->assertUnprocessable();
    DB::table('financial_tax_policies')->insert(['hotel_id' => $hotel->id, 'classification' => 'vat_standard', 'price_mode' => 'exclusive', 'rate_bps' => 1200, 'effective_from' => $input['checkIn'], 'status' => 'approved']);
    $settings = [...OnlineBookingPolicyService::DEFAULTS, 'revision' => 0, 'activationRequested' => true, 'paymentMode' => 'online_required', 'advanceKind' => 'percent', 'advanceValue' => 5000, 'securityDepositMinor' => 50000];
    $this->putJson('/api/v1/hotels/'.$hotel->id.'/online-booking-settings', $settings)->assertOk();
    $this->postJson($staff.'/quotes', $quote)->assertUnprocessable();
    $quote['paymentChoice'] = 'online';
    $token = $this->postJson($staff.'/quotes', $quote)->assertOk()->assertJsonPath('data.roomTotalMinor', 280000)
        ->assertJsonPath('data.advanceMinor', 140000)->assertJsonPath('data.dueAtHotelMinor', 190000)
        ->assertJsonPath('data.inventoryHeld', false)->json('data.quoteToken');
    expect(json_decode(Crypt::decryptString($token), true)['purpose'])->toBe('staff_preview');
    config(['booking.public_catalog_enabled' => true, 'booking.public_catalog_hotel_ids' => (string) $other->id]);
    $this->getJson($public)->assertNotFound();
    config(['booking.public_catalog_hotel_ids' => (string) $hotel->id]);
    $this->getJson($public)->assertOk()->assertJsonPath('data.name', 'Public Name')->assertJsonMissingPath('data.hotelId');
    $this->getJson($public.'/room-types')->assertOk()->assertJsonCount(1, 'data')->assertJsonMissingPath('data.0.ratePlanId');
    $calendarInput = ['from' => $input['checkIn'], 'to' => $input['checkOut'],
        'roomTypeId' => $type->id, 'nights' => 2, 'adults' => 2, 'children' => 1];
    $calendarUrl = $public.'/availability-calendar?'.http_build_query($calendarInput);
    $this->getJson($calendarUrl)->assertOk()->assertJsonCount(2, 'data.days')
        ->assertJsonPath('data.days.0.stayTotalMinor', 560000)->assertJsonPath('data.days.0.firstNightMinor', 280000)
        ->assertJsonPath('data.days.0.available', true)->assertJsonPath('data.inventoryHeld', false)
        ->assertJsonMissingPath('data.hotelId')->assertJsonMissingPath('data.days.0.websiteRemaining')
        ->assertJsonMissingPath('data.days.0.quoteToken');
    $this->getJson($staff.'/availability-calendar?'.http_build_query($calendarInput))->assertOk()
        ->assertJsonPath('data.hotelId', (string) $hotel->id)->assertJsonPath('data.days.0.stayTotalMinor', 560000);
    $this->postJson($public.'/quotes', [...$quote, 'checkOut' => now($hotel->timezone ?: 'Asia/Manila')->addDays(4)->toDateString()])
        ->assertOk()->assertJsonPath('data.roomTotalMinor', 560000);
    $this->getJson($public.'/availability-calendar?'.http_build_query([...$calendarInput, 'roomTypeId' => $foreign->id]))->assertNotFound();
    $this->getJson($public.'/availability-calendar?'.http_build_query([...$calendarInput, 'nights' => 32]))->assertUnprocessable();
    $this->getJson($public.'/availability-calendar?'.http_build_query([...$calendarInput, 'from' => now('Asia/Manila')->toDateString(), 'to' => now('Asia/Manila')->toDateString()]))
        ->assertOk()->assertJsonPath('data.days.0.status', 'price_unavailable')->assertJsonPath('data.days.0.stayTotalMinor', null);
    expect(DB::table('online_booking_holds')->count())->toBe(0);
    $publicToken = $this->postJson($public.'/quotes', $quote)->assertOk()->assertJsonPath('data.bookingEnabled', false)->json('data.quoteToken');
    expect(json_decode(Crypt::decryptString($publicToken), true)['purpose'])->toBe('public_quote');
    $competingToken = $this->postJson($public.'/quotes', $quote)->assertOk()->json('data.quoteToken');
    // Restrictions are website-only and are rechecked when a previously issued quote is used.
    $restrictionPath = '/api/v1/hotels/'.$hotel->id.'/website-inventory/room-types/'.$type->id;
    $restrictionDay = $input['checkIn'];
    $defaults = \App\Domain\Reservations\WebsiteInventoryService::DEFAULTS;
    $rule = ['from' => $restrictionDay, 'to' => $restrictionDay,
        'expectedRevisions' => [$restrictionDay => 0], 'rules' => [...$defaults, 'stopSell' => true]];
    $this->putJson($restrictionPath, $rule)->assertOk()->assertJsonPath('data.days.0.websiteRemaining', 0)
        ->assertJsonPath('data.days.0.remaining', 1);
    $this->putJson($restrictionPath, $rule)->assertConflict();
    $this->getJson($calendarUrl)->assertOk()->assertJsonPath('data.days.0.available', false)
        ->assertJsonPath('data.days.0.stayTotalMinor', null);
    $this->getJson($public.'/availability?'.http_build_query($input))->assertOk()->assertJsonPath('data.rooms.0.available', false);
    $this->postJson($public.'/quotes', $quote)->assertConflict();
    config(['booking.public_holds_enabled' => true]);
    $this->postJson($public.'/booking-holds', ['quoteToken' => $publicToken, 'checkoutSecret' => bin2hex(random_bytes(32))])->assertConflict();
    config(['booking.public_holds_enabled' => false]);
    expect(app(\App\Domain\Reservations\RoomInventoryService::class)->availability($hotel, $type->id,
        new \App\Domain\Reservations\StayPeriod($input['checkIn'], $input['checkOut']))['canBook'])->toBeTrue();
    $this->putJson($restrictionPath, [...$rule, 'expectedRevisions' => [$restrictionDay => 1], 'rules' => $defaults])->assertOk();
    $this->getJson($public.'/availability?'.http_build_query($input))->assertOk()->assertJsonPath('data.rooms.0.available', true);
    $holdPath = $public.'/booking-holds';
    $secret = bin2hex(random_bytes(32));
    $payload = ['quoteToken' => $publicToken, 'checkoutSecret' => $secret];
    $this->postJson($holdPath, $payload)->assertNotFound();
    config(['booking.public_holds_enabled' => true]);
    $this->postJson($holdPath, ['quoteToken' => $token, 'checkoutSecret' => $secret])->assertUnprocessable();
    $hold = $this->postJson($holdPath, $payload)->assertCreated()->assertJsonPath('data.inventoryHeld', true)->json('data.id');
    $this->postJson($holdPath, $payload)->assertOk()->assertJsonPath('data.id', $hold)->assertJsonPath('data.idempotentReplay', true);
    $this->postJson($holdPath, [...$payload, 'checkoutSecret' => bin2hex(random_bytes(32))])->assertConflict();
    $this->postJson($holdPath, ['quoteToken' => $competingToken, 'checkoutSecret' => bin2hex(random_bytes(32))])->assertConflict();
    $this->getJson($staff.'/availability?'.http_build_query($input))->assertOk()->assertJsonPath('data.rooms.0.available', false);
    $this->getJson('/api/v1/hotels/'.$hotel->id.'/online-booking-holds')->assertOk()->assertJsonPath('data.holds.0.id', $hold)->assertJsonMissingPath('data.holds.0.checkoutSecret');
    $this->postJson('/api/v1/hotels/'.$hotel->id.'/group-allotments', ['idempotencyKey' => 'hold-blocks-group', 'name' => 'Group test', 'roomTypeId' => $type->id, 'quantity' => 1, 'checkIn' => $input['checkIn'], 'checkOut' => $input['checkOut'], 'holdMinutes' => 15])->assertConflict();
    $guest = $hotel->guests()->create(['first_name' => 'Staff', 'last_name' => 'Guest']);
    $staffBooking = ['idempotencyKey' => 'hold-blocks-staff', 'guestId' => $guest->id, 'roomTypeId' => $type->id,
        'checkIn' => $input['checkIn'], 'checkOut' => $input['checkOut']];
    $this->postJson('/api/v1/hotels/'.$hotel->id.'/bookings', $staffBooking)->assertConflict();
    $this->postJson($holdPath.'/'.$hold.'/status', ['checkoutSecret' => bin2hex(random_bytes(32))])->assertNotFound();
    $this->postJson($holdPath.'/'.$hold.'/release', ['checkoutSecret' => $secret])->assertOk()->assertJsonPath('data.status', 'released');
    $this->getJson($staff.'/availability?'.http_build_query($input))->assertOk()->assertJsonPath('data.rooms.0.available', true);
    $stale = $this->postJson($public.'/quotes', $quote)->assertOk()->json('data.quoteToken');
    $this->putJson('/api/v1/hotels/'.$hotel->id.'/online-booking-settings', [...$settings, 'revision' => 1, 'advanceValue' => 2500])->assertOk();
    $this->postJson($holdPath, ['quoteToken' => $stale, 'checkoutSecret' => bin2hex(random_bytes(32))])->assertConflict();
    $nextToken = $this->postJson($public.'/quotes', $quote)->assertOk()->json('data.quoteToken');
    $next = $this->postJson($holdPath, ['quoteToken' => $nextToken, 'checkoutSecret' => bin2hex(random_bytes(32))])->assertCreated()->json('data.id');
    DB::table('online_booking_holds')->where('id', $next)->update(['expires_at' => now()->subMinute()]);
    $this->getJson($staff.'/availability?'.http_build_query($input))->assertOk()->assertJsonPath('data.rooms.0.available', true);
    $this->artisan('pms:online-holds-expire')->assertExitCode(0);
    expect(DB::table('online_booking_holds')->where('id', $next)->value('status'))->toBe('expired');
    expect(DB::table('reservation_records')->count())->toBe(0);
    expect(DB::table('folio_entries')->count())->toBe(0);

    // OB-7: unpaid hotel collection only, and explicit tax-aware activation.
    $bookingPath = $public.'/bookings';
    $requestPath = '/api/v1/hotels/'.$hotel->id.'/online-booking-requests';
    $guestDetails = ['firstName' => 'Online', 'lastName' => 'Guest', 'email' => 'online@example.test', 'phone' => '+639123456789'];
    $this->postJson($bookingPath, ['holdId' => $hold, 'checkoutSecret' => $secret, 'guest' => $guestDetails, 'acceptTerms' => true])->assertNotFound();
    config(['booking.public_reservations_enabled' => true, 'booking.dynamic_pricing_enabled' => true,
        'booking.tax_charge_writes_enabled' => true, 'booking.tax_charge_hotel_ids' => (string) $hotel->id,
        'financial_accounting.enable_live_folio_tax' => true]);
    DB::table('financial_business_clocks')->insert(['hotel_id' => $hotel->id, 'business_date' => now($hotel->timezone ?: 'Asia/Manila')->toDateString(), 'status' => 'open']);
    $prepaidToken = $this->postJson($public.'/quotes', $quote)->assertOk()->json('data.quoteToken');
    $prepaidSecret = bin2hex(random_bytes(32));
    $prepaid = $this->postJson($holdPath, ['quoteToken' => $prepaidToken, 'checkoutSecret' => $prepaidSecret])->assertCreated()->json('data.id');
    $this->postJson($bookingPath, ['holdId' => $prepaid, 'checkoutSecret' => $prepaidSecret, 'guest' => $guestDetails, 'acceptTerms' => true])->assertConflict();
    $this->postJson($holdPath.'/'.$prepaid.'/release', ['checkoutSecret' => $prepaidSecret])->assertOk();
    $manual = [...OnlineBookingPolicyService::DEFAULTS, 'revision' => 2, 'activationRequested' => true, 'securityDepositMinor' => 50000];
    $this->putJson('/api/v1/hotels/'.$hotel->id.'/online-booking-settings', $manual)->assertOk();
    $quote['paymentChoice'] = 'hotel';
    $manualToken = $this->postJson($public.'/quotes', $quote)->assertOk()->json('data.quoteToken');
    $manualSecret = bin2hex(random_bytes(32));
    $manualHold = $this->postJson($holdPath, ['quoteToken' => $manualToken, 'checkoutSecret' => $manualSecret])->assertCreated()->json('data.id');
    // Closing sales after a real hold must not strand a valid existing checkout.
    $this->putJson($restrictionPath, [...$rule, 'expectedRevisions' => [$restrictionDay => 2]])->assertOk();
    $emailPath='/api/v1/hotels/'.$hotel->id.'/online-booking-notifications';
    config(['booking.guest_email_delivery_enabled'=>false,'booking.guest_email_hotel_ids'=>'','mail.default'=>'array']);
    $this->getJson($emailPath)->assertOk()->assertJsonPath('data.settings.confirmationEmailEnabled',false);
    $this->getJson('/api/v1/hotels/'.$other->id.'/online-booking-notifications')->assertNotFound();
    $emailSettings=['revision'=>0,'confirmationEmailEnabled'=>true,'arrivalInstructions'=>'Present your booking reference at reception.'];
    $this->putJson($emailPath,$emailSettings)->assertOk()->assertJsonPath('data.revision',1);
    $this->putJson($emailPath,$emailSettings)->assertConflict();
    $submission = ['holdId' => $manualHold, 'checkoutSecret' => $manualSecret, 'guest' => $guestDetails, 'acceptTerms' => true];
    $this->postJson($bookingPath, [...$submission, 'acceptTerms' => false])->assertUnprocessable();
    $this->postJson($bookingPath, $submission)->assertStatus(202)->assertJsonPath('data.status', 'pending');
    $this->postJson($bookingPath, $submission)->assertOk()->assertJsonPath('data.idempotentReplay', true);
    $this->postJson($bookingPath, [...$submission, 'guest' => [...$guestDetails, 'firstName' => 'Changed']])->assertConflict();
    expect(DB::table('reservation_records')->count())->toBe(0);
    $this->getJson($requestPath)->assertOk()->assertJsonPath('data.requests.0.guest.email', 'online@example.test');
    $this->postJson($bookingPath.'/'.$manualHold.'/status', ['checkoutSecret' => bin2hex(random_bytes(32))])->assertNotFound();
    expect(DB::table('guest_confirmation_emails')->count())->toBe(0);
    // JSON storage may reorder object keys. A semantically identical quote must confirm.
    $storedQuote=json_decode(DB::table('online_booking_holds')->where('id',$manualHold)->value('quote_snapshot'),true,512,JSON_THROW_ON_ERROR);
    $reorder=function(array $value)use(&$reorder):array {
        if(!array_is_list($value))krsort($value,SORT_STRING);
        foreach($value as $key=>$part)if(is_array($part))$value[$key]=$reorder($part);
        return $value;
    };
    DB::table('online_booking_holds')->where('id',$manualHold)->update(['quote_snapshot'=>json_encode($reorder($storedQuote),JSON_THROW_ON_ERROR)]);
    $reference = $this->postJson($requestPath.'/'.$manualHold.'/confirm')->assertOk()->assertJsonPath('data.status', 'confirmed')->json('data.reference');
    $this->postJson($requestPath.'/'.$manualHold.'/confirm')->assertOk()->assertJsonPath('data.reference', $reference);
    $this->postJson($bookingPath, $submission)->assertOk()->assertJsonPath('data.reference', $reference)->assertJsonMissingPath('data.guest');
    expect(DB::table('reservation_records')->where('booking_source', 'website')->count())->toBe(1);
    expect((int) DB::table('folio_entries')->where('entry_type', 'room_night')->sum('amount_minor'))->toBe(280000);
    expect(DB::table('online_booking_holds')->where('id', $manualHold)->value('status'))->toBe('converted');
    expect(DB::table('online_booking_requests')->where('hold_id', $manualHold)->value('guest_payload'))->toBeNull();

    // Confirmed exactly once, even when both staff and guest repeat the request.
    expect(DB::table('guest_confirmation_emails')->where('hold_id',$manualHold)->count())->toBe(1);
    $email=DB::table('guest_confirmation_emails')->where('hold_id',$manualHold)->first();
    expect($email->status)->toBe('queued');
    expect($email->payload_encrypted)->not->toContain('online@example.test');
    $snapshot=json_decode(Crypt::decryptString($email->payload_encrypted),true,512,JSON_THROW_ON_ERROR);
    expect($snapshot['email'])->toBe('online@example.test');
    expect($snapshot['roomType'])->toBe('Deluxe');
    expect($snapshot['roomTotalMinor'])->toBe(280000);
    expect($snapshot['dueAtHotelMinor'])->toBe(330000);
    expect($snapshot)->not->toHaveKey('checkoutSecret');
    $this->getJson($emailPath)->assertOk()->assertJsonPath('data.deliveries.0.reference',$reference)
        ->assertJsonMissingPath('data.deliveries.0.payload_encrypted')->assertJsonMissingPath('data.deliveries.0.email');
    $mailer=app(\App\Domain\Reservations\GuestConfirmationEmailService::class);
    expect($mailer->sweep())->toBe(0);
    config(['booking.guest_email_delivery_enabled'=>true,'booking.guest_email_hotel_ids'=>(string)$hotel->id,'mail.default'=>'log']);
    expect($mailer->sweep())->toBe(0);
    expect(DB::table('guest_confirmation_emails')->where('id',$email->id)->value('status'))->toBe('retry');
    config(['mail.default'=>'array']);
    DB::table('guest_confirmation_emails')->where('id',$email->id)->update(['next_attempt_at'=>now()->subSecond()]);
    expect($mailer->sweep())->toBe(1);
    $delivered=DB::table('guest_confirmation_emails')->where('id',$email->id)->first();
    expect($delivered->status)->toBe('submitted');
    expect($delivered->payload_encrypted)->toBeNull();
    expect($mailer->sweep())->toBe(0);
    $messages=\Illuminate\Support\Facades\Mail::mailer('array')->getSymfonyTransport()->messages();
    expect($messages)->toHaveCount(1);
    $message=$messages->first()->getOriginalMessage();
    expect($message->getHtmlBody())->toContain('Public Name',$reference,'PHP 3,300.00');
    expect($message->getTextBody())->toContain($reference);
    // Automatic confirmation on another night, using only an explicit audit actor.
    $this->putJson('/api/v1/hotels/'.$hotel->id.'/online-booking-settings', [...$manual, 'revision' => 3, 'confirmationMode' => 'automatic'])->assertOk();
    $autoQuote = [...$quote, 'checkIn' => $input['checkOut'], 'checkOut' => now($hotel->timezone ?: 'Asia/Manila')->addDays(4)->toDateString()];
    $autoToken = $this->postJson($public.'/quotes', $autoQuote)->assertOk()->json('data.quoteToken');
    $autoSecret = bin2hex(random_bytes(32));
    $autoHold = $this->postJson($holdPath, ['quoteToken' => $autoToken, 'checkoutSecret' => $autoSecret])->assertCreated()->json('data.id');
    $auto = [...$submission, 'holdId' => $autoHold, 'checkoutSecret' => $autoSecret];
    $this->postJson($bookingPath, $auto)->assertConflict();
    expect(DB::table('online_booking_requests')->where('hold_id', $autoHold)->exists())->toBeFalse();
    config(['booking.public_actor_map' => $hotel->id.':'.$user->id]);
    $this->postJson($bookingPath, $auto)->assertCreated()->assertJsonPath('data.status', 'confirmed');
    expect(DB::table('reservation_records')->where('booking_source', 'website')->count())->toBe(2);
    expect(DB::table('guest_confirmation_emails')->where('hold_id',$autoHold)->value('status'))->toBe('queued');
    // Disabling the preference suppresses queued emails, without affecting confirmed bookings.
    $this->putJson($emailPath,[...$emailSettings,'revision'=>1,'confirmationEmailEnabled'=>false])->assertOk();
    expect(DB::table('guest_confirmation_emails')->where('hold_id',$autoHold)->value('status'))->toBe('suppressed');
    expect(DB::table('guest_confirmation_emails')->where('hold_id',$autoHold)->value('payload_encrypted'))->toBeNull();
    expect($mailer->sweep())->toBe(0);
    expect($messages)->toHaveCount(1);
    config(['booking.guest_email_delivery_enabled'=>false,'booking.guest_email_hotel_ids'=>'']);

    // Synthetic live-mode evidence exists only in the test database. No PayMongo call.
    $this->putJson('/api/v1/hotels/'.$hotel->id.'/online-booking-settings', [...$manual,
        'revision' => 4, 'confirmationMode' => 'automatic', 'paymentMode' => 'online_required',
        'advanceKind' => 'percent', 'advanceValue' => 5000])->assertOk();
    $paidQuote = [...$autoQuote, 'checkIn' => $autoQuote['checkOut'],
        'checkOut' => now($hotel->timezone ?: 'Asia/Manila')->addDays(5)->toDateString(), 'paymentChoice' => 'online'];
    $paidToken = $this->postJson($public.'/quotes', $paidQuote)->assertOk()->assertJsonPath('data.advanceMinor', 140000)->json('data.quoteToken');
    $paidSecret = bin2hex(random_bytes(32));
    $paidHold = $this->postJson($holdPath, ['quoteToken' => $paidToken, 'checkoutSecret' => $paidSecret])->assertCreated()->json('data.id');
    $paid = [...$submission, 'holdId' => $paidHold, 'checkoutSecret' => $paidSecret];
    config(['online_payments.live_conversion_enabled' => true,
        'online_payments.live_merchant_map' => $hotel->id.':merchant_fixture',
        'financial_accounting.enable_verified_settlement' => true]);
    $this->postJson($bookingPath, $paid)->assertConflict();
    $evidence = ['hold_id' => $paidHold, 'hotel_id' => $hotel->id, 'merchant_id' => 'merchant_fixture',
        'provider_session_id' => 'cs_livefixture', 'provider_payment_id' => 'pay_livefixture',
        'mode' => 'test', 'currency' => 'PHP', 'gross_minor' => 140000, 'fee_minor' => 3500, 'net_minor' => 136500,
        'provider_paid_at' => now(), 'verified_at' => now(), 'evidence_sha256' => str_repeat('a', 64), 'status' => 'verified',
        'created_at' => now(), 'updated_at' => now()];
    DB::table('online_booking_live_receipts')->insert($evidence);
    $this->postJson($bookingPath, $paid)->assertConflict();
    DB::table('online_booking_live_receipts')->where('hold_id', $paidHold)->update(['mode' => 'live', 'merchant_id' => 'other_merchant']);
    $this->postJson($bookingPath, $paid)->assertConflict();
    DB::table('online_booking_live_receipts')->where('hold_id', $paidHold)->update(['merchant_id' => 'merchant_fixture', 'net_minor' => 136499]);
    $this->postJson($bookingPath, $paid)->assertConflict();
    DB::table('online_booking_live_receipts')->where('hold_id', $paidHold)->update(['net_minor' => 136500]);
    // Without an open accounting period, both booking and receipt journals must roll back.
    $this->postJson($bookingPath, $paid)->assertUnprocessable();
    expect(DB::table('reservation_records')->where('booking_source', 'website')->count())->toBe(2);
    expect(DB::table('online_booking_holds')->where('id', $paidHold)->value('status'))->toBe('held');
    expect(DB::table('online_booking_requests')->where('hold_id', $paidHold)->exists())->toBeFalse();
    expect(DB::table('folio_payment_records')->count())->toBe(0);
    $businessDate = DB::table('financial_business_clocks')->where('hotel_id', $hotel->id)->value('business_date');
    DB::table('financial_accounting_periods')->insert(['hotel_id' => $hotel->id, 'starts_on' => $businessDate, 'ends_on' => $businessDate, 'status' => 'open']);
    $paidReference = $this->postJson($bookingPath, $paid)->assertCreated()->assertJsonPath('data.status', 'confirmed')->json('data.reference');
    $this->postJson($bookingPath, $paid)->assertOk()->assertJsonPath('data.reference', $paidReference);
    $live = DB::table('online_booking_live_receipts')->where('hold_id', $paidHold)->first();
    expect($live->status)->toBe('converted');
    expect(DB::table('reservation_records')->where('booking_source', 'website')->count())->toBe(3);
    expect(DB::table('folio_payment_records')->where('method', 'paymongo')->count())->toBe(1);
    expect(DB::table('folio_settlement_verifications')->where('payment_record_id', $live->folio_payment_record_id)->value('evidence_kind'))->toBe('gateway_receipt');
    expect(DB::table('folio_settlement_allocations')->where('payment_record_id', $live->folio_payment_record_id)->count())->toBe(0);
    expect(DB::table('cashier_shift_receipts')->where('payment_id', $live->folio_payment_record_id)->count())->toBe(0);
    $summary = app(\App\Domain\Reservations\FolioAccountingService::class)->summary($hotel, (int) $live->reservation_record_id);
    expect($summary['provisionalDifferenceMinor'])->toBe(140000);
    foreach ([$live->receipt_journal_id, $live->deposit_journal_id] as $journal) {
        $lines = DB::table('financial_posting_lines')->where('journal_id', $journal);
        expect((int) (clone $lines)->sum('debit_minor'))->toBe((int) (clone $lines)->sum('credit_minor'));
        expect((clone $lines)->where('account_code', 'cashier_cash')->exists())->toBeFalse();
    }

    // OB-10.3: use the actual converted web reservation and its immutable tax-aware folio.
    // Authorize guest access only in this isolated fixture. No real email or refund.
    config(['booking.guest_lookup_enabled'=>true,'booking.guest_lookup_hotel_ids'=>(string)$hotel->id,
        'booking.guest_cancellation_enabled'=>true]);
    $cancellationSettings=[...\App\Domain\Reservations\OnlineBookingPolicyService::DEFAULTS,
        'cancellationMode'=>'within_free_window'];
    DB::table('online_booking_policy_versions')->insert(['hotel_id'=>$hotel->id,'revision'=>6,
        'settings'=>json_encode($cancellationSettings),'created_by'=>$user->id,'created_at'=>now(),'updated_at'=>now()]);
    $bookingId=(int)DB::table('online_booking_requests')->where('hold_id',$autoHold)->value('reservation_record_id');
    $record=DB::table('reservation_records')->where('id',$bookingId)->first();
    $stay=new \App\Domain\Reservations\StayPeriod($record->check_in,$record->check_out);
    $inventory=app(\App\Domain\Reservations\RoomInventoryService::class);
    $beforeCancel=$inventory->availability($hotel,(int)$record->room_type_id,$stay);
    $lookup=app(\App\Domain\Reservations\GuestBookingLookupService::class);
    $cancellations=app(\App\Domain\Reservations\GuestCancellationService::class);
    $guestToken=bin2hex(random_bytes(32));
    $contact=DB::table('guest_booking_lookup_contacts')->where('reservation_record_id',$bookingId)->first();
    DB::table('guest_booking_lookup_sessions')->insert(['token_hash'=>hash('sha256',$guestToken),'hotel_id'=>$hotel->id,
        'reservation_record_id'=>$bookingId,'recipient_hash'=>$contact->recipient_hash,'expires_at'=>now()->addMinutes(15),'created_at'=>now()]);
    $slug=DB::table('hotel_public_profiles')->where('hotel_id',$hotel->id)->value('slug');
    $cancelPreview=$lookup->withBooking($slug,$guestToken,fn($h,$b)=>$cancellations->preview($h,$b));
    expect($cancelPreview['action'])->toBe('cancel_now');
    expect($cancelPreview['estimatedFeeMinor'])->toBe(0);
    $journalCount=DB::table('financial_posting_journals')->count();
    $cancelled=$lookup->withBooking($slug,$guestToken,fn($h,$b)=>$cancellations->submit($h,$b,$cancelPreview['previewVersion']));
    expect($cancelled['status'])->toBe('completed');
    expect($cancelled['bookingStatus'])->toBe('cancelled');
    expect($cancelled['refundIssued'])->toBeFalse();
    $replay=$lookup->withBooking($slug,$guestToken,fn($h,$b)=>$cancellations->submit($h,$b,$cancelPreview['previewVersion']));
    expect($replay)->toBe($cancelled);
    $afterCancel=$inventory->availability($hotel,(int)$record->room_type_id,$stay);
    foreach($beforeCancel['nights'] as $i=>$night){
        expect($afterCancel['nights'][$i]['reserved'])->toBe($night['reserved']-1);
        expect($afterCancel['nights'][$i]['remaining'])->toBe($night['remaining']+1);
    }
    $cancelFolio=app(\App\Domain\Reservations\FolioAccountingService::class)->summary($hotel,$bookingId);
    expect($cancelFolio['netRecordedChargesMinor'])->toBe(0);
    expect(DB::table('financial_posting_journals')->count())->toBe($journalCount);
    expect(DB::table('guest_cancellation_requests')->where('reservation_record_id',$bookingId)->count())->toBe(1);
    $paidTokenForLookup=bin2hex(random_bytes(32));
    $paidContact=DB::table('guest_booking_lookup_contacts')->where('reservation_record_id',$live->reservation_record_id)->first();
    DB::table('guest_booking_lookup_sessions')->insert(['token_hash'=>hash('sha256',$paidTokenForLookup),'hotel_id'=>$hotel->id,
        'reservation_record_id'=>$live->reservation_record_id,'recipient_hash'=>$paidContact->recipient_hash,'expires_at'=>now()->addMinutes(15),'created_at'=>now()]);
    $paidCancelPreview=$lookup->withBooking($slug,$paidTokenForLookup,fn($h,$b)=>$cancellations->preview($h,$b));
    expect($paidCancelPreview['action'])->toBe('request_review');
    expect(DB::table('reservation_records')->where('id',$live->reservation_record_id)->value('lifecycle_state'))->toBe('confirmed');
    config(['booking.guest_cancellation_enabled'=>false,'booking.guest_lookup_enabled'=>false]);

    // OB-8B.5: provider data is mocked; no real payout or bank account is used.
    $payoutPath = '/api/v1/hotels/'.$hotel->id.'/online-booking-live-payouts';
    $bankHash = hash('sha256','bank_fixture:000123456789');
    $merchantKey = 'sk_live_fixture_only';
    config(['online_payments.live_retrieval_enabled'=>true,'online_payments.live_credentials'=>json_encode([
        (string)$hotel->id=>['merchantId'=>'merchant_fixture','secretKey'=>$merchantKey,'returnUrl'=>'https://example.test/return',
            'methods'=>['gcash'],'payoutOrganizationId'=>'org_fixture','payoutBankDestinationSha256'=>$bankHash],
    ])]);
    $provider = ['data'=>['id'=>'po_fixture','type'=>'payout','attributes'=>[
        'organization'=>['id'=>'org_fixture'],'currency'=>'PHP','status'=>'deposited','bank_id'=>'bank_fixture',
        'bank_account_number'=>'000123456789','last_payout_transfer'=>['receiver_account_number'=>'000123456789','status'=>'deposited'],
        'amount'=>140000,'fee'=>3500,'net_amount'=>136500,'converted_net_amount'=>136500,'status_updated_at'=>now()->timestamp,
    ]]];
    $transactions = ['pagination'=>['next_cursor'=>null,'prev_cursor'=>null],'data'=>[
        ['id'=>'pay_livefixture','type'=>'payment','attributes'=>['balance_transaction_id'=>'bal_fixture','organization_id'=>'org_fixture',
            'payout_id'=>'po_fixture','livemode'=>true,'currency'=>'PHP','amount'=>140000,'fee'=>3500,'net_amount'=>136500]],
    ]];
    \Illuminate\Support\Facades\Http::preventStrayRequests();
    \Illuminate\Support\Facades\Http::fake([
        'https://api.paymongo.com/v1/payouts/po_fixture'=>\Illuminate\Support\Facades\Http::response($provider),
        'https://api.paymongo.com/v1/payouts/po_fixture/transactions*'=>\Illuminate\Support\Facades\Http::response($transactions),
    ]);
    $bank = ['providerPayoutId'=>'po_fixture','bankNetMinor'=>136500,'bankDepositDate'=>$businessDate,
        'bankReference'=>'BANK-TEST-001','statementReference'=>'STATEMENT-TEST-001','statementSha256'=>str_repeat('b',64)];
    $this->postJson($payoutPath,$bank)->assertConflict();
    config(['online_payments.live_payout_enabled'=>true]);
    $this->postJson($payoutPath,[...$bank,'bankNetMinor'=>136499])->assertUnprocessable();
    $this->getJson($payoutPath)->assertOk()->assertJsonPath('data.metrics.ledgerClearingMinor',136500);
    $payout=$this->postJson($payoutPath,$bank)->assertOk()->assertJsonPath('data.status','pending')->json('data.id');
    $this->postJson($payoutPath,$bank)->assertOk()->assertJsonPath('data.id',$payout);
    $this->postJson($payoutPath,[...$bank,'bankReference'=>'BANK-TEST-002'])->assertConflict();
    $reviewPayload=['decision'=>'post','note'=>'Independently matched synthetic bank statement','bankEvidenceReviewed'=>true];
    $this->postJson($payoutPath.'/'.$payout.'/review',$reviewPayload)->assertForbidden();
    $payoutReviewer=User::create(['name'=>'Payout reviewer','email'=>uniqid().'@example.test','password'=>'TestPassword123!']);
    HotelMembership::create(['hotel_id'=>$hotel->id,'user_id'=>$payoutReviewer->id,'role'=>'admin','is_active'=>true]);
    Sanctum::actingAs($payoutReviewer,['hotel:read','hotel:write']);
    $this->postJson($payoutPath.'/'.$payout.'/review',[...$reviewPayload,'bankEvidenceReviewed'=>false])->assertUnprocessable();
    $journal=$this->postJson($payoutPath.'/'.$payout.'/review',$reviewPayload)->assertOk()->assertJsonPath('data.status','posted')->json('data.journalId');
    $this->postJson($payoutPath.'/'.$payout.'/review',$reviewPayload)->assertOk()->assertJsonPath('data.journalId',$journal);
    $this->getJson($payoutPath)->assertOk()->assertJsonPath('data.metrics.ledgerClearingMinor',0)->assertJsonPath('data.metrics.reconciled',true);
    $payoutLines=DB::table('financial_posting_lines')->where('journal_id',$journal)->orderBy('line_number')->get();
    expect($payoutLines->pluck('account_code')->all())->toBe(['hotel_bank','gateway_clearing']);
    expect((int)$payoutLines[0]->debit_minor)->toBe(136500);
    expect((int)$payoutLines[1]->credit_minor)->toBe(136500);
    expect(DB::table('live_gateway_payout_items')->count())->toBe(1);
    Sanctum::actingAs($user,['hotel:read','hotel:write']);

    // OB-8B.4: the deposit remains unapplied until an approved room-night
    // receivable exists. All clock and stay mutations here are test fixtures.
    $application = '/api/v1/hotels/'.$hotel->id.'/bookings/'.$live->reservation_record_id.'/payment-records/'.$live->folio_payment_record_id.'/gateway-application';
    $this->postJson($application)->assertConflict();
    config(['online_payments.deposit_application_enabled' => true]);
    $this->postJson($application)->assertConflict(); // Still confirmed, not occupied.
    $folio = DB::table('reservation_folios')->where('reservation_record_id',$live->reservation_record_id)->first();
    $entry = DB::table('folio_entries')->where('folio_id',$folio->id)->where('entry_type','room_night')->first();
    DB::table('reservation_records')->where('id',$live->reservation_record_id)->update(['lifecycle_state'=>'checked_in']);
    DB::table('financial_business_clocks')->where('hotel_id',$hotel->id)->update(['business_date'=>$entry->stay_date]);
    DB::table('financial_accounting_periods')->where('hotel_id',$hotel->id)->update(['ends_on'=>$entry->stay_date]);
    $this->postJson($application)->assertOk()->assertJsonPath('data.appliedMinor',0)->assertJsonPath('data.remainingDepositMinor',140000);
    $policy = DB::table('folio_night_tax_charge_evidence')->where('folio_entry_id',$entry->id)->value('tax_policy_id');
    $assessmentService = app(\App\Services\Finance\FolioNightAssessmentService::class);
    $prepared = $assessmentService->prepare((int)$hotel->id,(int)$entry->id,(int)$policy,(int)$user->id);
    $reviewer = User::create(['name'=>'Gateway reviewer','email'=>uniqid().'@example.test','password'=>'TestPassword123!']);
    HotelMembership::create(['hotel_id'=>$hotel->id,'user_id'=>$reviewer->id,'role'=>'admin','is_active'=>true]);
    $assessment = DB::table('financial_folio_night_assessments')->where('folio_entry_id',$entry->id)->first();
    $assessmentService->approve((int)$hotel->id,(int)$assessment->id,(int)$reviewer->id);
    $before = DB::table('financial_posting_journals')->count();
    $this->postJson($application)->assertOk()->assertJsonPath('data.appliedMinor',140000)->assertJsonPath('data.remainingDepositMinor',0);
    $this->postJson($application)->assertOk()->assertJsonPath('data.appliedMinor',0)->assertJsonPath('data.totalAppliedMinor',140000);
    expect(DB::table('financial_posting_journals')->count())->toBe($before+1);
    $allocation = DB::table('gateway_deposit_applications')->where('hold_id',$paidHold)->first();
    expect((int)DB::table('folio_settlement_allocations')->where('id',$allocation->allocation_id)->value('amount_minor'))->toBe(140000);
    $lines = DB::table('financial_posting_lines')->where('journal_id',$allocation->journal_id)->orderBy('line_number')->get();
    expect($lines->pluck('account_code')->all())->toBe(['guest_deposit_liability','AR']);
    expect((int)$lines[0]->debit_minor)->toBe(140000);
    expect((int)$lines[1]->credit_minor)->toBe(140000);
    $checker = app(\App\Services\Finance\GatewayDepositApplicationService::class);
    expect($checker->findings($hotel,$folio))->toBe([]);
    DB::table('financial_posting_lines')->where('journal_id',$allocation->journal_id)->where('line_number',2)->update(['credit_minor'=>139999]);
    expect($checker->findings($hotel,$folio))->toContain('gateway_receipt_or_application_mismatch');
    $this->postJson($application)->assertConflict();

    // OB-8B.6C: a different pre-arrival booking with independently retrieved
    // synthetic refund deductions. Restore the prior tamper fixture first.
    DB::table('financial_posting_lines')->where('journal_id',$allocation->journal_id)->where('line_number',2)->update(['credit_minor'=>140000]);
    DB::table('financial_business_clocks')->where('hotel_id',$hotel->id)->update(['business_date'=>$businessDate]);
    // Cancellation test installed a separate policy with activation disabled.
    // Restore the original live payment policy before testing a new paid quote.
    $this->putJson('/api/v1/hotels/'.$hotel->id.'/online-booking-settings', [...$manual,
        'revision'=>6,'confirmationMode'=>'automatic','paymentMode'=>'online_required',
        'advanceKind'=>'percent','advanceValue'=>5000])->assertOk();
    $refundQuote=[...$paidQuote,'checkIn'=>now($hotel->timezone?:'Asia/Manila')->addDays(6)->toDateString(),
        'checkOut'=>now($hotel->timezone?:'Asia/Manila')->addDays(7)->toDateString()];
    $refundToken=$this->postJson($public.'/quotes',$refundQuote)->assertOk()->json('data.quoteToken');
    $refundSecret=bin2hex(random_bytes(32));
    $refundHold=$this->postJson($holdPath,['quoteToken'=>$refundToken,'checkoutSecret'=>$refundSecret])->assertCreated()->json('data.id');
    DB::table('online_booking_live_receipts')->insert([...$evidence,'hold_id'=>$refundHold,
        'mode'=>'live','provider_session_id'=>'cs_bookingrefundfixture','provider_payment_id'=>'pay_bookingrefundfixture',
        'provider_paid_at'=>now(),'verified_at'=>now(),'created_at'=>now(),'updated_at'=>now()]);
    $this->postJson($bookingPath,[...$submission,'holdId'=>$refundHold,'checkoutSecret'=>$refundSecret])->assertCreated();
    $receipt=DB::table('online_booking_live_receipts')->where('hold_id',$refundHold)->first();
    $bookingId=(int)$receipt->reservation_record_id;
    $refundFolio=DB::table('reservation_folios')->where('reservation_record_id',$bookingId)->first();
    config(['online_payments.live_exception_import_enabled'=>true,'online_payments.live_refund_posting_enabled'=>true,
        'online_payments.live_booking_refund_enabled'=>false]);
    $refundProvider=['data'=>['id'=>'po_bookingrefund','type'=>'payout','attributes'=>['organization'=>['id'=>'org_fixture'],'currency'=>'PHP','status'=>'deposited']]];
    $ra=['payment_id'=>'pay_bookingrefundfixture','organization_id'=>'org_fixture','payout_id'=>'po_bookingrefund',
        'livemode'=>true,'currency'=>'PHP','transaction_at'=>now()->timestamp,'fee'=>0];
    $refundTransactions=['pagination'=>['next_cursor'=>null],'data'=>[
        ['id'=>'ref_bookingpartial','type'=>'refund','attributes'=>[...$ra,'balance_transaction_id'=>'bal_bookingpartial','amount'=>50000,'net_amount'=>50000]],
        ['id'=>'ref_bookingfinal','type'=>'refund','attributes'=>[...$ra,'balance_transaction_id'=>'bal_bookingfinal','amount'=>90000,'net_amount'=>90000]],
    ]];
    \Illuminate\Support\Facades\Http::fake([
        'https://api.paymongo.com/v1/payouts/po_bookingrefund'=>\Illuminate\Support\Facades\Http::response($refundProvider),
        'https://api.paymongo.com/v1/payouts/po_bookingrefund/transactions*'=>\Illuminate\Support\Facades\Http::response($refundTransactions),
    ]);
    $refundPath='/api/v1/hotels/'.$hotel->id.'/online-booking-live-exceptions';
    $this->postJson($refundPath.'/import',['payoutId'=>'po_bookingrefund'])->assertOk()->assertJsonPath('data.imported',2);
    $first=DB::table('live_gateway_exceptions')->where('provider_resource_id','ref_bookingpartial')->value('id');
    $last=DB::table('live_gateway_exceptions')->where('provider_resource_id','ref_bookingfinal')->value('id');
    $post=['note'=>'Reviewed original unused advance and provider evidence','accountingReviewed'=>true];
    $cancel=['note'=>'Full refund verified and free cancellation reviewed','cancellationReviewed'=>true];
    $this->postJson($refundPath.'/'.$first.'/post-booking-refund',$post)->assertConflict();
    config(['online_payments.live_booking_refund_enabled'=>true]);
    Sanctum::actingAs($payoutReviewer,['hotel:read','hotel:write']);
    foreach([$first,$last] as $id)$this->postJson($refundPath.'/'.$id.'/review',['note'=>'Reviewed synthetic refund evidence','evidenceReviewed'=>true])->assertOk();
    $this->postJson($refundPath.'/'.$first.'/post-booking-refund',[...$post,'accountingReviewed'=>false])->assertUnprocessable();
    $firstJournal=$this->postJson($refundPath.'/'.$first.'/post-booking-refund',$post)->assertOk()
        ->assertJsonPath('data.bookingRefund.remainingAdvanceMinor',90000)->json('data.refundJournalId');
    $this->postJson($refundPath.'/'.$first.'/post-booking-refund',$post)->assertOk()->assertJsonPath('data.refundJournalId',$firstJournal);
    $this->postJson($refundPath.'/'.$first.'/cancel-refunded-booking',$cancel)->assertConflict();
    expect(app(\App\Domain\Reservations\FolioAccountingService::class)->summary($hotel,$bookingId)['provisionalDifferenceMinor'])->toBe(190000);
    $this->postJson($refundPath.'/'.$last.'/post-booking-refund',$post)->assertOk()
        ->assertJsonPath('data.bookingRefund.remainingAdvanceMinor',0)->assertJsonPath('data.bookingRefund.canCancel',true);
    expect(DB::table('reservation_records')->where('id',$bookingId)->value('lifecycle_state'))->toBe('confirmed');
    $statement=app(\App\Domain\Reservations\FolioSettlementService::class)->statement($hotel,$bookingId);
    expect($statement['verifiedRefundsMinor'])->toBe(140000);
    expect($statement['unallocatedVerifiedDepositsMinor'])->toBe(0);
    $this->postJson($refundPath.'/'.$last.'/cancel-refunded-booking',$cancel)->assertOk()->assertJsonPath('data.status','cancelled')->assertJsonPath('data.refundIssued',false);
    $this->postJson($refundPath.'/'.$last.'/cancel-refunded-booking',$cancel)->assertOk();
    expect(app(\App\Domain\Reservations\FolioAccountingService::class)->summary($hotel,$bookingId)['netRecordedChargesMinor'])->toBe(0);
    expect(DB::table('live_booking_refund_links')->where('folio_id',$refundFolio->id)->count())->toBe(2);
    expect(DB::table('live_booking_refund_cancellations')->where('reservation_record_id',$bookingId)->count())->toBe(1);
    expect(DB::table('folio_adjustments')->where('folio_id',$refundFolio->id)->count())->toBe(1);
    expect(DB::table('online_booking_holds')->where('id',$refundHold)->value('status'))->toBe('converted');
    expect(app(\App\Services\Finance\LiveBookingRefundService::class)->integrity($hotel))->toBe([]);
});

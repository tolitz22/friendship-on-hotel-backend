<?php

declare(strict_types=1);

use App\Domain\Reservations\OnlineBookingPolicyService;
use App\Models\Hotel;
use App\Models\HotelMembership;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

it('applies a website-only discount before tax and reserves capacity through conversion', function (): void {
    $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
    // Evening Manila bookings fall outside an incorrectly UTC-shifted reporting window.
    $this->travelTo(now('Asia/Manila')->setTime(20, 30));
    $hotel = Hotel::create(['name' => 'Promo hotel', 'currency' => 'PHP', 'timezone' => 'Asia/Manila']);
    $other = Hotel::create(['name' => 'Other hotel']);
    $type = RoomType::create(['hotel_id' => $hotel->id, 'name' => 'Deluxe', 'max_occupancy' => 2]);
    $foreign = RoomType::create(['hotel_id' => $other->id, 'name' => 'Foreign', 'max_occupancy' => 2]);
    Room::create(['hotel_id' => $hotel->id, 'room_type_id' => $type->id, 'number' => '101']);
    Room::create(['hotel_id' => $hotel->id, 'room_type_id' => $type->id, 'number' => '102']);
    $admin = User::create(['name' => 'Admin', 'email' => uniqid().'@example.test', 'password' => 'TestPassword123!']);
    HotelMembership::create(['hotel_id' => $hotel->id, 'user_id' => $admin->id, 'role' => 'admin', 'is_active' => true]);
    Sanctum::actingAs($admin, ['hotel:read', 'hotel:write']);
    $day = now('Asia/Manila')->toDateString();
    $arrival = now('Asia/Manila')->addDays(2)->toDateString();
    $departure = now('Asia/Manila')->addDays(3)->toDateString();
    $base = '/api/v1/hotels/'.$hotel->id;
    $public = '/api/v1/public/hotels/promo-test';
    $plan = DB::table('room_rate_plans')->insertGetId(['hotel_id' => $hotel->id, 'room_type_id' => $type->id,
        'name' => 'Public', 'nightly_minor' => 250000, 'currency' => 'PHP', 'created_by' => $admin->id]);
    DB::table('hotel_public_profiles')->insert(['hotel_id' => $hotel->id, 'slug' => 'promo-test', 'public_name' => 'Promo hotel', 'publication_ready' => true]);
    DB::table('room_type_public_profiles')->insert(['room_type_id' => $type->id, 'description' => 'Room',
        'bed_configuration' => 'Queen', 'max_adults' => 2, 'max_children' => 0, 'visible' => true]);
    $this->putJson($base.'/online-booking-preview/room-types/'.$type->id.'/rate', ['ratePlanId' => $plan])->assertOk();
    $this->postJson($base.'/rate-plans/'.$plan.'/booking-policies', ['expectedVersion' => 0,
        'depositKind' => 'none', 'depositValue' => 0, 'freeCancelDays' => 2, 'lateCancelKind' => 'none',
        'lateCancelValue' => 0, 'noShowKind' => 'none', 'noShowValue' => 0, 'reason' => 'Promotion test'])->assertCreated();
    DB::table('financial_tax_policies')->insert(['hotel_id' => $hotel->id, 'classification' => 'vat_standard',
        'price_mode' => 'exclusive', 'rate_bps' => 1200, 'effective_from' => $day, 'status' => 'approved']);
    DB::table('financial_business_clocks')->insert(['hotel_id' => $hotel->id, 'business_date' => $day, 'status' => 'open']);
    $this->putJson($base.'/online-booking-settings', [...OnlineBookingPolicyService::DEFAULTS, 'revision' => 0,
        'activationRequested' => true, 'securityDepositMinor' => 50000])->assertOk();
    config(['booking.public_catalog_enabled' => true, 'booking.public_catalog_hotel_ids' => (string) $hotel->id,
        'booking.public_holds_enabled' => true, 'booking.public_reservations_enabled' => true,
        'booking.dynamic_pricing_enabled' => true, 'booking.tax_charge_writes_enabled' => true,
        'booking.tax_charge_hotel_ids' => (string) $hotel->id, 'financial_accounting.enable_live_folio_tax' => true,
        'booking.website_promotions_enabled' => false, 'booking.website_promotions_hotel_ids' => (string) $hotel->id]);
    $promo = ['code' => 'SAVE10', 'name' => 'Website special', 'kind' => 'percent', 'value' => 1000,
        'startsOn' => $day, 'endsOn' => $day, 'minimumNights' => 1, 'maxRedemptions' => 1,
        'roomTypeIds' => [$type->id], 'publicOffer' => true];
    $this->postJson($base.'/website-promotions', [...$promo, 'roomTypeIds' => [$foreign->id]])->assertUnprocessable();
    $this->postJson($base.'/website-promotions', $promo)->assertCreated();
    $this->postJson($base.'/website-promotions', $promo)->assertUnprocessable();
    $input = ['roomTypeId' => $type->id, 'checkIn' => $arrival, 'checkOut' => $departure,
        'adults' => 2, 'children' => 0, 'paymentChoice' => 'hotel'];
    $this->postJson($public.'/quotes', [...$input, 'websitePromoCode' => 'SAVE10'])->assertUnprocessable();
    config(['booking.website_promotions_enabled' => true]);
    $this->getJson($public.'/offers')->assertOk()->assertJsonPath('data.0.code', 'SAVE10');
    $this->postJson($public.'/quotes', $input)->assertOk()->assertJsonPath('data.roomTotalMinor', 280000);
    $token = $this->postJson($public.'/quotes', [...$input, 'websitePromoCode' => 'save10'])->assertOk()
        ->assertJsonPath('data.websitePromotion.discountMinor', 25000)->assertJsonPath('data.roomTotalMinor', 252000)
        ->assertJsonPath('data.securityDepositMinor', 50000)->json('data.quoteToken');
    $calendarInput = ['from' => $arrival, 'to' => $arrival, 'roomTypeId' => $type->id,
        'nights' => 1, 'adults' => 2, 'children' => 0, 'websitePromoCode' => 'SAVE10'];
    $calendarUrl = $public.'/availability-calendar?'.http_build_query($calendarInput);
    $this->getJson($calendarUrl)->assertOk()->assertJsonPath('data.days.0.regularStayTotalMinor', 280000)
        ->assertJsonPath('data.days.0.promotionalStayTotalMinor', 252000)->assertJsonPath('data.days.0.promotionApplied', true);
    $this->getJson($public.'/availability-calendar?'.http_build_query([...$calendarInput, 'websitePromoCode' => 'BADCODE']))
        ->assertOk()->assertJsonPath('data.days.0.stayTotalMinor', 280000)->assertJsonPath('data.days.0.promotionApplied', false);
    $competing = $this->postJson($public.'/quotes', [...$input, 'websitePromoCode' => 'SAVE10'])->assertOk()->json('data.quoteToken');
    $secret = bin2hex(random_bytes(32));
    $hold = $this->postJson($public.'/booking-holds', ['quoteToken' => $token, 'checkoutSecret' => $secret])->assertCreated()->json('data.id');
    $this->postJson($public.'/booking-holds', ['quoteToken' => $token, 'checkoutSecret' => $secret])->assertOk();
    $this->getJson($calendarUrl)->assertOk()->assertJsonPath('data.days.0.stayTotalMinor', 280000)
        ->assertJsonPath('data.days.0.promotionApplied', false);
    $this->postJson($public.'/booking-holds', ['quoteToken' => $competing, 'checkoutSecret' => bin2hex(random_bytes(32))])->assertUnprocessable();
    $this->postJson($public.'/booking-holds/'.$hold.'/release', ['checkoutSecret' => $secret])->assertOk();
    $secret = bin2hex(random_bytes(32));
    $hold = $this->postJson($public.'/booking-holds', ['quoteToken' => $competing, 'checkoutSecret' => $secret])->assertCreated()->json('data.id');
    $this->postJson($public.'/bookings', ['holdId' => $hold, 'checkoutSecret' => $secret, 'acceptTerms' => true,
        'guest' => ['firstName' => 'Test', 'lastName' => 'Guest', 'email' => 'promo@example.test', 'phone' => '+639123456789']])->assertStatus(202);
    $id = DB::table('website_promotions')->where('hotel_id', $hotel->id)->value('id');
    $this->postJson($base.'/website-promotions/'.$id.'/retire')->assertOk();
    $this->postJson($base.'/online-booking-requests/'.$hold.'/confirm')->assertOk()->assertJsonPath('data.status', 'confirmed');
    $this->postJson($base.'/online-booking-requests/'.$hold.'/confirm')->assertOk();
    expect((int) DB::table('folio_entries')->where('entry_type', 'room_night')->sum('amount_minor'))->toBe(252000);
    $this->getJson($base.'/website-promotions?from='.$day.'&to='.$day)->assertOk()
        ->assertJsonPath('data.promotions.0.capacityUsed', 1)->assertJsonPath('data.promotions.0.confirmedBookings', 1)
        ->assertJsonPath('data.promotions.0.originalDiscountMinor', 25000)->assertJsonPath('data.promotions.0.originalBookedValueMinor', 252000);
    // Date filters must exclude the booking on both adjacent hotel-local days,
    // while the lifetime capacity claim remains consumed.
    foreach ([now('Asia/Manila')->subDay()->toDateString(), now('Asia/Manila')->addDay()->toDateString()] as $outsideDay) {
        $this->getJson($base.'/website-promotions?from='.$outsideDay.'&to='.$outsideDay)->assertOk()
            ->assertJsonPath('data.promotions.0.capacityUsed', 1)->assertJsonPath('data.promotions.0.confirmedBookings', 0)
            ->assertJsonPath('data.promotions.0.originalDiscountMinor', 0)->assertJsonPath('data.promotions.0.originalBookedValueMinor', 0);
    }
    $this->getJson('/api/v1/hotels/'.$other->id.'/website-promotions?from='.$day.'&to='.$day)->assertNotFound();
    $this->travelBack();
});

<?php

declare(strict_types=1);

use App\Domain\Reservations\OnlineBookingAnalyticsService;
use App\Domain\Reservations\OnlineBookingPolicyService;
use App\Models\Hotel;
use App\Models\HotelMembership;
use App\Models\RoomType;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

it('deduplicates consented sessions, protects checkout attribution and derives real booking outcomes', function (): void {
    $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
    $hotel = Hotel::create(['name' => 'Analytics', 'timezone' => 'Asia/Manila', 'currency' => 'PHP']);
    $other = Hotel::create(['name' => 'Other']);
    $admin = User::create(['name' => 'Admin', 'email' => uniqid().'@example.test', 'password' => 'TestPassword123!']);
    HotelMembership::create(['hotel_id' => $hotel->id, 'user_id' => $admin->id, 'role' => 'admin', 'is_active' => true]);
    Sanctum::actingAs($admin, ['hotel:read', 'hotel:write']);
    DB::table('hotel_public_profiles')->insert(['hotel_id' => $hotel->id, 'slug' => 'analytics-demo', 'public_name' => 'Analytics', 'publication_ready' => true]);
    DB::table('online_booking_policy_versions')->insert(['hotel_id' => $hotel->id, 'revision' => 1,
        'settings' => json_encode([...OnlineBookingPolicyService::DEFAULTS, 'activationRequested' => true]), 'created_by' => $admin->id]);
    config(['booking.public_catalog_enabled' => true, 'booking.public_catalog_hotel_ids' => (string) $hotel->id,
        'booking.public_analytics_enabled' => false, 'booking.public_analytics_hotel_ids' => (string) $hotel->id]);
    $public = '/api/v1/public/hotels/analytics-demo/analytics';
    $token = bin2hex(random_bytes(32));
    $body = ['sessionToken' => $token, 'consent' => true, 'source' => 'facebook', 'medium' => 'social', 'campaign' => 'summer'];
    $this->postJson($public.'/session', $body)->assertNotFound();
    config(['booking.public_analytics_enabled' => true]);
    $this->postJson($public.'/session', [...$body, 'consent' => false])->assertUnprocessable();
    $this->postJson($public.'/session', $body)->assertOk();
    $this->postJson($public.'/session', [...$body, 'source' => 'google'])->assertOk();
    $this->postJson($public.'/event', ['sessionToken' => $token, 'event' => 'availability_search'])->assertOk();
    $this->postJson($public.'/event', ['sessionToken' => $token, 'event' => 'availability_search'])->assertOk();
    $this->postJson($public.'/event', ['sessionToken' => $token, 'event' => 'booking_confirmed'])->assertUnprocessable();
    $this->postJson($public.'/event', ['sessionToken' => $token, 'event' => 'room_selection'])->assertOk();
    $type = RoomType::create(['hotel_id' => $hotel->id, 'name' => 'Room', 'max_occupancy' => 2]);
    $hold = (string) Str::uuid();
    $secret = bin2hex(random_bytes(32));
    $day = now('Asia/Manila')->toDateString();
    DB::table('online_booking_holds')->insert(['id' => $hold, 'hotel_id' => $hotel->id, 'room_type_id' => $type->id,
        'check_in' => $day, 'check_out' => now('Asia/Manila')->addDay()->toDateString(), 'status' => 'held',
        'expires_at' => now()->addMinutes(15), 'checkout_secret_hash' => hash('sha256', $secret),
        'quote_token_hash' => hash('sha256', 'quote'), 'quote_snapshot' => '{}', 'created_at' => now(), 'updated_at' => now()]);
    $link = ['sessionToken' => $token, 'holdId' => $hold, 'checkoutSecret' => $secret];
    $this->postJson($public.'/checkout', [...$link, 'checkoutSecret' => str_repeat('f', 64)])->assertNotFound();
    $this->postJson($public.'/checkout', $link)->assertOk();
    $this->postJson($public.'/checkout', $link)->assertOk();
    $anotherToken = bin2hex(random_bytes(32));
    $this->postJson($public.'/session', ['sessionToken' => $anotherToken, 'consent' => true])->assertOk();
    $this->postJson($public.'/checkout', [...$link, 'sessionToken' => $anotherToken])->assertConflict();
    $url = '/api/v1/hotels/'.$hotel->id.'/reports/website-conversion?from='.$day.'&to='.$day;
    $this->getJson($url)->assertOk()->assertJsonPath('data.sessions', 2)
        ->assertJsonPath('data.availabilitySearches', 1)->assertJsonPath('data.roomSelections', 1)
        ->assertJsonPath('data.checkoutSessions', 1)->assertJsonPath('data.confirmedSessions', 0)
        ->assertJsonPath('data.abandonedCheckoutSessions', 0)->assertJsonPath('data.sessionConversionRate', 0);
    expect(DB::table('online_booking_analytics_sessions')->where('session_hash', hash('sha256', $token))->value('source'))->toBe('facebook');
    // A recent checkout is not abandoned, but a mature, expired and unconverted one is.
    $sessionId = DB::table('online_booking_analytics_sessions')->where('session_hash', hash('sha256', $token))->value('id');
    $older = now()->subHours(25);
    DB::table('online_booking_analytics_sessions')->where('id', $sessionId)->update(['created_at' => $older]);
    DB::table('online_booking_holds')->where('id', $hold)->update(['expires_at' => now()->subMinute()]);
    $olderDay = $older->copy()->setTimezone('Asia/Manila')->toDateString();
    $range = '/api/v1/hotels/'.$hotel->id.'/reports/website-conversion?from='.$olderDay.'&to='.$day;
    $this->getJson($range)->assertOk()->assertJsonPath('data.abandonedCheckoutSessions', 1);
    $this->postJson($public.'/event', ['sessionToken' => $token, 'event' => 'room_selection'])->assertStatus(410);
    DB::table('online_booking_analytics_sessions')->where('id', $sessionId)->update(['created_at' => now()]);
    DB::table('online_booking_holds')->where('id', $hold)->update(['expires_at' => now()->addMinutes(15)]);
    $booking = DB::table('reservation_records')->insertGetId(['hotel_id' => $hotel->id, 'room_type_id' => $type->id,
        'reference' => 'FUNNEL', 'check_in' => $day, 'check_out' => now('Asia/Manila')->addDay()->toDateString(),
        'booking_source' => 'website', 'lifecycle_state' => 'confirmed']);
    DB::table('online_booking_requests')->insert(['hold_id' => $hold, 'hotel_id' => $hotel->id, 'status' => 'confirmed',
        'guest_fingerprint' => str_repeat('b', 64), 'reservation_record_id' => $booking]);
    DB::table('online_booking_holds')->where('id', $hold)->update(['status' => 'converted']);
    $this->getJson($url)->assertOk()->assertJsonPath('data.submittedSessions', 1)
        ->assertJsonPath('data.confirmedSessions', 1)->assertJsonPath('data.sessionConversionRate', 50);
    $this->getJson('/api/v1/hotels/'.$other->id.'/reports/website-conversion?from='.$day.'&to='.$day)->assertNotFound();
    config(['booking.public_analytics_enabled' => false]);
    $this->postJson($public.'/forget', ['sessionToken' => $token])->assertOk();
    expect(DB::table('online_booking_analytics_holds')->count())->toBe(0);
    expect(DB::table('online_booking_holds')->where('id', $hold)->value('status'))->toBe('converted');
    expect(DB::table('reservation_records')->where('id', $booking)->exists())->toBeTrue();
    DB::table('online_booking_analytics_sessions')->update(['created_at' => now()->subDays(401)]);
    expect(app(OnlineBookingAnalyticsService::class)->prune())->toBe(1);
});

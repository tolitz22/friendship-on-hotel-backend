<?php

declare(strict_types=1);

use App\Models\Hotel;
use App\Models\PushSubscription;
use App\Models\User;
use App\Services\PushDeliveryDiscovery;
use App\Services\PushPreferences;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

it('skips the hotel alert feed for personal-only preferences while retaining opted-in hotel deliveries', function (): void {
    $hotel = Hotel::create(['name' => 'QA discovery']);
    $recipient = User::create(['name' => 'QA admin', 'email' => 'push-discovery-admin@example.test', 'password' => 'test-password']);
    $sender = User::create(['name' => 'QA reception', 'email' => 'push-discovery-sender@example.test', 'password' => 'test-password']);
    $hotel->memberships()->create(['user_id' => $recipient->id, 'role' => 'admin']);
    $hotel->memberships()->create(['user_id' => $sender->id, 'role' => 'front_desk']);
    $endpoint = 'https://push-qa.example.test/discovery';
    $endpointHash = hash('sha256', $endpoint);
    DB::table('push_endpoint_owners')->insert(['endpoint_hash' => $endpointHash, 'user_id' => $recipient->id]);
    $device = PushSubscription::create(['hotel_id' => $hotel->id, 'user_id' => $recipient->id,
        'endpoint_hash' => $endpointHash, 'endpoint' => $endpoint, 'p256dh' => 'synthetic', 'auth' => 'synthetic',
        'device_name' => 'QA discovery device']);
    $conversation = DB::table('staff_conversations')->insertGetId(['hotel_id' => $hotel->id, 'kind' => 'group', 'title' => 'QA discovery']);
    DB::table('staff_conversation_members')->insert(['conversation_id' => $conversation, 'user_id' => $recipient->id]);
    $message = DB::table('staff_messages')->insertGetId(['conversation_id' => $conversation, 'sender_id' => $sender->id,
        'client_id' => (string) Str::uuid(), 'body' => 'Synthetic message', 'created_at' => now()]);
    $type = $hotel->roomTypes()->create(['name' => 'QA room type', 'max_occupancy' => 2]);
    $booking = DB::table('reservation_records')->insertGetId(['hotel_id' => $hotel->id, 'room_type_id' => $type->id,
        'reference' => 'QA-PUSH-BOOKING', 'check_in' => now()->addDay()->toDateString(), 'check_out' => now()->addDays(2)->toDateString(),
        'lifecycle_state' => 'confirmed', 'created_at' => now()]);
    $preferences = app(PushPreferences::class);
    $preferences->put($hotel->id, $recipient->id, array_replace(array_fill_keys(PushPreferences::KINDS, false), ['staff_message' => true]));
    $discovery = app(PushDeliveryDiscovery::class);

    DB::flushQueryLog();
    DB::enableQueryLog();
    try {
        $discovery->discover($hotel);
        $hotelQueries = collect(DB::getQueryLog())->filter(fn (array $query): bool => str_contains($query['query'], 'reservation_records'));
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }
    $deliveries = DB::table('push_deliveries')->where('push_subscription_id', $device->id);
    expect($hotelQueries)->toHaveCount(0)
        ->and($deliveries->pluck('notification_id')->all())->toBe(['staff_message:'.$message]);

    $preferences->put($hotel->id, $recipient->id, ['new_booking' => true]);
    $discovery->discover($hotel);
    expect($deliveries->orderBy('notification_id')->pluck('notification_id')->all())
        ->toBe(['new_booking:'.$booking, 'staff_message:'.$message]);
});

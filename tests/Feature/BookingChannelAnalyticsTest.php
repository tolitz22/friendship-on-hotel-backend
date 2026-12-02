<?php

declare(strict_types=1);

use App\Models\Hotel;
use App\Models\HotelMembership;
use App\Models\RoomType;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

it('reports hotel-scoped channel cohorts, cancellation rates and empty conversion honestly', function (): void {
    $hotel = Hotel::create(['name' => 'Analytics', 'timezone' => 'Asia/Manila', 'currency' => 'PHP']);
    $other = Hotel::create(['name' => 'Other']);
    $admin = User::create(['name' => 'Admin', 'email' => uniqid().'@example.test', 'password' => 'TestPassword123!']);
    HotelMembership::create(['hotel_id' => $hotel->id, 'user_id' => $admin->id, 'role' => 'admin', 'is_active' => true]);
    Sanctum::actingAs($admin, ['hotel:read', 'hotel:write']);
    foreach ([[$hotel, 'phone', 'confirmed', '2026-11-30 16:00:00'],
        [$hotel, 'direct', 'cancelled', '2026-12-01 01:00:00'],
        [$hotel, 'agoda', 'no_show', '2026-12-01 01:00:00'],
        [$hotel, 'website', 'confirmed', '2026-12-01 16:00:00'],
        [$other, 'direct', 'confirmed', '2026-12-01 01:00:00']] as $i => [$property, $source, $state, $created]) {
        $type = RoomType::create(['hotel_id' => $property->id, 'name' => 'Room '.$i, 'max_occupancy' => 2]);
        DB::table('reservation_records')->insert(['hotel_id' => $property->id, 'room_type_id' => $type->id,
            'reference' => 'AN-'.$i, 'check_in' => '2026-12-02', 'check_out' => '2026-12-03',
            'booking_source' => $source, 'lifecycle_state' => $state, 'created_at' => $created, 'updated_at' => $created]);
    }
    $url = '/api/v1/hotels/'.$hotel->id.'/reports/booking-channel-analytics?from=2026-12-01&to=2026-12-01';
    $this->getJson($url)->assertOk()
        ->assertJsonPath('data.channels.0.bookings', 2)
        ->assertJsonPath('data.channels.0.cancelled', 1)
        ->assertJsonPath('data.channels.0.cancellationRate', 50)
        ->assertJsonPath('data.channels.0.averageBookingValueMinor', null)
        ->assertJsonPath('data.channels.2.bookings', 0)
        ->assertJsonPath('data.channels.3.noShows', 1)
        ->assertJsonPath('data.website.checkoutConversionRate', null)
        ->assertJsonPath('data.website.visitorConversionRate', null);
    $this->getJson('/api/v1/hotels/'.$other->id.'/reports/booking-channel-analytics?from=2026-12-01&to=2026-12-01')->assertNotFound();
    $this->getJson('/api/v1/hotels/'.$hotel->id.'/reports/booking-channel-analytics?from=2026-12-02&to=2026-12-01')->assertUnprocessable();
});


it('separates effective booking charges from posted revenue and measures checkout cohorts', function (): void {
    $hotel = Hotel::create(['name' => 'Channel finance', 'timezone' => 'Asia/Manila', 'currency' => 'PHP']);
    $admin = User::create(['name' => 'Admin', 'email' => uniqid().'@example.test', 'password' => 'TestPassword123!']);
    HotelMembership::create(['hotel_id' => $hotel->id, 'user_id' => $admin->id, 'role' => 'admin', 'is_active' => true]);
    Sanctum::actingAs($admin, ['hotel:read', 'hotel:write']);
    $type = RoomType::create(['hotel_id' => $hotel->id, 'name' => 'Room', 'max_occupancy' => 2]);
    $booking = DB::table('reservation_records')->insertGetId(['hotel_id' => $hotel->id, 'room_type_id' => $type->id,
        'reference' => 'AN-FIN', 'check_in' => '2026-12-01', 'check_out' => '2026-12-02',
        'booking_source' => 'website', 'lifecycle_state' => 'checked_out',
        'created_at' => '2026-12-01 01:00:00', 'updated_at' => '2026-12-01 01:00:00']);
    $folio = DB::table('reservation_folios')->insertGetId(['hotel_id' => $hotel->id,
        'reservation_record_id' => $booking, 'currency' => 'PHP', 'created_by' => $admin->id]);
    DB::table('folio_entries')->insert(['hotel_id' => $hotel->id, 'folio_id' => $folio, 'entry_type' => 'room_night',
        'description' => 'Room', 'amount_minor' => 280000, 'stay_date' => '2026-12-01', 'actor_id' => $admin->id]);
    $period = DB::table('financial_accounting_periods')->insertGetId(['hotel_id' => $hotel->id,
        'starts_on' => '2026-12-01', 'ends_on' => '2026-12-31']);
    $journal = function (string $kind, string $key, ?int $reverses = null) use ($hotel, $period): int {
        return DB::table('financial_posting_journals')->insertGetId(['hotel_id' => $hotel->id,
            'accounting_period_id' => $period, 'business_date' => '2026-12-01', 'source_type' => $kind,
            'source_reference' => $key, 'idempotency_key' => $key, 'description' => $kind,
            'reverses_journal_id' => $reverses, 'posted_at' => now()]);
    };
    $source = $journal('folio_deferred', 'defer');
    $earned = $journal('nightly_revenue', 'recognize');
    $reversal = $journal('nightly_revenue_reversal', 'reverse', $earned);
    $unlinked = $journal('nightly_revenue', 'unlinked');
    foreach ([[$earned, 250000, 0], [$reversal, 0, 250000], [$unlinked, 50000, 0]] as [$id, $credit, $debit]) {
        DB::table('financial_posting_lines')->insert([
            ['journal_id' => $id, 'line_number' => 1, 'account_code' => 'ROOM_REV', 'credit_minor' => $credit, 'debit_minor' => $debit],
            ['journal_id' => $id, 'line_number' => 2, 'account_code' => 'DEFERRED_ROOM_REV', 'credit_minor' => $debit, 'debit_minor' => $credit],
        ]);
    }
    DB::table('financial_room_revenue_recognitions')->insert(['hotel_id' => $hotel->id,
        'source_journal_id' => $source, 'recognition_journal_id' => $earned, 'stay_date' => '2026-12-01',
        'amount_minor' => 250000, 'created_at' => now()]);
    DB::table('financial_folio_night_assessments')->insert(['hotel_id' => $hotel->id, 'reservation_record_id' => $booking,
        'folio_id' => $folio, 'folio_entry_id' => DB::table('folio_entries')->where('folio_id', $folio)->value('id'),
        'tax_policy_id' => 1, 'stay_date' => '2026-12-01', 'gross_minor' => 280000,
        'payload_sha256' => str_repeat('a', 64), 'room_revenue_minor' => 250000, 'payable_minor' => 280000,
        'prepared_by' => $admin->id, 'source_journal_id' => $source, 'status' => 'approved']);
    foreach (['converted','released'] as $i => $status) {
        DB::table('online_booking_holds')->insert(['id' => (string) \Illuminate\Support\Str::uuid(),
            'hotel_id' => $hotel->id, 'room_type_id' => $type->id, 'check_in' => '2026-12-01',
            'check_out' => '2026-12-02', 'status' => $status, 'expires_at' => '2026-12-01 02:00:00',
            'checkout_secret_hash' => hash('sha256', 'secret'.$i), 'quote_token_hash' => hash('sha256', 'quote'.$i),
            'quote_snapshot' => '{}', 'created_at' => '2026-12-01 01:00:00', 'updated_at' => '2026-12-01 01:00:00']);
    }
    $this->getJson('/api/v1/hotels/'.$hotel->id.'/reports/booking-channel-analytics?from=2026-12-01&to=2026-12-01')
        ->assertOk()
        ->assertJsonPath('data.channels.2.averageBookingValueMinor', 280000)
        ->assertJsonPath('data.channels.2.postedRoomRevenueMinor', 0)
        ->assertJsonPath('data.postedRoomRevenueMinor', 50000)
        ->assertJsonPath('data.unattributedRevenueMinor', 50000)
        ->assertJsonPath('data.website.checkoutStarts', 2)
        ->assertJsonPath('data.website.confirmedCheckouts', 1)
        ->assertJsonPath('data.website.checkoutConversionRate', 50);
});

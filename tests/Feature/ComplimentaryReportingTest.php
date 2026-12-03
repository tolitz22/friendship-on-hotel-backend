<?php

declare(strict_types=1);

use App\Models\Hotel;
use App\Models\HotelMembership;
use App\Models\RoomType;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

it('keeps complimentary waived values separate from revenue and retains cancelled authorization history', function (): void {
    $hotel = Hotel::create(['name' => 'Complimentary QA', 'timezone' => 'Asia/Manila', 'currency' => 'PHP']);
    $other = Hotel::create(['name' => 'Other QA']);
    $admin = User::create(['name' => 'QA Approver', 'email' => uniqid().'@example.test', 'password' => 'TestPassword123!']);
    HotelMembership::create(['hotel_id' => $hotel->id, 'user_id' => $admin->id, 'role' => 'admin', 'is_active' => true]);
    Sanctum::actingAs($admin, ['hotel:read', 'hotel:write']);
    foreach ([[$hotel, 'checked_out', '2026-12-01', '2026-12-04', 750000],
        [$hotel, 'cancelled', '2026-12-01', '2026-12-03', 500000],
        [$hotel, 'confirmed', '2026-11-30', '2026-12-02', 500000],
        [$other, 'confirmed', '2026-12-01', '2026-12-04', 750000]] as $i => [$property, $state, $arrival, $departure, $value]) {
        $type = RoomType::create(['hotel_id' => $property->id, 'name' => 'QA '.$i, 'max_occupancy' => 2]);
        $booking = DB::table('reservation_records')->insertGetId([
            'hotel_id' => $property->id, 'room_type_id' => $type->id,
            'reference' => 'COMP-QA-'.$i, 'check_in' => $arrival, 'check_out' => $departure,
            'booking_source' => 'direct', 'lifecycle_state' => $state, 'is_complimentary' => true,
            'complimentary_authorized_by' => $admin->id, 'complimentary_authorized_at' => '2026-12-01 01:00:00',
            'complimentary_reason' => 'Synthetic authorization', 'complimentary_room_value_minor' => $value,
            'created_at' => '2026-12-01 01:00:00', 'updated_at' => '2026-12-01 01:00:00',
        ]);
        DB::table('reservation_folios')->insert(['hotel_id' => $property->id,
            'reservation_record_id' => $booking, 'currency' => 'PHP', 'created_by' => $admin->id]);
    }
    $base = '/api/v1/hotels/'.$hotel->id.'/reports/';
    $range = '?from=2026-12-01&to=2026-12-02';
    $this->getJson($base.'booking-channel-analytics'.$range)->assertOk()
        ->assertJsonPath('data.complimentary.roomReservations', 2)
        ->assertJsonPath('data.complimentary.bookedRoomNights', 3)
        ->assertJsonPath('data.complimentary.checkedOutScheduledRoomNights', 2)
        ->assertJsonPath('data.complimentary.arrivalRoomReservations', 1)
        ->assertJsonPath('data.complimentary.arrivalCohortWaivedValueMinor', 750000)
        ->assertJsonPath('data.postedRoomRevenueMinor', 0);
    $audit = $this->getJson($base.'complimentary-authorizations'.$range)->assertOk()
        ->assertJsonPath('data.total', 3)->assertJsonCount(3, 'data.rows')->json('data.rows');
    expect(array_column($audit, 'reference'))->toContain('COMP-QA-1')->not->toContain('COMP-QA-3');
    expect(array_column($audit, 'authorizerName'))->each->toBe('QA Approver');
    $this->getJson('/api/v1/hotels/'.$other->id.'/reports/complimentary-authorizations'.$range)->assertNotFound();
    $this->getJson($base.'complimentary-authorizations?from=2026-12-02&to=2026-12-01')->assertUnprocessable();
});

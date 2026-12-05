<?php

declare(strict_types=1);

use App\Models\Hotel;
use App\Models\HotelMembership;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

function editCatalogStaff(Hotel $hotel, string $role = 'admin', array $abilities = ['hotel:read','hotel:write']): void
{
    $staff = User::create([
        'name' => 'Editor',
        'email' => 'editor-'.uniqid().'@example.test',
        'password' => 'editor-test-password',
    ]);
    HotelMembership::create(['hotel_id' => $hotel->id, 'user_id' => $staff->id, 'role' => $role, 'is_active' => true]);
    Sanctum::actingAs($staff, $abilities);
}

function editCatalogSeed(Hotel $hotel): array
{
    $type = RoomType::create(['hotel_id'=>$hotel->id,'name'=>'Standard','max_occupancy'=>2]);
    $room = Room::create(['hotel_id'=>$hotel->id,'room_type_id'=>$type->id,'number'=>'101','floor_number'=>1]);
    return [$type, $room];
}

function editReservation(Hotel $hotel, RoomType $type, ?Room $room, string $reference): void
{
    DB::table('reservation_records')->insert([
        'hotel_id'=>$hotel->id,'room_type_id'=>$type->id,
        'assigned_room_id'=>$room?->id,'reference'=>$reference,
        'check_in'=>'2026-11-17','check_out'=>'2026-11-20',
    ]);
}

it('edits physical room identifiers and records exact actor-linked before and after history', function (): void {
    $hotel = Hotel::create(['name'=>'Audit Hotel']);
    [$type, $room] = editCatalogSeed($hotel);
    editCatalogStaff($hotel);

    $url='/api/v1/hotels/'.$hotel->id;
    $this->patchJson($url.'/rooms/'.$room->id, ['number'=>'102','floor'=>null])
        ->assertOk()->assertJsonPath('data.number','102')->assertJsonPath('data.floor',null);
    $this->getJson($url.'/catalog-audit?subjectType=room&subjectId='.$room->id)
        ->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.before.number','101')
        ->assertJsonPath('data.0.after.number','102')
        ->assertJsonPath('data.0.before.floor',1)
        ->assertJsonPath('data.0.after.floor',null);

    // Repeating a no-op update does not produce a misleading audit event.
    $this->patchJson($url.'/rooms/'.$room->id, ['number'=>'102'])->assertOk();
    expect(DB::table('catalog_audit_logs')->where('hotel_id',$hotel->id)->count())->toBe(1);
    expect($room->fresh()->room_type_id)->toBe($type->id);
});

it('edits room type metadata and capacity without rewriting existing reservations', function (): void {
    $hotel = Hotel::create(['name'=>'Type Audit Hotel']);
    [$type,$room]=editCatalogSeed($hotel);
    editCatalogStaff($hotel);
    config(['filesystems.room_type_photo_storage' => 'database']);
    $base='/api/v1/hotels/'.$hotel->id.'/room-types/'.$type->id;
    editReservation($hotel,$type,$room,'REF-1');
    editReservation($hotel,$type,null,'REF-2');
    DB::table('reservation_records')->where('reference','REF-1')->update(['lifecycle_state'=>'checked_in']);
    DB::table('reservation_records')->where('reference','REF-2')->update(['lifecycle_state'=>'confirmed']);
    $before = DB::table('reservation_records')->where('hotel_id',$hotel->id)->orderBy('id')->get()->toArray();
    $png = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aWf0AAAAASUVORK5CYII=';
    $this->patchJson($base,['name'=>'Classic','maxOccupancy'=>3,'photo'=>$png])
        ->assertOk()->assertJsonPath('data.name','Classic')->assertJsonPath('data.maxOccupancy',3)
        ->assertJsonPath('data.photoHash',hash('sha256',$png));

    $this->patchJson($base,['maxOccupancy'=>1])
        ->assertOk()->assertJsonPath('data.maxOccupancy',1);
    $this->patchJson($base,['maxOccupancy'=>0])->assertUnprocessable()->assertJsonValidationErrors(['maxOccupancy']);
    $this->patchJson($base,['maxOccupancy'=>65536])->assertUnprocessable()->assertJsonValidationErrors(['maxOccupancy']);
    $this->patchJson($base,['name'=>'Classic Plus'])->assertOk()
        ->assertJsonPath('data.name','Classic Plus');
    $this->patchJson($base,['maxOccupancy'=>1])->assertOk();

    expect((int) $type->fresh()->max_occupancy)->toBe(1);
    expect(DB::table('reservation_records')->where('hotel_id',$hotel->id)->orderBy('id')->get()->toArray())->toEqual($before);
    expect((int) $room->fresh()->room_type_id)->toBe((int) $type->id);
    $this->getJson($base.'/photo')->assertOk()->assertJsonPath('data',$png);
    $this->getJson('/api/v1/hotels/'.$hotel->id.'/catalog-audit?subjectType=room_type&subjectId='.$type->id)
        ->assertOk()->assertJsonCount(3, 'data')
        ->assertJsonPath('data.1.before.maxOccupancy',3)
        ->assertJsonPath('data.1.after.maxOccupancy',1);
});

it('prevents room type reassignment if room or its type has reservations', function (): void {
    $hotel=Hotel::create(['name'=>'Assignment Hotel']);
    [$type,$room]=editCatalogSeed($hotel);
    $suite=RoomType::create(['hotel_id'=>$hotel->id,'name'=>'Suite','max_occupancy'=>4]);
    editReservation($hotel,$type,null,'UNASSIGNED');
    editCatalogStaff($hotel);

    $this->patchJson('/api/v1/hotels/'.$hotel->id.'/rooms/'.$room->id,[
        'roomTypeId'=>(string) $suite->id,
    ])->assertUnprocessable()->assertJsonValidationErrors(['roomTypeId']);
    expect($room->fresh()->room_type_id)->toBe($type->id);
    expect(DB::table('catalog_audit_logs')->count())->toBe(0);
});

it('allows safe room type reassignment when there are no references', function (): void {
    $hotel=Hotel::create(['name'=>'Safe Assignment']);
    [$type,$room]=editCatalogSeed($hotel);
    $suite=RoomType::create(['hotel_id'=>$hotel->id,'name'=>'Suite','max_occupancy'=>4]);
    editCatalogStaff($hotel);

    $this->patchJson('/api/v1/hotels/'.$hotel->id.'/rooms/'.$room->id, [
        'roomTypeId'=>(string) $suite->id,
    ])->assertOk()->assertJsonPath('data.roomTypeId',(string)$suite->id);
    expect((int)$room->fresh()->room_type_id)->toBe((int)$suite->id);
});

it('blocks cross-property catalogue updates and prevents audit-history leaks', function (): void {
    $a=Hotel::create(['name'=>'Hotel A']);
    $b=Hotel::create(['name'=>'Hotel B']);
    [$foreignType,$foreignRoom]=editCatalogSeed($b);
    [$ownType,$ownRoom]=editCatalogSeed($a);
    editCatalogStaff($a);
    $url='/api/v1/hotels/'.$a->id;
    $this->patchJson($url.'/rooms/'.$foreignRoom->id,['number'=>'888'])->assertNotFound();
    $this->patchJson($url.'/room-types/'.$foreignType->id,['name'=>'Changed'])->assertNotFound();
    $this->patchJson($url.'/rooms/'.$ownRoom->id,['roomTypeId'=>(string)$foreignType->id])
        ->assertUnprocessable()->assertJsonValidationErrors(['roomTypeId']);
    $this->getJson($url.'/catalog-audit?subjectType=room&subjectId='.$foreignRoom->id)->assertNotFound();
    expect($foreignRoom->fresh()->number)->toBe('101');
    expect($foreignType->fresh()->name)->toBe('Standard');
    expect($ownType->hotel_id)->toBe($a->id);
});

it('enforces admin membership, token abilities and catalogue uniqueness', function (): void {
    $hotel=Hotel::create(['name'=>'Permission Hotel']);
    [$type,$room]=editCatalogSeed($hotel);
    Room::create(['hotel_id'=>$hotel->id,'room_type_id'=>$type->id,'number'=>'102','floor_number'=>1]);
    $url='/api/v1/hotels/'.$hotel->id.'/rooms/'.$room->id;
    $this->patchJson($url,['number'=>'201'])->assertUnauthorized();
    editCatalogStaff($hotel,'front_desk',['hotel:read','hotel:write']);
    $this->patchJson($url,['number'=>'201'])->assertForbidden();
    editCatalogStaff($hotel,'admin',['hotel:read']);
    $this->patchJson($url,['number'=>'201'])->assertForbidden();
    editCatalogStaff($hotel);
    $this->patchJson($url,['number'=>'102'])->assertUnprocessable()->assertJsonValidationErrors(['number']);
    $this->patchJson($url,['floor'=>-1])->assertUnprocessable();
    expect(DB::table('catalog_audit_logs')->count())->toBe(0);
});

it('blocks room-type moves into categories already referenced by unassigned reservations', function (): void {
    $hotel=Hotel::create(['name'=>'Destination Inventory Hotel']);
    [$standard,$room]=editCatalogSeed($hotel);
    $suite=RoomType::create(['hotel_id'=>$hotel->id,'name'=>'Suite','max_occupancy'=>4]);
    editReservation($hotel,$suite,null,'SUITE-DEMAND');
    editCatalogStaff($hotel);

    $this->patchJson('/api/v1/hotels/'.$hotel->id.'/rooms/'.$room->id, [
        'roomTypeId'=>(string)$suite->id,
    ])->assertUnprocessable()->assertJsonValidationErrors(['roomTypeId']);

    expect((int)$room->fresh()->room_type_id)->toBe((int)$standard->id);
    expect(DB::table('catalog_audit_logs')->count())->toBe(0);
});

it('prevents non-admins from reading catalogue audit events', function (): void {
    $hotel=Hotel::create(['name'=>'Audit Visibility Hotel']);
    [$type,$room]=editCatalogSeed($hotel);
    editCatalogStaff($hotel,'front_desk',['hotel:read','hotel:write']);
    $this->getJson('/api/v1/hotels/'.$hotel->id.'/catalog-audit?subjectType=room&subjectId='.$room->id)
        ->assertForbidden();
});


it('supports room type photo creation, replacement, removal and property isolation', function (): void {
    $hotel = Hotel::create(['name' => 'Photo Hotel']);
    $other = Hotel::create(['name' => 'Other Hotel']);
    [$foreign] = editCatalogSeed($other);
    editCatalogStaff($hotel);
    $base = '/api/v1/hotels/'.$hotel->id.'/room-types';
    $png = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aWf0AAAAASUVORK5CYII=';
    $hash = hash('sha256', $png);
    $id = $this->postJson($base, ['name' => 'Deluxe', 'maxOccupancy' => 2, 'photo' => $png])
        ->assertCreated()->assertJsonPath('data.photoHash', $hash)->json('data.id');
    $this->getJson($base)->assertOk()->assertJsonPath('data.0.photoHash', $hash)->assertJsonMissingPath('data.0.photo');
    $this->getJson($base.'/'.$id.'/photo')->assertOk()->assertJsonPath('data', $png);
    $this->getJson($base.'/'.$foreign->id.'/photo')->assertNotFound();
    $this->patchJson($base.'/'.$foreign->id, ['photo' => $png])->assertNotFound();
    $this->patchJson($base.'/'.$id, ['photo' => 'data:image/png;base64,AAAA'])->assertUnprocessable();
    $this->patchJson($base.'/'.$id, ['name' => 'Deluxe Plus'])->assertOk()->assertJsonPath('data.photoHash', $hash);
    $this->patchJson($base.'/'.$id, ['photo' => null])->assertOk()->assertJsonPath('data.photoHash', null);
    $this->getJson($base.'/'.$id.'/photo')->assertOk()->assertJsonPath('data', null);
    $this->getJson($base)->assertOk()->assertJsonPath('data.0.photoHash', null);
    expect(DB::table('room_type_photos')->count())->toBe(0);
});

it('does not allow a front desk user to change a room type photo', function (): void {
    $hotel = Hotel::create(['name' => 'Photo Permissions']);
    [$type] = editCatalogSeed($hotel);
    editCatalogStaff($hotel, 'front_desk');
    $this->patchJson('/api/v1/hotels/'.$hotel->id.'/room-types/'.$type->id, ['photo' => null])->assertForbidden();
});


it('keeps legacy room pictures readable and stores new pictures on a private configured disk', function (): void {
    $hotel = Hotel::create(['name' => 'Bucket Photo Hotel']);
    [$legacy] = editCatalogSeed($hotel);
    editCatalogStaff($hotel);
    $base = '/api/v1/hotels/'.$hotel->id.'/room-types';
    $png = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aWf0AAAAASUVORK5CYII=';
    config(['filesystems.room_type_photo_storage' => 'database']);
    $this->patchJson($base.'/'.$legacy->id, ['photo' => $png])->assertOk();
    \Illuminate\Support\Facades\Storage::fake('room-type-bucket');
    config(['filesystems.room_type_photo_storage' => 'bucket']);

    $id = $this->postJson($base, ['name' => 'Bucket Deluxe', 'maxOccupancy' => 2, 'photo' => $png])
        ->assertCreated()->json('data.id');
    $row = DB::table('room_type_photos')->where('room_type_id', $id)->first();
    expect($row->photo_data)->toBe('');
    expect($row->object_key)->toStartWith('hotels/'.$hotel->id.'/room-types/'.$id.'/');
    \Illuminate\Support\Facades\Storage::disk('room-type-bucket')->assertExists($row->object_key);
    $this->getJson($base.'/'.$legacy->id.'/photo')->assertOk()->assertJsonPath('data', $png);
    $this->getJson($base.'/'.$id.'/photo')->assertOk()->assertJsonPath('data', $png);

    // Write-mode changes must not hide previously uploaded object-backed images.
    config(['filesystems.room_type_photo_storage' => 'database']);
    $this->getJson($base.'/'.$id.'/photo')->assertOk()->assertJsonPath('data', $png);
    \Illuminate\Support\Facades\Storage::disk('room-type-bucket')->put($row->object_key, 'corrupt bytes');
    $this->getJson($base.'/'.$id.'/photo')->assertStatus(503);
});


it('persists room metadata on creation and exposes it through the catalog and calendar', function (): void {
    $hotel = Hotel::create(['name' => 'Metadata Hotel']);
    [$type] = editCatalogSeed($hotel);
    editCatalogStaff($hotel);
    $url = '/api/v1/hotels/'.$hotel->id;
    $metadata = [
        'notes' => 'Near the elevator',
        'areaSqm' => 24.5,
        'color' => '#509AF3',
        'bedNamingStrategy' => 'custom',
        'bedNames' => ['Window bed', 'Door bed'],
    ];
    $id = $this->postJson($url.'/rooms', $metadata + [
        'roomTypeId' => (string) $type->id, 'number' => '202', 'floor' => 2,
    ])->assertCreated()->assertJsonPath('data.bedNames', $metadata['bedNames'])->json('data.id');
    $this->getJson($url.'/rooms?search=202')->assertOk()
        ->assertJsonPath('data.0.notes', $metadata['notes'])
        ->assertJsonPath('data.0.areaSqm', 24.5)
        ->assertJsonPath('data.0.color', '#509AF3')
        ->assertJsonPath('data.0.bedNamingStrategy', 'custom')
        ->assertJsonPath('data.0.bedNames', $metadata['bedNames']);
    $this->getJson($url.'/room-calendar?start=2026-12-05&end=2026-12-12&search=202')
        ->assertOk()->assertJsonPath('data.rooms.0.id', $id)
        ->assertJsonPath('data.rooms.0.color', '#509AF3')
        ->assertJsonCount(0, 'data.bookings');
    expect(Room::findOrFail($id)->bed_names)->toBe($metadata['bedNames']);
    expect($hotel->rooms()->count())->toBe(2);
});

it('audits metadata updates and preserves omitted fields and existing stays', function (): void {
    $hotel = Hotel::create(['name' => 'Metadata Audit Hotel']);
    [$type, $room] = editCatalogSeed($hotel);
    editReservation($hotel, $type, $room, 'META-STAY');
    editCatalogStaff($hotel);
    $url = '/api/v1/hotels/'.$hotel->id;
    $before = DB::table('reservation_records')->where('hotel_id', $hotel->id)->get()->toArray();
    $payload = ['notes' => 'Updated', 'areaSqm' => 30.25, 'color' => '#FF626B', 'bedNamingStrategy' => 'letters', 'bedNames' => ['Bed A', 'Bed B']];
    $this->patchJson($url.'/rooms/'.$room->id, $payload)->assertOk()->assertJsonPath('data.bedNames', ['Bed A', 'Bed B']);
    $this->patchJson($url.'/rooms/'.$room->id, $payload)->assertOk();
    $this->patchJson($url.'/rooms/'.$room->id, ['color' => null])->assertOk()
        ->assertJsonPath('data.color', null)->assertJsonPath('data.notes', 'Updated')->assertJsonPath('data.bedNames', ['Bed A', 'Bed B']);
    $this->getJson($url.'/catalog-audit?subjectType=room&subjectId='.$room->id)->assertOk()
        ->assertJsonCount(2, 'data')->assertJsonPath('data.0.before.color', '#FF626B')->assertJsonPath('data.0.after.color', null);
    expect(DB::table('reservation_records')->where('hotel_id', $hotel->id)->get()->toArray())->toEqual($before);
});

it('rejects invalid room metadata without changing stored values', function (): void {
    $hotel = Hotel::create(['name' => 'Metadata Validation Hotel']);
    [$type, $room] = editCatalogSeed($hotel);
    editCatalogStaff($hotel);
    $url = '/api/v1/hotels/'.$hotel->id.'/rooms';
    $invalid = [
        ['color' => 'red'],
        ['areaSqm' => -1],
        ['areaSqm' => 2.123],
        ['notes' => str_repeat('x', 4001)],
        ['bedNamingStrategy' => 'invalid', 'bedNames' => ['Bed A']],
        ['bedNamingStrategy' => 'custom', 'bedNames' => ['Same', 'same']],
        ['bedNamingStrategy' => 'custom', 'bedNames' => array_map(fn ($i) => 'Bed '.$i, range(1, 27))],
        ['bedNames' => ['Bed A']],
    ];
    foreach ($invalid as $payload) {
        $this->patchJson($url.'/'.$room->id, $payload)->assertUnprocessable();
        $this->postJson($url, $payload + ['roomTypeId' => (string) $type->id, 'number' => '202'])->assertUnprocessable();
    }
    expect($room->fresh()->color)->toBeNull();
    expect($room->fresh()->bed_names)->toBeNull();
    expect($hotel->rooms()->count())->toBe(1);
    expect(DB::table('catalog_audit_logs')->where('hotel_id', $hotel->id)->count())->toBe(0);
});

it('protects room metadata from unauthorized and cross-property writes', function (): void {
    $hotel = Hotel::create(['name' => 'Metadata Property A']);
    $other = Hotel::create(['name' => 'Metadata Property B']);
    [, $room] = editCatalogSeed($hotel);
    [, $foreign] = editCatalogSeed($other);
    $url = '/api/v1/hotels/'.$hotel->id.'/rooms/';
    $this->patchJson($url.$room->id, ['color' => '#509AF3'])->assertUnauthorized();
    editCatalogStaff($hotel, 'front_desk');
    $this->patchJson($url.$room->id, ['color' => '#509AF3'])->assertForbidden();
    editCatalogStaff($hotel);
    $this->patchJson($url.$foreign->id, ['notes' => 'Forbidden'])->assertNotFound();
    expect($foreign->fresh()->notes)->toBeNull();
    expect($room->fresh()->color)->toBeNull();
});


it('creates room types with independent base occupancy and an atomic standard rate', function (): void {
    $hotel = Hotel::create(['name' => 'Room metadata hotel']);
    editCatalogStaff($hotel);
    $url = '/api/v1/hotels/'.$hotel->id.'/room-types';
    $this->postJson($url, ['name' => 'Invalid', 'maxOccupancy' => 2, 'baseOccupancy' => 3, 'baseNightlyMinor' => 150000])->assertUnprocessable();
    $this->postJson($url, ['name' => 'Invalid price', 'maxOccupancy' => 2, 'baseNightlyMinor' => -1])->assertUnprocessable();
    $response = $this->postJson($url, ['name' => 'Family', 'roomKind' => 'private', 'maxOccupancy' => 4, 'baseOccupancy' => 2, 'baseNightlyMinor' => 150000])->assertCreated()->assertJsonPath('data.baseOccupancy', 2);
    $id = $response->json('data.id');
    $rate = DB::table('room_rate_plans')->where('hotel_id', $hotel->id)->where('room_type_id', $id)->first();
    expect((int) $rate->nightly_minor)->toBe(150000);
    $this->patchJson($url.'/'.$id, ['baseOccupancy' => 5])->assertUnprocessable();
    $this->patchJson($url.'/'.$id, ['baseOccupancy' => 3, 'baseNightlyMinor' => 170000, 'baseRateId' => (string) $rate->id, 'expectedNightlyMinor' => 150000])->assertOk()->assertJsonPath('data.baseOccupancy', 3);
    expect((int) DB::table('room_rate_plans')->where('id', $rate->id)->value('nightly_minor'))->toBe(170000);
    $this->patchJson($url.'/'.$id, ['baseNightlyMinor' => 180000, 'baseRateId' => (string) $rate->id, 'expectedNightlyMinor' => 150000])->assertConflict();
});


it('uses catalog pricing for new stays and preserves previously booked room charges', function (): void {
    $hotel = Hotel::create(['name' => 'Pricing integration hotel']);
    editCatalogStaff($hotel);
    $url = '/api/v1/hotels/'.$hotel->id;
    $type = $this->postJson($url.'/room-types', ['name' => 'Family', 'maxOccupancy' => 4, 'baseOccupancy' => 2, 'baseNightlyMinor' => 150000])
        ->assertCreated()->json('data.id');
    $this->postJson($url.'/rooms', ['roomTypeId' => $type, 'number' => '201'])->assertCreated();
    $this->postJson($url.'/rooms', ['roomTypeId' => $type, 'number' => '202'])->assertCreated();
    $plan = DB::table('room_rate_plans')->where('hotel_id', $hotel->id)->where('room_type_id', $type)->first();
    $guest = DB::table('guests')->insertGetId(['hotel_id' => $hotel->id, 'first_name' => 'Test', 'last_name' => 'Guest', 'created_at' => now(), 'updated_at' => now()]);
    $arrival = now()->addDays(10)->toDateString();
    $departure = now()->addDays(12)->toDateString();
    $payload = ['guestId' => $guest, 'roomTypeId' => $type, 'ratePlanId' => $plan->id, 'checkIn' => $arrival, 'checkOut' => $departure];
    $first = $this->postJson($url.'/bookings', $payload + ['idempotencyKey' => 'catalog-price-first'])->assertCreated()->json('data.id');
    $folio = DB::table('reservation_folios')->where('hotel_id', $hotel->id)->where('reservation_record_id', $first)->first();
    $entries = DB::table('folio_entries')->where('folio_id', $folio->id)->orderBy('id')->get()->toArray();
    expect((int) DB::table('folio_entries')->where('folio_id', $folio->id)->where('entry_type', 'room_night')->sum('amount_minor'))->toBe(300000);

    $this->postJson($url.'/rate-plans/'.$plan->id.'/rules', ['name' => 'Special night', 'kind' => 'date_override', 'startsOn' => $arrival, 'endsOn' => $arrival, 'nightlyMinor' => 220000])->assertCreated();
    $this->patchJson($url.'/room-types/'.$type, ['baseNightlyMinor' => 170000, 'baseRateId' => $plan->id, 'expectedNightlyMinor' => 150000])->assertOk();
    $preview = $url.'/rate-plans/'.$plan->id.'/seasonal-preview?'.http_build_query(['roomTypeId' => $type, 'checkIn' => $arrival, 'checkOut' => $departure]);
    $this->getJson($preview)->assertOk()->assertJsonPath('data.nightlyRates.0.amountMinor', 220000)
        ->assertJsonPath('data.nightlyRates.1.amountMinor', 170000)->assertJsonPath('data.roomSubtotalMinor', 390000);
    expect(DB::table('folio_entries')->where('folio_id', $folio->id)->orderBy('id')->get()->toArray())->toEqual($entries);

    config(['booking.dynamic_pricing_enabled' => true]);
    $quote = $this->postJson($url.'/dynamic-room-quote', array_diff_key($payload, ['guestId' => true]))
        ->assertOk()->assertJsonPath('data.roomSubtotalMinor', 390000)->json('data.quoteToken');
    $this->postJson($url.'/bookings/'.$first.'/additional-rooms', [
        'idempotencyKey' => 'catalog-price-second', 'roomTypeId' => $type, 'ratePlanId' => $plan->id,
        'checkIn' => $arrival, 'checkOut' => $departure, 'expectedMinor' => 390000,
        'currency' => 'PHP', 'dynamicQuoteToken' => $quote,
    ])->assertSuccessful();
    $this->getJson($url.'/bookings/'.$first.'/consolidated-bill')->assertOk()
        ->assertJsonPath('data.roomCount', 2)
        ->assertJsonPath('data.rooms.0.amounts.netRecordedChargesMinor', 300000)
        ->assertJsonPath('data.rooms.1.amounts.netRecordedChargesMinor', 390000)
        ->assertJsonPath('data.currencies.0.netRecordedChargesMinor', 690000);
    expect(DB::table('folio_entries')->where('folio_id', $folio->id)->orderBy('id')->get()->toArray())->toEqual($entries);
});

it('rejects unauthorized and cross-hotel catalog pricing writes', function (): void {
    $hotel = Hotel::create(['name' => 'Pricing scope A']);
    $other = Hotel::create(['name' => 'Pricing scope B']);
    [$foreign] = editCatalogSeed($other);
    editCatalogStaff($hotel, 'front_desk', ['hotel:read', 'booking:write']);
    $url = '/api/v1/hotels/'.$hotel->id.'/room-types';
    $this->postJson($url, ['name' => 'Forbidden', 'maxOccupancy' => 2, 'baseNightlyMinor' => 150000])->assertForbidden();
    editCatalogStaff($hotel);
    $this->patchJson($url.'/'.$foreign->id, ['baseNightlyMinor' => 150000])->assertNotFound();
    expect(DB::table('room_rate_plans')->where('hotel_id', $other->id)->count())->toBe(0);
});


it('supports maximum occupancy only without requiring legacy occupancy input', function (): void {
    $hotel = Hotel::create(['name' => 'Fixed capacity hotel']);
    editCatalogStaff($hotel);
    $url = '/api/v1/hotels/'.$hotel->id.'/room-types';
    $id = $this->postJson($url, ['name' => 'Family', 'maxOccupancy' => 4, 'baseNightlyMinor' => 150000])
        ->assertCreated()->assertJsonPath('data.baseOccupancy', 4)->json('data.id');
    $this->patchJson($url.'/'.$id, ['maxOccupancy' => 1])->assertOk()
        ->assertJsonPath('data.maxOccupancy', 1)->assertJsonPath('data.baseOccupancy', 1);
    $this->patchJson($url.'/'.$id, ['maxOccupancy' => 5])->assertOk()
        ->assertJsonPath('data.maxOccupancy', 5)->assertJsonPath('data.baseOccupancy', 5);
    $this->patchJson($url.'/'.$id, ['maxOccupancy' => 0])->assertUnprocessable();
    expect((int) DB::table('room_rate_plans')->where('hotel_id', $hotel->id)->where('room_type_id', $id)->value('nightly_minor'))->toBe(150000);
});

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

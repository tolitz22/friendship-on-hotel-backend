<?php

namespace App\Http\Controllers\Api;

use App\Models\Hotel;
use App\Services\RoomTypePhoto;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\DB;

class RoomCatalogController
{
    public function createRoomType(Request $request, Hotel $hotel): JsonResponse
    {
        $data = Validator::make($request->all(), [
            'name' => ['required', 'string', 'max:120', Rule::unique('room_types', 'name')->where('hotel_id', $hotel->id)],
            'maxOccupancy' => ['required', 'integer', 'min:1', 'max:65535'],
            'roomKind' => ['sometimes', 'required', Rule::in(['private', 'shared'])],
            'baseOccupancy' => ['sometimes', 'required', 'integer', 'min:1', 'lte:maxOccupancy'],
            'photo' => ['sometimes', 'nullable', 'string', 'max:699100'],
            'baseNightlyMinor' => ['sometimes', 'required', 'integer', 'min:0', 'max:100000000000'],
        ])->validate();

        if (isset($data['baseNightlyMinor'])) {
            $membership = $request->user()->memberships()->where('hotel_id', $hotel->id)->where('is_active', true)->first();
            abort_unless($membership && $membership->role === 'admin' && $request->user()->tokenCan('hotel:write') && in_array('rates.plan_create', \App\Http\Middleware\EnsureHotelPermission::effectiveForMembership($membership), true), 403);
        }

        $photo = RoomTypePhoto::normalize($data['photo'] ?? null);
        $type = DB::transaction(function () use ($hotel, $data, $photo, $request) {
            app(\App\Domain\Reservations\ReadinessWriteGuard::class)->lockHotel($hotel);
            $type = $hotel->roomTypes()->create([
                'name' => $data['name'],
                'max_occupancy' => $data['maxOccupancy'],
                'room_kind' => $data['roomKind'] ?? 'private',
                'base_occupancy' => $data['baseOccupancy'] ?? $data['maxOccupancy'],
            ]);
            if (isset($data['baseNightlyMinor'])) {
                $rateRequest = clone $request;
                $rateRequest->replace([
                    'roomTypeId' => $type->id,
                    'name' => 'Standard',
                    'nightlyMinor' => $data['baseNightlyMinor'],
                ]);
                $rateRequest->setUserResolver($request->getUserResolver());
                app(ReservationFinanceController::class)->createRate($rateRequest, $hotel);
            }
            if ($photo !== null) RoomTypePhoto::save((int) $type->id, $photo);
            return $type;
        });

        return response()->json(['data' => [
            'id' => (string) $type->id,
            'hotelId' => (string) $type->hotel_id,
            'name' => $type->name,
            'maxOccupancy' => $type->max_occupancy,
            'roomKind' => $type->room_kind ?? 'private',
            'baseOccupancy' => (int) ($type->base_occupancy ?? $type->max_occupancy),
            'photoHash' => $photo === null ? null : hash('sha256', $photo),
        ]], 201);
    }

    public function createRoom(Request $request, Hotel $hotel): JsonResponse
    {
        $data = Validator::make($request->all(), [
            'roomTypeId' => ['required', 'integer'],
            'number' => ['required', 'string', 'max:32', Rule::unique('rooms', 'number')->where('hotel_id', $hotel->id)],
            'floor' => ['nullable', 'integer', 'min:0', 'max:65535'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:4000'],
            'areaSqm' => ['sometimes', 'nullable', 'numeric', 'min:0.01', 'max:99999999.99', 'decimal:0,2'],
            'color' => ['sometimes', 'nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'bedNamingStrategy' => ['required_with:bedNames', 'nullable', Rule::in(['numbers', 'letters', 'custom'])],
            'bedNames' => ['required_with:bedNamingStrategy', 'nullable', 'array', 'list', 'min:1', 'max:26'],
            'bedNames.*' => ['required', 'string', 'max:64', 'distinct:ignore_case'],
        ])->validate();

        // Serialize changes to physical room capacity with booking/block writers.
        $result = DB::transaction(function () use ($hotel, $data): array {
            app(\App\Domain\Reservations\ReadinessWriteGuard::class)->lockHotel($hotel);
            $type = $hotel->roomTypes()->whereKey($data['roomTypeId'])->lockForUpdate()->first();
            if (! $type) {
                throw ValidationException::withMessages(['roomTypeId' => ['The room type does not belong to this property.']]);
            }

            app(\App\Services\PlatformSubscriptionCapacity::class)->requireSpace((int) $hotel->id, 'rooms');
            $room = $hotel->rooms()->create([
                'room_type_id' => $type->id,
                'number' => $data['number'],
                'floor_number' => $data['floor'] ?? null,
                'notes' => $data['notes'] ?? null,
                'area_sqm' => $data['areaSqm'] ?? null,
                'color' => $data['color'] ?? null,
                'bed_naming_strategy' => $data['bedNamingStrategy'] ?? null,
                'bed_names' => $data['bedNames'] ?? null,
            ]);

            return [$room, $type];
        }, 3);
        [$room, $type] = $result;

        return response()->json(['data' => [
            'id' => (string) $room->id,
            'hotelId' => (string) $hotel->id,
            'number' => $room->number,
            'floor' => $room->floor_number,
            'notes' => $room->notes,
            'areaSqm' => $room->area_sqm === null ? null : (float) $room->area_sqm,
            'color' => $room->color,
            'bedNamingStrategy' => $room->bed_naming_strategy,
            'bedNames' => $room->bed_names,
            'roomTypeId' => (string) $type->id,
            'roomTypeName' => $type->name,
            'maxOccupancy' => $type->max_occupancy,
            'roomKind' => $type->room_kind ?? 'private',
            'baseOccupancy' => (int) ($type->base_occupancy ?? $type->max_occupancy),
        ]], 201);
    }

    public function roomTypes(Hotel $hotel): JsonResponse
    {
        $types = $hotel->roomTypes()->select('room_types.*')->addSelect([
            'photo_hash' => DB::table('room_type_photos')->select('photo_hash')->whereColumn('room_type_id', 'room_types.id'),
            'base_rate_id' => DB::table('room_rate_plans')->select('id')->whereColumn('room_type_id', 'room_types.id')->whereColumn('hotel_id', 'room_types.hotel_id')->where('is_active', true)->orderBy('id')->limit(1),
            'base_nightly_minor' => DB::table('room_rate_plans')->select('nightly_minor')->whereColumn('room_type_id', 'room_types.id')->whereColumn('hotel_id', 'room_types.hotel_id')->where('is_active', true)->orderBy('id')->limit(1),
        ])->orderBy('name')->get();

        return response()->json(['data' => $types->map(fn ($type): array => [
            'id' => (string) $type->id,
            'hotelId' => (string) $type->hotel_id,
            'name' => $type->name,
            'maxOccupancy' => $type->max_occupancy,
            'roomKind' => $type->room_kind ?? 'private',
            'baseOccupancy' => (int) ($type->base_occupancy ?? $type->max_occupancy),
            'photoHash' => $type->photo_hash,
            'baseRateId' => $type->base_rate_id === null ? null : (string) $type->base_rate_id,
            'baseNightlyMinor' => $type->base_nightly_minor === null ? null : (int) $type->base_nightly_minor,
        ])->values()]);
    }

    public function roomTypePhoto(Hotel $hotel, string $type): JsonResponse
    {
        $record = $hotel->roomTypes()->findOrFail($type);
        $photo = DB::table('room_type_photos')->where('room_type_id', $record->id)->first();
        return response()->json(['data' => RoomTypePhoto::read($photo), 'photoHash' => $photo?->photo_hash])
            ->header('Cache-Control', 'private, no-store');
    }

    public function rooms(Request $request, Hotel $hotel): JsonResponse
    {
        $params = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'floor' => ['sometimes', 'integer', 'min:0', 'max:65535'],
            'search' => ['sometimes', 'string', 'max:120'],
        ]);
        $perPage = (int) ($params['per_page'] ?? 20);

        $query = $hotel->rooms()->with('roomType:id,name,max_occupancy');
        if (array_key_exists('floor', $params)) {
            $query->where('floor_number', (int) $params['floor']);
        }
        if (isset($params['search']) && trim($params['search']) !== '') {
            $term = mb_strtolower(trim($params['search']));
            $term = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term);
            $query->whereRaw("LOWER(number) LIKE ? ESCAPE '!'", ['%'.$term.'%']);
        }
        $results = $query->orderBy('number')->orderBy('id')->paginate($perPage);

        return response()->json([
            'data' => $results->getCollection()->map(fn ($room): array => [
                'id' => (string) $room->id,
                'hotelId' => (string) $room->hotel_id,
                'number' => $room->number,
                'floor' => $room->floor_number,
                'notes' => $room->notes,
                'areaSqm' => $room->area_sqm === null ? null : (float) $room->area_sqm,
                'color' => $room->color,
                'bedNamingStrategy' => $room->bed_naming_strategy,
                'bedNames' => $room->bed_names,
                'roomTypeId' => (string) $room->room_type_id,
                'roomTypeName' => $room->roomType->name,
                'maxOccupancy' => $room->roomType->max_occupancy,
            ])->values(),
            'meta' => [
                'page' => $results->currentPage(),
                'perPage' => $results->perPage(),
                'total' => $results->total(),
                'totalPages' => $results->lastPage(),
            ],
        ]);
    }
}

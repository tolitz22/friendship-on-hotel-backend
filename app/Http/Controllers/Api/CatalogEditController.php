<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Models\Hotel;
use App\Models\Room;
use App\Models\RoomType;
use App\Services\RoomTypePhoto;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class CatalogEditController
{
    public function updateType(Request $request, Hotel $hotel, string $type): JsonResponse
    {
        $record = $hotel->roomTypes()->findOrFail($type);
        $data = Validator::make($request->all(), [
            'name' => ['sometimes', 'required', 'string', 'max:120',
                Rule::unique('room_types', 'name')->where('hotel_id', $hotel->id)->ignore($record->id)],
            'maxOccupancy' => ['sometimes', 'required', 'integer', 'min:1', 'max:65535'],
            'roomKind' => ['sometimes', 'required', Rule::in(['private', 'shared'])],
            'baseOccupancy' => ['sometimes', 'required', 'integer', 'min:1', 'max:65535'],
            'photo' => ['sometimes', 'nullable', 'string', 'max:699100'],
            'baseNightlyMinor' => ['sometimes', 'required', 'integer', 'min:0', 'max:100000000000'],
            'baseRateId' => ['nullable', 'integer', 'min:1', 'required_with:expectedNightlyMinor'],
            'expectedNightlyMinor' => ['nullable', 'required_with:baseRateId', 'integer', 'min:0', 'max:100000000000'],
        ])->validate();

        $photo = RoomTypePhoto::normalize($data['photo'] ?? null);
        $result = DB::transaction(function () use ($request, $hotel, $record, $data, $photo): RoomType {
            app(\App\Domain\Reservations\ReadinessWriteGuard::class)->lockHotel($hotel);
            $type = $hotel->roomTypes()->lockForUpdate()->findOrFail($record->id);
            if (isset($data['baseNightlyMinor'])) {
                $rate = DB::table('room_rate_plans')->where('hotel_id', $hotel->id)->where('room_type_id', $type->id)
                    ->where('is_active', true)->orderBy('id')->first();
                if ($rate === null) {
                    abort_if(isset($data['baseRateId']), 409, 'The base rate has changed. Reload and try again.');
                    $membership = $request->user()->memberships()->where('hotel_id', $hotel->id)->where('is_active', true)->first();
                    abort_unless($membership && $membership->role === 'admin' && $request->user()->tokenCan('hotel:write') && in_array('rates.plan_create', \App\Http\Middleware\EnsureHotelPermission::effectiveForMembership($membership), true), 403);
                    $rateRequest = Request::create('/', 'POST', [
                        'roomTypeId' => $type->id,
                        'name' => 'Standard',
                        'nightlyMinor' => $data['baseNightlyMinor'],
                    ]);
                    $rateRequest->setUserResolver($request->getUserResolver());
                    app(ReservationFinanceController::class)->createRate($rateRequest, $hotel);
                } else {
                    abort_unless(isset($data['baseRateId']) && (int) $rate->id === (int) $data['baseRateId'], 409, 'The base rate has changed. Reload and try again.');
                    $rateRequest = Request::create('/', 'PATCH', [
                        'nightlyMinor' => $data['baseNightlyMinor'],
                        'expectedNightlyMinor' => $data['expectedNightlyMinor'],
                    ]);
                    $rateRequest->setUserResolver($request->getUserResolver());
                    app(\App\Http\Middleware\EnsureHotelPermission::class)->handle($request, fn () => app(ReservationFinanceController::class)->updateBaseRate($rateRequest, $hotel, (string) $rate->id), 'rates.base_update');
                }
            }
            $before = ['name' => $type->name, 'maxOccupancy' => (int) $type->max_occupancy, 'roomKind' => $type->room_kind ?? 'private', 'baseOccupancy' => (int) ($type->base_occupancy ?? $type->max_occupancy)];

            // Guest capacity is room-type metadata, not physical room inventory.
            // Keep the existing reservation IDs, stay dates, assignments and
            // financial records intact; only update the room type itself.
            if (isset($data['name'])) {
                $name = trim($data['name']);
                if ($name === '') {
                    throw ValidationException::withMessages(['name' => ['A nonempty name is required.']]);
                }
                $type->name = $name;
            }

            if (isset($data['maxOccupancy'])) {
                $type->max_occupancy = (int) $data['maxOccupancy'];
            }

            if (isset($data['roomKind'])) {
                $type->room_kind = $data['roomKind'];
            }
            if (isset($data['baseOccupancy'])) {
                $type->base_occupancy = (int) $data['baseOccupancy'];
            } elseif (isset($data['maxOccupancy'])) {
                // The simplified catalog uses a fixed rate for all permitted guests.
                // Keep the legacy field compatible when capacity is edited without it.
                $type->base_occupancy = (int) $type->max_occupancy;
            }
            if ((int) ($type->base_occupancy ?? $type->max_occupancy) > (int) $type->max_occupancy) {
                throw ValidationException::withMessages(['baseOccupancy' => ['Base occupancy cannot exceed maximum occupancy.']]);
            }
            $after = ['name' => $type->name, 'maxOccupancy' => (int) $type->max_occupancy, 'roomKind' => $type->room_kind ?? 'private', 'baseOccupancy' => (int) ($type->base_occupancy ?? $type->max_occupancy)];
            if (array_key_exists('photo', $data)) {
                $before['photoHash'] = RoomTypePhoto::hash((int) $type->id);
                $after['photoHash'] = $photo === null ? null : hash('sha256', $photo);
                if ($before['photoHash'] !== $after['photoHash']) RoomTypePhoto::save((int) $type->id, $photo);
            }
            if ($before !== $after) {
                $type->save();
                $this->recordAudit($hotel, $request, 'room_type', $type->id, $before, $after);
            }

            return $type;
        });

        return response()->json(['data' => [
            'id' => (string) $result->id,
            'hotelId' => (string) $hotel->id,
            'name' => $result->name,
            'maxOccupancy' => (int) $result->max_occupancy,
            'roomKind' => $result->room_kind ?? 'private',
            'baseOccupancy' => (int) ($result->base_occupancy ?? $result->max_occupancy),
            'photoHash' => RoomTypePhoto::hash((int) $result->id),
        ]]);
    }

    public function updateRoom(Request $request, Hotel $hotel, string $room): JsonResponse
    {
        $record = $hotel->rooms()->findOrFail($room);
        $data = Validator::make($request->all(), [
            'number' => ['sometimes', 'required', 'string', 'max:32',
                Rule::unique('rooms', 'number')->where('hotel_id', $hotel->id)->ignore($record->id)],
            'floor' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:65535'],
            'roomTypeId' => ['sometimes', 'required', 'integer'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:4000'],
            'areaSqm' => ['sometimes', 'nullable', 'numeric', 'min:0.01', 'max:99999999.99', 'decimal:0,2'],
            'color' => ['sometimes', 'nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'bedNamingStrategy' => ['present_with:bedNames', 'required_with:bedNames', 'nullable', Rule::in(['numbers', 'letters', 'custom'])],
            'bedNames' => ['present_with:bedNamingStrategy', 'required_with:bedNamingStrategy', 'nullable', 'array', 'list', 'min:1', 'max:26'],
            'bedNames.*' => ['required', 'string', 'max:64', 'distinct:ignore_case'],
        ])->validate();

        $result = DB::transaction(function () use ($request, $hotel, $record, $data): Room {
            app(\App\Domain\Reservations\ReadinessWriteGuard::class)->lockHotel($hotel);
            // The booking and inventory services lock the type before the room.
            // Use that same order for catalogue updates to prevent deadlocks.
            $original = $hotel->rooms()->findOrFail($record->id);
            $typeIds = [(int) $original->room_type_id];
            if (isset($data['roomTypeId'])) {
                $typeIds[] = (int) $data['roomTypeId'];
            }
            $typeIds = array_values(array_unique($typeIds));
            sort($typeIds, SORT_NUMERIC);
            foreach ($typeIds as $typeId) {
                $lockedType = $hotel->roomTypes()->whereKey($typeId)->lockForUpdate()->first();
                if ($lockedType === null) {
                    throw ValidationException::withMessages([
                        'roomTypeId' => ['The room type does not belong to this property.'],
                    ]);
                }
            }
            $room = $hotel->rooms()->lockForUpdate()->findOrFail($record->id);
            $before = [
                'number' => $room->number,
                'floor' => $room->floor_number === null ? null : (int) $room->floor_number,
                'roomTypeId' => (string) $room->room_type_id,
                'notes' => $room->notes,
                'areaSqm' => $room->area_sqm === null ? null : (float) $room->area_sqm,
                'color' => $room->color,
                'bedNamingStrategy' => $room->bed_naming_strategy,
                'bedNames' => $room->bed_names === null ? null : json_encode($room->bed_names, JSON_THROW_ON_ERROR),
            ];

            if (isset($data['roomTypeId']) && (int) $data['roomTypeId'] !== (int) $room->room_type_id) {
                $newType = $hotel->roomTypes()->find($data['roomTypeId']);
                if (! $newType) {
                    throw ValidationException::withMessages([
                        'roomTypeId' => ['The room type does not belong to this property.'],
                    ]);
                }
                // A type reassignment could invalidate room-type capacity and reservation assignment contracts.
                // Until reservation policies are approved, prohibit changes affecting referenced inventory.
                $referenced = DB::table('reservation_records')->where('hotel_id', $hotel->id)
                    ->where(function ($query) use ($room): void {
                        $query->where('assigned_room_id', $room->id)
                            ->orWhere('room_type_id', $room->room_type_id);
                    })->exists();
                $destinationReferenced = DB::table('reservation_records')
                    ->where('hotel_id', $hotel->id)
                    ->where('room_type_id', $newType->id)->exists();
                $blocked = DB::table('room_inventory_blocks')
                    ->where('hotel_id', $hotel->id)->where('room_id', $room->id)->exists();
                if ($referenced || $destinationReferenced || $blocked) {
                    throw ValidationException::withMessages([
                        'roomTypeId' => ['Room type reassignment is blocked when the room has inventory blocks or either room type has reservation records.'],
                    ]);
                }
                $room->room_type_id = $newType->id;
            }

            if (isset($data['number'])) {
                $number = trim($data['number']);
                if ($number === '') {
                    throw ValidationException::withMessages(['number' => ['A nonempty room number is required.']]);
                }
                $room->number = $number;
            }
            if (array_key_exists('floor', $data)) {
                $room->floor_number = $data['floor'];
            }

            foreach (['notes' => 'notes', 'areaSqm' => 'area_sqm', 'color' => 'color', 'bedNamingStrategy' => 'bed_naming_strategy', 'bedNames' => 'bed_names'] as $field => $column) {
                if (array_key_exists($field, $data)) {
                    $room->{$column} = $data[$field];
                }
            }

            $after = [
                'number' => $room->number,
                'floor' => $room->floor_number === null ? null : (int) $room->floor_number,
                'roomTypeId' => (string) $room->room_type_id,
                'notes' => $room->notes,
                'areaSqm' => $room->area_sqm === null ? null : (float) $room->area_sqm,
                'color' => $room->color,
                'bedNamingStrategy' => $room->bed_naming_strategy,
                'bedNames' => $room->bed_names === null ? null : json_encode($room->bed_names, JSON_THROW_ON_ERROR),
            ];
            if ($before !== $after) {
                $room->save();
                $this->recordAudit($hotel, $request, 'room', $room->id, $before, $after);
            }
            return $room->load('roomType');
        });

        return response()->json(['data' => [
            'id' => (string) $result->id,
            'hotelId' => (string) $hotel->id,
            'number' => $result->number,
            'floor' => $result->floor_number,
            'notes' => $result->notes,
            'areaSqm' => $result->area_sqm === null ? null : (float) $result->area_sqm,
            'color' => $result->color,
            'bedNamingStrategy' => $result->bed_naming_strategy,
            'bedNames' => $result->bed_names,
            'roomTypeId' => (string) $result->room_type_id,
            'roomTypeName' => $result->roomType->name,
            'maxOccupancy' => (int) $result->roomType->max_occupancy,
        ]]);
    }

    public function audit(Request $request, Hotel $hotel): JsonResponse
    {
        $data = $request->validate([
            'subjectType' => ['required', Rule::in(['room', 'room_type'])],
            'subjectId' => ['required', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ]);

        $subject = $data['subjectType'] === 'room'
            ? $hotel->rooms()->findOrFail($data['subjectId'])
            : $hotel->roomTypes()->findOrFail($data['subjectId']);

        $page = DB::table('catalog_audit_logs')
            ->leftJoin('users as audit_actor','audit_actor.id','=','catalog_audit_logs.actor_id')
            ->where('catalog_audit_logs.hotel_id', $hotel->id)
            ->where('catalog_audit_logs.subject_type', $data['subjectType'])
            ->where('catalog_audit_logs.subject_id', $subject->id)
            ->orderByDesc('catalog_audit_logs.id')
            ->paginate((int) ($data['per_page'] ?? 20), ['catalog_audit_logs.*','audit_actor.name as actor_name']);

        return response()->json([
            'data' => $page->getCollection()->map(fn (object $row): array => [
                'id' => (string) $row->id,
                'subjectType' => $row->subject_type,
                'subjectId' => (string) $row->subject_id,
                'actorId' => (string) $row->actor_id,
                'actorName' => $row->actor_name,
                'before' => json_decode($row->changes_before, true),
                'after' => json_decode($row->changes_after, true),
                'createdAt' => $row->created_at,
            ])->values(),
            'meta' => [
                'page' => $page->currentPage(),
                'perPage' => $page->perPage(),
                'total' => $page->total(),
                'totalPages' => $page->lastPage(),
            ],
        ]);
    }

    private function recordAudit(Hotel $hotel, Request $request, string $subjectType, int $id, array $before, array $after): void
    {
        DB::table('catalog_audit_logs')->insert([
            'hotel_id' => $hotel->id,
            'actor_id' => $request->user()->id,
            'subject_type' => $subjectType,
            'subject_id' => $id,
            'changes_before' => json_encode($before, JSON_THROW_ON_ERROR),
            'changes_after' => json_encode($after, JSON_THROW_ON_ERROR),
            'created_at' => now(),
        ]);
    }
}

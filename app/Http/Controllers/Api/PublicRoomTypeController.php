<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Models\Hotel;
use App\Models\RoomType;
use App\Services\RoomTypePhoto;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class PublicRoomTypeController
{
    private const MAX_PHOTOS = 8;

    public function show(Hotel $hotel, string $type): JsonResponse
    {
        return $this->response($this->type($hotel, $type));
    }

    public function update(Request $request, Hotel $hotel, string $type): JsonResponse
    {
        $data = $request->validate([
            'revision' => ['required', 'integer', 'min:0'],
            'description' => ['present', 'nullable', 'string', 'max:3000'],
            'amenities' => ['present', 'array', 'max:30'],
            'amenities.*' => ['required', 'string', 'max:80', 'distinct:ignore_case'],
            'bedConfiguration' => ['present', 'nullable', 'string', 'max:120'],
            'maxAdults' => ['required', 'integer', 'min:1', 'max:65535'],
            'maxChildren' => ['required', 'integer', 'min:0', 'max:65535'],
            'displayOrder' => ['required', 'integer', 'min:0', 'max:10000'],
            'visible' => ['required', 'boolean'],
            'photoOrder' => ['present', 'array', 'max:8'],
            'photoOrder.*' => ['required', 'integer', 'min:1', 'distinct'],
        ]);

        return DB::transaction(function () use ($hotel, $type, $data, $request): JsonResponse {
            $room = $this->type($hotel, $type, true);
            $before = $this->present($room);
            $this->revision($before, (int) $data['revision']);
            if ((int) $data['maxAdults'] + (int) $data['maxChildren'] > (int) $room->max_occupancy) {
                throw ValidationException::withMessages(['maxChildren' => ['Adult and child limits together cannot exceed the room capacity.']]);
            }
            if ($data['visible'] && (trim((string) $data['description']) === '' || trim((string) $data['bedConfiguration']) === '')) {
                throw ValidationException::withMessages(['description' => ['Enter a description and bed configuration before marking this room visible.']]);
            }
            $ids = array_map('intval', $data['photoOrder']);
            $current = array_map(fn (array $photo): int => (int) $photo['id'], $before['photos']);
            $sorted = $ids;
            sort($sorted);
            sort($current);
            abort_unless($sorted === $current, 422, 'Photo order must include every photo of this room exactly once.');
            foreach ($ids as $position => $id) {
                DB::table('room_type_public_photos')->where('room_type_id', $room->id)->where('id', $id)
                    ->update(['position' => $position, 'updated_at' => now()]);
            }
            $this->writeProfile($room, $before, [
                'description' => $data['description'],
                'amenities' => json_encode(array_values($data['amenities']), JSON_THROW_ON_ERROR),
                'bed_configuration' => $data['bedConfiguration'],
                'max_adults' => (int) $data['maxAdults'],
                'max_children' => (int) $data['maxChildren'],
                'display_order' => (int) $data['displayOrder'],
                'visible' => (bool) $data['visible'],
            ]);
            $this->audit($room, $request, $before, $this->present($room));
            return $this->response($room);
        }, 3);
    }

    public function upload(Request $request, Hotel $hotel, string $type): JsonResponse
    {
        $data = $request->validate(['revision' => ['required', 'integer', 'min:0'], 'photo' => ['required', 'string', 'max:699100']]);
        $photo = RoomTypePhoto::normalize($data['photo']);
        return DB::transaction(function () use ($hotel, $type, $data, $photo, $request): JsonResponse {
            $room = $this->type($hotel, $type, true);
            $before = $this->present($room);
            $this->revision($before, (int) $data['revision']);
            abort_if(count($before['photos']) >= self::MAX_PHOTOS, 422, 'A room type may have up to eight gallery photos.');
            $hash = hash('sha256', $photo);
            abort_if(in_array($hash, array_column($before['photos'], 'photoHash'), true), 422, 'This photo is already in the gallery.');
            $row = ['photo_data' => $photo, 'photo_hash' => $hash, 'object_key' => null, 'photo_mime' => null];
            $mode = config('filesystems.room_type_photo_storage', 'database');
            if ($mode === 'bucket') {
                [$header, $encoded] = explode(',', $photo, 2);
                $mime = substr($header, 5, -7);
                $ext = match ($mime) { 'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp' };
                $key = 'hotels/'.$hotel->id.'/room-types/'.$room->id.'/gallery/'.Str::uuid().'.'.$ext;
                try {
                    if (! Storage::disk('room-type-bucket')->put($key, base64_decode($encoded, true), ['ContentType' => $mime])) {
                        throw new \RuntimeException('Storage write failed.');
                    }
                } catch (\Throwable) {
                    Log::warning('Website room gallery upload failed.', ['room_type_id' => $room->id]);
                    abort(503, 'Could not save the gallery photo. Please retry.');
                }
                $row = [...$row, 'photo_data' => '', 'object_key' => $key, 'photo_mime' => $mime];
            } elseif ($mode !== 'database') {
                abort(503, 'Room photo storage is not configured correctly.');
            }
            DB::table('room_type_public_photos')->insert([
                ...$row, 'room_type_id' => $room->id, 'position' => count($before['photos']),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->writeProfile($room, $before, []);
            $this->audit($room, $request, $before, $this->present($room));
            return $this->response($room, 201);
        });
    }

    public function photo(Hotel $hotel, string $type, string $photo): JsonResponse
    {
        $room = $this->type($hotel, $type);
        $row = DB::table('room_type_public_photos')->where('room_type_id', $room->id)->where('id', $photo)->first();
        abort_unless($row, 404);
        return response()->json(['data' => RoomTypePhoto::read($row), 'photoHash' => $row->photo_hash])
            ->header('Cache-Control', 'private, no-store');
    }

    public function remove(Request $request, Hotel $hotel, string $type, string $photo): JsonResponse
    {
        $data = $request->validate(['revision' => ['required', 'integer', 'min:0']]);
        return DB::transaction(function () use ($hotel, $type, $photo, $data, $request): JsonResponse {
            $room = $this->type($hotel, $type, true);
            $before = $this->present($room);
            $this->revision($before, (int) $data['revision']);
            $query = DB::table('room_type_public_photos')->where('room_type_id', $room->id);
            $row = (clone $query)->where('id', $photo)->first();
            abort_unless($row, 404);
            (clone $query)->where('id', $photo)->delete();
            (clone $query)->where('position', '>', $row->position)->decrement('position');
            $this->writeProfile($room, $before, []);
            $this->audit($room, $request, $before, $this->present($room));
            if ($row->object_key !== null) {
                DB::afterCommit(static function () use ($row): void {
                    try {
                        if (! Storage::disk('room-type-bucket')->delete($row->object_key)) {
                            throw new \RuntimeException('Storage delete failed.');
                        }
                    } catch (\Throwable) {
                        Log::warning('Website room gallery cleanup needs retry.', ['photo_id' => $row->id]);
                    }
                });
            }
            return $this->response($room);
        }, 3);
    }

    private function type(Hotel $hotel, string $type, bool $lock = false): RoomType
    {
        $query = $hotel->roomTypes()->whereKey($type);
        if ($lock) $query->lockForUpdate();
        return $query->firstOrFail();
    }

    private function revision(array $before, int $revision): void
    {
        abort_unless($before['revision'] === $revision, 409, 'The room website profile changed. Reload before saving.');
    }

    private function writeProfile(RoomType $room, array $before, array $changes): void
    {
        $values = [
            'description' => $before['description'],
            'amenities' => json_encode($before['amenities'], JSON_THROW_ON_ERROR),
            'bed_configuration' => $before['bedConfiguration'],
            'max_adults' => $before['maxAdults'], 'max_children' => $before['maxChildren'],
            'display_order' => $before['displayOrder'], 'visible' => $before['visible'],
            ...$changes, 'revision' => $before['revision'] + 1, 'updated_at' => now(),
        ];
        if ($before['revision'] === 0) {
            DB::table('room_type_public_profiles')->insert(['room_type_id' => $room->id, 'created_at' => now(), ...$values]);
        } else {
            DB::table('room_type_public_profiles')->where('room_type_id', $room->id)->update($values);
        }
    }

    private function present(RoomType $room): array
    {
        $row = DB::table('room_type_public_profiles')->where('room_type_id', $room->id)->first();
        $photos = DB::table('room_type_public_photos')->where('room_type_id', $room->id)->orderBy('position')->orderBy('id')
            ->get(['id', 'photo_hash'])->map(fn ($photo): array => ['id' => (string) $photo->id, 'photoHash' => $photo->photo_hash])->all();
        $adults = (int) ($row?->max_adults ?? $room->max_occupancy);
        $children = (int) ($row?->max_children ?? 0);
        return [
            'hotelId' => (string) $room->hotel_id, 'roomTypeId' => (string) $room->id,
            'roomTypeName' => $room->name, 'maxOccupancy' => (int) $room->max_occupancy,
            'description' => $row?->description, 'amenities' => $row?->amenities === null ? [] : json_decode($row->amenities, true, 512, JSON_THROW_ON_ERROR),
            'bedConfiguration' => $row?->bed_configuration, 'maxAdults' => $adults, 'maxChildren' => $children,
            'displayOrder' => (int) ($row?->display_order ?? 0), 'visible' => (bool) ($row?->visible ?? false),
            'capacityValid' => $adults + $children <= (int) $room->max_occupancy,
            'legacyPhotoHash' => RoomTypePhoto::hash((int) $room->id), 'photos' => $photos,
            'coverPhotoId' => $photos[0]['id'] ?? null, 'revision' => (int) ($row?->revision ?? 0),
            'publicAccessEnabled' => false,
        ];
    }

    private function response(RoomType $room, int $status = 200): JsonResponse
    {
        return response()->json(['data' => $this->present($room)], $status)->header('Cache-Control', 'private, no-store');
    }

    private function audit(RoomType $room, Request $request, array $before, array $after): void
    {
        DB::table('catalog_audit_logs')->insert([
            'hotel_id' => $room->hotel_id, 'actor_id' => $request->user()->id, 'subject_type' => 'room_type',
            'subject_id' => $room->id,
            'changes_before' => json_encode(['websiteProfile' => json_encode($before, JSON_THROW_ON_ERROR)], JSON_THROW_ON_ERROR),
            'changes_after' => json_encode(['websiteProfile' => json_encode($after, JSON_THROW_ON_ERROR)], JSON_THROW_ON_ERROR),
            'created_at' => now(),
        ]);
    }
}

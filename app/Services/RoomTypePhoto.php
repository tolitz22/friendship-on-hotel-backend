<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Versioned private object storage with database compatibility for existing photos. */
final class RoomTypePhoto
{
    public static function normalize(?string $photo): ?string
    {
        if ($photo === null) return null;
        if (!preg_match('~^data:image/(png|jpeg|webp);base64,([A-Za-z0-9+/=]+)$~D', $photo, $matches)) {
            throw ValidationException::withMessages(['photo' => ['Choose a PNG, JPEG or WebP image.']]);
        }
        $bytes = base64_decode($matches[2], true);
        $info = $bytes === false ? false : @getimagesizefromstring($bytes);
        if (!$info || strlen($bytes) > 524288 || $info['mime'] !== 'image/'.$matches[1]
            || $info[0] < 1 || $info[1] < 1 || $info[0] > 2048 || $info[1] > 2048) {
            throw ValidationException::withMessages(['photo' => ['Choose a valid image up to 512 KB and 2048 pixels per side.']]);
        }
        return 'data:'.$info['mime'].';base64,'.base64_encode($bytes);
    }

    public static function hash(int $typeId): ?string
    {
        return DB::table('room_type_photos')->where('room_type_id', $typeId)->value('photo_hash');
    }

    public static function read(?object $row): ?string
    {
        if ($row === null) return null;
        if ($row->object_key === null) return $row->photo_data;

        // Read by the persisted storage location, not the current write mode.
        // Credentials and private object names are never exposed to browsers.
        try {
            $bytes = Storage::disk('room-type-bucket')->get($row->object_key);
            if (!is_string($bytes) || strlen($bytes) > 524288
                || !in_array($row->photo_mime, ['image/png', 'image/jpeg', 'image/webp'], true)) {
                abort(503, 'Room picture is temporarily unavailable.');
            }
            $photo = 'data:'.$row->photo_mime.';base64,'.base64_encode($bytes);
            abort_unless(hash_equals($row->photo_hash, hash('sha256', $photo)), 503, 'Room picture failed integrity verification.');
            return $photo;
        } catch (\Throwable $error) {
            // Avoid exposing SDK requests, bucket credentials or object paths.
            Log::warning('Room type picture storage read failed.', ['room_type_id' => $row->room_type_id]);
            abort(503, 'Room picture is temporarily unavailable.');
        }
    }

    /** Caller owns the room-type row lock, or has just inserted the type. */
    public static function save(int $typeId, ?string $photo): void
    {
        $previous = DB::table('room_type_photos')->where('room_type_id', $typeId)->first();
        if ($photo === null) {
            DB::table('room_type_photos')->where('room_type_id', $typeId)->delete();
            self::retireAfterCommit($previous?->object_key, $typeId);
            return;
        }

        $row = [
            'photo_data' => $photo, 'photo_hash' => hash('sha256', $photo),
            'object_key' => null, 'photo_mime' => null, 'updated_at' => now(),
        ];
        $mode = config('filesystems.room_type_photo_storage', 'database');
        if ($mode === 'bucket') {
            $hotelId = DB::table('room_types')->where('id', $typeId)->value('hotel_id');
            abort_unless($hotelId !== null, 404);
            [$header, $encoded] = explode(',', $photo, 2);
            $mime = substr($header, 5, -7);
            $extension = match ($mime) { 'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp' };
            // Immutable object names prevent a failed replacement from destroying
            // a previously committed picture. Failed DB commits can leave an
            // unreferenced object; never delete the old one before commit.
            $key = 'hotels/'.$hotelId.'/room-types/'.$typeId.'/'.Str::uuid().'.'.$extension;
            try {
                $written = Storage::disk('room-type-bucket')->put($key, base64_decode($encoded, true), ['ContentType' => $mime]);
                if (!$written) throw new \RuntimeException('Object write failed.');
            } catch (\Throwable $error) {
                Log::warning('Room type picture storage write failed.', ['room_type_id' => $typeId]);
                abort(503, 'Could not save room picture to storage. Please retry.');
            }
            $row['photo_data'] = '';
            $row['object_key'] = $key;
            $row['photo_mime'] = $mime;
        } elseif ($mode !== 'database') {
            abort(503, 'Room picture storage is not configured correctly.');
        }

        DB::table('room_type_photos')->updateOrInsert(['room_type_id' => $typeId], $row);
        self::retireAfterCommit($previous?->object_key, $typeId);
    }

    private static function retireAfterCommit(?string $key, int $typeId): void
    {
        if ($key === null) return;
        DB::afterCommit(static function () use ($key, $typeId): void {
            try {
                if (!Storage::disk('room-type-bucket')->delete($key)) {
                    Log::warning('Room type picture cleanup needs retry.', ['room_type_id' => $typeId]);
                }
            } catch (\Throwable $error) {
                Log::warning('Room type picture cleanup needs retry.', ['room_type_id' => $typeId]);
            }
        });
    }
}

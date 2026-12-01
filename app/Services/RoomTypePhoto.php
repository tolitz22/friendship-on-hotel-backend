<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Bounded photo data is persisted in the database, separate from inventory rows. */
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

    /** Caller owns the room-type row lock, or has just inserted the type. */
    public static function save(int $typeId, ?string $photo): void
    {
        if ($photo === null) {
            DB::table('room_type_photos')->where('room_type_id', $typeId)->delete();
            return;
        }
        DB::table('room_type_photos')->updateOrInsert(['room_type_id' => $typeId], [
            'photo_data' => $photo, 'photo_hash' => hash('sha256', $photo), 'updated_at' => now(),
        ]);
    }
}

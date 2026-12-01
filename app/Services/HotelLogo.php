<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Hotel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class HotelLogo
{
    public static function normalize(?string $logo): ?string
    {
        if ($logo === null) return null;
        if (!preg_match('~^data:image/(png|jpeg|webp);base64,([A-Za-z0-9+/=]+)$~D', $logo, $matches)) {
            throw ValidationException::withMessages(['logo' => ['Choose a PNG, JPEG or WebP logo.']]);
        }
        $bytes = base64_decode($matches[2], true);
        $info = $bytes === false ? false : @getimagesizefromstring($bytes);
        // Allow the previous client during deployment, while bounding every
        // payload. The new client sends at most 512 pixels and 256 KiB.
        if (!$info || strlen($bytes) > 524288 || $info['mime'] !== 'image/'.$matches[1]
            || $info[0] < 1 || $info[1] < 1 || $info[0] > 2048 || $info[1] > 2048) {
            throw ValidationException::withMessages(['logo' => ['Logo could not be optimized. Choose a valid image and try again.']]);
        }
        return 'data:'.$info['mime'].';base64,'.base64_encode($bytes);
    }

    public static function hash(Hotel $hotel): ?string
    {
        return $hotel->logo_object_key !== null
            ? $hotel->logo_hash
            : ($hotel->logo_data === null ? null : hash('sha256', $hotel->logo_data));
    }

    public static function read(Hotel $hotel): ?string
    {
        if ($hotel->logo_object_key === null) return $hotel->logo_data;
        try {
            $bytes = Storage::disk('room-type-bucket')->get($hotel->logo_object_key);
            if (!is_string($bytes) || strlen($bytes) > 524288
                || !in_array($hotel->logo_mime, ['image/png', 'image/jpeg', 'image/webp'], true)) {
                throw new \RuntimeException('Invalid logo object.');
            }
            $logo = 'data:'.$hotel->logo_mime.';base64,'.base64_encode($bytes);
            if (!hash_equals((string) $hotel->logo_hash, hash('sha256', $logo))) {
                throw new \RuntimeException('Logo integrity mismatch.');
            }
            return $logo;
        } catch (\Throwable $error) {
            Log::warning('Hotel logo storage read failed.', ['hotel_id' => $hotel->id]);
            abort(503, 'Hotel logo is temporarily unavailable.');
        }
    }

    /** Caller holds a hotel row lock. New logo bytes always go to the private bucket. */
    public static function save(Hotel $hotel, ?string $logo): void
    {
        $previous = $hotel->logo_object_key;
        if ($logo === null) {
            $hotel->logo_data = null;
            $hotel->logo_object_key = null;
            $hotel->logo_hash = null;
            $hotel->logo_mime = null;
            $hotel->save();
        } else {
            [$header, $encoded] = explode(',', $logo, 2);
            $mime = substr($header, 5, -7);
            $extension = match ($mime) { 'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp' };
            $key = 'hotels/'.$hotel->id.'/branding/'.Str::uuid().'.'.$extension;
            try {
                $written = Storage::disk('room-type-bucket')->put($key, base64_decode($encoded, true), ['ContentType' => $mime]);
                if (!$written) throw new \RuntimeException('Logo write failed.');
            } catch (\Throwable $error) {
                Log::warning('Hotel logo storage write failed.', ['hotel_id' => $hotel->id]);
                abort(503, 'Could not save the hotel logo to storage. Please retry.');
            }
            $hotel->logo_data = null;
            $hotel->logo_object_key = $key;
            $hotel->logo_hash = hash('sha256', $logo);
            $hotel->logo_mime = $mime;
            $hotel->save();
        }
        if ($previous !== null) {
            DB::afterCommit(static function () use ($previous, $hotel): void {
                try {
                    if (!Storage::disk('room-type-bucket')->delete($previous)) {
                        Log::warning('Hotel logo cleanup needs retry.', ['hotel_id' => $hotel->id]);
                    }
                } catch (\Throwable $error) {
                    Log::warning('Hotel logo cleanup needs retry.', ['hotel_id' => $hotel->id]);
                }
            });
        }
    }
}

<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class UserAvatarController
{
    private const MAX_BYTES = 98304;

    public function show(Request $request): JsonResponse
    {
        // Reload persisted avatar metadata rather than using a cached guard model.
        $user = User::query()->findOrFail($request->user()->id);
        abort_unless($user->is_active && !$user->must_change_password, 403);
        $avatar = null;
        if ($user->avatar_object_key !== null) {
            try {
                $bytes = Storage::disk('room-type-bucket')->get($user->avatar_object_key);
                if (!is_string($bytes) || strlen($bytes) > self::MAX_BYTES
                    || !in_array($user->avatar_mime, ['image/png', 'image/jpeg', 'image/webp'], true)) {
                    throw new \RuntimeException('Invalid avatar object.');
                }
                $avatar = 'data:'.$user->avatar_mime.';base64,'.base64_encode($bytes);
                if (!hash_equals((string) $user->avatar_hash, hash('sha256', $avatar))) {
                    throw new \RuntimeException('Avatar integrity mismatch.');
                }
            } catch (\Throwable $error) {
                Log::warning('User avatar read failed.', ['user_id' => $user->id]);
                abort(503, 'Profile picture is temporarily unavailable.');
            }
        }

        return $this->response($user, $avatar);
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'userId' => ['required', 'string'],
            'avatar' => ['present', 'nullable', 'string', 'max:131100'],
        ]);
        // The client supplies its expected account only as a stale-session guard;
        // it never selects the target account.
        abort_unless($data['userId'] === (string) $request->user()->id, 403);
        $avatar = $this->normalize($data['avatar']);
        $user = DB::transaction(function () use ($request, $avatar): User {
            $user = User::whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
            abort_unless($user->is_active && !$user->must_change_password, 403);
            $hash = $avatar === null ? null : hash('sha256', $avatar);
            if ($user->avatar_hash === $hash && ($avatar === null || $user->avatar_object_key !== null)) {
                return $user;
            }
            $previous = $user->avatar_object_key;
            if ($avatar === null) {
                $user->avatar_object_key = null;
                $user->avatar_hash = null;
                $user->avatar_mime = null;
            } else {
                [$header, $encoded] = explode(',', $avatar, 2);
                $mime = substr($header, 5, -7);
                $extension = match ($mime) { 'image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp' };
                $key = 'users/'.$user->id.'/avatars/'.Str::uuid().'.'.$extension;
                try {
                    if (!Storage::disk('room-type-bucket')->put($key, base64_decode($encoded, true), ['ContentType' => $mime])) {
                        throw new \RuntimeException('Avatar write failed.');
                    }
                } catch (\Throwable $error) {
                    Log::warning('User avatar write failed.', ['user_id' => $user->id]);
                    abort(503, 'Could not save your profile picture. Please retry.');
                }
                $user->avatar_object_key = $key;
                $user->avatar_hash = $hash;
                $user->avatar_mime = $mime;
            }
            $user->save();
            if ($previous !== null) {
                $userId = $user->id;
                DB::afterCommit(static function () use ($previous, $userId): void {
                    try {
                        if (!Storage::disk('room-type-bucket')->delete($previous)) {
                            Log::warning('User avatar cleanup needs retry.', ['user_id' => $userId]);
                        }
                    } catch (\Throwable $error) {
                        Log::warning('User avatar cleanup needs retry.', ['user_id' => $userId]);
                    }
                });
            }
            return $user;
        });

        return $this->response($user, $avatar);
    }

    private function normalize(?string $avatar): ?string
    {
        if ($avatar === null) return null;
        if (!preg_match('~^data:image/(png|jpeg|webp);base64,([A-Za-z0-9+/=]+)$~D', $avatar, $matches)) {
            throw ValidationException::withMessages(['avatar' => ['Choose a PNG, JPG or WebP picture.']]);
        }
        $bytes = base64_decode($matches[2], true);
        $info = $bytes === false ? false : @getimagesizefromstring($bytes);
        if (!$info || strlen($bytes) > self::MAX_BYTES || $info['mime'] !== 'image/'.$matches[1]
            || $info[0] < 1 || $info[1] < 1 || $info[0] > 256 || $info[1] > 256 || $info[0] !== $info[1]) {
            throw ValidationException::withMessages(['avatar' => ['Choose a valid optimized square profile picture.']]);
        }
        return 'data:'.$info['mime'].';base64,'.base64_encode($bytes);
    }

    private function response(User $user, ?string $avatar): JsonResponse
    {
        return response()->json(['data' => $avatar, 'userId' => (string) $user->id])
            ->header('Cache-Control', 'private, no-store');
    }
}

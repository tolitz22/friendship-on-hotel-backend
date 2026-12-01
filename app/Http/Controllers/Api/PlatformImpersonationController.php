<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Models\Hotel;
use App\Models\HotelMembership;
use App\Models\User;
use App\Support\PlatformAccess;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;

final class PlatformImpersonationController
{
    public static function authMode(Request $request): ?string
    {
        $token = $request->user()?->currentAccessToken();
        if ($request->bearerToken() && $token instanceof PersonalAccessToken && $token->name === 'hotel-pms') {
            return 'bearer';
        }
        if (! $request->bearerToken() && config('spa_auth.enabled') && $request->hasSession()
            && Auth::guard('web')->id() === $request->user()?->id) {
            return 'cookie';
        }
        return null;
    }

    private function requireEnabled(Request $request): string
    {
        $mode = self::authMode($request);
        abort_unless(config('platform.impersonation_enabled') && $mode !== null && PlatformAccess::allowed($request->user()), 403);
        return $mode;
    }

    public function users(Request $request, Hotel $hotel): JsonResponse
    {
        $this->requireEnabled($request);
        $members = HotelMembership::where('hotel_id', $hotel->id)->where('is_active', true)
            ->whereHas('user', fn ($q) => $q->where('is_active', true)->where('must_change_password', false))
            ->with('user:id,name,email,is_active,must_change_password')->orderBy('id')->get();
        $admins = array_map('strval', (array) config('platform.admin_ids', []));
        return response()->json(['data' => $members->filter(fn ($m) => ! in_array((string) $m->user_id, $admins, true))
            ->map(fn ($m) => ['id' => (string) $m->user_id, 'name' => $m->user->name, 'email' => $m->user->email, 'role' => $m->role])->values()])
            ->header('Cache-Control', 'private, no-store');
    }

    public function start(Request $request): JsonResponse
    {
        $mode = $this->requireEnabled($request);
        abort_if($request->attributes->has('impersonation') || ($request->hasSession() && $request->session()->has('pms.impersonation')), 409);
        $data = $request->validate([
            'hotelId' => ['required', 'integer', 'min:1'],
            'userId' => ['required', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
            'password' => ['required', 'string', 'max:72'],
        ]);
        $actor = $request->user();
        if (! Hash::check($data['password'], $actor->password)) {
            throw ValidationException::withMessages(['password' => ['Incorrect administrator password.']]);
        }
        $target = User::findOrFail($data['userId']);
        $admins = array_map('strval', (array) config('platform.admin_ids', []));
        abort_unless($target->is_active && ! $target->must_change_password
            && ! in_array((string) $target->id, $admins, true)
            && $target->memberships()->where('hotel_id', $data['hotelId'])->where('is_active', true)->exists(), 403);
        $id = (string) Str::uuid();
        $record = [
            'id' => $id, 'actor_id' => $actor->id, 'target_user_id' => $target->id,
            'hotel_id' => $data['hotelId'], 'reason' => trim($data['reason']),
            'started_at' => now(), 'expires_at' => now()->addMinutes(30),
        ];
        $response = ['id' => $id, 'authMode' => $mode];
        if ($mode === 'bearer') {
            $response['token'] = DB::transaction(function () use ($actor, $target, $record, $id): string {
                $original = PersonalAccessToken::whereKey($actor->currentAccessToken()->getKey())->lockForUpdate()->first();
                abort_unless($original && $original->name === 'hotel-pms', 401);
                DB::table('platform_impersonations')->insert($record);
                $token = $target->createToken('pms-support:'.$id, ['hotel:read', 'support:impersonation'], now()->addMinutes(30));
                $original->delete();
                return $token->plainTextToken;
            });
        } else {
            DB::table('platform_impersonations')->insert($record);
            $request->session()->put('pms.impersonation', $id);
            Auth::guard('web')->login($target);
            $request->session()->regenerate(true);
        }
        \App\Logging\SecurityLog::record('pms.security.platform.impersonation_started', [
            'actor_id' => (int) $actor->id, 'target_user_id' => (int) $target->id, 'hotel_id' => (int) $data['hotelId'],
        ]);
        return response()->json(['data' => $response])->header('Cache-Control', 'private, no-store');
    }

    public function stop(Request $request): JsonResponse
    {
        $session = $request->attributes->get('impersonation');
        abort_unless(is_array($session), 409, 'No active support session.');
        $actor = User::find($session['actorId']);
        abort_unless(PlatformAccess::allowed($actor), 403);
        $response = ['restored' => true, 'authMode' => $session['authMode']];
        if ($session['authMode'] === 'bearer') {
            $input = $request->validate(['password' => ['required', 'string', 'max:72']]);
            if (! Hash::check($input['password'], $actor->password)) {
                throw ValidationException::withMessages(['password' => ['Incorrect administrator password.']]);
            }
            $response['token'] = DB::transaction(function () use ($request, $session, $actor): string {
                $updated = DB::table('platform_impersonations')->where('id', $session['id'])->whereNull('ended_at')
                    ->where('expires_at', '>', now())->update(['ended_at' => now(), 'end_reason' => 'exited']);
                abort_unless($updated === 1, 401);
                $token = $request->user()->currentAccessToken();
                abort_unless($token instanceof PersonalAccessToken && $token->delete(), 401);
                return $actor->createToken('hotel-pms', ['hotel:read'])->plainTextToken;
            });
        } else {
            abort_unless($request->hasSession() && ! $request->bearerToken() && Auth::guard('web')->id() === $request->user()?->id, 403);
            DB::table('platform_impersonations')->where('id', $session['id'])->whereNull('ended_at')
                ->update(['ended_at' => now(), 'end_reason' => 'exited']);
            $request->session()->forget('pms.impersonation');
            Auth::guard('web')->login($actor);
            $request->session()->regenerate(true);
        }
        \App\Logging\SecurityLog::record('pms.security.platform.impersonation_ended', [
            'actor_id' => (int) $actor->id, 'target_user_id' => (int) $session['targetUserId'], 'hotel_id' => (int) $session['hotelId'],
        ]);
        return response()->json(['data' => $response])->header('Cache-Control', 'private, no-store');
    }

    public function history(Request $request): JsonResponse
    {
        $this->requireEnabled($request);
        return response()->json(DB::table('platform_impersonations')->orderByDesc('started_at')->paginate(25))
            ->header('Cache-Control', 'private, no-store');
    }
}

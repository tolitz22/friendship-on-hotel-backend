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

final class PlatformImpersonationController
{
    private function requireBrowser(Request $request): void
    {
        abort_unless(config('platform.impersonation_enabled') && config('spa_auth.enabled')
            && $request->hasSession() && ! $request->bearerToken()
            && Auth::guard('web')->id() === $request->user()?->id, 403);
    }

    public function users(Request $request, Hotel $hotel): JsonResponse
    {
        $this->requireBrowser($request);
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
        $this->requireBrowser($request);
        abort_if($request->session()->has('pms.impersonation'), 409);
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
        DB::table('platform_impersonations')->insert([
            'id' => $id, 'actor_id' => $actor->id, 'target_user_id' => $target->id,
            'hotel_id' => $data['hotelId'], 'reason' => trim($data['reason']),
            'started_at' => now(), 'expires_at' => now()->addMinutes(30),
        ]);
        $request->session()->put('pms.impersonation', $id);
        Auth::guard('web')->login($target);
        $request->session()->regenerate(true);
        \App\Logging\SecurityLog::record('pms.security.platform.impersonation_started', [
            'actor_id' => (int) $actor->id, 'target_user_id' => (int) $target->id, 'hotel_id' => (int) $data['hotelId'],
        ]);
        return response()->json(['data' => ['id' => $id]])->header('Cache-Control', 'private, no-store');
    }

    public function stop(Request $request): JsonResponse
    {
        $this->requireBrowserForStop($request);
        $session = $request->attributes->get('impersonation');
        abort_unless(is_array($session), 409, 'No active support session.');
        $actor = User::find($session['actorId']);
        abort_unless(PlatformAccess::allowed($actor), 403);
        DB::table('platform_impersonations')->where('id', $session['id'])->whereNull('ended_at')
            ->update(['ended_at' => now(), 'end_reason' => 'exited']);
        $request->session()->forget('pms.impersonation');
        Auth::guard('web')->login($actor);
        $request->session()->regenerate(true);
        \App\Logging\SecurityLog::record('pms.security.platform.impersonation_ended', [
            'actor_id' => (int) $actor->id, 'target_user_id' => (int) $session['targetUserId'], 'hotel_id' => (int) $session['hotelId'],
        ]);
        return response()->json(['data' => ['restored' => true]])->header('Cache-Control', 'private, no-store');
    }

    private function requireBrowserForStop(Request $request): void
    {
        abort_unless($request->hasSession() && ! $request->bearerToken()
            && Auth::guard('web')->id() === $request->user()?->id, 403);
    }

    public function history(Request $request): JsonResponse
    {
        $this->requireBrowser($request);
        return response()->json(DB::table('platform_impersonations')->orderByDesc('started_at')->paginate(25))
            ->header('Cache-Control', 'private, no-store');
    }
}

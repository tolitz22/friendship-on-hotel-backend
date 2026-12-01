<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use App\Support\PlatformAccess;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\Response;

final class EnforceImpersonation
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->hasSession() || ! $request->session()->has('pms.impersonation')) {
            return $next($request);
        }

        $id = $request->session()->get('pms.impersonation');
        $record = DB::table('platform_impersonations')->where('id', $id)->first();
        $user = $request->user();
        $valid = $record && ! $record->ended_at && config('platform.impersonation_enabled')
            && ! $request->bearerToken() && (string) $record->target_user_id === (string) $user?->id
            && Carbon::parse($record->expires_at)->isFuture()
            && PlatformAccess::allowed(User::find($record->actor_id))
            && $user->is_active && ! $user->must_change_password
            && ! in_array((string) $user->id, array_map('strval', (array) config('platform.admin_ids', [])), true)
            && $user->memberships()->where('hotel_id', $record->hotel_id)->where('is_active', true)->exists();

        if (! $valid) {
            if ($record) {
                DB::table('platform_impersonations')->where('id', $id)->whereNull('ended_at')
                    ->update(['ended_at' => now(), 'end_reason' => 'expired_or_revoked']);
            }
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
            abort(401, 'Support session expired or was revoked. Sign in again.');
        }

        $request->attributes->set('impersonation', [
            'id' => $id, 'actorId' => (string) $record->actor_id, 'targetUserId' => (string) $record->target_user_id,
            'hotelId' => (string) $record->hotel_id, 'expiresAt' => Carbon::parse($record->expires_at)->toIso8601String(),
            'readOnly' => true,
        ]);
        $route = $request->route()->uri();
        if (in_array($route, ['api/v1/auth/impersonation/stop', 'api/v1/auth/spa-logout'], true)) {
            if ($route === 'api/v1/auth/spa-logout') {
                DB::table('platform_impersonations')->where('id', $id)->whereNull('ended_at')
                    ->update(['ended_at' => now(), 'end_reason' => 'signed_out']);
            }
            return $next($request);
        }

        abort_unless($request->isMethodSafe(), 403, 'Support sessions are read-only.');
        if ($route !== 'api/v1/auth/me') {
            abort_unless(str_starts_with($route, 'api/v1/hotels/{hotel}/'), 403);
            $hotel = $request->route('hotel');
            $hotelId = $hotel instanceof \App\Models\Hotel ? $hotel->getKey() : $hotel;
            abort_unless((string) $hotelId === (string) $record->hotel_id, 404);
            abort_if(str_contains($route, '/messages') || str_contains($route, '/push-') || str_contains($route, '/conversations') || str_contains($route, '/realtime'), 403);
        }

        $response = $next($request);
        $response->headers->set('Cache-Control', 'private, no-store');
        return $response;
    }
}

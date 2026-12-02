<?php

declare(strict_types=1);

namespace App\Domain\Reservations;

use App\Models\Hotel;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class OnlineBookingAnalyticsService
{
    public const SESSION_HOURS = 24;
    public const RETENTION_DAYS = 400;

    public static function enabled(Hotel $hotel): bool
    {
        return (bool) config('booking.public_analytics_enabled', false)
            && in_array((string) $hotel->id, array_map('trim', explode(',', (string) config('booking.public_analytics_hotel_ids', ''))), true);
    }

    private static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    public function start(Hotel $hotel, array $input): void
    {
        // First-touch attribution is immutable. A retry cannot increment sessions or change attribution.
        DB::table('online_booking_analytics_sessions')->insertOrIgnore([
            'hotel_id' => $hotel->id, 'session_hash' => self::hash($input['sessionToken']),
            'source' => strtolower($input['source'] ?? 'direct'),
            'medium' => strtolower($input['medium'] ?? 'none'),
            'campaign' => strtolower($input['campaign'] ?? 'none'),
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function lockSession(Hotel $hotel, string $token): object
    {
        $session = DB::table('online_booking_analytics_sessions')->where('hotel_id', $hotel->id)
            ->where('session_hash', self::hash($token))->lockForUpdate()->first();
        abort_unless($session !== null, 404);
        abort_if(CarbonImmutable::parse($session->created_at, config('app.timezone', 'UTC'))
            ->addHours(self::SESSION_HOURS)->lessThanOrEqualTo(now()), 410, 'Analytics session expired.');
        return $session;
    }

    public function event(Hotel $hotel, string $token, string $event): void
    {
        $column = match ($event) {
            'availability_search' => 'searched_at',
            'room_selection' => 'selected_at',
        };
        DB::transaction(function () use ($hotel, $token, $column): void {
            $session = $this->lockSession($hotel, $token);
            DB::table('online_booking_analytics_sessions')->where('id', $session->id)
                ->whereNull($column)->update([$column => now(), 'updated_at' => now()]);
        }, 3);
    }

    public function linkHold(Hotel $hotel, string $token, string $holdId, string $secret): void
    {
        DB::transaction(function () use ($hotel, $token, $holdId, $secret): void {
            $session = $this->lockSession($hotel, $token);
            $hold = DB::table('online_booking_holds')->where('hotel_id', $hotel->id)
                ->where('id', $holdId)->lockForUpdate()->first();
            abort_unless($hold !== null && hash_equals($hold->checkout_secret_hash, hash('sha256', $secret)), 404);
            abort_if(CarbonImmutable::parse($hold->created_at, config('app.timezone', 'UTC'))
                ->lt(CarbonImmutable::parse($session->created_at, config('app.timezone', 'UTC'))),
                409, 'Checkout predates the analytics session.');
            $existing = DB::table('online_booking_analytics_holds')->where('hold_id', $holdId)->first();
            if ($existing !== null) {
                abort_unless((int) $existing->session_id === (int) $session->id, 409, 'Checkout already attributed.');
                return;
            }
            DB::table('online_booking_analytics_holds')->insert([
                'session_id' => $session->id, 'hold_id' => $holdId, 'created_at' => now(),
            ]);
        }, 3);
    }

    public function forget(Hotel $hotel, string $token): void
    {
        DB::table('online_booking_analytics_sessions')->where('hotel_id', $hotel->id)
            ->where('session_hash', self::hash($token))->delete();
    }

    public function prune(): int
    {
        $count = 0;
        do {
            $ids = DB::table('online_booking_analytics_sessions')
                ->where('created_at', '<', now()->subDays(self::RETENTION_DAYS))->orderBy('id')->limit(1000)->pluck('id');
            if ($ids->isEmpty()) break;
            $count += DB::table('online_booking_analytics_sessions')->whereIn('id', $ids)->delete();
        } while ($ids->count() === 1000);
        return $count;
    }

    public function report(Hotel $hotel, string $from, string $to): array
    {
        $zone = $hotel->timezone ?: 'Asia/Manila';
        // Query-builder timestamps are stored in the application's configured
        // timezone, not necessarily UTC. Convert hotel-local boundaries into
        // that same storage timezone before comparing timestamps.
        $storageZone = config('app.timezone','UTC');
        $start = CarbonImmutable::parse($from, $zone)->startOfDay()->setTimezone($storageZone)->toDateTimeString();
        $end = CarbonImmutable::parse($to, $zone)->startOfDay()->addDay()->setTimezone($storageZone)->toDateTimeString();
        $now = now($storageZone)->toDateTimeString();
        $matureBefore = now($storageZone)->subHours(self::SESSION_HOURS)->toDateTimeString();

        // A real, secret-verified hold is required for checkout. Submitted and
        // confirmed stages come exclusively from persisted booking requests.
        $outcomes = DB::table('online_booking_analytics_holds as link')
            ->join('online_booking_analytics_sessions as owner', 'owner.id', '=', 'link.session_id')
            ->join('online_booking_holds as h', function ($join): void {
                $join->on('h.id', '=', 'link.hold_id')->on('h.hotel_id', '=', 'owner.hotel_id');
            })
            ->leftJoin('online_booking_requests as r', function ($join): void {
                $join->on('r.hold_id', '=', 'h.id')->on('r.hotel_id', '=', 'h.hotel_id');
            })
            ->where('owner.hotel_id', $hotel->id)->where('owner.created_at', '>=', $start)->where('owner.created_at', '<', $end)
            ->groupBy('link.session_id')->select('link.session_id')
            ->selectRaw('COUNT(*) as holds')
            ->selectRaw('MAX(CASE WHEN r.hold_id IS NOT NULL THEN 1 ELSE 0 END) as submitted')
            ->selectRaw("MAX(CASE WHEN h.status = 'converted' AND r.status = 'confirmed' AND r.reservation_record_id IS NOT NULL THEN 1 ELSE 0 END) as confirmed")
            ->selectRaw("MAX(CASE WHEN h.status IN ('held', 'converting') AND h.expires_at > ? THEN 1 ELSE 0 END) as active", [$now]);

        $cohort = DB::table('online_booking_analytics_sessions as s')
            ->leftJoinSub($outcomes, 'o', 'o.session_id', '=', 's.id')
            ->where('s.hotel_id', $hotel->id)->where('s.created_at', '>=', $start)->where('s.created_at', '<', $end);

        $aggregate = (clone $cohort)->selectRaw('COUNT(*) as sessions')
            ->selectRaw('SUM(CASE WHEN s.searched_at IS NOT NULL THEN 1 ELSE 0 END) as searches')
            ->selectRaw('SUM(CASE WHEN s.selected_at IS NOT NULL THEN 1 ELSE 0 END) as selections')
            ->selectRaw('SUM(CASE WHEN COALESCE(o.holds, 0) > 0 THEN 1 ELSE 0 END) as checkouts')
            ->selectRaw('SUM(COALESCE(o.submitted, 0)) as submitted')
            ->selectRaw('SUM(COALESCE(o.confirmed, 0)) as confirmed')
            ->selectRaw('SUM(CASE WHEN COALESCE(o.holds, 0) > 0 AND COALESCE(o.confirmed, 0) = 0 AND COALESCE(o.active, 0) = 0 AND s.created_at <= ? THEN 1 ELSE 0 END) as abandoned', [$matureBefore]);
        $totals = $aggregate->first();
        $campaigns = (clone $cohort)->select('s.source', 's.medium', 's.campaign')
            ->selectRaw('COUNT(*) as sessions')
            ->selectRaw('SUM(COALESCE(o.confirmed, 0)) as confirmed')
            ->groupBy('s.source', 's.medium', 's.campaign')
            ->orderByDesc('sessions')->orderBy('s.source')->orderBy('s.medium')->orderBy('s.campaign')->limit(21)->get();
        $rate = static fn (int $n, int $d): ?float => $d > 0 ? round(100 * $n / $d, 2) : null;
        $sessions = (int) $totals->sessions;
        $confirmed = (int) $totals->confirmed;
        $cutoff = now($zone)->subDays(self::RETENTION_DAYS)->toDateString();

        return [
            'hotelId' => (string) $hotel->id, 'from' => $from, 'to' => $to,
            'trackingEnabled' => self::enabled($hotel), 'retentionDays' => self::RETENTION_DAYS,
            'rangeMayBePruned' => $from <= $cutoff,
            'sessions' => $sessions, 'availabilitySearches' => (int) $totals->searches,
            'roomSelections' => (int) $totals->selections, 'checkoutSessions' => (int) $totals->checkouts,
            'submittedSessions' => (int) $totals->submitted, 'confirmedSessions' => $confirmed,
            'abandonedCheckoutSessions' => (int) $totals->abandoned,
            'sessionConversionRate' => $rate($confirmed, $sessions),
            'campaignsTruncated' => $campaigns->count() > 20,
            'campaigns' => $campaigns->take(20)->map(fn ($row): array => [
                'source' => $row->source, 'medium' => $row->medium, 'campaign' => $row->campaign,
                'sessions' => (int) $row->sessions, 'confirmedSessions' => (int) $row->confirmed,
                'conversionRate' => $rate((int) $row->confirmed, (int) $row->sessions),
            ])->values()->all(),
        ];
    }
}

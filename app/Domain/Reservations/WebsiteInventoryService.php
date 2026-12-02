<?php

declare(strict_types=1);

namespace App\Domain\Reservations;

use App\Models\Hotel;
use App\Services\PlatformHotelAccess;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class WebsiteInventoryService
{
    public function __construct(private RoomInventoryService $inventory) {}

    public const DEFAULTS = [
        'websiteLimit' => null, 'staffReserve' => 0, 'stopSell' => false,
        'closedArrival' => false, 'closedDeparture' => false,
        'minNights' => null, 'maxNights' => null, 'sameDayCutoff' => null,
    ];

    private function rules(Hotel $hotel, int $typeId, string $from, string $to)
    {
        return DB::table('website_inventory_restrictions')->where('hotel_id', $hotel->id)
            ->where('room_type_id', $typeId)->whereBetween('stay_date', [$from, $to])->get()->keyBy('stay_date');
    }

    private function present(?object $row): array
    {
        return $row === null ? [...self::DEFAULTS, 'revision' => 0] : [
            'websiteLimit' => $row->website_limit === null ? null : (int) $row->website_limit,
            'staffReserve' => (int) $row->staff_reserve,
            'stopSell' => (bool) $row->stop_sell, 'closedArrival' => (bool) $row->closed_arrival,
            'closedDeparture' => (bool) $row->closed_departure,
            'minNights' => $row->min_nights === null ? null : (int) $row->min_nights,
            'maxNights' => $row->max_nights === null ? null : (int) $row->max_nights,
            'sameDayCutoff' => $row->same_day_cutoff, 'revision' => (int) $row->revision,
        ];
    }

    public function calendar(Hotel $hotel, int $typeId, string $from, string $to): array
    {
        $stay = new StayPeriod($from, CarbonImmutable::parse($to)->addDay()->toDateString());
        $physical = $this->inventory->availability($hotel, $typeId, $stay);
        $rules = $this->rules($hotel, $typeId, $from, $to);
        $websiteBookings = DB::table('reservation_records')->where('hotel_id', $hotel->id)
            ->where('room_type_id', $typeId)->where('booking_source', 'website')
            ->where('check_in', '<', $stay->departure)->where('check_out', '>', $stay->arrival)
            ->where(fn ($q) => $q->whereNull('lifecycle_state')
                ->orWhereNotIn('lifecycle_state', config('booking.released_states', ['cancelled', 'checked_out', 'no_show'])))
            ->get(['check_in', 'check_out']);
        $days = array_map(function (array $day) use ($rules, $websiteBookings): array {
            $rule = $this->present($rules->get($day['date']));
            $sold = $websiteBookings->filter(fn ($b) => $b->check_in <= $day['date'] && $day['date'] < $b->check_out)->count();
            // Reserve a share of sellable stock for non-website channels, not
            // an additional deduction for staff bookings that already used it.
            $channelCapacity = max(0, $day['physicalRooms'] - $day['blocked'] - $rule['staffReserve']);
            $cap = min($channelCapacity, $rule['websiteLimit'] ?? $channelCapacity);
            $remaining = $rule['stopSell'] ? 0 : min($day['remaining'], max(0, $cap - $sold - $day['websiteHeld']));
            return [...$day, ...$rule, 'websiteBooked' => $sold,
                'websiteCapacity' => $cap, 'websiteRemaining' => $remaining];
        }, $physical['nights']);
        return ['hotelId' => (string) $hotel->id, 'roomTypeId' => (string) $typeId,
            'from' => $from, 'to' => $to, 'days' => $days];
    }

    public function canBook(Hotel $hotel, int $typeId, StayPeriod $stay, ?string $reservedHold = null): bool
    {
        if ($reservedHold !== null) {
            // Conversion is an internal operation after the exact live hold
            // was locked and marked converting. Honor the capacity allocated
            // at checkout, even if administrators subsequently close sales.
            // The shared physical inventory is still revalidated.
            $valid = DB::table('online_booking_holds')->where('hotel_id', $hotel->id)
                ->where('room_type_id', $typeId)->where('id', $reservedHold)
                ->where('check_in', $stay->arrival)->where('check_out', $stay->departure)
                ->where('status', 'converting')->where('expires_at', '>', now())->exists();
            return $valid && $this->inventory->availability($hotel, $typeId, $stay)['canBook'];
        }
        $last = CarbonImmutable::parse($stay->departure)->subDay()->toDateString();
        $days = $this->calendar($hotel, $typeId, $stay->arrival, $last)['days'];
        $departure = $this->present($this->rules($hotel, $typeId, $stay->departure, $stay->departure)->get($stay->departure));
        return $this->allowsItinerary($stay, $days, $departure, now($hotel->timezone ?: 'Asia/Manila'));
    }

    /** Shared itinerary check for a preloaded calendar and live quotes. */
    public function allowsItinerary(StayPeriod $stay, array $days, array $departure, \DateTimeInterface $local): bool
    {
        if (count($days) !== $stay->nights() || $days === []) return false;
        $arrival = $days[0];
        if ($arrival['closedArrival'] || $departure['closedDeparture']
            || ($arrival['minNights'] !== null && $stay->nights() < $arrival['minNights'])
            || ($arrival['maxNights'] !== null && $stay->nights() > $arrival['maxNights'])
            || ($stay->arrival === $local->format('Y-m-d') && $arrival['sameDayCutoff'] !== null
                && $local->format('H:i') >= $arrival['sameDayCutoff'])) {
            return false;
        }
        return collect($days)->every(fn (array $day): bool => $day['websiteRemaining'] > 0);
    }

    public function save(Hotel $hotel, int $actor, int $typeId, array $input): array
    {
        return DB::transaction(function () use ($hotel, $actor, $typeId, $input): array {
            $hotel = PlatformHotelAccess::lock((int) $hotel->id);
            PlatformHotelAccess::requireWritable($hotel);
            DB::table('room_types')->where('hotel_id', $hotel->id)->where('id', $typeId)->lockForUpdate()->firstOrFail();
            $old = $this->rules($hotel, $typeId, $input['from'], $input['to']);
            $expected = $input['expectedRevisions'];
            $patch = array_intersect_key($input['rules'], self::DEFAULTS);
            $dates = [];
            $end = CarbonImmutable::parse($input['to']);
            for ($date = CarbonImmutable::parse($input['from']); $date->lte($end); $date = $date->addDay()) {
                $day = $date->toDateString();
                $before = $this->present($old->get($day));
                abort_unless(array_key_exists($day, $expected) && (int) $expected[$day] === $before['revision'], 409,
                    'Restrictions changed. Refresh the calendar and review your selection.');
                $dates[$day] = ['before' => $before, 'after' => [...$patch, 'revision' => $before['revision'] + 1]];
            }
            abort_unless(count($expected) === count($dates), 422, 'Revision dates must exactly match the selected range.');
            foreach ($dates as $day => $change) {
                $row = $change['after'];
                $values = ['website_limit' => $row['websiteLimit'], 'staff_reserve' => $row['staffReserve'],
                    'stop_sell' => $row['stopSell'], 'closed_arrival' => $row['closedArrival'], 'closed_departure' => $row['closedDeparture'],
                    'min_nights' => $row['minNights'], 'max_nights' => $row['maxNights'], 'same_day_cutoff' => $row['sameDayCutoff'],
                    'revision' => $row['revision'], 'updated_by' => $actor, 'updated_at' => now()];
                $key = ['hotel_id' => $hotel->id, 'room_type_id' => $typeId, 'stay_date' => $day];
                if ($old->has($day)) DB::table('website_inventory_restrictions')->where($key)->update($values);
                else DB::table('website_inventory_restrictions')->insert([...$key, ...$values, 'created_at' => now()]);
            }
            DB::table('catalog_audit_logs')->insert([
                'hotel_id' => $hotel->id, 'actor_id' => $actor, 'subject_type' => 'room_type', 'subject_id' => $typeId,
                'changes_before' => json_encode(['websiteRestrictions' => array_map(fn ($r) => $r['before'], $dates)], JSON_THROW_ON_ERROR),
                'changes_after' => json_encode(['websiteRestrictions' => array_map(fn ($r) => $r['after'], $dates)], JSON_THROW_ON_ERROR),
                'created_at' => now(),
            ]);
            return $this->calendar($hotel, $typeId, $input['from'], $input['to']);
        }, 3);
    }
}

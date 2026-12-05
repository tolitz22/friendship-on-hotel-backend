<?php

declare(strict_types=1);

namespace App\Domain\Reservations;

use App\Models\Hotel;
use App\Services\PlatformHotelAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class WebsitePromotionService
{
    public static function enabled(Hotel $hotel): bool
    {
        return (bool) config('booking.website_promotions_enabled', false)
            && in_array((string) $hotel->id, array_map('trim', explode(',', (string) config('booking.website_promotions_hotel_ids', ''))), true);
    }

    public function claims(Hotel $hotel, int $promotionId)
    {
        return DB::table('website_promotion_claims as c')
            ->join('online_booking_holds as h', function ($join): void {
                $join->on('h.id', '=', 'c.hold_id')->on('h.hotel_id', '=', 'c.hotel_id');
            })->where('c.hotel_id', $hotel->id)->where('c.promotion_id', $promotionId);
    }

    private function used(Hotel $hotel, int $id): int
    {
        return $this->claims($hotel, $id)->where(function ($query): void {
            $query->where('h.status', 'converted')->orWhere(fn ($q) => $q
                ->whereIn('h.status', ['held', 'converting'])->where('h.expires_at', '>', now()));
        })->count();
    }

    public function apply(Hotel $hotel, int $typeId, StayPeriod $stay, array $quote, string $code, ?string $reservedHold = null): array
    {
        // All callers hold the hotel row lock before room-type and promotion reads.
        abort_unless(DB::transactionLevel() > 0, 409);
        $row = DB::table('website_promotions')->where('hotel_id', $hotel->id)->where('code', strtoupper($code))->first();
        $invalid = static fn () => ValidationException::withMessages(['websitePromoCode' => ['This website offer is unavailable for the selected stay.']]);
        if ($row === null || $quote['currency'] !== 'PHP') throw $invalid();
        $today = now($hotel->timezone ?: 'Asia/Manila')->toDateString();
        if ($reservedHold !== null) {
            // A valid existing claim retains its promotion terms even if the
            // offer was retired or the sales window/feature flag has closed.
            $claim = $this->claims($hotel, (int) $row->id)->where('c.hold_id', $reservedHold)
                ->whereIn('h.status', ['held', 'converting'])->where('h.expires_at', '>', now())
                ->where('h.room_type_id', $typeId)->where('h.check_in', $stay->arrival)->where('h.check_out', $stay->departure)->exists();
            if (!$claim) throw $invalid();
        } elseif (!self::enabled($hotel) || $row->retired_at !== null || $today < $row->starts_on || $today > $row->ends_on
            || ($row->max_redemptions !== null && $this->used($hotel, (int) $row->id) >= (int) $row->max_redemptions)) {
            throw $invalid();
        }
        return $this->discountQuote($row, $typeId, $stay, $quote);
    }

    /** Advisory only: no claim or capacity reservation. Never expose the row publicly. */
    public function calendarOffer(Hotel $hotel, string $code): ?object
    {
        if (!self::enabled($hotel)) return null;
        $today = now($hotel->timezone ?: 'Asia/Manila')->toDateString();
        $row = DB::table('website_promotions')->where('hotel_id', $hotel->id)->where('code', strtoupper($code))
            ->whereNull('retired_at')->where('starts_on', '<=', $today)->where('ends_on', '>=', $today)->first();
        if ($row === null || ($row->max_redemptions !== null && $this->used($hotel, (int) $row->id) >= (int) $row->max_redemptions)) return null;
        return $row;
    }

    public function discountQuote(object $row, int $typeId, StayPeriod $stay, array $quote): array
    {
        $invalid = static fn () => ValidationException::withMessages(['websitePromoCode' => ['This website offer is unavailable for the selected stay.']]);
        if ($quote['currency'] !== 'PHP') throw $invalid();
        $types = json_decode($row->room_type_ids, true, 512, JSON_THROW_ON_ERROR);
        if (($types !== [] && !in_array($typeId, array_map('intval', $types), true)) || $stay->nights() < (int) $row->minimum_nights) {
            throw $invalid();
        }
        $total = (int) $quote['roomSubtotalMinor'];
        if ($total <= 0 || $total > 1000000000000) throw $invalid();
        $value = (int) $row->value;
        $discount = 0;
        $remaining = $value;
        $rates = $quote['nightlyRates'];
        if ($row->kind === 'fixed' && $value >= $total) throw $invalid();
        foreach ($rates as $index => &$night) {
            $amount = $night['amountMinor'];
            // Fixed per-stay discount distributed across nights while keeping
            // every charge positive; percent calculated in integer basis points.
            $off = $row->kind === 'percent'
                ? intdiv($amount * $value + 5000, 10000)
                : min($remaining, max(0, $amount - 1));
            if ($amount <= 0 || $off >= $amount) throw $invalid();
            $remaining -= $row->kind === 'fixed' ? $off : 0;
            $discount += $off;
            $night['amountMinor'] -= $off;
        }
        unset($night);
        if ($discount <= 0 || ($row->kind === 'fixed' && $remaining !== 0)) throw $invalid();
        $quote['nightlyRates'] = $rates;
        $quote['roomSubtotalMinor'] = $total - $discount;
        $quote['websitePromotion'] = [
            'id' => (string) $row->id, 'code' => $row->code, 'name' => $row->name,
            'discountMinor' => $discount, 'originalEnteredMinor' => $total,
        ];
        return $quote;
    }

    public function reserve(Hotel $hotel, string $holdId, array $quote): void
    {
        $promotion = $quote['websitePromotion'] ?? null;
        if ($promotion === null) return;
        DB::table('website_promotion_claims')->insert([
            'hold_id' => $holdId, 'hotel_id' => $hotel->id, 'promotion_id' => $promotion['id'],
            'discount_minor' => $promotion['discountMinor'], 'quoted_total_minor' => $quote['roomTotalMinor'],
            'created_at' => now(),
        ]);
    }

    public function create(Hotel $hotel, int $actor, array $input): void
    {
        DB::transaction(function () use ($hotel, $actor, $input): void {
            $hotel = PlatformHotelAccess::lock((int) $hotel->id);
            PlatformHotelAccess::requireWritable($hotel);
            abort_unless(($hotel->currency ?: 'PHP') === 'PHP', 422, 'Website promotions currently require PHP.');
            $code = strtoupper($input['code']);
            if (DB::table('website_promotions')->where('hotel_id', $hotel->id)->where('code', $code)->exists()) {
                throw ValidationException::withMessages(['code' => ['This code has already been used. Create a new code.']]);
            }
            $types = array_values(array_unique(array_map('intval', $input['roomTypeIds'])));
            if ($hotel->roomTypes()->whereIn('id', $types)->count() !== count($types)) {
                throw ValidationException::withMessages(['roomTypeIds' => ['Select room types belonging to this hotel.']]);
            }
            DB::table('website_promotions')->insert([
                'hotel_id' => $hotel->id, 'code' => $code, 'name' => $input['name'], 'kind' => $input['kind'],
                'value' => $input['value'], 'starts_on' => $input['startsOn'], 'ends_on' => $input['endsOn'],
                'minimum_nights' => $input['minimumNights'], 'max_redemptions' => $input['maxRedemptions'] ?? null,
                'room_type_ids' => json_encode($types, JSON_THROW_ON_ERROR), 'public_offer' => $input['publicOffer'],
                'created_by' => $actor, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }, 3);
    }

    public function retire(Hotel $hotel, int $actor, int $id): void
    {
        DB::transaction(function () use ($hotel, $actor, $id): void {
            $hotel = PlatformHotelAccess::lock((int) $hotel->id);
            PlatformHotelAccess::requireWritable($hotel);
            $row = DB::table('website_promotions')->where('hotel_id', $hotel->id)->where('id', $id)->first();
            abort_unless($row !== null, 404);
            if ($row->retired_at === null) {
                DB::table('website_promotions')->where('id', $id)->update(['retired_at' => now(), 'retired_by' => $actor, 'updated_at' => now()]);
            }
        }, 3);
    }

    private function present(object $row): array
    {
        return ['code' => $row->code, 'name' => $row->name, 'kind' => $row->kind, 'value' => (int) $row->value,
            'startsOn' => $row->starts_on, 'endsOn' => $row->ends_on, 'minimumNights' => (int) $row->minimum_nights,
            'roomTypeIds' => array_map('strval', json_decode($row->room_type_ids, true, 512, JSON_THROW_ON_ERROR))];
    }

    public function offers(Hotel $hotel): array
    {
        if (!self::enabled($hotel)) return [];
        $today = now($hotel->timezone ?: 'Asia/Manila')->toDateString();
        return DB::table('website_promotions')->where('hotel_id', $hotel->id)->whereNull('retired_at')
            ->where('public_offer', true)->where('starts_on', '<=', $today)->where('ends_on', '>=', $today)
            ->orderBy('id')->limit(100)->get()->filter(fn ($row) => $row->max_redemptions === null
                || $this->used($hotel, (int) $row->id) < (int) $row->max_redemptions)
            ->map(fn ($row) => $this->present($row))->values()->all();
    }

    public function report(Hotel $hotel, string $from, string $to): array
    {
        $zone = $hotel->timezone ?: 'Asia/Manila';
        // Query-builder timestamps use the configured application timezone.
        // Convert hotel-local boundaries into the same storage timezone.
        $storageZone = config('app.timezone', 'UTC');
        $start = \Carbon\CarbonImmutable::parse($from, $zone)->startOfDay()->setTimezone($storageZone)->toDateTimeString();
        $end = \Carbon\CarbonImmutable::parse($to, $zone)->startOfDay()->addDay()->setTimezone($storageZone)->toDateTimeString();
        $promotions = DB::table('website_promotions')->where('hotel_id', $hotel->id)->orderByDesc('id')->limit(201)->get();
        // Actual ROOM_REV movements, by posting business date; original
        // promotion claim provides booking attribution, not a payment receipt.
        $revenue = DB::table('financial_posting_journals as j')
            ->join('financial_posting_lines as l', 'l.journal_id', '=', 'j.id')
            ->leftJoin('financial_room_revenue_recognitions as n', function ($join): void {
                $join->on('n.hotel_id', '=', 'j.hotel_id')->on('n.recognition_journal_id', '=', DB::raw('COALESCE(j.reverses_journal_id, j.id)'));
            })->leftJoin('financial_folio_night_assessments as a', function ($join): void {
                $join->on('a.hotel_id', '=', 'j.hotel_id')->on('a.source_journal_id', '=', 'n.source_journal_id');
            })->leftJoin('financial_folio_night_corrections as c', function ($join): void {
                $join->on('c.hotel_id', '=', 'j.hotel_id')->on('c.journal_id', '=', 'j.id');
            })->leftJoin('financial_folio_night_assessments as ca', function ($join): void {
                $join->on('ca.hotel_id', '=', 'j.hotel_id')->on('ca.id', '=', 'c.assessment_id');
            })->join('online_booking_requests as r', function ($join): void {
                $join->on('r.hotel_id', '=', 'j.hotel_id')->on('r.reservation_record_id', '=', DB::raw('COALESCE(ca.reservation_record_id, a.reservation_record_id)'));
            })->join('website_promotion_claims as pc', function ($join): void {
                $join->on('pc.hotel_id', '=', 'j.hotel_id')->on('pc.hold_id', '=', 'r.hold_id');
            })->where('j.hotel_id', $hotel->id)->whereBetween('j.business_date', [$from, $to])
            ->where('j.currency', 'PHP')->where('l.account_code', 'ROOM_REV')
            ->whereIn('j.source_type', ['nightly_revenue', 'nightly_revenue_reversal', 'folio_tax_correction'])
            ->groupBy('pc.promotion_id')->select('pc.promotion_id')
            ->selectRaw('SUM(l.credit_minor - l.debit_minor) as total')->pluck('total', 'promotion_id');
        return ['hotelId' => (string) $hotel->id, 'enabled' => self::enabled($hotel), 'from' => $from, 'to' => $to,
            'truncated' => $promotions->count() > 200,
            'promotions' => $promotions->take(200)->map(function ($row) use ($hotel, $start, $end, $revenue): array {
                $claims = $this->claims($hotel, (int) $row->id);
                $confirmed = (clone $claims)->join('online_booking_requests as r', function ($join): void {
                    $join->on('r.hold_id', '=', 'h.id')->on('r.hotel_id', '=', 'h.hotel_id');
                })->join('reservation_records as b', function ($join): void {
                    $join->on('b.id', '=', 'r.reservation_record_id')->on('b.hotel_id', '=', 'r.hotel_id');
                })->where('h.status', 'converted')->where('b.created_at', '>=', $start)->where('b.created_at', '<', $end);
                $totals = (clone $confirmed)->selectRaw('COUNT(*) as count, SUM(c.discount_minor) as discount, SUM(c.quoted_total_minor) as value')->first();
                return [...$this->present($row), 'id' => (string) $row->id, 'retired' => $row->retired_at !== null,
                    'publicOffer' => (bool) $row->public_offer, 'maxRedemptions' => $row->max_redemptions === null ? null : (int) $row->max_redemptions,
                    'capacityUsed' => $this->used($hotel, (int) $row->id), 'confirmedBookings' => (int) $totals->count,
                    'cancelledBookings' => (clone $confirmed)->where('b.lifecycle_state', 'cancelled')->count(),
                    'originalDiscountMinor' => (int) $totals->discount, 'originalBookedValueMinor' => (int) $totals->value,
                    'postedRoomRevenueMinor' => (int) ($revenue[$row->id] ?? 0)];
            })->values()->all()];
    }
}

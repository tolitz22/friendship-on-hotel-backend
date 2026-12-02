<?php

declare(strict_types=1);

namespace App\Domain\Reservations;

use App\Models\Hotel;
use App\Services\Finance\BookingTaxChargeActivation;
use App\Services\Finance\BookingTaxChargePlan;
use App\Services\Finance\BookingTaxPreviewService;
use App\Services\HotelLogo;
use App\Services\PlatformHotelAccess;
use App\Services\RoomTypePhoto;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class PublicBookingCatalogService
{
    public function __construct(private OnlineBookingPolicyService $policies)
    {
    }

    public function resolve(string $slug): Hotel
    {
        abort_unless(config('booking.public_catalog_enabled', false), 404);
        $id = DB::table('hotel_public_profiles')->where('slug', $slug)->where('publication_ready', true)->value('hotel_id');
        abort_unless($id !== null && in_array((string) $id, array_map('trim', explode(',', (string) config('booking.public_catalog_hotel_ids', ''))), true), 404);
        $hotel = Hotel::findOrFail($id);
        abort_unless(PlatformHotelAccess::state($hotel) === 'active' && $this->policies->current($hotel)['activationRequested'], 404);
        return $hotel;
    }

    public function profile(Hotel $hotel): array
    {
        $row = DB::table('hotel_public_profiles')->where('hotel_id', $hotel->id)->first();
        return [
            'slug' => $row?->slug, 'name' => $row?->public_name, 'description' => $row?->description,
            'address' => $row?->address, 'contactEmail' => $row?->contact_email, 'contactPhone' => $row?->contact_phone,
            'checkInTime' => $row?->check_in_time ?? '14:00', 'checkOutTime' => $row?->check_out_time ?? '12:00',
            'currency' => $hotel->currency ?: 'PHP', 'timeZone' => $hotel->timezone ?: 'Asia/Manila',
            'logoAvailable' => HotelLogo::hash($hotel) !== null, 'bookingEnabled' => false,
        ];
    }

    public function policy(Hotel $hotel): array
    {
        $policy = $this->policies->current($hotel);
        unset($policy['activationRequested'], $policy['notifyStaff']);
        return [...$policy, 'bookingEnabled' => false];
    }

    private function listings(Hotel $hotel)
    {
        return DB::table('room_types as r')->join('room_type_public_profiles as p', 'p.room_type_id', '=', 'r.id')
            ->join('online_booking_public_rates as m', 'm.room_type_id', '=', 'r.id')
            ->join('room_rate_plans as rate', function ($join): void {
                $join->on('rate.id', '=', 'm.rate_plan_id')->on('rate.room_type_id', '=', 'r.id')->on('rate.hotel_id', '=', 'r.hotel_id');
            })
            ->where('r.hotel_id', $hotel->id)->where('p.visible', true)->where('rate.is_active', true)
            ->where('rate.currency', $hotel->currency ?: 'PHP')->whereRaw('p.max_adults + p.max_children <= r.max_occupancy')
            ->select('r.id', 'r.name', 'r.max_occupancy', 'p.description', 'p.amenities', 'p.bed_configuration', 'p.max_adults', 'p.max_children', 'p.display_order', 'p.revision', 'm.rate_plan_id', 'rate.nightly_minor');
    }

    public function rooms(Hotel $hotel): array
    {
        return $this->listings($hotel)->orderBy('p.display_order')->orderBy('r.id')->limit(100)->get()->map(function ($room): array {
            $photos = DB::table('room_type_public_photos')->where('room_type_id', $room->id)->orderBy('position')->orderBy('id')->pluck('id')->map(fn ($id) => (string) $id)->all();
            if ($photos === [] && RoomTypePhoto::hash((int) $room->id) !== null) $photos = ['legacy'];
            return ['id' => (string) $room->id, 'name' => $room->name, 'description' => $room->description,
                'amenities' => json_decode($room->amenities ?? '[]', true, 512, JSON_THROW_ON_ERROR), 'bedConfiguration' => $room->bed_configuration,
                'maxOccupancy' => (int) $room->max_occupancy, 'maxAdults' => (int) $room->max_adults, 'maxChildren' => (int) $room->max_children,
                'photoIds' => $photos, 'coverPhotoId' => $photos[0] ?? null];
        })->all();
    }

    public function photo(Hotel $hotel, int $type, string $photo): ?string
    {
        abort_unless($this->listings($hotel)->where('r.id', $type)->exists(), 404);
        if ($photo === 'legacy') {
            abort_if(DB::table('room_type_public_photos')->where('room_type_id', $type)->exists(), 404);
            $row = DB::table('room_type_photos')->where('room_type_id', $type)->first();
        } else {
            $row = DB::table('room_type_public_photos')->where('room_type_id', $type)->where('id', $photo)->first();
        }
        abort_unless($row !== null, 404);
        return RoomTypePhoto::read($row);
    }

    public static function rules(bool $quote = false): array
    {
        return [
            'checkIn' => ['required', 'date_format:Y-m-d'], 'checkOut' => ['required', 'date_format:Y-m-d', 'after:checkIn'],
            'adults' => ['required', 'integer', 'min:1', 'max:65535'], 'children' => ['required', 'integer', 'min:0', 'max:65535'],
            ...($quote ? ['roomTypeId' => ['required', 'integer', 'min:1'], 'paymentChoice' => ['required', 'in:online,hotel'], 'websitePromoCode' => ['sometimes', 'string', 'regex:/^[A-Za-z0-9_-]{3,32}$/D']] : []),
        ];
    }

    private function stay(Hotel $hotel, array $input, array $policy): StayPeriod
    {
        $stay = new StayPeriod($input['checkIn'], $input['checkOut']);
        $today = now($hotel->timezone ?: 'Asia/Manila')->startOfDay();
        if ($stay->arrival < $today->copy()->addDays($policy['minimumLeadDays'])->toDateString()
            || $stay->arrival > $today->copy()->addDays($policy['maximumLeadDays'])->toDateString()
            || $stay->nights() < max($policy['minimumNights'], (int) config('booking.minimum_nights', 1))
            || $stay->nights() > min($policy['maximumNights'], (int) config('booking.maximum_nights', 31))) {
            throw ValidationException::withMessages(['checkIn' => ['Stay falls outside the online booking date or night limits.']]);
        }
        return $stay;
    }

    private function eligible($query, array $input)
    {
        return $query->where('p.max_adults', '>=', (int) $input['adults'])->where('p.max_children', '>=', (int) $input['children'])
            ->where('r.max_occupancy', '>=', (int) $input['adults'] + (int) $input['children']);
    }

    /** Scope calendar reads to the same published rate and occupancy rules as quotation. */
    public function calendarRoom(Hotel $hotel, array $input): ?object
    {
        return $this->eligible($this->listings($hotel), $input)->where('r.id', $input['roomTypeId'])->first();
    }

    public function availability(Hotel $hotel, array $input): array
    {
        $stay = $this->stay($hotel, $input, $this->policies->current($hotel));
        $rooms = $this->eligible($this->listings($hotel), $input)->orderBy('p.display_order')->orderBy('r.id')->limit(100)->get();
        return ['checkIn' => $stay->arrival, 'checkOut' => $stay->departure, 'adults' => (int) $input['adults'], 'children' => (int) $input['children'],
            'rooms' => $rooms->map(function ($room) use ($hotel, $stay): array {
                $available = app(WebsiteInventoryService::class)->canBook($hotel, (int) $room->id, $stay);
                return ['roomTypeId' => (string) $room->id, 'name' => $room->name, 'available' => $available];
            })->all(), 'advisoryOnly' => true, 'bookingEnabled' => false];
    }

    public function quote(Hotel $hotel, array $input, bool $preview, ?string $reservedHold = null): array
    {
        return DB::transaction(function () use ($hotel, $input, $preview, $reservedHold): array {
            $hotel = PlatformHotelAccess::lock((int) $hotel->id);
            PlatformHotelAccess::requireNewBooking($hotel);
            $policy = $this->policies->current($hotel);
            $stay = $this->stay($hotel, $input, $policy);
            DB::table('room_types')->where('hotel_id', $hotel->id)->where('id', $input['roomTypeId'])->lockForUpdate()->firstOrFail();
            $room = $this->eligible($this->listings($hotel), $input)->where('r.id', $input['roomTypeId'])->first();
            abort_unless($room !== null, 404, 'Room is not available for online quotation.');
            abort_unless(app(WebsiteInventoryService::class)->canBook($hotel, (int) $room->id, $stay, $reservedHold), 409, 'Room is no longer available for online booking for the selected dates.');
            $raw = app(BookingDynamicQuoteService::class)->quote($hotel, (int) $room->id, (int) $room->rate_plan_id, $stay, null, null, $input['websitePromoCode'] ?? null, $reservedHold);
            $terms = $raw['policyTerms'];
            abort_unless($terms !== null, 422, 'Configure a rate-plan booking policy before quoting this room.');
            $tax = app(BookingTaxPreviewService::class)->preview((int) $hotel->id, $raw);
            abort_unless($tax['status'] === 'available', 422, 'An approved tax policy is required for every night.');
            try {
                $plan = (new BookingTaxChargePlan())->build($raw, $tax);
            } catch (\InvalidArgumentException) {
                throw new HttpException(422, 'Tax-inclusive quote is unavailable.');
            }
            $total = $plan['grossMinor'];
            $first = $plan['roomNightCharges'][0]['amountMinor'];
            abort_unless($total > 0 && $total <= 1000000000000 && app(BookingTaxChargeActivation::class)->supported($plan), 422, 'Quote exceeds supported charge limits.');
            $rateAdvance = self::amount($terms['depositKind'], $terms['depositValue'], $raw['roomSubtotalMinor'], $raw['nightlyRates'][0]['amountMinor']);
            $channelAdvance = self::amount($policy['advanceKind'], $policy['advanceValue'], $total, $first);
            $choice = $input['paymentChoice'];
            $online = $choice === 'online';
            abort_if(($policy['paymentMode'] === 'online_required' && ! $online) || ($policy['paymentMode'] === 'pay_at_hotel' && $online), 422, 'Selected payment option is not available.');
            abort_if(! $online && $rateAdvance > 0, 422, 'This rate requires advance payment.');
            $advance = $online ? min($total, max($rateAdvance, $channelAdvance)) : 0;
            $expires = now()->addMinutes(10);
            $quote = ['roomTypeId' => (string) $room->id, 'roomName' => $room->name, 'checkIn' => $stay->arrival, 'checkOut' => $stay->departure,
                'adults' => (int) $input['adults'], 'children' => (int) $input['children'], 'currency' => $raw['currency'],
                'nights' => array_map(fn ($night) => ['date' => $night['date'], 'baseMinor' => $night['baseMinor'], 'taxMinor' => $night['taxMinor'], 'totalMinor' => $night['amountMinor']], $plan['roomNightCharges']),
                'roomBaseMinor' => $plan['netMinor'], 'taxMinor' => $plan['vatMinor'], 'roomTotalMinor' => $total,
                'advanceMinor' => $advance, 'remainingRoomMinor' => $total - $advance, 'securityDepositMinor' => $policy['securityDepositMinor'],
                'dueAtHotelMinor' => $total - $advance + $policy['securityDepositMinor'], 'paymentChoice' => $choice,
                'confirmationMode' => $policy['confirmationMode'], 'policyRevision' => $policy['revision'], 'ratePolicyVersion' => $terms['version'],
                'ratePolicy' => $terms, 'expiresAt' => $expires->toIso8601String(), 'advisoryOnly' => true, 'inventoryHeld' => false,
                'bookingEnabled' => false];
            if (isset($raw['websitePromotion'])) {
                $quote['websitePromoCode'] = $raw['websitePromotion']['code'];
                $quote['websitePromotion'] = $raw['websitePromotion'];
            }
            // Authenticated encrypted token binds the complete quote to tenant, policy,
            // rate and purpose. Preview tokens must never be accepted by a booking writer.
            $quote['quoteToken'] = Crypt::encryptString(json_encode([
                'version' => 1, 'purpose' => $preview ? 'staff_preview' : 'public_quote', 'hotelId' => (string) $hotel->id,
                'ratePlanId' => (string) $room->rate_plan_id, 'roomRevision' => (int) $room->revision,
                'dynamicQuoteToken' => $raw['quoteToken'], 'taxReviewToken' => (new BookingTaxChargePlan())->reviewToken((int) $hotel->id, $raw, $plan),
                'expiresAt' => $expires->getTimestamp(), 'quote' => $quote,
            ], JSON_THROW_ON_ERROR));
            return $quote;
        }, 3);
    }

    public static function amount(string $kind, int $value, int $total, int $first): int
    {
        return match ($kind) {
            'none', 'rate_plan' => 0, 'fixed' => min($total, $value), 'first_night' => $first, 'full' => $total,
            'percent' => intdiv($total, 10000) * $value + intdiv(($total % 10000) * $value + 5000, 10000),
            default => throw new HttpException(422, 'Unsupported advance rule.'),
        };
    }
}

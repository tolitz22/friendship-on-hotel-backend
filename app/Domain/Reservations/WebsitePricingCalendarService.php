<?php

declare(strict_types=1);

namespace App\Domain\Reservations;

use App\Models\Hotel;
use App\Services\Finance\BookingTaxChargeActivation;
use App\Services\Finance\BookingTaxChargePlan;
use App\Services\Finance\BookingTaxPreviewService;
use App\Services\PlatformHotelAccess;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/** Bounded, advisory calendar read. Never generates quote tokens or creates holds. */
final class WebsitePricingCalendarService
{
    public function __construct(
        private PublicBookingCatalogService $catalog,
        private OnlineBookingPolicyService $policies,
        private WebsiteInventoryService $inventory,
        private SeasonalRateService $rates,
        private WebsitePromotionService $promotions,
        private BookingTaxPreviewService $tax,
    ) {}

    private function gross(array $quote, iterable $taxPolicies): ?array
    {
        // Same supported charge limits as the actual public quote.
        if ($quote['currency'] !== 'PHP' || $quote['roomSubtotalMinor'] <= 0
            || $quote['roomSubtotalMinor'] > 1000000000000) return null;
        try {
            $preview = $this->tax->calculateRates($quote['nightlyRates'], $taxPolicies);
            if ($preview['status'] !== 'available') return null;
            $plan = (new BookingTaxChargePlan())->build($quote, $preview);
            if ($plan['grossMinor'] <= 0 || $plan['grossMinor'] > 1000000000000
                || !app(BookingTaxChargeActivation::class)->supported($plan)) return null;
            return ['stayTotalMinor' => $plan['grossMinor'], 'firstNightMinor' => $plan['roomNightCharges'][0]['amountMinor']];
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    public function calendar(Hotel $hotel, array $input): array
    {
        PlatformHotelAccess::requireNewBooking($hotel);
        $room = $this->catalog->calendarRoom($hotel, $input);
        abort_unless($room !== null, 404, 'Room is unavailable for the selected occupancy.');
        $type = (int) $room->id;
        $plan = (int) $room->rate_plan_id;
        $zone = $hotel->timezone ?: 'Asia/Manila';
        $local = now($zone);
        $policy = $this->policies->current($hotel);
        $from = CarbonImmutable::parse($input['from'], $zone)->startOfDay();
        $to = CarbonImmutable::parse($input['to'], $zone)->startOfDay();
        $length = (int) $input['nights'];
        $lastDeparture = $to->addDays($length)->toDateString();
        $lastNight = $to->addDays($length - 1)->toDateString();
        // One preloaded range, including the final departure restriction.
        $inventory = collect($this->inventory->calendar($hotel, $type, $input['from'], $lastDeparture)['days'])->keyBy('date');
        $rules = $this->rates->rules($hotel, $plan)->whereNull('retired_at')
            ->where('starts_on', '<=', $lastNight)->where('ends_on', '>=', $input['from'])->get();
        $dates = [];
        for ($day = $from; $day->toDateString() <= $lastNight; $day = $day->addDay()) $dates[] = $day->toDateString();
        $nightly = collect($this->rates->nightlyRates($dates, (int) $room->nightly_minor, $rules))->keyBy('date');
        $taxPolicies = DB::table('financial_tax_policies')->where('hotel_id', $hotel->id)->where('status', 'approved')
            ->where('effective_from', '<=', $lastNight)->where(fn ($q) => $q->whereNull('effective_until')
                ->orWhere('effective_until', '>=', $input['from']))->get()->all();
        $terms = DB::table('rate_booking_policies')->where('hotel_id', $hotel->id)->where('rate_plan_id', $plan)->orderByDesc('version')->first();
        $code = isset($input['websitePromoCode']) ? strtoupper($input['websitePromoCode']) : null;
        $offer = $code === null ? null : $this->promotions->calendarOffer($hotel, $code);
        $currency = $hotel->currency ?: 'PHP';
        $minArrival = $local->copy()->addDays($policy['minimumLeadDays'])->toDateString();
        $maxArrival = $local->copy()->addDays($policy['maximumLeadDays'])->toDateString();
        $days = [];
        for ($arrival = $from; $arrival->lte($to); $arrival = $arrival->addDay()) {
            $date = $arrival->toDateString();
            $departure = $arrival->addDays($length)->toDateString();
            $stay = new StayPeriod($date, $departure);
            $stock = $stayRates = [];
            for ($i = 0; $i < $length; $i++) {
                $night = $arrival->addDays($i)->toDateString();
                $stock[] = $inventory->get($night);
                $stayRates[] = $nightly->get($night);
            }
            $allowed = $date >= $minArrival && $date <= $maxArrival
                && $length >= max($policy['minimumNights'], (int) config('booking.minimum_nights', 1))
                && $length <= min($policy['maximumNights'], (int) config('booking.maximum_nights', 31))
                && $this->inventory->allowsItinerary($stay, $stock, $inventory->get($departure), $local);
            $regular = $promotional = null;
            if ($allowed && $terms !== null) {
                $quote = ['currency' => $currency, 'nightlyRates' => $stayRates,
                    'roomSubtotalMinor' => array_sum(array_column($stayRates, 'amountMinor'))];
                $regular = $this->gross($quote, $taxPolicies);
                // A pay-at-hotel-only property cannot quote a rate that requires advance.
                if ($regular !== null && $policy['paymentMode'] === 'pay_at_hotel'
                    && PublicBookingCatalogService::amount($terms->deposit_kind, (int) $terms->deposit_value,
                        $quote['roomSubtotalMinor'], $stayRates[0]['amountMinor']) > 0) $regular = null;
                if ($offer !== null) {
                    try {
                        $discounted = $this->promotions->discountQuote($offer, $type, $stay, $quote);
                        $promotional = $this->gross($discounted, $taxPolicies);
                        if ($promotional !== null && $policy['paymentMode'] === 'pay_at_hotel'
                            && PublicBookingCatalogService::amount($terms->deposit_kind, (int) $terms->deposit_value,
                                $discounted['roomSubtotalMinor'], $discounted['nightlyRates'][0]['amountMinor']) > 0) $promotional = null;
                    } catch (ValidationException) {
                        // Generic ineligibility; never disclose remaining promotion capacity.
                    }
                }
            }
            $chosen = $promotional ?? $regular;
            $days[] = ['date' => $date, 'checkOut' => $departure, 'available' => $chosen !== null,
                'status' => !$allowed ? 'unavailable' : ($chosen === null ? 'price_unavailable' : 'available'),
                'regularStayTotalMinor' => $regular['stayTotalMinor'] ?? null,
                'promotionalStayTotalMinor' => $promotional['stayTotalMinor'] ?? null,
                'stayTotalMinor' => $chosen['stayTotalMinor'] ?? null,
                'firstNightMinor' => $chosen['firstNightMinor'] ?? null,
                'promotionApplied' => $promotional !== null];
        }
        return ['roomTypeId' => (string) $type, 'roomName' => $room->name, 'currency' => $currency,
            'timeZone' => $zone, 'hotelToday' => $local->toDateString(),
            'from' => $input['from'], 'to' => $input['to'], 'nights' => $length,
            'adults' => (int) $input['adults'], 'children' => (int) $input['children'],
            'promotionRequested' => $code !== null, 'days' => $days,
            'advisoryOnly' => true, 'inventoryHeld' => false];
    }
}

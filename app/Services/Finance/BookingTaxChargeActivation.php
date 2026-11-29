<?php

declare(strict_types=1);

namespace App\Services\Finance;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final class BookingTaxChargeActivation
{
    public function requested(int $hotelId): bool
    {
        return self::allowed($hotelId, (bool) config('booking.tax_charge_writes_enabled', false),
            (string) config('booking.tax_charge_hotel_ids', ''));
    }

    public static function allowed(int $hotelId, bool $enabled, string $ids): bool
    {
        return $enabled && $hotelId > 0 && in_array((string) $hotelId,
            array_map('trim', explode(',', $ids)), true);
    }

    public function ready(): bool
    {
        return (bool) config('financial_accounting.enable_live_folio_tax', false)
            && Schema::hasTable('folio_night_tax_charge_evidence')
            && Schema::hasTable('booking_tax_snapshots');
    }

    public function describe(int $hotelId, array $quote, array $preview): array
    {
        $requested = $this->requested($hotelId);
        $result = ['activationStatus' => $requested ? 'blocked' : 'staged',
            'writesEnabled' => false, 'requiresReview' => $requested];
        try {
            $planner = new BookingTaxChargePlan();
            $plan = $planner->build($quote, $preview);
            $result['reviewToken'] = $planner->reviewToken($hotelId, $quote, $plan);
            $result['plan'] = $plan;
            if ($requested && $this->ready() && $this->supported($plan)) {
                $result['activationStatus'] = 'active';
                $result['writesEnabled'] = true;
            }
        } catch (InvalidArgumentException $e) {
            $result['activationStatus'] = 'blocked';
        }
        return $result;
    }

    public function supported(array $plan): bool
    {
        // The existing assessment workflow cannot recognize zero-value or
        // out-of-range folio entries.
        foreach ($plan['roomNightCharges'] as $night) {
            if ($night['amountMinor'] < 1 || $night['amountMinor'] > 1000000000000) return false;
        }
        return true;
    }

    public function reviewedPlan(int $hotelId, ?array $quote, ?string $token): ?array
    {
        if (!$this->requested($hotelId)) {
            if ($token !== null) {
                throw ValidationException::withMessages(['taxReviewToken' => 'Tax charging is no longer active. Review the booking again.']);
            }
            return null;
        }
        if (!$this->ready() || $quote === null || $token === null) {
            throw ValidationException::withMessages(['taxReviewToken' => 'Tax charge readiness or reviewed priced quote is missing.']);
        }
        // Serialize with tax policy approval. This lock lasts until the
        // outer booking transaction commits.
        $clock = DB::table('financial_business_clocks')->where('hotel_id', $hotelId)->lockForUpdate()->first();
        if ($clock === null || $clock->status !== 'open') {
            throw ValidationException::withMessages(['taxReviewToken' => 'An open financial clock is required.']);
        }
        $preview = app(BookingTaxPreviewService::class)->preview($hotelId, $quote);
        $planner = new BookingTaxChargePlan();
        try {
            $plan = $planner->build($quote, $preview);
            if (!$this->supported($plan)) throw new InvalidArgumentException('Unsupported gross room-night amount.');
            $planner->assertReviewed($hotelId, $quote, $plan, $token);
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['taxReviewToken' => $e->getMessage()]);
        }
        return ['plan' => $plan, 'preview' => $preview];
    }

    public function record(int $hotelId, int $bookingId, int $folioId, int $entryId, array $night, string $token): void
    {
        DB::table('folio_night_tax_charge_evidence')->insert([
            'hotel_id' => $hotelId, 'reservation_record_id' => $bookingId,
            'folio_id' => $folioId, 'folio_entry_id' => $entryId,
            'tax_policy_id' => (int) $night['policyId'], 'stay_date' => $night['date'],
            'classification' => $night['classification'], 'price_mode' => $night['priceMode'],
            'rate_bps' => $night['rateBps'], 'entered_minor' => $night['enteredMinor'],
            'base_minor' => $night['baseMinor'], 'tax_minor' => $night['taxMinor'],
            'gross_minor' => $night['amountMinor'], 'review_token' => $token, 'created_at' => now(),
        ]);
    }
}

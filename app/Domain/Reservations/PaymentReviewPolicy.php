<?php

declare(strict_types=1);

namespace App\Domain\Reservations;

use App\Models\Hotel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Routine bank receipts can be confirmed by one authorized hotel administrator. */
final class PaymentReviewPolicy
{
    public static function requiresIndependentReview(Hotel $hotel, int $bookingId): bool
    {
        // Fail closed during rolling deployments or on legacy schemas.
        if (!Schema::hasColumn('hotels', 'require_independent_payment_review')) {
            return true;
        }

        $setting = DB::table('hotels')->where('id', $hotel->id)
            ->value('require_independent_payment_review');
        if ($setting === null || (bool) $setting) {
            return true;
        }

        // No-show, cancelled, checked-out and other exceptional financial
        // workflows retain their original independent review requirements.
        return !DB::table('reservation_records')->where('hotel_id', $hotel->id)
            ->where('id', $bookingId)->whereIn('lifecycle_state', ['confirmed', 'checked_in'])->exists();
    }
}

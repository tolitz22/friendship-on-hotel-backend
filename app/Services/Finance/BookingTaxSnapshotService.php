<?php

declare(strict_types=1);

namespace App\Services\Finance;

use Illuminate\Support\Facades\DB;

final class BookingTaxSnapshotService
{
    /**
     * Called only when a new priced reservation is created, inside the same
     * booking transaction. No update or recalculation of an existing snapshot.
     */
    public function capture(int $hotelId, int $bookingId, int $actorId, array $quote, ?array $preview = null, bool $chargesRecorded = false): void
    {
        $preview ??= app(BookingTaxPreviewService::class)->preview($hotelId, $quote);
        $snapshot = $this->payload($quote, $preview);
        if ($chargesRecorded) $snapshot['chargeStatus'] = 'gross_recorded';
        DB::table('booking_tax_snapshots')->insert([
            'hotel_id' => $hotelId,
            'reservation_record_id' => $bookingId,
            'created_by' => $actorId,
            'currency' => $quote['currency'],
            'status' => $preview['status'],
            'snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR),
            'created_at' => now(),
        ]);
    }

    public function payload(array $quote, array $preview): array
    {
        $rates = $quote['nightlyRates'] ?? array_map(
            fn ($date) => ['date' => $date, 'amountMinor' => $quote['nightlyMinor']],
            $quote['nights'] ?? []
        );
        return [
            'version' => 1,
            'scope' => 'original_booking',
            'postingStatus' => 'not_posted',
            'currency' => $quote['currency'],
            'ratePlanId' => (string) $quote['ratePlanId'],
            'originalRoomSubtotalMinor' => (int) $quote['roomSubtotalMinor'],
            'originalNightlyRates' => array_map(fn ($rate) => [
                'date' => $rate['date'], 'amountMinor' => (int) $rate['amountMinor'],
            ], $rates),
            'taxEstimate' => $preview,
        ];
    }

    public function find(int $hotelId, int $bookingId): ?array
    {
        $record = DB::table('booking_tax_snapshots')->where('hotel_id', $hotelId)
            ->where('reservation_record_id', $bookingId)->first();
        if ($record === null) return null;
        return [
            'status' => $record->status,
            'capturedAt' => $record->created_at,
            'snapshot' => json_decode($record->snapshot, true, 512, JSON_THROW_ON_ERROR),
        ];
    }
}

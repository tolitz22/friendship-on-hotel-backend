<?php

declare(strict_types=1);

namespace App\Domain\Reservations;

use App\Models\Hotel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** Operational departure is not an independently verified settlement. */
final class ConsolidatedCheckoutPolicy
{
    public function requirePaid(Hotel $hotel, int $bookingId): void
    {
        $statement = app(FolioSettlementService::class)->statement($hotel, $bookingId);
        if ($statement['signed']) {
            abort_unless($statement['signedSnapshotIntegrity'] && $statement['canSignOff'], 409, 'Signed room bill needs reconciliation.');
            return;
        }
        $confirmed = 0;
        foreach ($statement['payments'] as $payment) {
            if ($payment['status'] === 'voided') continue;
            abort_unless($payment['status'] === 'staff_confirmed' && $payment['verificationStatus'] !== 'rejected', 409,
                'A room payment is pending or rejected. Review the booking bill.');
            $confirmed += (int) $payment['amountMinor'];
        }
        $net = (int) $statement['netRecordedChargesMinor'];
        abort_unless($net >= 0 && $confirmed === $net, 409, 'All linked room balances must be paid exactly before checkout.');
        if ($statement['canSignOff']) return;
        abort_if(PaymentReviewPolicy::requiresIndependentReview($hotel, $bookingId), 409, 'This booking requires reviewed financial settlement.');
        abort_if($statement['refunds'] !== [], 409, 'Resolve refund obligations before checkout.');
        $blockers = array_values(array_diff($statement['blockers'], [
            'Unverified or rejected payment evidence remains.',
            'Verified payment allocations do not equal recorded charges.',
            'Unallocated verified deposit remains; apply it or review a documented refund.',
        ]));
        if ($blockers !== []) throw new HttpException(409, $blockers[0]);
    }

    /**
     * Verify a shift-free cash payment against the original shared receipt,
     * including every allocation, not just a status label or review note.
     */
    public function shiftlessEvidence(Hotel $hotel, int $bookingId, array $payment): ?array
    {
        if (!Schema::hasTable('consolidated_payment_receipts')) return null;
        $rows = DB::table('consolidated_payment_receipts')->where('hotel_id', $hotel->id)
            ->where('method', 'cash')->orderBy('id')->cursor();
        foreach ($rows as $row) {
            $receipt = json_decode($row->receipt_snapshot, true);
            if (!is_array($receipt) || ($receipt['cashCustody'] ?? null) !== 'staff_attested_no_drawer'
                || ($receipt['shiftId'] ?? null) !== null) continue;
            $parts = $receipt['roomPayments'] ?? [];
            $matching = array_values(array_filter($parts, fn ($p) => ($p['paymentId'] ?? null) === $payment['id']));
            if ($matching === []) continue;
            abort_unless(count($matching) === 1 && ($receipt['hotelId'] ?? null) === (string) $hotel->id
                && ($receipt['receiptId'] ?? null) === (string) $row->id
                && ($receipt['reference'] ?? null) === $row->reference
                && ($receipt['currency'] ?? null) === $row->currency
                && ($receipt['method'] ?? null) === 'cash'
                && ($receipt['amountMinor'] ?? null) === (int) $row->amount_minor
                && array_sum(array_column($parts, 'amountMinor')) === (int) $row->amount_minor
                && count(array_unique(array_column($parts, 'paymentId'))) === count($parts), 409, 'Consolidated cash receipt needs reconciliation.');
            foreach ($parts as $part) {
                $stored = DB::table('folio_payment_records as p')
                    ->join('reservation_folios as f', fn ($j) => $j->on('f.id', '=', 'p.folio_id')->on('f.hotel_id', '=', 'p.hotel_id'))
                    ->where('p.hotel_id', $hotel->id)->where('p.id', $part['paymentId'])
                    ->first(['p.*', 'f.reservation_record_id', 'f.currency']);
                abort_unless($stored && $stored->method === 'cash'
                    && (int) $stored->recorded_by === (int) $row->actor_id
                    && (string) $stored->reservation_record_id === $part['bookingId']
                    && (string) $stored->folio_id === $part['folioId']
                    && $stored->currency === $row->currency
                    && $stored->reference === $part['internalReference']
                    && (int) $stored->amount_minor === $part['amountMinor'], 409, 'Consolidated cash allocation needs reconciliation.');
            }
            $part = $matching[0];
            abort_unless($part['bookingId'] === (string) $bookingId && $part['amountMinor'] === $payment['amountMinor']
                && $payment['method'] === 'cash' && $payment['status'] === 'staff_confirmed'
                && $payment['verificationStatus'] !== 'rejected', 409, 'Shift-free cash payment needs reconciliation.');
            return ['paymentId' => $payment['id'], 'consolidatedReceiptId' => (string) $row->id,
                'cashierShiftId' => null, 'cashAmountMinor' => $part['amountMinor'],
                'cashTenderedMinor' => null, 'changeGivenMinor' => null, 'netReceiptMinor' => $part['amountMinor'],
                'cashCustody' => 'staff_attested_no_drawer'];
        }
        return null;
    }
}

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
    public function requirePaid(Hotel $hotel, int $bookingId, ?array $statement = null): void
    {
        $statement ??= app(FolioSettlementService::class)->statement($hotel, $bookingId);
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
        abort_if(config('financial_accounting.enable_live_folio_tax', false), 409, 'Live tax accounts require reviewed settlement.');
        foreach ($statement['payments'] as $payment) {
            if ($payment['status'] === 'voided') continue;
            abort_unless(in_array($payment['method'], ['cash', 'bank_transfer'], true), 409, 'Gateway receipts require reviewed settlement.');
            if ($payment['method'] !== 'cash') continue;
            $drawer = DB::table('cashier_shift_receipts as r')
                ->join('cashier_shifts as s', fn ($j) => $j->on('s.id', '=', 'r.shift_id')->on('s.hotel_id', '=', 'r.hotel_id'))
                ->where('r.hotel_id', $hotel->id)->where('r.reservation_record_id', $bookingId)
                ->where('r.payment_id', $payment['id'])->first(['r.*', 's.status as shift_status']);
            if ($drawer === null) {
                abort_unless($this->shiftlessEvidence($hotel, $bookingId, $payment) !== null, 409, 'Cash receipt evidence is missing.');
            } else {
                abort_unless(in_array($drawer->shift_status, ['open', 'submitted', 'reconciled'], true)
                    && (int) $drawer->amount_minor === $payment['amountMinor'], 409, 'Cash drawer receipt needs reconciliation.');
            }
        }
        $blockers = array_values(array_diff($statement['blockers'], [
            'Unverified or rejected payment evidence remains.',
            'Verified payment allocations do not equal recorded charges.',
            'Unallocated verified deposit remains; apply it or review a documented refund.',
        ]));
        if ($blockers !== []) throw new HttpException(409, $blockers[0]);
    }

    public function readiness(Hotel $hotel, int $bookingId, ?array $statement = null): array
    {
        try {
            $this->requirePaid($hotel, $bookingId, $statement);
            return ['eligible' => true, 'reason' => null];
        } catch (HttpException $exception) {
            return ['eligible' => false, 'reason' => $exception->getMessage()];
        }
    }

    public function hasConsolidatedCollection(Hotel $hotel, int $bookingId): bool
    {
        if (!Schema::hasTable('consolidated_payment_receipts')) return false;
        $group = DB::table('group_reservation_members')->where('hotel_id', $hotel->id)
            ->where('reservation_record_id', $bookingId)->value('group_reservation_id');
        $ids = $group === null ? [$bookingId] : DB::table('group_reservation_members')
            ->where('hotel_id', $hotel->id)->where('group_reservation_id', $group)->pluck('reservation_record_id')->all();
        return DB::table('consolidated_payment_receipts')->where('hotel_id', $hotel->id)
            ->whereIn('booking_id', $ids)->exists();
    }

    /** Keep operational evidence separate from immutable financial sign-off. */
    public function recordOperationalCheckout(Hotel $hotel, int $bookingId, int $actor): void
    {
        $this->requirePaid($hotel, $bookingId);
        $statement = app(FolioSettlementService::class)->statement($hotel, $bookingId);
        $snapshot = json_encode([
            'bookingId' => (string) $bookingId, 'folioId' => $statement['folioId'],
            'currency' => $statement['currency'], 'netRecordedChargesMinor' => $statement['netRecordedChargesMinor'],
            'payments' => $statement['payments'], 'allocations' => $statement['allocations'],
            'refunds' => $statement['refunds'], 'signed' => $statement['signed'],
        ], JSON_THROW_ON_ERROR);
        DB::table('consolidated_checkout_audits')->insert([
            'hotel_id' => $hotel->id, 'reservation_record_id' => $bookingId,
            'performed_by' => $actor, 'snapshot' => $snapshot, 'snapshot_sha256' => hash('sha256', $snapshot),
            'created_at' => now(),
        ]);
    }

    /**
     * Verify a shift-free cash payment against the original shared receipt,
     * including every allocation, not just a status label or review note.
     */
    public function shiftlessEvidence(Hotel $hotel, int $bookingId, array $payment): ?array
    {
        if (!Schema::hasTable('consolidated_payment_receipts')) return null;
        $group = DB::table('group_reservation_members')->where('hotel_id', $hotel->id)
            ->where('reservation_record_id', $bookingId)->value('group_reservation_id');
        $ids = $group === null ? [$bookingId] : DB::table('group_reservation_members')->where('hotel_id', $hotel->id)
            ->where('group_reservation_id', $group)->pluck('reservation_record_id')->all();
        $rows = DB::table('consolidated_payment_receipts')->where('hotel_id', $hotel->id)
            ->whereIn('booking_id', $ids)->where('method', 'cash')->orderBy('id')->get();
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

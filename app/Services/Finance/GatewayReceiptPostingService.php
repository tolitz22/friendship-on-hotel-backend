<?php

declare(strict_types=1);

namespace App\Services\Finance;

use App\Domain\Reservations\FolioAccountingService;
use App\Models\Hotel;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Internal consumer of durable, independently retrieved LIVE payment evidence.
 * No HTTP input can populate that evidence table. A live merchant adapter must
 * be implemented and accepted separately; sandbox events are never copied.
 */
final class GatewayReceiptPostingService
{
    public function merchant(Hotel $hotel): ?string
    {
        $matches = [];
        $merchantIds = [];
        foreach (explode(',', (string) config('online_payments.live_merchant_map', '')) as $item) {
            $parts = explode(':', trim($item), 2);
            if (count($parts) !== 2 || !preg_match('/^[1-9][0-9]*$/D', $parts[0])
                || !preg_match('/^[a-zA-Z0-9_-]{3,120}$/D', $parts[1])
                || isset($matches[$parts[0]]) || isset($merchantIds[$parts[1]])) return null;
            $matches[$parts[0]] = $parts[1];
            $merchantIds[$parts[1]] = true;
        }
        return $matches[(string) $hotel->id] ?? null;
    }

    public function lockVerifiedReceipt(Hotel $hotel, object $hold, array $snapshot): object
    {
        abort_unless(DB::transactionLevel() > 0 && config('online_payments.live_conversion_enabled', false)
            && config('financial_accounting.enable_verified_settlement', false), 409, 'Live gateway conversion is disabled.');
        $merchant = $this->merchant($hotel);
        abort_unless($merchant !== null && (int) $hold->hotel_id === (int) $hotel->id, 409, 'Live gateway merchant is not configured.');
        $row = DB::table('online_booking_live_receipts')->where('hotel_id', $hotel->id)->where('hold_id', $hold->id)->lockForUpdate()->first();
        abort_unless($row !== null && $row->mode === 'live' && $row->status === 'verified'
            && $row->merchant_id === $merchant && $row->currency === 'PHP'
            && $row->reservation_record_id === null && $row->folio_payment_record_id === null
            && $row->receipt_journal_id === null && $row->deposit_journal_id === null
            && preg_match('/^cs_[A-Za-z0-9]+$/D', $row->provider_session_id)
            && preg_match('/^pay_[A-Za-z0-9]+$/D', $row->provider_payment_id)
            && preg_match('/^[a-f0-9]{64}$/D', $row->evidence_sha256), 409, 'Verified live payment evidence is required.');
        // Even a misconfigured live receipt cannot reuse a known sandbox session/payment.
        abort_if(DB::table('online_booking_payments')->where(function ($query) use ($row): void {
            $query->where('hold_id', $row->hold_id)->orWhere('provider_payment_id', $row->provider_payment_id)
                ->orWhere('provider_session_id', $row->provider_session_id);
        })->exists(), 409, 'Sandbox checkout evidence cannot fund a live reservation.');
        abort_unless(\App\Domain\Reservations\GatewayProviderIdentity::claim('session',$row->provider_session_id,'single_live',$hold->id,(int)$hotel->id)
            && \App\Domain\Reservations\GatewayProviderIdentity::claim('payment',$row->provider_payment_id,'single_live',$hold->id,(int)$hotel->id),409,'Gateway identity already claimed.');
        LiveGatewayExceptionService::assertReceiptClear($hotel, $row->provider_payment_id);
        $quote = $snapshot['quote'];
        abort_unless(($snapshot['purpose'] ?? null) === 'public_quote' && ($snapshot['hotelId'] ?? null) === (string) $hotel->id
            && $quote['paymentChoice'] === 'online' && $quote['currency'] === 'PHP'
            && is_int($quote['advanceMinor']) && $quote['advanceMinor'] === (int) $row->gross_minor
            && $quote['advanceMinor'] > 0 && $quote['advanceMinor'] <= $quote['roomTotalMinor'], 409, 'Live payment does not match the reviewed quote.');
        try { GatewayAccountingPlan::validate((int) $row->gross_minor, (int) $row->fee_minor, (int) $row->net_minor); }
        catch (InvalidArgumentException) { abort(409, 'Gateway gross, fee and net do not reconcile.'); }
        $zone = config('app.timezone', 'UTC');
        $paid = CarbonImmutable::parse($row->provider_paid_at, $zone);
        $verified = CarbonImmutable::parse($row->verified_at, $zone);
        abort_unless($hold->status === 'held' && CarbonImmutable::parse($hold->expires_at, $zone)->isFuture()
            && $paid->greaterThanOrEqualTo(CarbonImmutable::parse($hold->created_at, $zone))
            && $paid->lessThan(CarbonImmutable::parse($hold->expires_at, $zone))
            && $verified->greaterThanOrEqualTo($paid) && !$verified->isFuture(), 409, 'Expired or invalid payment timing requires finance review.');
        return $row;
    }

    public function postForBooking(Hotel $hotel, object $hold, array $snapshot, object $receipt, int $bookingId, int $actor): void
    {
        abort_unless(DB::transactionLevel() > 0, 409, 'Atomic reservation transaction required.');
        // The reservation service retains hotel/type/hold locks and has temporarily
        // removed this hold from inventory in its outer transaction.
        $stored = DB::table('online_booking_live_receipts')->where('hotel_id', $hotel->id)->where('hold_id', $hold->id)->lockForUpdate()->first();
        abort_unless($stored !== null && $stored->status === 'verified' && $stored->mode === 'live'
            && $stored->provider_payment_id === $receipt->provider_payment_id && $stored->evidence_sha256 === $receipt->evidence_sha256
            && config('online_payments.live_conversion_enabled', false)
            && config('financial_accounting.enable_verified_settlement', false)
            && $this->merchant($hotel) === $stored->merchant_id, 409, 'Live receipt changed or conversion disabled.');
        abort_unless(DB::table('online_booking_holds')->where('hotel_id', $hotel->id)->where('id', $hold->id)->where('status', 'converting')->exists(), 409);
        $booking = DB::table('reservation_records')->where('hotel_id', $hotel->id)->where('id', $bookingId)->where('booking_source', 'website')
            ->where('lifecycle_state', 'confirmed')->where('room_type_id', $hold->room_type_id)
            ->where('check_in', $hold->check_in)->where('check_out', $hold->check_out)->first();
        abort_unless($booking !== null, 409, 'Website reservation does not match hold.');
        $clock = DB::table('financial_business_clocks')->where('hotel_id', $hotel->id)->lockForUpdate()->first();
        $date = CarbonImmutable::parse($stored->provider_paid_at, config('app.timezone', 'UTC'))->setTimezone($hotel->timezone ?: 'Asia/Manila')->toDateString();
        abort_unless($clock !== null && $clock->status === 'open' && $clock->business_date === $date, 409, 'Historical or closed-date gateway receipt requires reviewed reconciliation.');
        $folio = app(FolioAccountingService::class)->findFolio($hotel, $bookingId, true);
        $guard = app(TaxAwareDispositionGuard::class);
        abort_unless($guard->applies($folio) && $folio->currency === 'PHP', 409, 'Reviewed gross folio required.');
        $guard->assertIntact($folio);
        $summary = app(FolioAccountingService::class)->summaryFor($folio);
        $gross = (int) $stored->gross_minor;
        abort_unless($summary['netRecordedChargesMinor'] === $snapshot['quote']['roomTotalMinor']
            && $gross === $snapshot['quote']['advanceMinor']
            && !DB::table('folio_payment_records')->where('hotel_id', $hotel->id)->where('folio_id', $folio->id)->exists(), 409, 'Folio balance or receipt changed.');
        $key = 'gateway-'.$hold->id;
        $payment = DB::table('folio_payment_records')->insertGetId([
            'hotel_id' => $hotel->id, 'folio_id' => $folio->id, 'request_key' => $key,
            'payload_sha256' => hash('sha256', json_encode([$bookingId, $stored->provider_payment_id, $gross], JSON_THROW_ON_ERROR)),
            'method' => 'paymongo', 'reference' => $stored->provider_payment_id, 'amount_minor' => $gross,
            'status' => 'staff_confirmed', 'recorded_by' => $actor, 'review_note' => 'Independently retrieved live provider receipt',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('folio_settlement_verifications')->insert([
            'hotel_id' => $hotel->id, 'folio_id' => $folio->id, 'payment_record_id' => $payment,
            'evidence_kind' => 'gateway_receipt', 'evidence_reference' => $stored->provider_payment_id,
            'status' => 'verified', 'prepared_by' => $actor, 'reviewed_by' => null,
            'review_note' => 'Machine-verified provider evidence, not a staff bank statement',
            'reviewed_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $journal = app(FinancialJournalPostingService::class);
        $lines = static fn (array $plan): array => array_map(fn ($line) => [
            'account_code' => $line['accountCode'], 'debit_minor' => $line['debitMinor'], 'credit_minor' => $line['creditMinor'],
        ], $plan);
        $receiptJournal = $journal->post((int) $hotel->id, $key.'-receipt', 'gateway_receipt', 'gateway-payment-'.$payment,
            'Verified live gateway receipt', $lines(GatewayAccountingPlan::receipt($gross, (int) $stored->fee_minor, (int) $stored->net_minor)), $actor);
        $depositJournal = $journal->post((int) $hotel->id, $key.'-deposit', 'gateway_guest_deposit', 'gateway-payment-'.$payment,
            'Gateway receipt assigned to guest deposit', $lines(GatewayAccountingPlan::allocate($gross, $snapshot['quote']['roomTotalMinor'])['lines']), $actor);
        // Deposit remains a liability until the dedicated AR application flow is
        // accepted. No ordinary settlement allocation or cash receipt is written.
        $updated = DB::table('online_booking_live_receipts')->where('hotel_id', $hotel->id)->where('hold_id', $hold->id)->where('status', 'verified')->update([
            'status' => 'converted', 'reservation_record_id' => $bookingId, 'folio_payment_record_id' => $payment,
            'receipt_journal_id' => $receiptJournal, 'deposit_journal_id' => $depositJournal, 'updated_at' => now(),
        ]);
        abort_unless($updated === 1, 409, 'Receipt already consumed.');
    }
}

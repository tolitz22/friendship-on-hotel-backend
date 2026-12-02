<?php

declare(strict_types=1);

namespace App\Services\Finance;

use App\Domain\Reservations\ActiveFolioEntryScope;
use App\Domain\Reservations\FolioAccountingService;
use App\Models\Hotel;
use App\Services\PlatformHotelAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/** Apply existing gateway deposit liability to independently approved room-night AR. */
final class GatewayDepositApplicationService
{
    private function lines(array $plan): array
    {
        return array_map(fn (array $line): array => ['account_code'=>$line['accountCode'],
            'debit_minor'=>$line['debitMinor'],'credit_minor'=>$line['creditMinor']], $plan);
    }

    private function applicationLines(int $amount): array
    {
        return [
            ['account_code'=>'guest_deposit_liability','debit_minor'=>$amount,'credit_minor'=>0],
            ['account_code'=>'AR','debit_minor'=>0,'credit_minor'=>$amount],
        ];
    }

    public function journal(int $hotelId, mixed $id, string $type, string $ref, array $expected): void
    {
        $query = DB::table('financial_posting_journals')->where('hotel_id',$hotelId);
        $rows = (clone $query)->where('source_type',$type)->where('source_reference',$ref)->get();
        abort_unless($id !== null && $rows->count() === 1 && (int)$rows[0]->id === (int)$id
            && $rows[0]->currency === 'PHP' && $rows[0]->reverses_journal_id === null
            && !(clone $query)->where('reverses_journal_id',$id)->exists(),409,'Gateway journal identity or reversal mismatch.');
        $actual=DB::table('financial_posting_lines')->where('journal_id',$id)->orderBy('line_number')->get()
            ->map(fn ($l)=>['account_code'=>$l->account_code,'debit_minor'=>(int)$l->debit_minor,'credit_minor'=>(int)$l->credit_minor])->all();
        abort_unless($actual === $expected,409,'Gateway journal amounts mismatch.');
    }

    public function verifiedConvertedReceipt(Hotel $hotel, object $folio, object $payment): object
    {
        $receipt=DB::table('online_booking_live_receipts')->where('hotel_id',$hotel->id)
            ->where('folio_payment_record_id',$payment->id)->first();
        if ($receipt === null && Schema::hasTable('multi_room_live_allocations')) {
            return app(MultiRoomDepositIntegrity::class)->forPayment($hotel,$folio,$payment);
        }
        abort_unless($receipt !== null && $receipt->status === 'converted' && $receipt->mode === 'live'
            && $receipt->currency === 'PHP' && $folio->currency === 'PHP'
            && (int)$receipt->reservation_record_id === (int)$folio->reservation_record_id
            && $payment->status === 'staff_confirmed' && $payment->method === 'paymongo'
            && $payment->reference === $receipt->provider_payment_id && (int)$receipt->gross_minor === (int)$payment->amount_minor
            && DB::table('folio_settlement_verifications')->where('hotel_id',$hotel->id)->where('folio_id',$folio->id)
                ->where('payment_record_id',$payment->id)->where('evidence_kind','gateway_receipt')
                ->where('evidence_reference',$receipt->provider_payment_id)->where('status','verified')->exists(),409,'Verified converted gateway receipt required.');
        $hold=DB::table('online_booking_holds')->where('hotel_id',$hotel->id)->where('id',$receipt->hold_id)->first();
        abort_unless($hold !== null && $hold->status === 'converted',409,'Converted hold missing.');
        $gross=(int)$receipt->gross_minor;
        $this->journal((int)$hotel->id,$receipt->receipt_journal_id,'gateway_receipt','gateway-payment-'.$payment->id,
            $this->lines(GatewayAccountingPlan::receipt($gross,(int)$receipt->fee_minor,(int)$receipt->net_minor)));
        $this->journal((int)$hotel->id,$receipt->deposit_journal_id,'gateway_guest_deposit','gateway-payment-'.$payment->id,
            $this->lines(GatewayAccountingPlan::allocate($gross,$gross)['lines']));
        return $receipt;
    }

    private function assessment(Hotel $hotel, object $folio, object $entry, object $a): void
    {
        abort_unless($a->status === 'approved' && (int)$a->folio_id === (int)$folio->id
            && (int)$a->reservation_record_id === (int)$folio->reservation_record_id
            && (int)$a->folio_entry_id === (int)$entry->id && $a->stay_date === $entry->stay_date
            && (int)$a->gross_minor === (int)$entry->amount_minor
            && (int)$a->folio_credit_minor === 0 && (int)$a->payable_minor === (int)$entry->amount_minor
            && !DB::table('financial_folio_night_corrections')->where('hotel_id',$hotel->id)
                ->where('assessment_id',$a->id)->exists(),409,'Corrected or discounted room-night requires reviewed reconciliation.');
        app(FolioNightJournalIntegrity::class)->verify((int)$hotel->id,$a);
    }

    public function allocated(Hotel $hotel, object $folio, object $payment, object $receipt): int
    {
        $sum=0;
        foreach (DB::table('folio_settlement_allocations')->where('hotel_id',$hotel->id)->where('payment_record_id',$payment->id)->get() as $allocation) {
            $multi=isset($receipt->multiRoomAllocationId);
            $link=DB::table($multi?'multi_room_deposit_applications':'gateway_deposit_applications')->where('hotel_id',$hotel->id)->where('allocation_id',$allocation->id)->first();
            abort_unless($link !== null && ($multi?(int)$link->room_allocation_id===$receipt->multiRoomAllocationId:$link->hold_id === $receipt->hold_id) && (int)$allocation->folio_id === (int)$folio->id
                && $allocation->folio_entry_id !== null && (int)$allocation->amount_minor > 0,409,'Gateway allocation is missing its journal linkage.');
            $entry=ActiveFolioEntryScope::apply(DB::table('folio_entries'))->where('hotel_id',$hotel->id)->where('folio_id',$folio->id)
                ->where('id',$allocation->folio_entry_id)->where('entry_type','room_night')->first();
            $a=DB::table('financial_folio_night_assessments')->where('hotel_id',$hotel->id)->where('id',$link->assessment_id)->first();
            abort_unless($entry !== null && $a !== null && (int)$allocation->amount_minor <= (int)$entry->amount_minor,409,'Gateway allocation source missing.');
            $this->assessment($hotel,$folio,$entry,$a);
            $this->journal((int)$hotel->id,$link->journal_id,'gateway_deposit_application','folio-allocation-'.$allocation->id,
                $this->applicationLines((int)$allocation->amount_minor));
            $sum+=(int)$allocation->amount_minor;
            abort_unless($sum <= (int)$payment->amount_minor,409,'Gateway deposit overallocated.');
        }
        return $sum;
    }

    public function apply(Hotel $hotel, int $bookingId, int $paymentId, int $actor): array
    {
        abort_unless(config('online_payments.deposit_application_enabled',false)
            && config('financial_accounting.enable_verified_settlement',false),409,'Gateway deposit application is disabled.');
        return DB::transaction(function () use ($hotel,$bookingId,$paymentId,$actor): array {
            $hotel=PlatformHotelAccess::lock((int)$hotel->id);
            $clock=DB::table('financial_business_clocks')->where('hotel_id',$hotel->id)->lockForUpdate()->first();
            abort_unless($clock !== null && $clock->status === 'open' && !DB::table('financial_day_closes')->where('hotel_id',$hotel->id)
                ->where('business_date',$clock->business_date)->exists(),409,'Open financial date required.');
            $booking=DB::table('reservation_records')->where('hotel_id',$hotel->id)->where('id',$bookingId)->first();
            abort_unless($booking !== null && $booking->booking_source === 'website' && in_array($booking->lifecycle_state,['checked_in','checked_out'],true),409,'Occupied or completed website stay required.');
            $folio=app(FolioAccountingService::class)->findFolio($hotel,$bookingId,true);
            app(FolioAccountingService::class)->assertNotSigned($hotel,$folio);
            app(TaxAwareDispositionGuard::class)->assertIntact($folio);
            $payment=DB::table('folio_payment_records')->where('hotel_id',$hotel->id)->where('folio_id',$folio->id)->where('id',$paymentId)->lockForUpdate()->first();
            abort_unless($payment !== null,404);
            $receipt=$this->verifiedConvertedReceipt($hotel,$folio,$payment);
            LiveBookingRefundService::assertNoUnresolved($hotel,$receipt->provider_payment_id);
            $already=$this->allocated($hotel,$folio,$payment,$receipt);
            $multi=isset($receipt->multiRoomAllocationId);
            if ($multi) {
                abort_unless(config('online_payments.multi_room_deposit_application_enabled',false),409,'Multi-room deposit application is disabled.');
                app(MultiRoomDepositIntegrity::class)->assertNoRefundOrDispute($hotel,$receipt->provider_payment_id);
            }
            $refunded=$multi?0:app(LiveBookingRefundService::class)->verifiedPrincipal($hotel,$receipt,$folio,$payment);
            $remaining=(int)$payment->amount_minor-$already-$refunded;
            abort_unless($remaining>=0,409,'Refund and allocations exceed original payment.');
            if ($remaining === 0) return ['appliedMinor'=>0,'totalAppliedMinor'=>$already,'remainingDepositMinor'=>0,'allocationIds'=>[]];
            // Existing ordinary allocations are not linked to AR journals. Do
            // not guess which receivables they consumed or silently backfill.
            abort_if(DB::table('folio_settlement_allocations')->where('hotel_id',$hotel->id)->where('folio_id',$folio->id)
                ->where('payment_record_id','!=',$paymentId)->exists(),409,'Other allocations require reviewed receivables reconciliation first.');
            abort_if(DB::table('folio_adjustments')->where('hotel_id',$hotel->id)->where('folio_id',$folio->id)->exists()
                || DB::table('folio_refund_requests as r')->where('r.hotel_id',$hotel->id)->where('r.folio_id',$folio->id)->whereIn('r.status',['requested','approved'])->whereNotExists(fn($q)=>$q->selectRaw('1')->from('live_booking_refund_links as l')->join('live_gateway_exceptions as e','e.id','=','l.exception_id')->whereColumn('l.refund_request_id','r.id')->whereColumn('l.hotel_id','r.hotel_id')->where('e.status','posted'))->exists(),409,'Adjusted or refunding folio requires review.');
            $entries=ActiveFolioEntryScope::apply(DB::table('folio_entries'))->where('hotel_id',$hotel->id)->where('folio_id',$folio->id)
                ->where('entry_type','room_night')->whereDate('stay_date','<=',$clock->business_date)->orderBy('stay_date')->orderBy('id')->get();
            $applied=0; $ids=[];
            foreach ($entries as $entry) {
                if ($remaining === 0) break;
                $a=DB::table('financial_folio_night_assessments')->where('hotel_id',$hotel->id)->where('folio_entry_id',$entry->id)->where('status','approved')->first();
                if ($a === null) continue;
                $this->assessment($hotel,$folio,$entry,$a);
                $links=DB::table($multi?'multi_room_deposit_applications':'gateway_deposit_applications')
                    ->where($multi?'room_allocation_id':'hold_id',$multi?$receipt->multiRoomAllocationId:$receipt->hold_id);
                if ($links->where('assessment_id',$a->id)->exists()) continue;
                $amount=min($remaining,(int)$a->payable_minor);
                abort_unless($amount > 0,409,'Invalid approved receivable.');
                $id=DB::table('folio_settlement_allocations')->insertGetId(['hotel_id'=>$hotel->id,'folio_id'=>$folio->id,
                    'payment_record_id'=>$paymentId,'folio_entry_id'=>$entry->id,'payer_kind'=>'guest','payer_reference'=>'website-guest-'.$booking->guest_id,
                    'amount_minor'=>$amount,'idempotency_key'=>'gateway-apply-'.$paymentId.'-'.$a->id,'allocated_by'=>$actor,'created_at'=>now()]);
                $journal=app(FinancialJournalPostingService::class)->post((int)$hotel->id,'gateway-application-'.$id,
                    'gateway_deposit_application','folio-allocation-'.$id,'Apply gateway deposit to approved room-night receivable',$this->applicationLines($amount),$actor);
                DB::table($multi?'multi_room_deposit_applications':'gateway_deposit_applications')->insert([
                    'allocation_id'=>$id,'hotel_id'=>$hotel->id,
                    ...($multi?['room_allocation_id'=>$receipt->multiRoomAllocationId]:['hold_id'=>$receipt->hold_id]),
                    'assessment_id'=>$a->id,'journal_id'=>$journal,'created_at'=>now()]);
                $remaining-=$amount; $applied+=$amount; $ids[]=(string)$id;
            }
            return ['appliedMinor'=>$applied,'totalAppliedMinor'=>$already+$applied,'remainingDepositMinor'=>$remaining,'allocationIds'=>$ids];
        },3);
    }

    /** Read-only validation, independent of the activation flag. */
    public function findings(Hotel $hotel, object $folio): array
    {
        if (!Schema::hasTable('gateway_deposit_applications')) return [];
        $issues=[];
        foreach (DB::table('folio_payment_records')->where('hotel_id',$hotel->id)->where('folio_id',$folio->id)->where('method','paymongo')->get() as $payment) {
            try {
                $receipt=$this->verifiedConvertedReceipt($hotel,$folio,$payment);
                if (\App\Domain\Reservations\LiveGatewayWebhookService::hasPendingRisk($hotel,$receipt->provider_payment_id)) $issues[]='gateway_webhook_risk_unresolved';
                $allocated=$this->allocated($hotel,$folio,$payment,$receipt);
                $multi=isset($receipt->multiRoomAllocationId);
                if ($multi) app(MultiRoomDepositIntegrity::class)->assertNoRefundOrDispute($hotel,$receipt->provider_payment_id);
                $refunded=$multi?0:app(LiveBookingRefundService::class)->verifiedPrincipal($hotel,$receipt,$folio,$payment);
                abort_unless($allocated+$refunded<=(int)$payment->amount_minor,409,'Refund and allocations exceed receipt.');
                if (DB::table('live_gateway_exceptions')->where('hotel_id',$hotel->id)
                    ->where('provider_payment_id',$receipt->provider_payment_id)->where('status','!=','posted')->exists()) {
                    $issues[]='gateway_refund_or_dispute_unreconciled';
                }
            } catch (HttpExceptionInterface|ValidationException|InvalidArgumentException) {
                $issues[]='gateway_receipt_or_application_mismatch';
            }
        }
        return array_values(array_unique($issues));
    }
}

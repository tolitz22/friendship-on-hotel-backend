<?php

declare(strict_types=1);

namespace App\Services\Finance;

use App\Models\Hotel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use InvalidArgumentException;
use JsonException;

/** Validate the entire original receipt and all of its room allocations, not only the selected folio. */
final class MultiRoomDepositIntegrity
{
    private function lines(array $plan): array
    {
        return array_map(fn($l)=>['account_code'=>$l['accountCode'],'debit_minor'=>$l['debitMinor'],'credit_minor'=>$l['creditMinor']],$plan);
    }

    public function assertNoRefundOrDispute(Hotel $hotel,string $payment): void
    {
        // Batch refund and dispute disposition are not implemented yet. Even a
        // posted legacy exception must not silently reduce the wrong room.
        LiveGatewayExceptionService::assertReceiptClear($hotel,$payment);
    }

    public function validate(Hotel $hotel,object $receipt): array
    {
        $data=app(MultiRoomLiveReceiptService::class)->historicalPlan($hotel,$receipt);
        $hold=$data['hold'];$cart=$data['cart'];$plan=$data['plan'];
        abort_unless(in_array($receipt->status,['converted','unapplied_posted'],true),409,'Receipt is not posted.');
        $gateway=app(GatewayDepositApplicationService::class);
        $gateway->journal((int)$hotel->id,$receipt->receipt_journal_id,'multi_room_gateway_receipt','multi-'.$hold->id,
            $this->lines(GatewayAccountingPlan::receipt((int)$receipt->gross_minor,(int)$receipt->fee_minor,(int)$receipt->net_minor)));
        $rows=DB::table('multi_room_live_allocations')->where('checkout_id',$hold->id)->orderBy('position')->get();
        if ($receipt->status==='unapplied_posted') {
            abort_unless($rows->isEmpty()&&$hold->group_reservation_id===null,409,'Unapplied receipt has booking allocations.');
            return ['roomCount'=>0,'grossMinor'=>$plan['advanceMinor'],'appliedMinor'=>0,'remainingDepositMinor'=>0,'unappliedReceiptMinor'=>$plan['advanceMinor'],'rooms'=>[]];
        }
        abort_unless($hold->status==='confirmed'&&$hold->group_reservation_id!==null&&$rows->count()===count($plan['allocations'])
            &&DB::table('group_reservations')->where('hotel_id',$hotel->id)->where('id',$hold->group_reservation_id)->exists()
            &&DB::table('group_reservation_members')->where('hotel_id',$hotel->id)->where('group_reservation_id',$hold->group_reservation_id)->count()===$rows->count(),409,'Group membership mismatch.');
        $rooms=[];$applied=0;
        foreach($rows as $i=>$row) {
            $expected=$plan['allocations'][$i];$quote=$cart['rooms'][$i]['quote'];$advance=$expected['advanceMinor'];
            abort_unless((int)$row->position===$i+1&&(int)$row->advance_minor===$advance,409,'Room allocation amount mismatch.');
            $booking=DB::table('group_reservation_members as m')->join('reservation_records as b','b.id','=','m.reservation_record_id')
                ->where('m.hotel_id',$hotel->id)->where('m.group_reservation_id',$hold->group_reservation_id)->where('m.position',$i+1)
                ->where('b.hotel_id',$hotel->id)->where('b.id',$row->reservation_record_id)->where('b.booking_source','website')->first(['b.id','b.room_type_id']);
            abort_unless($booking!==null&&(string)$booking->room_type_id===$quote['roomTypeId'],409,'Room booking linkage mismatch.');
            $folio=DB::table('reservation_folios')->where('hotel_id',$hotel->id)->where('reservation_record_id',$booking->id)->first();
            abort_unless($folio!==null&&$folio->currency==='PHP',409,'Room folio missing.');
            $roomApplied=0;
            if($advance===0) {
                abort_unless($row->folio_payment_record_id===null&&$row->deposit_journal_id===null
                    &&!DB::table('multi_room_deposit_applications')->where('room_allocation_id',$row->id)->exists(),409,'Unexpected zero-advance payment.');
            } else {
                $payment=DB::table('folio_payment_records')->where('hotel_id',$hotel->id)->where('folio_id',$folio->id)->where('id',$row->folio_payment_record_id)->first();
                abort_unless($payment!==null&&$payment->method==='paymongo'&&$payment->status==='staff_confirmed'
                    &&$payment->reference==='multi-'.$hold->id.'-'.($i+1)&&(int)$payment->amount_minor===$advance
                    &&DB::table('folio_settlement_verifications')->where('hotel_id',$hotel->id)->where('folio_id',$folio->id)
                        ->where('payment_record_id',$payment->id)->where('evidence_kind','gateway_receipt')
                        ->where('evidence_reference',$receipt->provider_payment_id)->where('status','verified')->exists(),409,'Room payment evidence mismatch.');
                $gateway->journal((int)$hotel->id,$row->deposit_journal_id,'multi_room_gateway_deposit','gateway-payment-'.$payment->id,$this->lines($expected['depositJournalLines']));
                $context=(object)['multiRoomAllocationId'=>(int)$row->id,'provider_payment_id'=>$receipt->provider_payment_id,'gross_minor'=>$advance];
                $roomApplied=$gateway->allocated($hotel,$folio,$payment,$context);
                $linkCount=DB::table('multi_room_deposit_applications')->where('room_allocation_id',$row->id)->count();
                abort_unless($linkCount===DB::table('folio_settlement_allocations')->where('hotel_id',$hotel->id)->where('payment_record_id',$payment->id)->count(),409,'Orphan room deposit application.');
            }
            $applied+=$roomApplied;
            $rooms[]=['position'=>$i+1,'bookingId'=>(string)$booking->id,'paymentId'=>$row->folio_payment_record_id===null?null:(string)$row->folio_payment_record_id,
                'roomAllocationId'=>(int)$row->id,'advanceMinor'=>$advance,'appliedMinor'=>$roomApplied,'remainingDepositMinor'=>$advance-$roomApplied];
        }
        abort_unless(array_sum(array_column($rooms,'advanceMinor'))===$plan['advanceMinor']&&$applied<=$plan['advanceMinor'],409,'Group deposit totals mismatch.');
        // No untracked verification may reuse the consolidated payment identity.
        $paymentIds=array_values(array_filter(array_column($rooms,'paymentId')));
        abort_if(DB::table('folio_settlement_verifications')->where('hotel_id',$hotel->id)->where('evidence_kind','gateway_receipt')
            ->where('evidence_reference',$receipt->provider_payment_id)->whereNotIn('payment_record_id',$paymentIds)->exists(),409,'Unlinked consolidated payment evidence.');
        return ['roomCount'=>count($rooms),'grossMinor'=>$plan['advanceMinor'],'appliedMinor'=>$applied,
            'remainingDepositMinor'=>$plan['advanceMinor']-$applied,'unappliedReceiptMinor'=>0,'rooms'=>$rooms];
    }

    public function forPayment(Hotel $hotel,object $folio,object $payment): object
    {
        $row=DB::table('multi_room_live_allocations as a')->join('multi_room_live_receipts as r','r.checkout_id','=','a.checkout_id')
            ->where('r.hotel_id',$hotel->id)->where('a.folio_payment_record_id',$payment->id)->first(['a.id','a.checkout_id','a.reservation_record_id','a.advance_minor']);
        abort_unless($row!==null&&(int)$row->reservation_record_id===(int)$folio->reservation_record_id
            &&(int)$payment->folio_id===(int)$folio->id&&(int)$payment->hotel_id===(int)$hotel->id,409,'Verified converted gateway receipt required.');
        $receipt=DB::table('multi_room_live_receipts')->where('hotel_id',$hotel->id)->where('checkout_id',$row->checkout_id)->firstOrFail();
        $this->validate($hotel,$receipt);
        return (object)['multiRoomAllocationId'=>(int)$row->id,'provider_payment_id'=>$receipt->provider_payment_id,
            'gross_minor'=>(int)$row->advance_minor,'checkout_id'=>$row->checkout_id];
    }

    public function group(Hotel $hotel,int $groupId): ?array
    {
        $receipt=DB::table('multi_room_live_receipts as r')->join('website_multi_room_checkouts as h','h.id','=','r.checkout_id')
            ->where('r.hotel_id',$hotel->id)->where('h.hotel_id',$hotel->id)->where('h.group_reservation_id',$groupId)->first(['r.*']);
        if ($receipt===null) return null;
        try {
            $totals=$this->validate($hotel,$receipt);
            $this->assertNoRefundOrDispute($hotel,$receipt->provider_payment_id);
            return ['integrityValid'=>true,'checkoutId'=>$receipt->checkout_id,...$totals];
        } catch(HttpExceptionInterface|ValidationException|InvalidArgumentException|JsonException) {
            return ['integrityValid'=>false,'checkoutId'=>$receipt->checkout_id,'reason'=>'multi_room_deposit_integrity_mismatch'];
        }
    }

    public function report(Hotel $hotel): array
    {
        $issues=[];$net=$gross=$applied=$remaining=$unapplied=0;$pending=0;
        if (!Schema::hasTable('multi_room_deposit_applications')) return compact('issues','net','gross','applied','remaining','unapplied','pending');
        foreach(DB::table('multi_room_live_receipts')->where('hotel_id',$hotel->id)->orderBy('checkout_id')->cursor() as $receipt) {
            if(in_array($receipt->status,['verified','late_payment'],true)) {
                $pending++;
                continue;
            }
            try {
                $r=$this->validate($hotel,$receipt);
                $this->assertNoRefundOrDispute($hotel,$receipt->provider_payment_id);
                $net+=(int)$receipt->net_minor;$gross+=$r['grossMinor'];$applied+=$r['appliedMinor'];
                $remaining+=$r['remainingDepositMinor'];$unapplied+=$r['unappliedReceiptMinor'];
            } catch(HttpExceptionInterface|ValidationException|InvalidArgumentException|JsonException) {
                $issues[]=['reason'=>'multi_room_deposit_integrity_mismatch','checkoutId'=>$receipt->checkout_id];
            }
        }
        foreach ([
            'multi_room_gateway_receipt'=>['multi_room_live_receipts','receipt_journal_id'],
            'multi_room_gateway_deposit'=>['multi_room_live_allocations','deposit_journal_id'],
        ] as $type=>[$table,$column]) {
            if(DB::table('financial_posting_journals as j')->where('j.hotel_id',$hotel->id)->where('j.source_type',$type)
                ->whereNotExists(fn($q)=>$q->selectRaw('1')->from($table.' as x')->whereColumn('x.'.$column,'j.id'))->exists())
                $issues[]=['reason'=>'orphan_'.$type.'_journal'];
        }
        return compact('issues','net','gross','applied','remaining','unapplied','pending');
    }
}

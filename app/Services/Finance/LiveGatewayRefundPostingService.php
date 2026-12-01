<?php
declare(strict_types=1);
namespace App\Services\Finance;

use App\Models\Hotel;
use App\Services\PlatformHotelAccess;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Accounting only, never sends money. Limited to expired, unconverted live receipts. */
final class LiveGatewayRefundPostingService
{
    private function gate():void {
        abort_unless(config('online_payments.live_refund_posting_enabled',false)
            &&config('online_payments.live_exception_import_enabled',false)
            &&config('online_payments.live_retrieval_enabled',false),409,'Gateway refund posting is disabled.');
    }
    private function receiptLines(object $r):array {
        return array_map(fn($l)=>['account_code'=>$l['accountCode'],'debit_minor'=>$l['debitMinor'],'credit_minor'=>$l['creditMinor']],
            GatewayAccountingPlan::receipt((int)$r->gross_minor,(int)$r->fee_minor,(int)$r->net_minor));
    }
    private function refundLines(object $e):array {
        $amount=(int)$e->amount_minor;$fee=(int)$e->fee_minor;$deduction=(int)$e->deduction_minor;
        abort_unless($e->kind==='refund'&&$amount>0&&$fee>=0&&$deduction===$amount+$fee&&$deduction<=GatewayAccountingPlan::MAX_MINOR,409,'Invalid refund amounts.');
        $lines=[['account_code'=>'unapplied_gateway_receipts','debit_minor'=>$amount,'credit_minor'=>0]];
        if($fee>0)$lines[]=['account_code'=>'gateway_processing_fee_expense','debit_minor'=>$fee,'credit_minor'=>0];
        $lines[]=['account_code'=>'gateway_clearing','debit_minor'=>0,'credit_minor'=>$deduction];
        return $lines;
    }
    private function verifyJournal(Hotel $hotel,mixed $id,string $type,string $ref,array $lines):void {
        $q=DB::table('financial_posting_journals')->where('hotel_id',$hotel->id);
        $j=(clone $q)->where('source_type',$type)->where('source_reference',$ref)->get();
        abort_unless($id!==null&&$j->count()===1&&(int)$j[0]->id===(int)$id&&$j[0]->currency==='PHP'
            &&$j[0]->reverses_journal_id===null&&!(clone $q)->where('reverses_journal_id',$id)->exists(),409,'Refund journal identity or reversal mismatch.');
        $actual=DB::table('financial_posting_lines')->where('journal_id',$id)->orderBy('line_number')->get()
            ->map(fn($l)=>['account_code'=>$l->account_code,'debit_minor'=>(int)$l->debit_minor,'credit_minor'=>(int)$l->credit_minor])->all();
        abort_unless($actual===$lines,409,'Refund journal amount mismatch.');
    }
    private function date(Hotel $hotel,mixed $date):string {
        return CarbonImmutable::parse($date,config('app.timezone','UTC'))->setTimezone($hotel->timezone?:'Asia/Manila')->toDateString();
    }
    private function verifiedRefunds(Hotel $hotel,object $r):int {
        $sum=0;
        foreach(DB::table('live_gateway_exceptions')->where('hotel_id',$hotel->id)->where('provider_payment_id',$r->provider_payment_id)->where('status','posted')->get() as $e){
            abort_unless($e->hold_id===$r->hold_id&&$e->merchant_id===$r->merchant_id&&$e->posted_by!==null
                &&$e->reviewed_by!==null&&(int)$e->reviewed_by!==(int)$e->imported_by&&(int)$e->posted_by!==(int)$e->imported_by
                &&CarbonImmutable::parse($e->provider_transaction_at,config('app.timezone','UTC'))->greaterThanOrEqualTo(CarbonImmutable::parse($r->provider_paid_at,config('app.timezone','UTC'))),409,'Refund linkage mismatch.');
            $this->verifyJournal($hotel,$e->refund_journal_id,'gateway_unapplied_refund',$e->id,$this->refundLines($e));
            $sum+=(int)$e->amount_minor;
        }
        abort_unless($sum<=(int)$r->gross_minor,409,'Refund principal exceeds receipt.');
        return $sum;
    }
    private function assertUnconverted(Hotel $hotel,object $r):void {
        abort_unless($r->mode==='live'&&$r->currency==='PHP'&&$r->reservation_record_id===null&&$r->folio_payment_record_id===null
            &&$r->deposit_journal_id===null&&in_array($r->status,['verified','unapplied_posted','refunded'],true),409,'Confirmed booking refunds need dedicated folio reversal.');
        $h=DB::table('online_booking_holds')->where('hotel_id',$hotel->id)->where('id',$r->hold_id)->first();
        abort_unless($h!==null&&(in_array($h->status,['expired','released'],true)||($h->status==='held'&&CarbonImmutable::parse($h->expires_at,config('app.timezone','UTC'))->isPast())),409,'Only expired or released unconverted holds qualify.');
        abort_if(DB::table('online_booking_payments')->where('hold_id',$r->hold_id)->orWhere('provider_payment_id',$r->provider_payment_id)
            ->orWhere('provider_session_id',$r->provider_session_id)->exists(),409,'Sandbox evidence cannot be posted.');
        try{GatewayAccountingPlan::validate((int)$r->gross_minor,(int)$r->fee_minor,(int)$r->net_minor);}
        catch(\InvalidArgumentException){abort(409,'Original receipt totals do not reconcile.');}
    }
    public function post(Hotel $hotel,int $actor,string $id,string $note):array {
        $this->gate();
        $initial=DB::table('live_gateway_exceptions')->where('hotel_id',$hotel->id)->where('id',$id)->firstOrFail();
        abort_unless($initial->kind==='refund'&&in_array($initial->status,['reviewed','posted'],true),409,'Independently reviewed refund required.');
        abort_if((int)$initial->imported_by===$actor,403,'Independent posting administrator required.');
        // Re-read the deposited payout and exact deduction, never call a refund endpoint.
        if($initial->status!=='posted')app(LiveGatewayExceptionService::class)->import($hotel,$actor,$initial->provider_payout_id,$initial);
        return DB::transaction(function()use($hotel,$actor,$id,$note,$initial){
            $hotel=PlatformHotelAccess::lock((int)$hotel->id);$this->gate();
            $e=DB::table('live_gateway_exceptions')->where('hotel_id',$hotel->id)->where('id',$id)->lockForUpdate()->firstOrFail();
            abort_unless(hash_equals($initial->evidence_sha256,$e->evidence_sha256)&&$e->kind==='refund'
                &&in_array($e->status,['reviewed','posted'],true)&&$e->reviewed_by!==null&&(int)$e->reviewed_by!==(int)$e->imported_by,409,'Reviewed evidence changed.');
            abort_if((int)$e->imported_by===$actor,403,'Independent posting administrator required.');
            $r=DB::table('online_booking_live_receipts')->where('hotel_id',$hotel->id)->where('provider_payment_id',$e->provider_payment_id)->lockForUpdate()->first();
            abort_unless($r!==null&&$r->merchant_id===$e->merchant_id&&$r->hold_id===$e->hold_id,409,'Refund does not match a live receipt.');
            $this->assertUnconverted($hotel,$r);
            $prior=$this->verifiedRefunds($hotel,$r);
            if($r->receipt_journal_id!==null)$this->verifyJournal($hotel,$r->receipt_journal_id,'gateway_unapplied_receipt',$r->hold_id,$this->receiptLines($r));
            if($e->status==='posted'){
                abort_unless($r->receipt_journal_id!==null,409,'Original receipt journal missing.');
                return app(LiveGatewayExceptionService::class)->present($e);
            }
            abort_unless($r->status!=='refunded'&&(($r->status==='verified')===($r->receipt_journal_id===null)),409,'Receipt recognition state inconsistent.');
            abort_if(DB::table('live_gateway_exceptions')->where('hotel_id',$hotel->id)->where('provider_payment_id',$r->provider_payment_id)->where('kind','dispute')->exists(),409,'Disputed receipts require separate reconciliation.');
            $all=(int)DB::table('live_gateway_exceptions')->where('hotel_id',$hotel->id)->where('provider_payment_id',$r->provider_payment_id)->where('kind','refund')->sum('amount_minor');
            abort_unless($all<=(int)$r->gross_minor&&$prior+(int)$e->amount_minor<=(int)$r->gross_minor,409,'Cumulative refund exceeds original payment.');
            abort_if(DB::table('live_gateway_payout_items as i')->join('live_gateway_payouts as p','p.id','=','i.payout_id')
                ->where('i.hold_id',$r->hold_id)->where('p.status','!=','posted')->exists(),409,'Unresolved payout assignment requires reconciliation.');
            $clock=DB::table('financial_business_clocks')->where('hotel_id',$hotel->id)->lockForUpdate()->first();
            abort_unless(CarbonImmutable::parse($e->provider_transaction_at,config('app.timezone','UTC'))->greaterThanOrEqualTo(CarbonImmutable::parse($r->provider_paid_at,config('app.timezone','UTC'))),409,'Refund cannot precede payment.');
            $date=$this->date($hotel,$e->provider_transaction_at);
            abort_unless($clock!==null&&$clock->status==='open'&&$clock->business_date===$date
                &&($r->receipt_journal_id!==null||$this->date($hotel,$r->provider_paid_at)===$date),409,'Historical or cross-date receipt/refund needs reviewed correction.');
            $journal=app(FinancialJournalPostingService::class);
            $receiptId=$r->receipt_journal_id??$journal->post((int)$hotel->id,'gateway-unapplied-'.$r->hold_id,'gateway_unapplied_receipt',$r->hold_id,
                'Recognize expired-hold gateway receipt',$this->receiptLines($r),$actor);
            $refundId=$journal->post((int)$hotel->id,'gateway-refund-'.$e->id,'gateway_unapplied_refund',$e->id,
                'Apply verified provider refund deduction',$this->refundLines($e),$actor);
            $total=$prior+(int)$e->amount_minor;
            DB::table('online_booking_live_receipts')->where('hold_id',$r->hold_id)->update([
                'receipt_journal_id'=>$receiptId,'status'=>$total===(int)$r->gross_minor?'refunded':'unapplied_posted','updated_at'=>now()]);
            DB::table('live_gateway_exceptions')->where('id',$e->id)->update(['status'=>'posted','refund_journal_id'=>$refundId,
                'posted_by'=>$actor,'posting_note'=>trim($note),'posted_at'=>now(),'updated_at'=>now()]);
            return app(LiveGatewayExceptionService::class)->present(DB::table('live_gateway_exceptions')->where('id',$e->id)->firstOrFail());
        },3);
    }
    public function verifiedUnconvertedReceipt(Hotel $hotel,object $r):void {
        $this->assertUnconverted($hotel,$r);
        $this->verifyJournal($hotel,$r->receipt_journal_id,'gateway_unapplied_receipt',$r->hold_id,$this->receiptLines($r));
        $total=$this->verifiedRefunds($hotel,$r);
        abort_unless(in_array($r->status,['unapplied_posted','refunded'],true)&&$total>0
            &&($r->status==='refunded')===($total===(int)$r->gross_minor),409,'Refunded receipt state mismatch.');
    }
    public function integrity(Hotel $hotel):array {
        if(!Schema::hasColumn('live_gateway_exceptions','refund_journal_id'))return [];
        $issues=[...app(LiveBookingRefundService::class)->integrity($hotel),...app(LiveGatewayChargebackService::class)->integrity($hotel)];
        foreach(DB::table('online_booking_live_receipts')->where('hotel_id',$hotel->id)->whereIn('status',['unapplied_posted','refunded'])->cursor() as $r){
            try{
                $this->assertUnconverted($hotel,$r);
                $this->verifyJournal($hotel,$r->receipt_journal_id,'gateway_unapplied_receipt',$r->hold_id,$this->receiptLines($r));
                $total=$this->verifiedRefunds($hotel,$r);
                abort_unless($total>0&&($r->status==='refunded')===($total===(int)$r->gross_minor),409);
            }catch(\Throwable){$issues[]=['reason'=>'gateway_unapplied_refund_integrity_mismatch'];}
        }
        $unlinked=DB::table('live_gateway_exceptions as e')->where('e.hotel_id',$hotel->id)->where('e.status','posted')
            ->whereNotExists(fn($q)=>$q->selectRaw('1')->from('online_booking_live_receipts as r')->whereColumn('r.hold_id','e.hold_id')
                ->whereColumn('r.hotel_id','e.hotel_id')->whereColumn('r.provider_payment_id','e.provider_payment_id')
                ->whereIn('r.status',['unapplied_posted','refunded','converted','charged_back']))->exists();
        if($unlinked)$issues[]=['reason'=>'posted_gateway_refund_receipt_missing'];
        $orphan=DB::table('financial_posting_journals as j')->where('j.hotel_id',$hotel->id)->where('j.source_type','gateway_unapplied_refund')
            ->whereNotExists(fn($q)=>$q->selectRaw('1')->from('live_gateway_exceptions as e')->whereColumn('e.refund_journal_id','j.id')->whereColumn('e.hotel_id','j.hotel_id')->where('e.status','posted'))->exists();
        if($orphan)$issues[]=['reason'=>'orphan_gateway_refund_journal'];
        $orphanReceipt=DB::table('financial_posting_journals as j')->where('j.hotel_id',$hotel->id)->where('j.source_type','gateway_unapplied_receipt')
            ->whereNotExists(fn($q)=>$q->selectRaw('1')->from('online_booking_live_receipts as r')->whereColumn('r.receipt_journal_id','j.id')->whereColumn('r.hotel_id','j.hotel_id')->whereIn('r.status',['unapplied_posted','refunded']))->exists();
        if($orphanReceipt)$issues[]=['reason'=>'orphan_gateway_unapplied_receipt_journal'];
        return $issues;
    }
}

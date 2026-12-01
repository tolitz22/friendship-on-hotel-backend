<?php
declare(strict_types=1);
namespace App\Services\Finance;

use App\Models\Hotel;
use App\Services\PlatformHotelAccess;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Final lost chargeback on an expired unconverted receipt only. No external writes. */
final class LiveGatewayChargebackService {
    public function enabled():bool {
        return (bool)config('online_payments.live_chargeback_enabled',false)
            &&(bool)config('online_payments.live_exception_import_enabled',false)
            &&(bool)config('online_payments.live_retrieval_enabled',false);
    }
    private function gate():void {abort_unless($this->enabled(),409,'Chargeback posting disabled.');}
    private function receiptLines(object $r):array {
        return array_map(fn($l)=>['account_code'=>$l['accountCode'],'debit_minor'=>$l['debitMinor'],'credit_minor'=>$l['creditMinor']],
            GatewayAccountingPlan::receipt((int)$r->gross_minor,(int)$r->fee_minor,(int)$r->net_minor));
    }
    private function lines(object $e):array {
        $principal=(int)$e->amount_minor;$fee=(int)$e->fee_minor;$net=(int)$e->deduction_minor;
        abort_unless($e->kind==='dispute'&&$principal>0&&$fee>=0&&$net===$principal+$fee&&$net<=GatewayAccountingPlan::MAX_MINOR,409,'Invalid chargeback amounts.');
        $lines=[['account_code'=>'unapplied_gateway_receipts','debit_minor'=>$principal,'credit_minor'=>0]];
        if($fee>0)$lines[]=['account_code'=>'gateway_chargeback_fee_expense','debit_minor'=>$fee,'credit_minor'=>0];
        $lines[]=['account_code'=>'gateway_clearing','debit_minor'=>0,'credit_minor'=>$net];
        return $lines;
    }
    private function date(Hotel $hotel,mixed $value):string {
        return CarbonImmutable::parse($value,config('app.timezone','UTC'))->setTimezone($hotel->timezone?:'Asia/Manila')->toDateString();
    }
    private function assertReceipt(Hotel $hotel,object $r,object $e):void {
        abort_unless($r->mode==='live'&&$r->currency==='PHP'&&$r->hold_id===$e->hold_id
            &&$r->merchant_id===$e->merchant_id&&$r->provider_payment_id===$e->provider_payment_id
            &&$r->reservation_record_id===null&&$r->folio_payment_record_id===null&&$r->deposit_journal_id===null
            &&in_array($r->status,['verified','charged_back'],true)&&(int)$r->gross_minor===(int)$e->amount_minor,409,'Only fully charged-back unconverted receipts qualify.');
        $hold=DB::table('online_booking_holds')->where('hotel_id',$hotel->id)->where('id',$r->hold_id)->first();
        abort_unless($hold!==null&&(in_array($hold->status,['expired','released'],true)
            ||($hold->status==='held'&&CarbonImmutable::parse($hold->expires_at,config('app.timezone','UTC'))->isPast())),409,'Expired or released hold required.');
        abort_if(DB::table('online_booking_payments')->where('hold_id',$r->hold_id)->orWhere('provider_payment_id',$r->provider_payment_id)
            ->orWhere('provider_session_id',$r->provider_session_id)->exists(),409,'Sandbox evidence cannot be posted.');
        abort_if(DB::table('live_gateway_exceptions')->where('hotel_id',$hotel->id)->where('provider_payment_id',$r->provider_payment_id)
            ->where('id','!=',$e->id)->exists(),409,'Other refund or dispute evidence needs separate reconciliation.');
        abort_if(DB::table('live_gateway_payout_items')->where('hold_id',$r->hold_id)->exists(),409,'Existing payout assignment requires separate chargeback reconciliation.');
        abort_unless(CarbonImmutable::parse($e->provider_transaction_at,config('app.timezone','UTC'))
            ->greaterThanOrEqualTo(CarbonImmutable::parse($r->provider_paid_at,config('app.timezone','UTC'))),409,'Chargeback predates receipt.');
        try{GatewayAccountingPlan::validate((int)$r->gross_minor,(int)$r->fee_minor,(int)$r->net_minor);}
        catch(\InvalidArgumentException){abort(409,'Invalid original receipt totals.');}
    }
    private function verifyJournal(Hotel $hotel,mixed $id,string $type,string $ref,array $expected):void {
        $q=DB::table('financial_posting_journals')->where('hotel_id',$hotel->id);
        $j=(clone $q)->where('source_type',$type)->where('source_reference',$ref)->get();
        abort_unless($id!==null&&$j->count()===1&&(int)$j[0]->id===(int)$id&&$j[0]->currency==='PHP'
            &&$j[0]->reverses_journal_id===null&&!(clone $q)->where('reverses_journal_id',$id)->exists(),409,'Chargeback journal identity mismatch.');
        $actual=DB::table('financial_posting_lines')->where('journal_id',$id)->orderBy('line_number')->get()
            ->map(fn($l)=>['account_code'=>$l->account_code,'debit_minor'=>(int)$l->debit_minor,'credit_minor'=>(int)$l->credit_minor])->all();
        abort_unless($actual===$expected,409,'Chargeback journal amounts mismatch.');
    }
    public function verify(Hotel $hotel,object $r,object $e,object $link):void {
        $this->assertReceipt($hotel,$r,$e);
        abort_unless($r->status==='charged_back'&&$e->status==='posted'&&$e->kind==='dispute'&&$e->refund_journal_id===null
            &&$link->hold_id===$r->hold_id&&$link->exception_id===$e->id
            &&$e->reviewed_by!==null&&$e->posted_by!==null&&(int)$e->reviewed_by!==(int)$e->imported_by
            &&(int)$e->posted_by!==(int)$e->imported_by&&(int)$link->posted_by===(int)$e->posted_by,409,'Chargeback review linkage mismatch.');
        $this->verifyJournal($hotel,$r->receipt_journal_id,'gateway_chargeback_receipt',$r->hold_id,$this->receiptLines($r));
        $this->verifyJournal($hotel,$link->journal_id,'gateway_chargeback_lost',$e->id,$this->lines($e));
        if($link->posting_business_date!==null){
            abort_unless($link->original_paid_date===$this->date($hotel,$r->provider_paid_at)
                &&$link->original_deduction_date===$this->date($hotel,$e->provider_transaction_at)
                &&$link->original_paid_date<=$link->original_deduction_date&&$link->original_deduction_date<=$link->decision_date
                &&$link->decision_date<=$link->posting_business_date
                &&DB::table('financial_posting_journals')->where('hotel_id',$hotel->id)->whereIn('id',[$r->receipt_journal_id,$link->journal_id])
                    ->where('business_date',$link->posting_business_date)->count()===2,409,'Historical correction date linkage mismatch.');
            if($link->original_paid_date!==$link->posting_business_date||$link->original_deduction_date!==$link->posting_business_date||$link->decision_date!==$link->posting_business_date)
                abort_unless(is_string($link->historical_reason)&&strlen(trim($link->historical_reason))>=20,409,'Historical correction review missing.');
        }
    }
    public function post(Hotel $hotel,int $actor,string $id,array $input):array {
        $this->gate();
        $initial=DB::table('live_gateway_exceptions')->where('hotel_id',$hotel->id)->where('id',$id)->firstOrFail();
        abort_unless($initial->kind==='dispute'&&in_array($initial->status,['reviewed','posted'],true),409,'Independently reviewed dispute required.');
        abort_if((int)$initial->imported_by===$actor,403,'Independent posting administrator required.');
        // Provider retrieval verifies deduction, NOT the outcome. Final lost outcome is a separate retained, independently reviewed attestation.
        if($initial->status!=='posted')app(LiveGatewayExceptionService::class)->import($hotel,$actor,$initial->provider_payout_id,$initial);
        return DB::transaction(function()use($hotel,$actor,$id,$input,$initial){
            $hotel=PlatformHotelAccess::lock((int)$hotel->id);$this->gate();
            $e=DB::table('live_gateway_exceptions')->where('hotel_id',$hotel->id)->where('id',$id)->lockForUpdate()->firstOrFail();
            abort_unless($e->kind==='dispute'&&in_array($e->status,['reviewed','posted'],true)&&hash_equals($initial->evidence_sha256,$e->evidence_sha256)
                &&$e->reviewed_by!==null&&(int)$e->reviewed_by!==(int)$e->imported_by,409,'Reviewed evidence changed.');
            abort_if((int)$e->imported_by===$actor,403,'Independent posting administrator required.');
            $r=DB::table('online_booking_live_receipts')->where('hotel_id',$hotel->id)->where('provider_payment_id',$e->provider_payment_id)->lockForUpdate()->first();
            abort_unless($r!==null,409,'Matching receipt required.');
            $this->assertReceipt($hotel,$r,$e);
            $fields=['decision_reference'=>trim($input['decisionReference']),'decision_sha256'=>$input['decisionSha256'],'decision_date'=>$input['decisionDate']];
            $old=DB::table('live_gateway_chargebacks')->where('hotel_id',$hotel->id)->where('exception_id',$id)->first();
            if($old!==null){
                foreach($fields as $k=>$v)abort_unless($old->{$k}===$v,409,'Decision evidence differs from posted record.');
                $this->verify($hotel,$r,$e,$old);
                return app(LiveGatewayExceptionService::class)->present($e);
            }
            abort_unless($e->status==='reviewed'&&$r->status==='verified'&&$r->receipt_journal_id===null,409,'Receipt recognition state inconsistent.');
            abort_if(DB::table('live_gateway_chargebacks')->where('hotel_id',$hotel->id)->where('decision_reference',$fields['decision_reference'])->exists(),409,'Decision reference already used.');
            $date=$this->date($hotel,$e->provider_transaction_at);
            $clock=DB::table('financial_business_clocks')->where('hotel_id',$hotel->id)->lockForUpdate()->first();
            $paidDate=$this->date($hotel,$r->provider_paid_at);
            $decisionDate=$fields['decision_date'];
            abort_unless($clock!==null&&$clock->status==='open'&&$paidDate<=$date&&$date<=$decisionDate
                &&$decisionDate<=$clock->business_date&&$clock->business_date<=now($hotel->timezone?:'Asia/Manila')->toDateString(),409,'Receipt, deduction and decision chronology invalid.');
            $historical=$paidDate!==$clock->business_date||$date!==$clock->business_date||$decisionDate!==$clock->business_date;
            if($historical){
                abort_unless(config('online_payments.live_chargeback_history_enabled',false)
                    &&filter_var($input['historicalCorrectionReviewed']??false,FILTER_VALIDATE_BOOLEAN)
                    &&strlen(trim((string)($input['historicalReason']??'')))>=20,409,'Reviewed historical correction reason required.');
                abort_unless(DB::table('financial_accounting_periods')->where('hotel_id',$hotel->id)->where('status','open')
                    ->whereDate('starts_on','<=',$paidDate)->whereDate('ends_on','>=',$clock->business_date)->lockForUpdate()->get()->count()===1,409,'Historical receipt and posting must belong to the same open accounting period.');
            }
            $fields=[...$fields,'original_paid_date'=>$paidDate,'original_deduction_date'=>$date,'posting_business_date'=>$clock->business_date,
                'historical_reason'=>$historical?trim($input['historicalReason']):null];
            $journal=app(FinancialJournalPostingService::class);
            $receiptId=$journal->post((int)$hotel->id,'gateway-chargeback-receipt-'.$r->hold_id,'gateway_chargeback_receipt',$r->hold_id,
                'Recognize expired-hold gateway receipt before final chargeback',$this->receiptLines($r),$actor);
            $chargebackId=$journal->post((int)$hotel->id,'gateway-chargeback-'.$id,'gateway_chargeback_lost',$id,
                'Reviewed final lost chargeback on unused receipt',$this->lines($e),$actor);
            DB::table('live_gateway_chargebacks')->insert(['exception_id'=>$id,'hotel_id'=>$hotel->id,'hold_id'=>$r->hold_id,'journal_id'=>$chargebackId,
                ...$fields,'posted_by'=>$actor,'note'=>trim($input['note']),'created_at'=>now()]);
            DB::table('online_booking_live_receipts')->where('hold_id',$r->hold_id)->update(['status'=>'charged_back','receipt_journal_id'=>$receiptId,'updated_at'=>now()]);
            DB::table('live_gateway_exceptions')->where('id',$id)->update(['status'=>'posted','posted_by'=>$actor,'posting_note'=>trim($input['note']),'posted_at'=>now(),'updated_at'=>now()]);
            $e=DB::table('live_gateway_exceptions')->where('id',$id)->firstOrFail();
            $r=DB::table('online_booking_live_receipts')->where('hold_id',$r->hold_id)->firstOrFail();
            $this->verify($hotel,$r,$e,DB::table('live_gateway_chargebacks')->where('exception_id',$id)->firstOrFail());
            return app(LiveGatewayExceptionService::class)->present($e);
        },3);
    }
    public function preview(object $e,?object $r,bool $expired):?array {
        if($e->kind!=='dispute')return null;
        $link=DB::table('live_gateway_chargebacks')->where('hotel_id',$e->hotel_id)->where('exception_id',$e->id)->first();
        return ['eligible'=>$e->status==='reviewed'&&$r!==null&&$expired&&$r->status==='verified'&&$r->reservation_record_id===null
                &&$r->receipt_journal_id===null&&(int)$r->gross_minor===(int)$e->amount_minor,
            'journalId'=>$link===null?null:(string)$link->journal_id,'decisionReference'=>$link?->decision_reference,'decisionDate'=>$link?->decision_date,
            'outcome'=>$link===null?null:'lost','outcomeApiVerified'=>false,
            'historicalEnabled'=>(bool)config('online_payments.live_chargeback_history_enabled',false),
            'postingDate'=>$link?->posting_business_date,'historicalReason'=>$link?->historical_reason,
            'recovery'=>app(LiveDisputeRecoveryService::class)->preview($e,$link)];
    }
    public function integrity(Hotel $hotel):array {
        if(!Schema::hasTable('live_gateway_chargebacks'))return [];
        $issues=[];
        foreach(DB::table('live_gateway_chargebacks')->where('hotel_id',$hotel->id)->get() as $link){
            try{
                $r=DB::table('online_booking_live_receipts')->where('hotel_id',$hotel->id)->where('hold_id',$link->hold_id)->firstOrFail();
                $e=DB::table('live_gateway_exceptions')->where('hotel_id',$hotel->id)->where('id',$link->exception_id)->firstOrFail();
                $this->verify($hotel,$r,$e,$link);
            }catch(\Throwable){$issues[]=['reason'=>'gateway_chargeback_integrity_mismatch'];}
        }
        foreach(['live_gateway_exceptions'=>'exception_id','online_booking_live_receipts'=>'hold_id'] as $table=>$key){
            $q=DB::table($table.' as x')->where('x.hotel_id',$hotel->id);
            if($table==='live_gateway_exceptions')$q->where('x.kind','dispute')->where('x.status','posted');
            else $q->where('x.status','charged_back');
            $column=$table==='live_gateway_exceptions'?'x.id':'x.hold_id';
            if($q->whereNotExists(fn($s)=>$s->selectRaw('1')->from('live_gateway_chargebacks as c')->whereColumn('c.'.$key,$column)->whereColumn('c.hotel_id','x.hotel_id'))->exists())
                $issues[]=['reason'=>'gateway_chargeback_link_missing'];
        }
        foreach(['gateway_chargeback_lost'=>'journal_id','gateway_chargeback_receipt'=>'receipt_journal_id'] as $type=>$field){
            $q=DB::table('financial_posting_journals as j')->where('j.hotel_id',$hotel->id)->where('j.source_type',$type);
            if($type==='gateway_chargeback_lost')$q->whereNotExists(fn($s)=>$s->selectRaw('1')->from('live_gateway_chargebacks as c')->whereColumn('c.journal_id','j.id')->whereColumn('c.hotel_id','j.hotel_id'));
            else $q->whereNotExists(fn($s)=>$s->selectRaw('1')->from('online_booking_live_receipts as r')->whereColumn('r.receipt_journal_id','j.id')->whereColumn('r.hotel_id','j.hotel_id')->where('r.status','charged_back'));
            if($q->exists())$issues[]=['reason'=>'orphan_gateway_chargeback_journal'];
        }
        return [...$issues,...app(LiveDisputeRecoveryService::class)->integrity($hotel)];
    }
}

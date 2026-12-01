<?php
declare(strict_types=1);
namespace App\Services\Finance;
use App\Models\Hotel;
use App\Services\PlatformHotelAccess;
use App\Domain\Reservations\LiveGatewayWebhookService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
final class RecoveryDispositionService {
    private function enabled():bool{return (bool)config('online_payments.live_recovery_disposition_enabled',false);}
    private function recovery(Hotel $h,string $id):object{
        [$e]=app(LiveDisputeRecoveryService::class)->context($h,$id);
        $r=DB::table('live_dispute_recoveries')->where('hotel_id',$h->id)->where('exception_id',$id)->where('status','posted')->firstOrFail();
        app(LiveDisputeRecoveryService::class)->verify($h,$r,$e);
        abort_if(LiveGatewayWebhookService::returnedPayout((int)$h->id,$r->provider_payout_id),409,'Recovery payout returned.');
        return $r;
    }
    private function lines(int $n):array{return [['account_code'=>'unapplied_gateway_receipts','debit_minor'=>$n,'credit_minor'=>0],['account_code'=>'hotel_bank','debit_minor'=>0,'credit_minor'=>$n]];}
    public function prepare(Hotel $h,int $actor,string $id,array $in):array {
        abort_unless($this->enabled(),409,'Recovery disposition disabled.');
        return DB::transaction(function()use($h,$actor,$id,$in){
            $h=PlatformHotelAccess::lock((int)$h->id);abort_unless($this->enabled(),409);
            $r=$this->recovery($h,$id);
            abort_unless((int)$in['bankAmountMinor']===(int)$r->amount_minor&&$in['bankDate']>=$r->bank_date
                &&$in['bankDate']<=now($h->timezone?:'Asia/Manila')->toDateString(),422,'Full actual bank debit and matching date required.');
            $fields=['amount_minor'=>(int)$r->amount_minor,'bank_date'=>$in['bankDate'],'bank_reference'=>trim($in['bankReference']),
                'statement_reference'=>trim($in['statementReference']),'statement_sha256'=>$in['statementSha256'],
                'recipient_evidence_reference'=>trim($in['recipientEvidenceReference']),'recipient_evidence_sha256'=>$in['recipientEvidenceSha256']];
            $old=DB::table('live_recovery_dispositions')->where('hotel_id',$h->id)->where('exception_id',$id)->first();
            if($old!==null){foreach($fields as $k=>$v)abort_unless((string)$old->{$k}===(string)$v,409,'Disposition already reserved with different evidence.');if($old->status==='posted')$this->verify($h,$r,$old);return $this->present($old);}
            foreach(['live_gateway_payouts','live_gateway_payout_returns','live_dispute_recoveries','live_recovery_dispositions'] as $table)
                abort_if(DB::table($table)->where('hotel_id',$h->id)->where('bank_reference',$fields['bank_reference'])->exists(),409,'Bank evidence already assigned.');
            DB::table('live_recovery_dispositions')->insert(['exception_id'=>$id,'hotel_id'=>$h->id,...$fields,'status'=>'pending','prepared_by'=>$actor,'created_at'=>now(),'updated_at'=>now()]);
            return $this->present(DB::table('live_recovery_dispositions')->where('exception_id',$id)->firstOrFail());
        },3);
    }
    public function review(Hotel $h,int $actor,string $id,string $note):array{
        abort_unless($this->enabled(),409,'Recovery disposition disabled.');
        return DB::transaction(function()use($h,$actor,$id,$note){
            $h=PlatformHotelAccess::lock((int)$h->id);abort_unless($this->enabled(),409);
            $r=$this->recovery($h,$id);
            $d=DB::table('live_recovery_dispositions')->where('hotel_id',$h->id)->where('exception_id',$id)->lockForUpdate()->firstOrFail();
            abort_if((int)$d->prepared_by===$actor,403,'Independent review required.');
            if($d->status==='posted'){$this->verify($h,$r,$d);return $this->present($d);}
            abort_unless($d->status==='pending'&&(int)$d->amount_minor===(int)$r->amount_minor,409,'Disposition amount mismatch.');
            $clock=DB::table('financial_business_clocks')->where('hotel_id',$h->id)->lockForUpdate()->first();
            abort_unless($clock!==null&&$clock->status==='open'&&$clock->business_date===$d->bank_date,409,'Actual debit must match open financial date.');
            $j=app(FinancialJournalPostingService::class)->post((int)$h->id,'recovery-disposition-'.$id,'gateway_recovery_disposition',$id,
                'Reviewed return of recovered guest principal via bank',$this->lines((int)$r->amount_minor),$actor);
            DB::table('live_recovery_dispositions')->where('exception_id',$id)->update(['status'=>'posted','reviewed_by'=>$actor,'review_note'=>trim($note),'journal_id'=>$j,'updated_at'=>now()]);
            $d=DB::table('live_recovery_dispositions')->where('exception_id',$id)->firstOrFail();$this->verify($h,$r,$d);
            return $this->present($d);
        },3);
    }
    private function verify(Hotel $h,object $r,object $d):void{
        $q=DB::table('financial_posting_journals')->where('hotel_id',$h->id);$j=(clone $q)->where('source_type','gateway_recovery_disposition')->where('source_reference',$d->exception_id)->get();
        abort_unless($d->status==='posted'&&$d->journal_id!==null&&$d->reviewed_by!==null&&(int)$d->reviewed_by!==(int)$d->prepared_by
            &&(int)$d->amount_minor===(int)$r->amount_minor&&$j->count()===1&&(int)$j[0]->id===(int)$d->journal_id
            &&$j[0]->currency==='PHP'&&$j[0]->business_date===$d->bank_date&&$j[0]->reverses_journal_id===null
            &&!(clone $q)->where('reverses_journal_id',$d->journal_id)->exists(),409,'Disposition journal identity mismatch.');
        $lines=DB::table('financial_posting_lines')->where('journal_id',$d->journal_id)->orderBy('line_number')->get()->map(fn($l)=>['account_code'=>$l->account_code,'debit_minor'=>(int)$l->debit_minor,'credit_minor'=>(int)$l->credit_minor])->all();
        abort_unless($lines===$this->lines((int)$r->amount_minor),409,'Disposition journal amount mismatch.');
    }
    public function integrity(Hotel $h):array{
        if(!Schema::hasTable('live_recovery_dispositions'))return [];
        $issues=[];
        foreach(DB::table('live_recovery_dispositions')->where('hotel_id',$h->id)->where('status','posted')->cursor() as $d){
            try{$this->verify($h,$this->recovery($h,$d->exception_id),$d);}catch(\Throwable){$issues[]=['reason'=>'gateway_recovery_disposition_integrity_mismatch'];}
        }
        if(DB::table('financial_posting_journals as j')->where('j.hotel_id',$h->id)->where('j.source_type','gateway_recovery_disposition')
            ->whereNotExists(fn($q)=>$q->selectRaw('1')->from('live_recovery_dispositions as d')->whereColumn('d.hotel_id','j.hotel_id')->whereColumn('d.journal_id','j.id')->where('d.status','posted'))->exists())$issues[]=['reason'=>'orphan_gateway_recovery_disposition_journal'];
        return $issues;
    }
    public function isPosted(object $r):bool{return Schema::hasTable('live_recovery_dispositions')&&DB::table('live_recovery_dispositions')->where('hotel_id',$r->hotel_id)->where('exception_id',$r->exception_id)->where('status','posted')->exists();}
    public function preview(object $r):array{
        $d=DB::table('live_recovery_dispositions')->where('hotel_id',$r->hotel_id)->where('exception_id',$r->exception_id)->first();
        return ['enabled'=>$this->enabled(),'record'=>$d===null?null:$this->present($d)];
    }
    private function present(object $d):array{return ['status'=>$d->status,'amountMinor'=>(int)$d->amount_minor,'bankDate'=>$d->bank_date,'bankReference'=>$d->bank_reference,
        'statementReference'=>$d->statement_reference,'recipientEvidenceReference'=>$d->recipient_evidence_reference,'journalId'=>$d->journal_id===null?null:(string)$d->journal_id,
        'preparedBy'=>(string)$d->prepared_by,'reviewedBy'=>$d->reviewed_by===null?null:(string)$d->reviewed_by,'fundsSentByPms'=>false];}
}

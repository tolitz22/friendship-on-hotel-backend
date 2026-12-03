<?php
declare(strict_types=1);
namespace App\Services\Finance;
use App\Models\Hotel;
use App\Domain\Reservations\LiveGatewayMerchant;
use App\Services\PlatformHotelAccess;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

final class LiveDisputeRecoveryService {
    private function enabled():bool {
        return (bool)config('online_payments.live_dispute_recovery_enabled',false)
            &&(bool)config('online_payments.live_retrieval_enabled',false);
    }
    public function context(Hotel $hotel,string $id):array {
        $link=DB::table('live_gateway_chargebacks')->where('hotel_id',$hotel->id)->where('exception_id',$id)->firstOrFail();
        $e=DB::table('live_gateway_exceptions')->where('hotel_id',$hotel->id)->where('id',$id)->firstOrFail();
        $r=DB::table('online_booking_live_receipts')->where('hotel_id',$hotel->id)->where('hold_id',$link->hold_id)->firstOrFail();
        app(LiveGatewayChargebackService::class)->verify($hotel,$r,$e,$link);
        return [$e,$link];
    }
    /** Only a positive, adjustment-only payout equal to original principal. No inferred adjustment direction. */
    private function evidence(Hotel $hotel,object $e,string $payout,string $adjustment):array {
        $m=app(LiveGatewayMerchant::class)->forHotel($hotel);
        $entry=json_decode((string)config('online_payments.live_credentials','{}'),true)[(string)$hotel->id]??[];
        $dest=$entry['payoutBankDestinationSha256']??null;
        abort_unless($m['merchantId']===$e->merchant_id&&($entry['payoutOrganizationId']??null)===$e->organization_id&&is_string($dest),409,'Merchant mapping mismatch.');
        abort_unless(preg_match('/^po_[A-Za-z0-9]+$/D',$payout)&&preg_match('/^adj_[A-Za-z0-9]+$/D',$adjustment),422,'Invalid provider identity.');
        $http=Http::baseUrl('https://api.paymongo.com')->withBasicAuth($m['secretKey'],'')->acceptJson()->connectTimeout(4)->timeout(12)->withOptions(['allow_redirects'=>false]);
        try {
            $resource=$http->get('/v1/payouts/'.$payout)->throw()->json('data');
            $page=$http->get('/v1/payouts/'.$payout.'/transactions',['limit'=>100])->throw()->json();
        }catch(\Throwable){abort(503,'Recovery evidence retrieval unavailable.');}
        $a=$resource['attributes']??[];$n=(int)$e->amount_minor;
        $bank=$a['bank_id']??null;$account=$a['bank_account_number']??null;$time=$a['status_updated_at']??null;
        abort_unless(($resource['id']??null)===$payout&&($resource['type']??null)==='payout'&&($a['status']??null)==='deposited'
            &&($a['organization']['id']??null)===$e->organization_id&&($a['currency']??null)==='PHP'
            &&is_string($bank)&&is_string($account)&&hash_equals($dest,hash('sha256',$bank.':'.$account))
            &&($a['last_payout_transfer']['receiver_account_number']??null)===$account
            &&($a['amount']??null)===0&&($a['adjustment_amount']??null)===$n&&($a['net_amount']??null)===$n
            &&($a['converted_net_amount']??null)===$n&&is_int($time)&&$time>0&&$time<=now()->timestamp,409,'Standalone deposited principal recovery required.');
        foreach(['fee','refund_amount','dispute_amount','digital_tax','digital_withholding_vat_amount','tax_amount','foreign_fee'] as $f)
            abort_unless(($a[$f]??0)===0,409,'Mixed recovery or additional deductions unsupported.');
        abort_unless(($a['taxes']??[])===[]&&is_array($page['data']??null)&&array_is_list($page['data'])&&count($page['data'])===1
            &&is_array($page['pagination']??null)&&array_key_exists('next_cursor',$page['pagination'])&&$page['pagination']['next_cursor']===null,409,'Exact single adjustment payout required.');
        $t=$page['data'][0];$v=$t['attributes']??[];$balance=$v['balance_transaction_id']??null;$ts=$v['transaction_at']??null;
        abort_unless(($t['id']??null)===$adjustment&&($t['type']??null)==='adjustment'&&($v['amount']??null)===$n
            &&($v['currency']??null)==='PHP'&&($v['livemode']??null)===true&&($v['organization_id']??null)===$e->organization_id
            &&($v['payout_id']??null)===$payout&&is_string($balance)&&preg_match('/^[A-Za-z0-9_-]{3,120}$/D',$balance)
            &&is_int($ts)&&$ts>=CarbonImmutable::parse($e->provider_transaction_at,config('app.timezone','UTC'))->timestamp&&$ts<=$time,409,'Adjustment evidence does not qualify.');
        $data=['provider_payout_id'=>$payout,'adjustment_id'=>$adjustment,'balance_transaction_id'=>$balance,
            'amount_minor'=>$n,'provider_deposit_date'=>CarbonImmutable::createFromTimestamp($time,$hotel->timezone?:'Asia/Manila')->toDateString()];
        return [...$data,'evidence_sha256'=>hash('sha256',json_encode([$data,$m['merchantId'],$m['fingerprint'],$dest,$e->organization_id,$ts,$time],JSON_THROW_ON_ERROR))];
    }
    public function prepare(Hotel $hotel,int $actor,string $id,array $input):array {
        abort_unless($this->enabled(),409,'Recovery disabled.');
        [$e,$link]=$this->context($hotel,$id);
        $proof=$this->evidence($hotel,$e,$input['payoutId'],$input['adjustmentId']);
        abort_unless((int)$input['bankAmountMinor']===$proof['amount_minor']&&$input['bankDate']>=$proof['provider_deposit_date']
            &&$input['bankDate']>=$link->decision_date&&$input['bankDate']<=now($hotel->timezone?:'Asia/Manila')->toDateString(),422,'Actual bank credit amount/date mismatch.');
        return DB::transaction(function()use($hotel,$actor,$id,$input,$proof){
            $hotel=PlatformHotelAccess::lock((int)$hotel->id);abort_unless($this->enabled(),409);
            [$e,$link]=$this->context($hotel,$id);
            $fields=[...$proof,'bank_date'=>$input['bankDate'],'bank_reference'=>trim($input['bankReference']),
                'decision_reference'=>trim($input['decisionReference']),'decision_sha256'=>$input['decisionSha256'],
                'statement_reference'=>trim($input['statementReference']),'statement_sha256'=>$input['statementSha256']];
            abort_if(DB::table('live_recovery_dispositions')->where('hotel_id',$hotel->id)->where('bank_reference',$fields['bank_reference'])->exists(),409,'Bank reference reserved for recovery disposition.');
            $old=DB::table('live_dispute_recoveries')->where('hotel_id',$hotel->id)->where('exception_id',$id)->first();
            if($old!==null){
                foreach($fields as $k=>$v)abort_unless((string)$old->{$k}===(string)$v,409,'Recovery already prepared with different evidence.');
                if($old->status==='posted')$this->verify($hotel,$old,$e);
                return $this->present($old);
            }
            abort_if(DB::table('live_gateway_payouts')->where('provider_payout_id',$proof['provider_payout_id'])->exists()
                ||DB::table('live_gateway_payout_items')->where('balance_transaction_id',$proof['balance_transaction_id'])->exists()
                ||DB::table('live_gateway_payout_refunds')->where('balance_transaction_id',$proof['balance_transaction_id'])->exists()
                ||DB::table('live_gateway_exceptions')->where('balance_transaction_id',$proof['balance_transaction_id'])->exists()
                ||DB::table('live_dispute_recoveries')->where('provider_payout_id',$proof['provider_payout_id'])->orWhere('adjustment_id',$proof['adjustment_id'])->orWhere('balance_transaction_id',$proof['balance_transaction_id'])->exists(),409,'Provider evidence already assigned.');
            abort_if(DB::table('live_gateway_payouts')->where('hotel_id',$hotel->id)->where('bank_reference',$fields['bank_reference'])->exists()
                ||DB::table('live_gateway_payout_returns')->where('hotel_id',$hotel->id)->where('bank_reference',$fields['bank_reference'])->exists()
                ||DB::table('live_dispute_recoveries')->where('hotel_id',$hotel->id)->where(fn($q)=>$q->where('bank_reference',$fields['bank_reference'])->orWhere('decision_reference',$fields['decision_reference']))->exists(),409,'Bank or decision reference reused.');
            GatewayPayoutTransactionClaim::claim($hotel,$proof['balance_transaction_id'],'recovery',$id);
            DB::table('live_dispute_recoveries')->insert(['exception_id'=>$id,'hotel_id'=>$hotel->id,...$fields,'status'=>'pending','prepared_by'=>$actor,'created_at'=>now(),'updated_at'=>now()]);
            return $this->present(DB::table('live_dispute_recoveries')->where('exception_id',$id)->firstOrFail());
        },3);
    }
    private function lines(int $n):array {
        return [['account_code'=>'hotel_bank','debit_minor'=>$n,'credit_minor'=>0],['account_code'=>'unapplied_gateway_receipts','debit_minor'=>0,'credit_minor'=>$n]];
    }
    public function review(Hotel $hotel,int $actor,string $id,string $note):array {
        abort_unless($this->enabled(),409,'Recovery disabled.');
        [$e]=$this->context($hotel,$id);
        $initial=DB::table('live_dispute_recoveries')->where('hotel_id',$hotel->id)->where('exception_id',$id)->firstOrFail();
        abort_if((int)$initial->prepared_by===$actor,403,'Independent reviewer required.');
        $proof=$initial->status==='posted'?null:$this->evidence($hotel,$e,$initial->provider_payout_id,$initial->adjustment_id);
        return DB::transaction(function()use($hotel,$actor,$id,$note,$proof){
            $hotel=PlatformHotelAccess::lock((int)$hotel->id);abort_unless($this->enabled(),409);
            [$e]=$this->context($hotel,$id);
            $r=DB::table('live_dispute_recoveries')->where('hotel_id',$hotel->id)->where('exception_id',$id)->lockForUpdate()->firstOrFail();
            abort_if((int)$r->prepared_by===$actor,403,'Independent reviewer required.');
            if($r->status==='posted'){$this->verify($hotel,$r,$e);return $this->present($r);}
            abort_unless($r->status==='pending'&&$proof!==null&&hash_equals($r->evidence_sha256,$proof['evidence_sha256'])
                &&(int)$r->amount_minor===$proof['amount_minor'],409,'Recovery evidence changed.');
            abort_if(\App\Domain\Reservations\LiveGatewayWebhookService::returnedPayout((int)$hotel->id,$r->provider_payout_id),409,'Recovery payout return requires separate reconciliation.');
            $clock=DB::table('financial_business_clocks')->where('hotel_id',$hotel->id)->lockForUpdate()->first();
            abort_unless($clock!==null&&$clock->status==='open'&&$clock->business_date===$r->bank_date,409,'Bank credit must match open business date.');
            $j=app(FinancialJournalPostingService::class)->post((int)$hotel->id,'gateway-recovery-'.$id,'gateway_dispute_recovery',$id,
                'Reviewed standalone recovered guest principal deposited to bank',$this->lines((int)$r->amount_minor),$actor);
            DB::table('live_dispute_recoveries')->where('exception_id',$id)->update(['status'=>'posted','journal_id'=>$j,'reviewed_by'=>$actor,'review_note'=>trim($note),'updated_at'=>now()]);
            $r=DB::table('live_dispute_recoveries')->where('exception_id',$id)->firstOrFail();$this->verify($hotel,$r,$e);
            return $this->present($r);
        },3);
    }
    public function verify(Hotel $hotel,object $r,object $e):void {
        $q=DB::table('financial_posting_journals')->where('hotel_id',$hotel->id);
        $j=(clone $q)->where('source_type','gateway_dispute_recovery')->where('source_reference',$e->id)->get();
        abort_unless($r->status==='posted'&&$r->journal_id!==null&&$r->reviewed_by!==null&&(int)$r->reviewed_by!==(int)$r->prepared_by
            &&(int)$r->amount_minor===(int)$e->amount_minor&&$j->count()===1&&(int)$j[0]->id===(int)$r->journal_id
            &&$j[0]->currency==='PHP'&&$j[0]->business_date===$r->bank_date&&$j[0]->reverses_journal_id===null
            &&!(clone $q)->where('reverses_journal_id',$r->journal_id)->exists(),409,'Recovery journal linkage mismatch.');
        $actual=DB::table('financial_posting_lines')->where('journal_id',$r->journal_id)->orderBy('line_number')->get()
            ->map(fn($l)=>['account_code'=>$l->account_code,'debit_minor'=>(int)$l->debit_minor,'credit_minor'=>(int)$l->credit_minor])->all();
        abort_unless($actual===$this->lines((int)$r->amount_minor),409,'Recovery journal amounts mismatch.');
    }
    public function integrity(Hotel $hotel):array {
        if(!Schema::hasTable('live_dispute_recoveries'))return [];
        $issues=[];
        foreach(DB::table('live_dispute_recoveries')->where('hotel_id',$hotel->id)->where('status','posted')->get() as $r){
            try{[$e]=$this->context($hotel,$r->exception_id);$this->verify($hotel,$r,$e);}
            catch(\Throwable){$issues[]=['reason'=>'gateway_dispute_recovery_integrity_mismatch'];}
        }
        if(DB::table('financial_posting_journals as j')->where('j.hotel_id',$hotel->id)->where('j.source_type','gateway_dispute_recovery')
            ->whereNotExists(fn($q)=>$q->selectRaw('1')->from('live_dispute_recoveries as r')->whereColumn('r.hotel_id','j.hotel_id')->whereColumn('r.journal_id','j.id')->where('r.status','posted'))->exists())$issues[]=['reason'=>'orphan_gateway_recovery_journal'];
        return [...$issues,...app(RecoveryDispositionService::class)->integrity($hotel)];
    }
    public function preview(object $e,?object $link):array {
        $r=$link===null?null:DB::table('live_dispute_recoveries')->where('hotel_id',$e->hotel_id)->where('exception_id',$e->id)->first();
        return ['enabled'=>$this->enabled(),'eligible'=>$link!==null&&$r===null,'record'=>$r===null?null:$this->present($r)];
    }
    private function present(object $r):array {
        return ['status'=>$r->status,'amountMinor'=>(int)$r->amount_minor,'payoutId'=>$r->provider_payout_id,'adjustmentId'=>$r->adjustment_id,
            'bankDate'=>$r->bank_date,'bankReference'=>$r->bank_reference,'statementReference'=>$r->statement_reference,
            'decisionReference'=>$r->decision_reference,'preparedBy'=>(string)$r->prepared_by,'reviewedBy'=>$r->reviewed_by===null?null:(string)$r->reviewed_by,
            'journalId'=>$r->journal_id===null?null:(string)$r->journal_id,'requiresDisposition'=>!app(RecoveryDispositionService::class)->isPosted($r),'disposition'=>app(RecoveryDispositionService::class)->preview($r),'outcomeApiVerified'=>false];
    }
}

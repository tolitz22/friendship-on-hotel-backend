<?php
declare(strict_types=1);
namespace App\Services\Finance;

use App\Domain\Reservations\LiveGatewayMerchant;
use App\Models\Hotel;
use App\Services\PlatformHotelAccess;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

/** Reverses a previously booked bank receipt, never initiates a transfer. */
final class LiveGatewayPayoutReturnService {
    public function enabled():bool {
        return (bool)config('online_payments.live_payout_return_enabled',false)
            &&(bool)config('online_payments.live_payout_enabled',false)
            &&(bool)config('online_payments.live_retrieval_enabled',false);
    }
    private function gate():void {abort_unless($this->enabled(),409,'Payout return reconciliation disabled.');}
    private function payout(Hotel $hotel,string $id,bool $lock=false):object {
        $q=DB::table('live_gateway_payouts')->where('hotel_id',$hotel->id)->where('id',$id)->where('status','posted');
        return ($lock?$q->lockForUpdate():$q)->firstOrFail();
    }
    private function evidence(Hotel $hotel,object $p):array {
        $m=app(LiveGatewayMerchant::class)->forHotel($hotel);
        abort_unless($p->merchant_id===$m['merchantId']&&hash_equals($p->credential_fingerprint,$m['fingerprint']),409,'Merchant configuration changed.');
        $config=json_decode((string)config('online_payments.live_credentials','{}'),true)[(string)$hotel->id]??[];
        abort_unless(($config['payoutOrganizationId']??null)===$p->organization_id
            &&($config['payoutBankDestinationSha256']??null)===$p->bank_destination_sha256,409,'Merchant organization or bank destination changed.');
        abort_unless(preg_match('/^po_[A-Za-z0-9]+$/D',$p->provider_payout_id),409,'Invalid stored payout identity.');
        try{$r=Http::baseUrl('https://api.paymongo.com')->withBasicAuth($m['secretKey'],'')->acceptJson()->connectTimeout(4)->timeout(12)
            ->withOptions(['allow_redirects'=>false])->get('/v1/payouts/'.$p->provider_payout_id)->throw()->json('data');}
        catch(\Throwable){abort(503,'Provider return verification unavailable.');}
        $a=$r['attributes']??[];$transfer=$a['last_payout_transfer']??[];$bank=$a['bank_id']??null;$account=$a['bank_account_number']??null;
        $time=$a['status_updated_at']??null;$tid=$transfer['id']??null;
        abort_unless(($r['id']??null)===$p->provider_payout_id&&($r['type']??null)==='payout'
            &&($a['status']??null)==='returned'&&($transfer['status']??null)==='returned'
            &&($a['organization']['id']??null)===$p->organization_id&&($a['currency']??null)==='PHP'
            &&is_string($bank)&&is_string($account)&&hash_equals($p->bank_destination_sha256,hash('sha256',$bank.':'.$account))
            &&($transfer['receiver_account_number']??null)===$account&&is_string($tid)&&preg_match('/^[A-Za-z0-9_-]{3,160}$/D',$tid)
            &&($a['amount']??null)===(int)$p->gross_minor&&($a['fee']??null)===(int)$p->fee_minor
            &&($a['refund_amount']??0)===(int)$p->refund_offset_minor&&($a['net_amount']??null)===(int)$p->net_minor
            &&($a['converted_net_amount']??null)===(int)$p->net_minor&&is_int($time)&&$time>0&&$time<=now()->timestamp,409,'Returned payout evidence does not match original bank receipt.');
        foreach(['adjustment_amount','dispute_amount','digital_tax','digital_withholding_vat_amount','tax_amount','foreign_fee'] as $f)
            abort_unless(($a[$f]??0)===0,409,'Complex returned payout requires separate review.');
        abort_unless(($a['taxes']??[])===[],409,'Unsupported return taxes.');
        $date=CarbonImmutable::createFromTimestamp($time,$hotel->timezone?:'Asia/Manila')->toDateString();
        abort_unless($date>=$p->provider_deposit_date,409,'Return predates original payout.');
        $proof=['provider_transfer_id'=>$tid,'amount_minor'=>(int)$p->net_minor,'provider_return_date'=>$date];
        return [...$proof,'evidence_sha256'=>hash('sha256',json_encode([$p->provider_payout_id,$p->merchant_id,$p->organization_id,$p->bank_destination_sha256,$time,$proof],JSON_THROW_ON_ERROR))];
    }
    public function prepare(Hotel $hotel,int $actor,string $id,array $input):array {
        $this->gate();$p=$this->payout($hotel,$id);$e=$this->evidence($hotel,$p);
        abort_unless((int)$input['bankAmountMinor']===$e['amount_minor']&&$input['bankReturnDate']>=$e['provider_return_date']
            &&$input['bankReturnDate']>= $p->bank_deposit_date&&$input['bankReturnDate']<=now($hotel->timezone?:'Asia/Manila')->toDateString(),422,'Actual bank return must match payout net and dates.');
        return DB::transaction(function()use($hotel,$actor,$id,$input,$e){
            $hotel=PlatformHotelAccess::lock((int)$hotel->id);$this->gate();$p=$this->payout($hotel,$id,true);
            $fields=[...$e,'bank_return_date'=>$input['bankReturnDate'],'bank_reference'=>trim($input['bankReference']),
                'statement_reference'=>trim($input['statementReference']),'statement_sha256'=>$input['statementSha256']];
            abort_if(DB::table('live_dispute_recoveries')->where('hotel_id',$hotel->id)->where('bank_reference',$fields['bank_reference'])->exists(),409,'Bank reference reserved for recovery.');
            abort_if(DB::table('live_recovery_dispositions')->where('hotel_id',$hotel->id)->where('bank_reference',$fields['bank_reference'])->exists(),409,'Bank reference reserved for recovery disposition.');
            $old=DB::table('live_gateway_payout_returns')->where('hotel_id',$hotel->id)->where('payout_id',$id)->first();
            if($old!==null){
                foreach($fields as $k=>$v)abort_unless((string)$old->{$k}===(string)$v,409,'Return already recorded with different evidence.');
                if($old->status==='posted')$this->verifiedReversal($hotel,$p);
                return $this->presentFor($p);
            }
            app(LiveGatewayPayoutService::class)->verifyPosted($hotel,$p);
            abort_if(DB::table('live_gateway_payout_returns')->where('provider_transfer_id',$e['provider_transfer_id'])->exists()
                ||DB::table('live_gateway_payout_returns')->where('hotel_id',$hotel->id)->where('bank_reference',$fields['bank_reference'])->exists()
                ||DB::table('live_gateway_payouts')->where('hotel_id',$hotel->id)->where('bank_reference',$fields['bank_reference'])->exists(),409,'Bank return or provider transfer already used.');
            DB::table('live_gateway_payout_returns')->insert(['payout_id'=>$id,'hotel_id'=>$hotel->id,...$fields,'status'=>'pending','prepared_by'=>$actor,'created_at'=>now(),'updated_at'=>now()]);
            return $this->presentFor($p);
        },3);
    }
    public function review(Hotel $hotel,int $actor,string $id,string $note):array {
        $this->gate();$p=$this->payout($hotel,$id);
        $initial=DB::table('live_gateway_payout_returns')->where('hotel_id',$hotel->id)->where('payout_id',$id)->firstOrFail();
        abort_if((int)$initial->prepared_by===$actor,403,'Independent bank return review required.');
        $e=$initial->status==='posted'?null:$this->evidence($hotel,$p);
        return DB::transaction(function()use($hotel,$actor,$id,$note,$e){
            $hotel=PlatformHotelAccess::lock((int)$hotel->id);$this->gate();$p=$this->payout($hotel,$id,true);
            $r=DB::table('live_gateway_payout_returns')->where('hotel_id',$hotel->id)->where('payout_id',$id)->lockForUpdate()->firstOrFail();
            abort_if((int)$r->prepared_by===$actor,403,'Independent bank return review required.');
            if($r->status==='posted'){$this->verifiedReversal($hotel,$p);return $this->presentFor($p);}
            abort_unless($r->status==='pending'&&$e!==null&&hash_equals($r->evidence_sha256,$e['evidence_sha256'])
                &&(int)$r->amount_minor===$e['amount_minor'],409,'Return evidence changed.');
            app(LiveGatewayPayoutService::class)->verifyPosted($hotel,$p);
            $clock=DB::table('financial_business_clocks')->where('hotel_id',$hotel->id)->lockForUpdate()->first();
            abort_unless($clock!==null&&$clock->status==='open'&&$clock->business_date===$r->bank_return_date,409,'Return must match the open bank business date.');
            $journal=app(FinancialJournalPostingService::class)->post((int)$hotel->id,'gateway-return-'.$id,'gateway_payout_return',
                $p->provider_payout_id,'Reviewed returned bank payout',$this->lines((int)$p->net_minor),$actor,(int)$p->journal_id);
            DB::table('live_gateway_payout_returns')->where('payout_id',$id)->update(['status'=>'posted','journal_id'=>$journal,'reviewed_by'=>$actor,'review_note'=>trim($note),'updated_at'=>now()]);
            $this->verifiedReversal($hotel,$p);
            return $this->presentFor($p);
        },3);
    }
    private function lines(int $n):array {
        return [['account_code'=>'hotel_bank','debit_minor'=>0,'credit_minor'=>$n],['account_code'=>'gateway_clearing','debit_minor'=>$n,'credit_minor'=>0]];
    }
    public function verifiedReversal(Hotel $hotel,object $p):?int {
        if(!Schema::hasTable('live_gateway_payout_returns'))return null;
        $r=DB::table('live_gateway_payout_returns')->where('hotel_id',$hotel->id)->where('payout_id',$p->id)->first();
        if($r===null||$r->status==='pending')return null;
        abort_unless($r->status==='posted'&&$r->journal_id!==null&&$r->reviewed_by!==null&&(int)$r->reviewed_by!==(int)$r->prepared_by
            &&(int)$r->amount_minor===(int)$p->net_minor,409,'Return review linkage mismatch.');
        $q=DB::table('financial_posting_journals')->where('hotel_id',$hotel->id);
        $j=(clone $q)->where('source_type','gateway_payout_return')->where('source_reference',$p->provider_payout_id)->get();
        abort_unless($j->count()===1&&(int)$j[0]->id===(int)$r->journal_id&&(int)$j[0]->reverses_journal_id===(int)$p->journal_id
            &&$j[0]->currency==='PHP'&&$j[0]->business_date===$r->bank_return_date
            &&!(clone $q)->where('reverses_journal_id',$r->journal_id)->exists(),409,'Return journal mismatch.');
        $actual=DB::table('financial_posting_lines')->where('journal_id',$r->journal_id)->orderBy('line_number')->get()
            ->map(fn($l)=>['account_code'=>$l->account_code,'debit_minor'=>(int)$l->debit_minor,'credit_minor'=>(int)$l->credit_minor])->all();
        abort_unless($actual===$this->lines((int)$p->net_minor),409,'Return journal amounts mismatch.');
        app(LiveGatewayPayoutService::class)->verifyPosted($hotel,$p,(int)$r->journal_id);
        return (int)$r->journal_id;
    }
    public function hasOrphanJournal(Hotel $hotel):bool {
        if(!Schema::hasTable('live_gateway_payout_returns'))return false;
        return DB::table('financial_posting_journals as j')->where('j.hotel_id',$hotel->id)->where('j.source_type','gateway_payout_return')
            ->whereNotExists(fn($q)=>$q->selectRaw('1')->from('live_gateway_payout_returns as r')->whereColumn('r.hotel_id','j.hotel_id')->whereColumn('r.journal_id','j.id')->where('r.status','posted'))->exists();
    }
    public function hasIntegrityIssue(Hotel $hotel):bool {
        if($this->hasOrphanJournal($hotel))return true;
        foreach(DB::table('live_gateway_payout_returns')->where('hotel_id',$hotel->id)->where('status','posted')->get() as $r){
            try{$this->verifiedReversal($hotel,$this->payout($hotel,$r->payout_id));}catch(\Throwable){return true;}
        }
        return false;
    }
    public function presentFor(object $p):?array {
        if(!Schema::hasTable('live_gateway_payout_returns'))return null;
        $r=DB::table('live_gateway_payout_returns')->where('hotel_id',$p->hotel_id)->where('payout_id',$p->id)->first();
        if($r===null)return null;
        return ['status'=>$r->status,'amountMinor'=>(int)$r->amount_minor,'providerReturnDate'=>$r->provider_return_date,'bankReturnDate'=>$r->bank_return_date,
            'bankReference'=>$r->bank_reference,'statementReference'=>$r->statement_reference,'statementSha256'=>$r->statement_sha256,
            'preparedBy'=>(string)$r->prepared_by,'reviewedBy'=>$r->reviewed_by===null?null:(string)$r->reviewed_by,'reviewNote'=>$r->review_note,
            'journalId'=>$r->journal_id===null?null:(string)$r->journal_id];
    }
}

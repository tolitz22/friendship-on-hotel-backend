<?php
declare(strict_types=1);
namespace App\Services\Finance;
use App\Models\Hotel;
use App\Domain\Reservations\LiveGatewayMerchant;
use App\Domain\Reservations\LiveGatewayWebhookService;
use App\Services\PlatformHotelAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Carbon\CarbonImmutable;

final class LiveRefundRequestService {
    public function enabled():bool {
        return (bool)config('online_payments.live_refund_submission_enabled',false)
            &&(bool)config('online_payments.live_retrieval_enabled',false)
            &&(bool)config('online_payments.live_exception_import_enabled',false)
            &&(bool)config('online_payments.live_refund_posting_enabled',false);
    }
    private function gate(Hotel $hotel):void {abort_unless($this->enabled() && OnlinePaymentReleaseReadiness::authorized($hotel,'refund'),409,'Live refund submission is not released for this hotel.');}
    private function row(Hotel $h,string $id,bool $lock=false):object {
        $q=DB::table('live_refund_submissions')->where('hotel_id',$h->id)->where('hold_id',$id);
        return ($lock?$q->lockForUpdate():$q)->firstOrFail();
    }
    private function receipt(Hotel $h,string $id):object {
        $r=DB::table('online_booking_live_receipts')->where('hotel_id',$h->id)->where('hold_id',$id)->firstOrFail();
        $hold=DB::table('online_booking_holds')->where('hotel_id',$h->id)->where('id',$id)->first();
        abort_unless($r->mode==='live'&&$r->currency==='PHP'&&$r->status==='verified'&&$r->reservation_record_id===null
            &&$r->folio_payment_record_id===null&&$r->receipt_journal_id===null&&$r->deposit_journal_id===null
            &&(int)$r->gross_minor>=100&&(int)$r->gross_minor<=100000000&&$hold!==null
            &&(in_array($hold->status,['expired','released'],true)||($hold->status==='held'&&CarbonImmutable::parse($hold->expires_at,config('app.timezone','UTC'))->isPast())),409,'Only untouched expired-hold live receipts qualify.');
        abort_if(DB::table('live_gateway_exceptions')->where('hotel_id',$h->id)->where('provider_payment_id',$r->provider_payment_id)->exists()
            ||DB::table('online_booking_payments')->where('hold_id',$id)->orWhere('provider_payment_id',$r->provider_payment_id)->orWhere('provider_session_id',$r->provider_session_id)->exists()
            ||DB::table('live_gateway_payout_items')->where('hold_id',$id)->exists(),409,'Existing refund, dispute, sandbox or payout evidence requires manual reconciliation.');
        LiveGatewayWebhookService::assertNoPendingRisk($h,$r->provider_payment_id);
        return $r;
    }
    private function merchant(Hotel $h,object $r):array {
        $m=app(LiveGatewayMerchant::class)->forHotel($h);
        if(isset($r->provider_session_id)){
            $s=DB::table('online_booking_live_sessions')->where('hotel_id',$h->id)->where('hold_id',$r->hold_id)->first();
            abort_unless($s!==null&&$s->provider_session_id===$r->provider_session_id&&$s->merchant_id===$m['merchantId']
                &&hash_equals($s->credential_fingerprint,$m['fingerprint'])&&in_array($s->status,['verified','late_payment'],true)
                &&(int)$s->amount_minor===(int)$r->gross_minor,409,'Original checkout merchant evidence missing or changed.');
        }
        abort_unless($m['merchantId']===$r->merchant_id&&(!isset($r->credential_fingerprint)||hash_equals($r->credential_fingerprint,$m['fingerprint'])),409,'Merchant changed.');
        return $m;
    }
    private function http(array $m) {
        return Http::baseUrl('https://api.paymongo.com')->withBasicAuth($m['secretKey'],'')->acceptJson()->connectTimeout(4)->timeout(12)->withOptions(['allow_redirects'=>false]);
    }
    public function prepare(Hotel $h,int $actor,string $id,string $reason):array {
        $this->gate($h);
        return DB::transaction(function()use($h,$actor,$id,$reason){
            $h=PlatformHotelAccess::lock((int)$h->id);$this->gate($h);
            $old=DB::table('live_refund_submissions')->where('hotel_id',$h->id)->where('hold_id',$id)->first();
            if($old!==null){abort_unless($old->reason===trim($reason),409,'Refund request already reserved.');return $this->present($old);}
            $r=$this->receipt($h,$id);$m=$this->merchant($h,$r);
            DB::table('live_refund_submissions')->insert(['hold_id'=>$id,'hotel_id'=>$h->id,'provider_payment_id'=>$r->provider_payment_id,
                'merchant_id'=>$m['merchantId'],'credential_fingerprint'=>$m['fingerprint'],'request_id'=>(string)Str::uuid(),
                'amount_minor'=>$r->gross_minor,'reason'=>trim($reason),'status'=>'prepared','prepared_by'=>$actor,'created_at'=>now(),'updated_at'=>now()]);
            return $this->present($this->row($h,$id));
        },3);
    }
    private function proof(object $row,mixed $resource):array {
        $a=$resource['attributes']??[];$id=$resource['id']??null;
        abort_unless(is_string($id)&&preg_match('/^ref_[A-Za-z0-9]+$/D',$id)&&($resource['type']??null)==='refund'
            &&($a['livemode']??null)===true&&($a['currency']??null)==='PHP'
            &&($a['payment_id']??null)===$row->provider_payment_id&&($a['amount']??null)===(int)$row->amount_minor
            &&($a['notes']??null)==='PMS refund '.$row->request_id&&in_array($a['status']??null,['pending','processing','succeeded','failed'],true)
            &&($row->provider_refund_id===null||$row->provider_refund_id===$id),409,'Provider refund identity or evidence mismatch.');
        return ['provider_refund_id'=>$id,'provider_status'=>$a['status'],'evidence_sha256'=>hash('sha256',json_encode([$id,$a['payment_id'],$a['amount'],$a['status'],$a['notes']],JSON_THROW_ON_ERROR))];
    }
    private function saveProof(Hotel $h,string $id,array $proof):array {
        return DB::transaction(function()use($h,$id,$proof){
            PlatformHotelAccess::lock((int)$h->id);$r=$this->row($h,$id,true);
            abort_unless(in_array($r->status,['attempted','unknown','provider_pending','provider_succeeded','provider_failed'],true)
                &&($r->provider_refund_id===null||$r->provider_refund_id===$proof['provider_refund_id']),409,'Refund identity changed.');
            // Never regress a confirmed success or allow a second submission.
            abort_if($r->provider_status==='succeeded'&&$proof['provider_status']!=='succeeded',409,'Provider success evidence changed.');
            DB::table('live_refund_submissions')->where('hold_id',$id)->update([...$proof,
                'status'=>match($proof['provider_status']){'succeeded'=>'provider_succeeded','failed'=>'provider_failed',default=>'provider_pending'},'updated_at'=>now()]);
            return $this->present($this->row($h,$id));
        },3);
    }
    public function submit(Hotel $h,int $actor,string $id,string $note):array {
        $this->gate($h);$initial=$this->row($h,$id);
        abort_if((int)$initial->prepared_by===$actor,403,'Independent approval required.');
        if($initial->status!=='prepared')return $this->present($initial);
        $m=$this->merchant($h,$initial);$r=$this->receipt($h,$id);
        // Fail closed if the provider cannot explicitly show an empty refund history.
        try{$resource=$this->http($m)->get('/v1/payments/'.$r->provider_payment_id)->throw()->json('data');}
        catch(\Throwable){abort(503,'Original payment verification unavailable.');}
        $a=$resource['attributes']??[];
        abort_unless(($resource['id']??null)===$r->provider_payment_id&&($resource['type']??null)==='payment'
            &&($a['livemode']??null)===true&&($a['currency']??null)==='PHP'&&($a['status']??null)==='paid'
            &&($a['amount']??null)===(int)$r->gross_minor&&($a['refunds']??null)===[],409,'Provider must confirm paid amount and explicit empty refund history.');
        $claimed=DB::transaction(function()use($h,$actor,$id,$note,$initial){
            $h=PlatformHotelAccess::lock((int)$h->id);$this->gate($h);$row=$this->row($h,$id,true);
            if($row->status!=='prepared')return false;
            abort_if((int)$row->prepared_by===$actor,403);$r=$this->receipt($h,$id);$this->merchant($h,$r);$this->merchant($h,$row);
            abort_unless($r->provider_payment_id===$row->provider_payment_id&&(int)$r->gross_minor===(int)$row->amount_minor,409,'Receipt changed.');
            DB::table('live_refund_submissions')->where('hold_id',$id)->update(['status'=>'attempted','approved_by'=>$actor,
                'approval_note'=>trim($note),'attempted_at'=>now(),'updated_at'=>now()]);
            return true;
        },3);
        if(!$claimed)return $this->present($this->row($h,$id));
        // Committed one-shot claim BEFORE network I/O. No retries, even after timeouts or crashes.
        try {
            $response=$this->http($m)->post('/v1/refunds',['data'=>['attributes'=>['amount'=>(int)$initial->amount_minor,
                'payment_id'=>$initial->provider_payment_id,'reason'=>'others','notes'=>'PMS refund '.$initial->request_id]]])->throw()->json('data');
            return $this->saveProof($h,$id,$this->proof($initial,$response));
        }catch(\Throwable){
            DB::table('live_refund_submissions')->where('hotel_id',$h->id)->where('hold_id',$id)->where('status','attempted')
                ->update(['status'=>'unknown','updated_at'=>now()]);
            return $this->present($this->row($h,$id));
        }
    }
    public function verify(Hotel $h,string $id,string $refundId):array {
        // Read-only verification remains available after withdrawal of submission approval.
        abort_unless(config('online_payments.live_retrieval_enabled',false),409,'Live retrieval disabled.');
        $r=$this->row($h,$id);
        abort_unless($r->attempted_at!==null&&$r->approved_by!==null,409,'No authorized submission.');
        abort_unless($r->provider_refund_id===null||$r->provider_refund_id===$refundId,409,'Refund identity differs.');
        $m=$this->merchant($h,$r);
        try{$resource=$this->http($m)->get('/v1/refunds/'.$refundId)->throw()->json('data');}
        catch(\Throwable){abort(503,'Refund retrieval unavailable. Never resubmit an ambiguous request.');}
        return $this->saveProof($h,$id,$this->proof($r,$resource));
    }
    private function posted(object $r):bool {
        return $r->provider_refund_id!==null&&$r->provider_status==='succeeded'
            &&DB::table('live_gateway_exceptions')->where('hotel_id',$r->hotel_id)->where('provider_payment_id',$r->provider_payment_id)
                ->where('provider_resource_id',$r->provider_refund_id)->where('kind','refund')->where('amount_minor',$r->amount_minor)
                ->where('status','posted')->whereNotNull('refund_journal_id')->exists();
    }
    public function unresolved(int $hotel):bool {
        foreach(DB::table('live_refund_submissions')->where('hotel_id',$hotel)->cursor() as $r)if(!$this->posted($r))return true;
        return false;
    }
    public function index(Hotel $h):array {
        return ['hotelId'=>(string)$h->id,'enabled'=>$this->enabled() && OnlinePaymentReleaseReadiness::authorized($h,'refund'),'verificationEnabled'=>(bool)config('online_payments.live_retrieval_enabled',false),'requests'=>DB::table('live_refund_submissions')->where('hotel_id',$h->id)
            ->orderByDesc('created_at')->limit(100)->get()->map(fn($r)=>$this->present($r))->all()];
    }
    private function present(object $r):array {
        return ['holdId'=>$r->hold_id,'paymentId'=>$r->provider_payment_id,'requestId'=>$r->request_id,'amountMinor'=>(int)$r->amount_minor,
            'status'=>$r->status,'reason'=>$r->reason,'preparedBy'=>(string)$r->prepared_by,'approvedBy'=>$r->approved_by===null?null:(string)$r->approved_by,
            'refundId'=>$r->provider_refund_id,'providerStatus'=>$r->provider_status,'ledgerPosted'=>$this->posted($r)];
    }
}

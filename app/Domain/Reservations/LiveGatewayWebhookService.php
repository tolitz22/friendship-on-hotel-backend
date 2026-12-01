<?php
declare(strict_types=1);
namespace App\Domain\Reservations;

use App\Models\Hotel;
use App\Services\Finance\LiveGatewayExceptionService;
use App\Services\PlatformHotelAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

final class LiveGatewayWebhookService {
    private const TYPES=['checkout_session.payment.paid','payment.paid','payment.failed','payment.refunded','payment.refund.updated','dispute.created','dispute.resolved','payout.deposited','payout.returned'];
    private const RISKS=['payment.refunded','payment.refund.updated','dispute.created','dispute.resolved'];

    private function key(Hotel $hotel):array {
        $merchant=app(LiveGatewayMerchant::class)->forHotel($hotel);
        $all=json_decode((string)config('online_payments.live_credentials','{}'),true);
        $entry=$all[(string)$hotel->id]??[];
        $secret=$entry['webhookSecret']??null;
        abort_unless(is_string($secret)&&strlen($secret)>=24&&strlen($secret)<=256&&$secret!==$merchant['secretKey']
            &&$secret!==config('paymongo_sandbox.webhook_secret'),503,'Live webhook secret unavailable.');
        foreach($all as $id=>$other)if((string)$id!==(string)$hotel->id)abort_if(($other['webhookSecret']??null)===$secret,503,'Webhook secret must be unique per hotel.');
        return [$merchant,$secret,$entry];
    }
    private function id(mixed $value,string $prefix):?string {
        return is_string($value)&&strlen($value)<=160&&preg_match('/^'.preg_quote($prefix,'/').'[A-Za-z0-9_-]+$/D',$value)?$value:null;
    }
    public function receive(Request $request,int $hotelId):array {
        abort_unless(config('online_payments.live_webhook_enabled',false),404);
        $hotel=Hotel::findOrFail($hotelId);
        [$merchant,$secret]=$this->key($hotel);
        $raw=$request->getContent();
        abort_if(strlen($raw)>65536,413,'Webhook payload too large.');
        $header=$request->header('Paymongo-Signature','');
        abort_unless(is_string($header)&&strlen($header)<=512,401,'Invalid signature.');
        $parts=[];
        foreach(explode(',',$header) as $part){
            $pair=explode('=',trim($part),2);
            abort_unless(count($pair)===2&&in_array($pair[0],['t','te','li'],true)&&!array_key_exists($pair[0],$parts),401,'Invalid signature.');
            $parts[$pair[0]]=$pair[1];
        }
        $t=$parts['t']??'';$li=$parts['li']??'';
        abort_unless(preg_match('/^[0-9]{10}$/D',$t)&&preg_match('/^[a-f0-9]{64}$/D',$li)&&abs(now()->timestamp-(int)$t)<=300
            &&hash_equals(hash_hmac('sha256',$t.'.'.$raw,$secret),$li),401,'Invalid or stale live signature.');
        $event=json_decode($raw,true)['data']??null;$a=is_array($event)?($event['attributes']??null):null;
        abort_unless(is_array($a)&&($event['type']??null)==='event'&&($a['livemode']??null)===true,422,'Live event envelope required.');
        $eid=$this->id($event['id']??null,'evt_');$type=$a['type']??null;$resource=$a['data']??null;
        abort_unless($eid!==null&&is_string($type)&&strlen($type)<=80&&preg_match('/^[a-z0-9_.]+$/D',$type),422,'Invalid event identity.');
        if(!in_array($type,self::TYPES,true))return ['status'=>'ignored','replayed'=>false];
        abort_unless(is_array($resource)&&is_array($resource['attributes']??null),422,'Invalid resource.');
        $v=$resource['attributes'];$rid=$resource['id']??null;
        $prefix=match($type){'checkout_session.payment.paid'=>'cs_','payout.deposited','payout.returned'=>'po_','payment.paid','payment.failed'=>'pay_','payment.refund.updated','payment.refunded'=>'ref_',default=>'dsp_'};
        $rid=$this->id($rid,$prefix)??($type==='payment.refunded'?$this->id($rid,'pay_'):null);
        abort_unless($rid!==null,422,'Invalid event resource identity.');
        $payment=$this->id($v['payment_id']??null,'pay_')??$this->id($rid,'pay_');
        $payout=$this->id($v['payout_id']??null,'po_')??$this->id($rid,'po_');
        $digest=hash('sha256',$raw);
        return DB::transaction(function()use($hotel,$merchant,$eid,$type,$rid,$payment,$payout,$digest){
            // Same hotel lock as conversion and settlement, so a received risk signal is visible before later writes.
            PlatformHotelAccess::lock((int)$hotel->id);
            $inserted=DB::table('live_gateway_events')->insertOrIgnore(['id'=>(string)Str::uuid(),'hotel_id'=>$hotel->id,
                'merchant_id'=>$merchant['merchantId'],'credential_fingerprint'=>$merchant['fingerprint'],'provider_event_id'=>$eid,
                'event_type'=>$type,'resource_id'=>$rid,'payment_id'=>$payment,'payout_id'=>$payout,
                'payload_sha256'=>$digest,'status'=>'queued','next_attempt_at'=>now(),'created_at'=>now(),'updated_at'=>now()]);
            $row=DB::table('live_gateway_events')->where('provider_event_id',$eid)->first();
            abort_unless($row!==null&&(int)$row->hotel_id===(int)$hotel->id&&hash_equals($row->payload_sha256,$digest),409,'Event identity reused.');
            return ['status'=>$row->status,'replayed'=>!$inserted];
        },3);
    }
    private static function pendingRiskQuery(int $hotelId) {
        return DB::table('live_gateway_events as w')->where('w.hotel_id',$hotelId)
            ->whereIn('w.event_type',self::RISKS)->where('w.status','!=','processed')
            ->whereNotExists(fn($q)=>$q->selectRaw('1')->from('live_gateway_exceptions as e')
                ->whereColumn('e.hotel_id','w.hotel_id')->whereColumn('e.provider_resource_id','w.resource_id')
                ->whereColumn('e.provider_payment_id','w.payment_id')->where('e.status','posted'));
    }
    public static function hasPendingRisk(Hotel $hotel,string $payment):bool {
        return Schema::hasTable('live_gateway_events')&&self::pendingRiskQuery((int)$hotel->id)->where('w.payment_id',$payment)->exists();
    }
    public static function assertNoPendingRisk(Hotel $hotel,string $payment):void {
        abort_if(self::hasPendingRisk($hotel,$payment),409,'Authenticated gateway refund or dispute notification requires reconciliation.');
    }
    public static function returnedPayout(int $hotelId,string $payout):bool {
        return Schema::hasTable('live_gateway_events')&&DB::table('live_gateway_events')->where('hotel_id',$hotelId)
            ->where('event_type','payout.returned')->where('resource_id',$payout)->exists();
    }
    public static function closingRisk(int $hotelId):bool {
        if(!Schema::hasTable('live_gateway_events'))return false;
        return self::pendingRiskQuery($hotelId)->whereExists(fn($q)=>$q->selectRaw('1')->from('online_booking_live_receipts as r')
            ->whereColumn('r.hotel_id','w.hotel_id')->whereColumn('r.provider_payment_id','w.payment_id'))->exists()
            ||DB::table('live_gateway_events as w')->where('w.hotel_id',$hotelId)->where('w.event_type','payout.returned')
                ->whereExists(fn($q)=>$q->selectRaw('1')->from('live_gateway_payouts as p')->whereColumn('p.hotel_id','w.hotel_id')
                    ->whereColumn('p.provider_payout_id','w.resource_id')->whereNotExists(fn($r)=>$r->selectRaw('1')->from('live_gateway_payout_returns as t')->whereColumn('t.payout_id','p.id')->whereColumn('t.hotel_id','p.hotel_id')->where('t.status','posted')))->exists();
    }
    private function actor(Hotel $hotel,array $entry):int {
        $actor=$entry['webhookActorId']??null;
        abort_unless(is_int($actor)&&$actor>0&&DB::table('hotel_memberships')->join('users','users.id','=','hotel_memberships.user_id')
            ->where('hotel_memberships.hotel_id',$hotel->id)->where('hotel_memberships.user_id',$actor)
            ->where('hotel_memberships.role','admin')->where('hotel_memberships.is_active',true)->where('users.is_active',true)->exists(),409,'Webhook import actor unavailable.');
        return $actor;
    }
    private function handle(object $row):array {
        $hotel=Hotel::findOrFail($row->hotel_id);
        [$merchant,,$entry]=$this->key($hotel);
        if($row->merchant_id!==$merchant['merchantId']||!hash_equals($row->credential_fingerprint,$merchant['fingerprint']))return ['needs_review','merchant_configuration_changed'];
        if($row->event_type==='checkout_session.payment.paid'){
            $session=DB::table('online_booking_live_sessions')->where('hotel_id',$hotel->id)->where('provider_session_id',$row->resource_id)->first();
            if($session===null)return ['needs_review','unmapped_checkout'];
            $result=app(LiveGatewayPaymentService::class)->reconcile($hotel,$session->hold_id,true);
            if($result['verified'])return ['processed','receipt_verified'];
            if($result['status']==='mismatch')return ['needs_review','provider_evidence_mismatch'];
            return ['retry','paid_evidence_not_ready'];
        }
        if(in_array($row->event_type,['payment.paid','payment.failed'],true)){
            // Payment-only notifications lack a reliable session binding. The checkout event and polling own receipt verification.
            $receipt=DB::table('online_booking_live_receipts')->where('hotel_id',$hotel->id)->where('provider_payment_id',$row->resource_id)->exists();
            return $receipt?['processed','receipt_already_known']:['needs_review','payment_without_session_mapping'];
        }
        if($row->event_type==='payout.returned')return ['needs_review','returned_payout_requires_reversal'];
        if($row->event_type==='payout.deposited'||(in_array($row->event_type,self::RISKS,true)&&$row->payout_id!==null)){
            app(LiveGatewayExceptionService::class)->import($hotel,$this->actor($hotel,$entry),$row->payout_id);
            if($row->event_type==='payout.deposited')return ['processed','payout_deductions_checked'];
            $match=DB::table('live_gateway_exceptions')->where('hotel_id',$hotel->id)->where('provider_resource_id',$row->resource_id)
                ->where('provider_payment_id',$row->payment_id)->exists();
            return $match?['processed','deduction_evidence_imported']:['needs_review','deduction_not_matched'];
        }
        return ['needs_review','pre_payout_or_dispute_notification'];
    }
    public function sweep():int {
        if(!config('online_payments.live_webhook_worker_enabled',false)||!config('online_payments.live_retrieval_enabled',false))return 0;
        $count=0;
        // Recover abandoned leases, with bounded attempts. No remote call inside a claim transaction.
        DB::table('live_gateway_events')->where('status','processing')->where('lease_until','<=',now())
            ->update(['status'=>'retry','next_attempt_at'=>now(),'lease_token'=>null,'lease_until'=>null,'updated_at'=>now()]);
        $ids=DB::table('live_gateway_events')->whereIn('status',['queued','retry'])->where('next_attempt_at','<=',now())->orderBy('next_attempt_at')->limit(5)->pluck('id');
        foreach($ids as $id){
            $token=(string)Str::uuid();
            $row=DB::transaction(function()use($id,$token){
                $r=DB::table('live_gateway_events')->where('id',$id)->lockForUpdate()->first();
                if($r===null||!in_array($r->status,['queued','retry'],true)||$r->next_attempt_at>now()->toDateTimeString())return null;
                if((int)$r->attempts>=8){
                    DB::table('live_gateway_events')->where('id',$id)->update(['status'=>'needs_review','outcome'=>'retry_limit','next_attempt_at'=>null,'updated_at'=>now()]);
                    return null;
                }
                DB::table('live_gateway_events')->where('id',$id)->update(['status'=>'processing','attempts'=>(int)$r->attempts+1,
                    'lease_token'=>$token,'lease_until'=>now()->addMinutes(5),'updated_at'=>now()]);
                return DB::table('live_gateway_events')->where('id',$id)->first();
            },3);
            if($row===null)continue;
            try{[$status,$outcome]=$this->handle($row);}
            catch(\Throwable){$status='retry';$outcome='retrieval_or_configuration_unavailable';}
            if($status==='retry'&&(int)$row->attempts>=8){$status='needs_review';$outcome='retry_limit';}
            DB::table('live_gateway_events')->where('id',$id)->where('lease_token',$token)->update([
                'status'=>$status,'outcome'=>$outcome,'lease_token'=>null,'lease_until'=>null,
                'next_attempt_at'=>$status==='retry'?now()->addMinutes(min(60,2**(int)$row->attempts)):null,'updated_at'=>now()]);
            $count++;
        }
        return $count;
    }
    public function index(Hotel $hotel):array {
        $rows=DB::table('live_gateway_events')->where('hotel_id',$hotel->id)->orderByDesc('created_at')->limit(100)->get();
        return ['hotelId'=>(string)$hotel->id,'intakeEnabled'=>(bool)config('online_payments.live_webhook_enabled',false),
            'workerEnabled'=>(bool)config('online_payments.live_webhook_worker_enabled',false),
            'events'=>$rows->map(fn($r)=>$this->present($r))->all()];
    }
    public function retry(Hotel $hotel,string $id):array {
        abort_unless(config('online_payments.live_webhook_worker_enabled',false),409,'Worker disabled.');
        return DB::transaction(function()use($hotel,$id){
            $r=DB::table('live_gateway_events')->where('hotel_id',$hotel->id)->where('id',$id)->lockForUpdate()->firstOrFail();
            abort_unless(in_array($r->status,['needs_review','retry'],true),409,'Event cannot be retried.');
            DB::table('live_gateway_events')->where('id',$id)->update(['status'=>'queued','attempts'=>0,'outcome'=>null,'next_attempt_at'=>now(),'updated_at'=>now()]);
            return $this->present(DB::table('live_gateway_events')->where('id',$id)->firstOrFail());
        },3);
    }
    private function present(object $r):array {
        return ['id'=>$r->id,'eventType'=>$r->event_type,'resourceId'=>$r->resource_id,'paymentId'=>$r->payment_id,'payoutId'=>$r->payout_id,
            'status'=>$r->status,'attempts'=>(int)$r->attempts,'outcome'=>$r->outcome,'receivedAt'=>(string)$r->created_at,'ledgerPosted'=>false];
    }
}

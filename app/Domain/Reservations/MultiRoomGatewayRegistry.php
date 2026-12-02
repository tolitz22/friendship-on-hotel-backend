<?php

declare(strict_types=1);

namespace App\Domain\Reservations;

use App\Http\Controllers\Api\MultiRoomPaymentPreviewController;
use App\Models\Hotel;
use App\Services\Finance\GatewayAccountingPlan;
use App\Services\Finance\MultiRoomGatewayAccountingPlan;
use App\Services\PlatformHotelAccess;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use InvalidArgumentException;

/** Sandbox evidence only. No real booking, hold, receipt journal or folio writer. */
final class MultiRoomGatewayRegistry
{
    private function key(Hotel $hotel): string
    {
        $key = config('online_payments.secret_key');
        abort_unless(config('online_payments.multi_room_sandbox_enabled', false)
            && config('online_payments.sandbox_enabled', false) && config('paymongo_sandbox.enabled', false)
            && (string)$hotel->id === (string)config('online_payments.hotel_id')
            && (string)$hotel->id === (string)config('paymongo_sandbox.hotel_id')
            && is_string($key) && preg_match('/^sk_test_[A-Za-z0-9_-]+$/D', $key), 404, 'Multi-room sandbox is not authorized.');
        return $key;
    }

    private function client(string $key)
    {
        return Http::baseUrl('https://api.paymongo.com')->withBasicAuth($key, '')
            ->acceptJson()->asJson()->connectTimeout(4)->timeout(12)->withOptions(['allow_redirects'=>false]);
    }

    private function row(Hotel $hotel, string $id, bool $lock = false): object
    {
        $q = DB::table('multi_room_gateway_attempts')->where('hotel_id',$hotel->id)->where('id',$id);
        if ($lock) $q->lockForUpdate();
        return $q->firstOrFail();
    }

    private function canonical(array $value): array
    {
        if (!array_is_list($value)) ksort($value, SORT_STRING);
        foreach ($value as $k=>$v) if (is_array($v)) $value[$k]=$this->canonical($v);
        return $value;
    }

    private function digest(array $value): string
    {
        return hash('sha256',json_encode($this->canonical($value),JSON_THROW_ON_ERROR));
    }

    private function snapshot(object $row): array
    {
        $data = json_decode($row->quote_snapshot,true,512,JSON_THROW_ON_ERROR);
        abort_unless(hash_equals($row->quote_hash,$this->digest($data)) && $data['hotelId']===(string)$row->hotel_id
            && $data['plan']['advanceMinor']===(int)$row->gross_minor,409,'Stored proposal integrity mismatch.');
        return $data;
    }

    private function evidenceDigest(object $row, array $evidence): string
    {
        return $this->digest([$row->id,(string)$row->hotel_id,$row->reference,$row->quote_hash,$row->credential_fingerprint,
            $row->provider_session_id,$evidence['paymentId'],$evidence['gross'],$evidence['fee'],$evidence['net'],$evidence['paidAt'],'test','PHP']);
    }

    private function foreignSession(string $id): bool
    {
        return DB::table('online_booking_payments')->where('provider_session_id',$id)->exists()
            || DB::table('online_booking_live_sessions')->where('provider_session_id',$id)->exists()
            || DB::table('online_booking_live_receipts')->where('provider_session_id',$id)->exists();
    }

    private function foreignPayment(string $id): bool
    {
        return DB::table('online_booking_payments')->where('provider_payment_id',$id)->exists()
            || DB::table('online_booking_live_receipts')->where('provider_payment_id',$id)->exists();
    }

    public function create(Hotel $hotel, int $actor, array $input): array
    {
        $key=$this->key($hotel);
        $return=config('online_payments.return_url');
        $methods=array_values(array_unique(array_filter(array_map('trim',explode(',',(string)config('online_payments.methods'))))));
        abort_unless(is_string($return) && filter_var($return,FILTER_VALIDATE_URL) && parse_url($return,PHP_URL_SCHEME)==='https'
            && parse_url($return,PHP_URL_USER)===null && parse_url($return,PHP_URL_PASS)===null
            && $methods!==[] && array_diff($methods,['card','gcash','paymaya','qrph'])===[],503,'Sandbox checkout configuration unavailable.');
        [$row,$created]=DB::transaction(function () use ($hotel,$actor,$input,$key): array {
            $hotel=PlatformHotelAccess::lock((int)$hotel->id);
            abort_unless(hash_equals($key,$this->key($hotel)),409);
            $requestKey=$input['requestKey']; unset($input['requestKey']);
            $hash=$this->digest($input);
            $old=DB::table('multi_room_gateway_attempts')->where('hotel_id',$hotel->id)->where('request_key',$requestKey)->first();
            if ($old!==null) {
                abort_unless(hash_equals($old->request_hash,$hash),409,'Request key was already used with different details.');
                return [$old,false];
            }
            abort_if(DB::table('multi_room_gateway_attempts')->where('hotel_id',$hotel->id)
                ->whereIn('status',['creating','creation_unknown','active','review_required'])->count()>=10,429,'Review existing sandbox attempts first.');
            $preview=app(MultiRoomPaymentPreviewController::class)->calculate($hotel,[...$input,'simulatedFeeMinor'=>0],
                app(PublicBookingCatalogService::class),app(WebsiteInventoryService::class));
            $id=(string)Str::uuid();
            DB::table('multi_room_gateway_attempts')->insert([
                'id'=>$id,'hotel_id'=>$hotel->id,'created_by'=>$actor,'request_key'=>$requestKey,'request_hash'=>$hash,
                'reference'=>'PMS-MULTI-TEST-'.$id,'credential_fingerprint'=>hash('sha256',$key),
                'quote_snapshot'=>json_encode($preview,JSON_THROW_ON_ERROR),'quote_hash'=>$this->digest($preview),
                'gross_minor'=>$preview['plan']['advanceMinor'],'expires_at'=>now()->addMinutes(10),
                'status'=>'creating','created_at'=>now(),'updated_at'=>now(),
            ]);
            return [$this->row($hotel,$id),true];
        },3);
        if (!$created) return [...$this->present($row),'idempotentReplay'=>true];
        // Commit the attempt first. No retry if the POST result is ambiguous.
        try {
            $data=$this->client($key)->post('/v2/checkout_sessions',['data'=>['attributes'=>[
                'line_items'=>[['name'=>'Multi-room TEST advance','amount'=>(int)$row->gross_minor,'currency'=>'PHP','quantity'=>1]],
                'reference_number'=>$row->reference,'payment_method_types'=>$methods,'success_url'=>$return,'cancel_url'=>$return,
                'pass_on_fees'=>false,'send_email_receipt'=>false,
            ]]])->throw()->json('data');
            $id=$data['id']??null; $a=$data['attributes']??[];
            if (!is_string($id)||!preg_match('/^cs_[A-Za-z0-9]{1,110}$/D',$id)
                || ($a['livemode']??null)!==false || ($a['reference_number']??null)!==$row->reference) {
                throw new InvalidArgumentException('Invalid test session identity.');
            }
            $url=$a['checkout_url']??null;
            $safeUrl=is_string($url)&&parse_url($url,PHP_URL_SCHEME)==='https'&&parse_url($url,PHP_URL_HOST)==='checkout.paymongo.com'
                &&parse_url($url,PHP_URL_USER)===null&&parse_url($url,PHP_URL_PASS)===null;
            DB::transaction(function () use ($hotel,$row,$id,$url,$safeUrl): void {
                PlatformHotelAccess::lock((int)$hotel->id);
                $current=$this->row($hotel,$row->id,true);
                if ($current->status!=='creating') return;
                abort_if($this->foreignSession($id)||DB::table('multi_room_gateway_attempts')->where('provider_session_id',$id)->exists()
                    || !GatewayProviderIdentity::claim('session',$id,'multi_test',$row->id,(int)$hotel->id),409);
                DB::table('multi_room_gateway_attempts')->where('id',$row->id)->update([
                    'provider_session_id'=>$id,'checkout_url_encrypted'=>$safeUrl?Crypt::encryptString($url):null,
                    'status'=>$safeUrl?'active':'creation_unknown','exception_code'=>$safeUrl?null:'checkout_url_requires_review','updated_at'=>now(),
                ]);
            },3);
        } catch (\Throwable) {
            DB::table('multi_room_gateway_attempts')->where('id',$row->id)->where('status','creating')
                ->update(['status'=>'creation_unknown','exception_code'=>'provider_creation_requires_review','updated_at'=>now()]);
        }
        return [...$this->present($this->row($hotel,$row->id)),'idempotentReplay'=>false];
    }

    private function staleCreation(object $row): bool
    {
        return $row->status==='creating' && CarbonImmutable::parse($row->updated_at,config('app.timezone','UTC'))->lessThan(now()->subMinutes(2));
    }

    /** A reference-bound GET is the only path that can create test payment evidence. */
    public function reconcile(Hotel $hotel, string $id, ?string $recoverySession = null): array
    {
        $key=$this->key($hotel);
        $row=$this->row($hotel,$id);
        abort_unless(hash_equals($row->credential_fingerprint,hash('sha256',$key)),409,'Sandbox credential changed.');
        $this->snapshot($row);
        $session=$row->provider_session_id??$recoverySession;
        abort_unless(is_string($session)&&preg_match('/^cs_[A-Za-z0-9]{1,110}$/D',$session)
            && ($recoverySession===null||$row->provider_session_id===null||$recoverySession===$row->provider_session_id),422,'Supply the original test session ID.');
        if ($row->provider_session_id===null) abort_unless($row->status==='creation_unknown'||$this->staleCreation($row),409,'Only ambiguous creation can be recovered.');
        // Retrieve outside database locks; never trust browser redirect, uploaded evidence or webhook body.
        try {
            $data=$this->client($key)->get('/v1/checkout_sessions/'.$session)->throw()->json('data');
        } catch (\Throwable) {
            abort(503,'Test provider retrieval unavailable.');
        }
        $a=$data['attributes']??null;
        abort_unless(($data['id']??null)===$session&&is_array($a)&&($a['livemode']??null)===false
            && ($a['reference_number']??null)===$row->reference&&is_array($a['payments']??null),409,'Provider session does not match the test attempt.');
        $paid=array_values(array_filter($a['payments'],fn($p)=>($p['attributes']['status']??null)==='paid'));
        $evidence=null;
        if ($paid!==[]) {
            $p=$paid[0]; $v=$p['attributes']; $pid=$p['id']??null;
            abort_unless(count($paid)===1&&is_string($pid)&&preg_match('/^pay_[A-Za-z0-9]{1,110}$/D',$pid)
                && ($v['livemode']??null)===false&&($v['currency']??null)==='PHP'
                && ($v['amount']??null)===(int)$row->gross_minor&&is_int($v['fee']??null)&&is_int($v['net_amount']??null)
                &&is_int($v['paid_at']??null)&&$v['paid_at']>0&&$v['paid_at']<=now()->timestamp
                &&$v['paid_at']>=CarbonImmutable::parse($row->created_at,config('app.timezone','UTC'))->timestamp,409,'Test payment identity, amount or timing mismatch.');
            try {GatewayAccountingPlan::validate($v['amount'],$v['fee'],$v['net_amount']);}
            catch (InvalidArgumentException) {abort(409,'Test receipt gross, fee and net do not reconcile.');}
            $evidence=['paymentId'=>$pid,'gross'=>$v['amount'],'fee'=>$v['fee'],'net'=>$v['net_amount'],'paidAt'=>$v['paid_at']];
        }
        return DB::transaction(function () use ($hotel,$id,$key,$session,$a,$evidence): array {
            $hotel=PlatformHotelAccess::lock((int)$hotel->id);
            $row=$this->row($hotel,$id,true);
            abort_unless(hash_equals($row->credential_fingerprint,hash('sha256',$this->key($hotel)))&&hash_equals($key,$this->key($hotel))
                &&($row->provider_session_id===null||$row->provider_session_id===$session),409,'Attempt changed during verification.');
            $snapshot=$this->snapshot($row);
            abort_if($this->foreignSession($session)||DB::table('multi_room_gateway_attempts')->where('provider_session_id',$session)->where('id','!=',$id)->exists(),409,'Provider session already belongs to another checkout.');
            abort_unless(GatewayProviderIdentity::claim('session',$session,'multi_test',$id,(int)$hotel->id),409,'Provider session already claimed.');
            $existing=DB::table('multi_room_gateway_receipts')->where('attempt_id',$id)->first();
            if ($existing!==null) {
                abort_unless($evidence!==null&&hash_equals($existing->evidence_sha256,$this->evidenceDigest($row,$evidence)),409,'Previously verified evidence changed; review required.');
                return [...$this->present($row),'idempotentReplay'=>true];
            }
            if ($row->provider_session_id===null) {
                abort_unless($row->status==='creation_unknown'||$this->staleCreation($row),409,'Creation is still in progress.');
                DB::table('multi_room_gateway_attempts')->where('id',$id)->update(['provider_session_id'=>$session]);
                $row=$this->row($hotel,$id,true);
            }
            if ($evidence===null) {
                $status=($a['status']??null)==='expired'?'expired':'active';
                if (CarbonImmutable::parse($row->expires_at,config('app.timezone','UTC'))->isPast()&&$status==='active') $status='review_required';
                DB::table('multi_room_gateway_attempts')->where('id',$id)->update([
                    'status'=>$status,'checkout_url_encrypted'=>$status==='active'?$row->checkout_url_encrypted:null,
                    'exception_code'=>$status==='review_required'?'expired_proposal_open_session':null,'last_checked_at'=>now(),'updated_at'=>now(),
                ]);
                return [...$this->present($this->row($hotel,$id)),'idempotentReplay'=>false];
            }
            abort_if($this->foreignPayment($evidence['paymentId'])||DB::table('multi_room_gateway_receipts')->where('provider_payment_id',$evidence['paymentId'])->exists(),409,'Provider payment already belongs to another checkout.');
            abort_unless(GatewayProviderIdentity::claim('payment',$evidence['paymentId'],'multi_test',$id,(int)$hotel->id),409,'Provider payment already claimed.');
            $expiry=CarbonImmutable::parse($row->expires_at,config('app.timezone','UTC'));
            $late=$expiry->isPast()||$evidence['paidAt']>=$expiry->timestamp;
            $status=$late?'late_test_payment':'test_verified';
            $plan=MultiRoomGatewayAccountingPlan::build($snapshot['rooms'],$evidence['fee']);
            DB::table('multi_room_gateway_receipts')->insert([
                'attempt_id'=>$id,'hotel_id'=>$hotel->id,'provider_session_id'=>$session,'provider_payment_id'=>$evidence['paymentId'],
                'mode'=>'test','currency'=>'PHP','gross_minor'=>$evidence['gross'],'fee_minor'=>$evidence['fee'],'net_minor'=>$evidence['net'],
                'provider_paid_at'=>CarbonImmutable::createFromTimestamp($evidence['paidAt'],config('app.timezone','UTC')),
                'verified_at'=>now(),'evidence_sha256'=>$this->evidenceDigest($row,$evidence),'status'=>$status,'created_at'=>now(),'updated_at'=>now(),
            ]);
            foreach ($plan['allocations'] as $i=>$allocation) DB::table('multi_room_gateway_allocations')->insert([
                'attempt_id'=>$id,'room_type_id'=>$snapshot['rooms'][$i]['roomTypeId'],'position'=>$allocation['position'],
                'room_total_minor'=>$allocation['roomTotalMinor'],'tax_minor'=>$allocation['taxMinor'],
                'advance_minor'=>$allocation['advanceMinor'],'security_minor'=>$allocation['securityDepositMinor'],
            ]);
            DB::table('multi_room_gateway_attempts')->where('id',$id)->update([
                'status'=>$status,'exception_code'=>$late?'paid_after_proposal_expiry':'test_only_no_financial_posting',
                'checkout_url_encrypted'=>null,'last_checked_at'=>now(),'updated_at'=>now(),
            ]);
            return [...$this->present($this->row($hotel,$id)),'idempotentReplay'=>false];
        },3);
    }

    private function present(object $row): array
    {
        $snapshot=$this->snapshot($row);
        $receipt=DB::table('multi_room_gateway_receipts')->where('attempt_id',$row->id)->first();
        $allocations=DB::table('multi_room_gateway_allocations')->where('attempt_id',$row->id)->orderBy('position')->get();
        if ($receipt!==null) {
            $paid=CarbonImmutable::parse($receipt->provider_paid_at,config('app.timezone','UTC'))->timestamp;
            $evidence=['paymentId'=>$receipt->provider_payment_id,'gross'=>(int)$receipt->gross_minor,
                'fee'=>(int)$receipt->fee_minor,'net'=>(int)$receipt->net_minor,'paidAt'=>$paid];
            abort_unless((int)$receipt->hotel_id===(int)$row->hotel_id&&$receipt->mode==='test'&&$receipt->currency==='PHP'
                &&$receipt->provider_session_id===$row->provider_session_id&&$receipt->status===$row->status
                &&$evidence['gross']===(int)$row->gross_minor&&$evidence['gross']===$evidence['fee']+$evidence['net']
                &&hash_equals($receipt->evidence_sha256,$this->evidenceDigest($row,$evidence))
                &&$allocations->count()===count($snapshot['rooms']),409,'Receipt integrity mismatch.');
            foreach ($allocations as $i=>$line) {
                $expected=$snapshot['rooms'][$i];
                abort_unless((int)$line->position===$i+1&&(string)$line->room_type_id===$expected['roomTypeId']
                    &&(int)$line->room_total_minor===$expected['roomTotalMinor']&&(int)$line->tax_minor===$expected['taxMinor']
                    &&(int)$line->advance_minor===$expected['advanceMinor']&&(int)$line->security_minor===$expected['securityDepositMinor'],409,'Room allocation integrity mismatch.');
            }
        } else abort_unless($allocations->isEmpty()&&!in_array($row->status,['test_verified','late_test_payment'],true),409,'Receipt missing.');
        $expiry=CarbonImmutable::parse($row->expires_at,config('app.timezone','UTC'));
        $url=$row->status==='active'&&$expiry->isFuture()&&$row->checkout_url_encrypted!==null?Crypt::decryptString($row->checkout_url_encrypted):null;
        return ['id'=>$row->id,'reference'=>$row->reference,'status'=>$this->staleCreation($row)?'creation_unknown':$row->status,'mode'=>'test','currency'=>'PHP',
            'grossMinor'=>(int)$row->gross_minor,'rooms'=>$snapshot['rooms'],'expiresAt'=>$expiry->toIso8601String(),
            'providerSessionId'=>$row->provider_session_id,'providerPaymentId'=>$receipt?->provider_payment_id,
            'feeMinor'=>$receipt===null?null:(int)$receipt->fee_minor,'netMinor'=>$receipt===null?null:(int)$receipt->net_minor,
            'checkoutUrl'=>$url,'exceptionCode'=>$row->exception_code,'providerVerified'=>$receipt!==null,
            'allocationCount'=>$allocations->count(),'inventoryHeld'=>false,'journalPosted'=>false,'bookingCreated'=>false];
    }

    public function index(Hotel $hotel): array
    {
        $enabled=false;
        try {$this->key($hotel);$enabled=true;} catch (\Throwable) {}
        return ['hotelId'=>(string)$hotel->id,'enabled'=>$enabled,
            'attempts'=>DB::table('multi_room_gateway_attempts')->where('hotel_id',$hotel->id)->orderByDesc('created_at')->orderByDesc('id')->limit(100)->get()
                ->map(fn($row)=>$this->present($row))->all()];
    }
}

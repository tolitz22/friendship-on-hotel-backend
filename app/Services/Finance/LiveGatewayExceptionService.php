<?php
declare(strict_types=1);
namespace App\Services\Finance;

use App\Domain\Reservations\LiveGatewayMerchant;
use App\Models\Hotel;
use App\Services\PlatformHotelAccess;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

final class LiveGatewayExceptionService
{
    public static function assertReceiptClear(Hotel $hotel,string $payment): void
    {
        \App\Domain\Reservations\LiveGatewayWebhookService::assertNoPendingRisk($hotel,$payment);
        abort_if(DB::table('live_refund_submissions')->where('hotel_id',$hotel->id)->where('provider_payment_id',$payment)->exists(),409,'Refund request prevents receipt conversion.');
        abort_if(DB::table('live_gateway_exceptions')->where('hotel_id',$hotel->id)
            ->where('provider_payment_id',$payment)->exists(),409,'Gateway refund or dispute requires financial reconciliation.');
    }

    private function gate(): void
    {
        abort_unless(config('online_payments.live_exception_import_enabled',false)
            && config('online_payments.live_retrieval_enabled',false),409,'Live exception import is disabled.');
    }

    /** Read-only provider requests. Never issues a refund or contests a dispute. */
    public function import(Hotel $hotel,int $actor,string $payout,?object $expected=null): array
    {
        $this->gate();
        abort_unless(preg_match('/^po_[A-Za-z0-9]+$/D',$payout),422,'Invalid payout ID.');
        $merchant=app(LiveGatewayMerchant::class)->forHotel($hotel);
        $configs=json_decode((string)config('online_payments.live_credentials','{}'),true);
        $org=$configs[(string)$hotel->id]['payoutOrganizationId']??null;
        abort_unless(is_string($org)&&preg_match('/^org_[A-Za-z0-9]+$/D',$org),409,'Payout organization not configured.');
        foreach($configs as $id=>$config) if((string)$id!==(string)$hotel->id)abort_if(($config['payoutOrganizationId']??null)===$org,409,'Shared organization is not supported.');
        $http=Http::baseUrl('https://api.paymongo.com')->withBasicAuth($merchant['secretKey'],'')->acceptJson()
            ->connectTimeout(4)->timeout(12)->withOptions(['allow_redirects'=>false]);
        try{$resource=$http->get('/v1/payouts/'.$payout)->throw()->json('data');}
        catch(\Throwable){abort(503,'Provider payout retrieval unavailable.');}
        $a=$resource['attributes']??[];
        abort_unless(($resource['id']??null)===$payout&&($resource['type']??null)==='payout'
            &&($a['organization']['id']??null)===$org&&($a['currency']??null)==='PHP',409,'Payout organization mismatch.');
        if($expected!==null) abort_unless(($a['status']??null)==='deposited',409,'Provider payout is not deposited.');
        $items=[];$seen=[];$cursor=null;$balances=[];$count=0;
        for($page=0;$page<10;$page++){
            try{$body=$http->get('/v1/payouts/'.$payout.'/transactions',['limit'=>100,...($cursor===null?[]:['after'=>$cursor])])->throw()->json();}
            catch(\Throwable){abort(503,'Provider transactions unavailable.');}
            abort_unless(is_array($body['data']??null)&&array_is_list($body['data'])&&is_array($body['pagination']??null)
                &&array_key_exists('next_cursor',$body['pagination']),409,'Incomplete transaction pagination.');
            foreach($body['data'] as $t){
                abort_if(++$count>500,409,'Payout exceeds supported import size.');
                $kind=$t['type']??null;
                if(!in_array($kind,['refund','dispute'],true))continue;
                $v=$t['attributes']??[];$id=$t['id']??null;$balance=$v['balance_transaction_id']??null;
                $payment=$v['payment_id']??null;$amount=$v['amount']??null;$fee=$kind==='dispute'?($v['dispute_fee']??null):($v['fee']??0);
                $net=$v['net_amount']??null;$time=$v['transaction_at']??null;
                abort_unless(is_string($id)&&preg_match($kind==='refund'?'/^ref_[A-Za-z0-9]+$/D':'/^dp_[A-Za-z0-9]+$/D',$id)
                    &&is_string($balance)&&preg_match('/^[A-Za-z0-9_-]{3,120}$/D',$balance)&&!isset($balances[$balance])
                    &&is_string($payment)&&preg_match('/^pay_[A-Za-z0-9]+$/D',$payment)
                    &&($v['livemode']??null)===true&&($v['currency']??null)==='PHP'&&($v['organization_id']??null)===$org
                    &&($v['payout_id']??null)===$payout&&is_int($amount)&&$amount>0&&$amount<=GatewayAccountingPlan::MAX_MINOR
                    &&is_int($fee)&&$fee>=0&&$fee<=GatewayAccountingPlan::MAX_MINOR&&is_int($net)&&$net===$amount+$fee
                    &&is_int($time)&&$time>0&&$time<=now()->timestamp,409,'Unsupported or invalid refund/dispute deduction.');
                $balances[$balance]=true;
                $data=['merchant_id'=>$merchant['merchantId'],'organization_id'=>$org,'provider_payout_id'=>$payout,
                    'provider_resource_id'=>$id,'balance_transaction_id'=>$balance,'provider_payment_id'=>$payment,'kind'=>$kind,
                    'amount_minor'=>$amount,'fee_minor'=>$fee,'deduction_minor'=>$net,
                    'provider_transaction_at'=>CarbonImmutable::createFromTimestamp($time,config('app.timezone','UTC'))->toDateTimeString()];
                $items[]=[...$data,'evidence_sha256'=>hash('sha256',json_encode($data,JSON_THROW_ON_ERROR))];
            }
            $cursor=$body['pagination']['next_cursor'];if($cursor===null)break;
            abort_unless(is_string($cursor)&&$cursor!==''&&strlen($cursor)<=512&&!isset($seen[$cursor]),409,'Invalid pagination cursor.');
            $seen[$cursor]=true;
        }
        abort_unless($cursor===null,409,'Full transaction evidence required.');
        if($expected!==null){
            $matches=array_values(array_filter($items,fn($item)=>$item['balance_transaction_id']===$expected->balance_transaction_id && hash_equals($expected->evidence_sha256,$item['evidence_sha256'])));
            abort_unless(count($matches)===1,409,'Provider refund evidence changed or is missing.');
            return $matches[0];
        }
        return DB::transaction(function()use($hotel,$actor,$items,$merchant){
            $hotel=PlatformHotelAccess::lock((int)$hotel->id);
            $this->gate();
            $current=app(LiveGatewayMerchant::class)->forHotel($hotel);
            abort_unless($current['merchantId']===$merchant['merchantId']&&hash_equals($current['fingerprint'],$merchant['fingerprint']),409,'Merchant changed during retrieval.');
            $inserted=0;$replayed=0;
            foreach($items as $data){
                $existing=DB::table('live_gateway_exceptions')->where('balance_transaction_id',$data['balance_transaction_id'])->first();
                if($existing!==null){
                    abort_unless((int)$existing->hotel_id===(int)$hotel->id&&hash_equals($existing->evidence_sha256,$data['evidence_sha256']),409,'Provider exception changed or belongs to another hotel.');
                    $replayed++;continue;
                }
                abort_if(DB::table('live_gateway_exceptions')->where('provider_resource_id',$data['provider_resource_id'])->where('kind',$data['kind'])->exists(),409,'Provider exception already imported under different evidence.');
                $receipt=DB::table('online_booking_live_receipts')->where('provider_payment_id',$data['provider_payment_id'])->first();
                abort_if($receipt!==null&&((int)$receipt->hotel_id!==(int)$hotel->id||$receipt->merchant_id!==$data['merchant_id']||$receipt->mode!=='live'),409,'Payment belongs to another merchant.');
                // Preserve anomalous evidence rather than hide it. Amount mismatches
                // and unknown receipts remain blockers; never post an allocation.
                DB::table('live_gateway_exceptions')->insert(['id'=>(string)Str::uuid(),'hotel_id'=>$hotel->id,...$data,
                    'hold_id'=>$receipt?->hold_id,'status'=>'pending','imported_by'=>$actor,'created_at'=>now(),'updated_at'=>now()]);
                $inserted++;
            }
            return ['imported'=>$inserted,'replayed'=>$replayed,'ledgerPosted'=>false];
        },3);
    }

    public function review(Hotel $hotel,int $actor,string $id,string $note): array
    {
        $this->gate();
        return DB::transaction(function()use($hotel,$actor,$id,$note){
            $hotel=PlatformHotelAccess::lock((int)$hotel->id);
            $row=DB::table('live_gateway_exceptions')->where('hotel_id',$hotel->id)->where('id',$id)->lockForUpdate()->firstOrFail();
            abort_if((int)$row->imported_by===$actor,403,'Independent reviewer required.');
            if(in_array($row->status,['reviewed','posted'],true))return $this->present($row);
            abort_unless($row->status==='pending',409,'Exception already resolved.');
            DB::table('live_gateway_exceptions')->where('id',$id)->update(['status'=>'reviewed','reviewed_by'=>$actor,'review_note'=>trim($note),'reviewed_at'=>now(),'updated_at'=>now()]);
            return $this->present(DB::table('live_gateway_exceptions')->where('id',$id)->firstOrFail());
        },3);
    }

    public function index(Hotel $hotel): array
    {
        $rows=DB::table('live_gateway_exceptions')->where('hotel_id',$hotel->id)->orderByDesc('created_at')->limit(100)->get();
        $unapplied=DB::table('online_booking_live_receipts as r')->join('online_booking_holds as h','h.id','=','r.hold_id')
            ->where('r.hotel_id',$hotel->id)->whereIn('r.status',['verified','unapplied_posted'])->where('r.mode','live')->where(function($q){
                $q->where('h.status','!=','held')->orWhere('h.expires_at','<=',now());
            })->orderByDesc('r.verified_at')->limit(100)->get(['r.hold_id','r.provider_payment_id','r.gross_minor']);
        return ['hotelId'=>(string)$hotel->id,'enabled'=>(bool)config('online_payments.live_exception_import_enabled',false)&& (bool)config('online_payments.live_retrieval_enabled',false),
            'refundPostingEnabled'=>(bool)config('online_payments.live_refund_posting_enabled',false)&& (bool)config('online_payments.live_retrieval_enabled',false)&& (bool)config('online_payments.live_exception_import_enabled',false),
            'chargebackEnabled'=>app(LiveGatewayChargebackService::class)->enabled(),
            'bookingRefundEnabled'=>(bool)config('online_payments.live_booking_refund_enabled',false)&& (bool)config('online_payments.live_refund_posting_enabled',false)&& (bool)config('online_payments.live_retrieval_enabled',false)&& (bool)config('online_payments.live_exception_import_enabled',false),
            'exceptions'=>$rows->map(fn($r)=>$this->present($r))->all(),'unappliedReceipts'=>$unapplied->map(fn($r)=>[
                'holdId'=>$r->hold_id,'paymentId'=>$r->provider_payment_id,'grossMinor'=>(int)$r->gross_minor])->all()];
    }

    public function present(object $row): array
    {
        $receipt=DB::table('online_booking_live_receipts')->where('hotel_id',$row->hotel_id)->where('provider_payment_id',$row->provider_payment_id)->first();
        $total=(int)DB::table('live_gateway_exceptions')->where('hotel_id',$row->hotel_id)->where('provider_payment_id',$row->provider_payment_id)
            ->where('kind','refund')->sum('amount_minor');
        $hold=$receipt===null?null:DB::table('online_booking_holds')->where('hotel_id',$row->hotel_id)->where('id',$receipt->hold_id)->first();
        $expired=$hold!==null&&(in_array($hold->status,['expired','released'],true)||($hold->status==='held'&&CarbonImmutable::parse($hold->expires_at,config('app.timezone','UTC'))->isPast()));
        $hasDispute=DB::table('live_gateway_exceptions')->where('hotel_id',$row->hotel_id)->where('provider_payment_id',$row->provider_payment_id)->where('kind','dispute')->exists();
        return ['id'=>$row->id,'kind'=>$row->kind,'resourceId'=>$row->provider_resource_id,'paymentId'=>$row->provider_payment_id,
            'payoutId'=>$row->provider_payout_id,'amountMinor'=>(int)$row->amount_minor,'feeMinor'=>(int)$row->fee_minor,
            'deductionMinor'=>(int)$row->deduction_minor,'status'=>$row->status,'receiptMatched'=>$receipt!==null,
            'refundExceedsReceipt'=>$receipt!==null&&$total>(int)$receipt->gross_minor,'reviewNote'=>$row->review_note,
            'ledgerPosted'=>$row->status==='posted','requiresFinancialReconciliation'=>$row->status!=='posted',
            'refundJournalId'=>$row->refund_journal_id===null?null:(string)$row->refund_journal_id,
            'postingNote'=>$row->posting_note,
            'chargeback'=>app(LiveGatewayChargebackService::class)->preview($row,$receipt,$expired),
            'bookingRefund'=>app(LiveBookingRefundService::class)->preview($row,$receipt),
            'eligibleUnconvertedRefund'=>$row->kind==='refund'&&$row->status==='reviewed'&&$receipt!==null
                &&in_array($receipt->status,['verified','unapplied_posted'],true)&&$receipt->reservation_record_id===null
                &&$expired&&!$hasDispute&&$total<=(int)$receipt->gross_minor];
    }
}

<?php

declare(strict_types=1);

namespace App\Services\Finance;

use App\Domain\Reservations\FolioAccountingService;
use App\Domain\Reservations\GatewayProviderIdentity;
use App\Domain\Reservations\LiveGatewayMerchant;
use App\Models\Hotel;
use App\Services\PlatformHotelAccess;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;

/**
 * Internal live-evidence consumer. No controller or scheduled writer calls it.
 * Never promotes sandbox receipts. Provider retrieval is required before posting.
 */
final class MultiRoomLiveReceiptService
{
    public static function assertConversionEnabled(Hotel $hotel): void
    {
        abort_unless(config('online_payments.multi_room_live_conversion_enabled',false)
            && config('online_payments.live_conversion_enabled',false)
            && config('online_payments.live_retrieval_enabled',false)
            && config('financial_accounting.enable_verified_settlement',false)
            && OnlinePaymentReleaseReadiness::authorized($hotel,'checkout'),409,'Internal multi-room live conversion is disabled.');
    }

    private function canonical(array $value): array
    {
        if (!array_is_list($value)) ksort($value,SORT_STRING);
        foreach ($value as $k=>$v) if (is_array($v)) $value[$k]=$this->canonical($v);
        return $value;
    }

    private function digest(array $value): string
    {
        return hash('sha256',json_encode($this->canonical($value),JSON_THROW_ON_ERROR));
    }

    private function hold(Hotel $hotel,string $id,bool $lock=false): object
    {
        $q=DB::table('website_multi_room_checkouts')->where('hotel_id',$hotel->id)->where('id',$id)->where('payment_choice','online');
        if ($lock) $q->lockForUpdate();
        return $q->firstOrFail();
    }

    private function plan(object $hold,array $cart,int $fee=0): array
    {
        abort_unless(($cart['purpose']??null)==='website_multi_room'&&($cart['version']??null)===1
            &&($cart['hotelId']??null)===(string)$hold->hotel_id&&($cart['paymentChoice']??null)==='online'
            &&$cart['checkIn']===$hold->check_in&&$cart['checkOut']===$hold->check_out,409,'Prepaid cart linkage mismatch.');
        $quotes=array_column($cart['rooms'],'quote');
        foreach ($quotes as $quote) abort_unless($quote['paymentChoice']==='online'&&$quote['currency']==='PHP',409,'Non-live cart line.');
        try {$plan=MultiRoomGatewayAccountingPlan::build($quotes,$fee);}
        catch (InvalidArgumentException $e) {abort(409,$e->getMessage());}
        foreach (['advanceMinor','roomTotalMinor','securityDepositMinor','dueAtHotelMinor'] as $field)
            abort_unless($plan[$field]===$cart[$field],409,'Cart totals changed.');
        $lines=DB::table('website_multi_room_lines')->where('checkout_id',$hold->id)->orderBy('position')->get();
        abort_unless($lines->count()===count($quotes),409,'Cart inventory linkage mismatch.');
        foreach ($lines as $i=>$line) abort_unless((int)$line->position===$i+1&&(string)$line->room_type_id===$quotes[$i]['roomTypeId'],409,'Cart inventory linkage mismatch.');
        return $plan;
    }

    private function evidenceHash(object $hold,object $receipt): string
    {
        return $this->digest([$hold->id,(string)$hold->hotel_id,$receipt->merchant_id,$receipt->credential_fingerprint,
            $receipt->provider_session_id,$receipt->provider_payment_id,$receipt->quote_sha256,
            (int)$receipt->gross_minor,(int)$receipt->fee_minor,(int)$receipt->net_minor,
            CarbonImmutable::parse($receipt->provider_paid_at,config('app.timezone','UTC'))->timestamp,'live','PHP']);
    }

    /** Independent merchant-authenticated retrieval; no user-supplied amount or paid flag. */
    public function retrieve(Hotel $hotel,string $id,string $session): array
    {
        self::assertConversionEnabled($hotel);
        abort_unless(preg_match('/^cs_[A-Za-z0-9]{1,110}$/D',$session),422,'Invalid provider session.');
        $hold=$this->hold($hotel,$id);
        $cart=json_decode($hold->quote_snapshot,true,512,JSON_THROW_ON_ERROR);
        $plan=$this->plan($hold,$cart);
        $merchant=app(LiveGatewayMerchant::class)->forHotel($hotel);
        try {
            $data=Http::baseUrl('https://api.paymongo.com')->withBasicAuth($merchant['secretKey'],'')
                ->acceptJson()->connectTimeout(4)->timeout(12)->withOptions(['allow_redirects'=>false])
                ->get('/v1/checkout_sessions/'.$session)->throw()->json('data');
        } catch (\Throwable) {abort(503,'Provider retrieval unavailable.');}
        $a=$data['attributes']??null;
        abort_unless(($data['id']??null)===$session&&is_array($a)&&($a['livemode']??null)===true
            &&($a['reference_number']??null)==='PMS-MULTI-LIVE-'.$id&&is_array($a['payments']??null),409,'Provider session identity mismatch.');
        $paid=array_values(array_filter($a['payments'],fn($p)=>($p['attributes']['status']??null)==='paid'));
        abort_unless(count($paid)===1,409,'Exactly one paid provider receipt is required.');
        $v=$paid[0]['attributes']; $payment=$paid[0]['id']??null;
        abort_unless(is_string($payment)&&preg_match('/^pay_[A-Za-z0-9]{1,110}$/D',$payment)
            &&($v['livemode']??null)===true&&($v['currency']??null)==='PHP'
            &&($v['amount']??null)===$plan['advanceMinor']&&is_int($v['fee']??null)&&is_int($v['net_amount']??null)
            &&is_int($v['paid_at']??null)&&$v['paid_at']>0&&$v['paid_at']<=now()->timestamp,409,'Payment identity, amount or timing mismatch.');
        try {GatewayAccountingPlan::validate($v['amount'],$v['fee'],$v['net_amount']);}
        catch (InvalidArgumentException) {abort(409,'Gateway totals do not reconcile.');}
        return DB::transaction(function () use ($hotel,$id,$session,$payment,$merchant,$cart,$v): array {
            $hotel=PlatformHotelAccess::lock((int)$hotel->id);
            self::assertConversionEnabled($hotel);
            $currentMerchant=app(LiveGatewayMerchant::class)->forHotel($hotel);
            abort_unless($merchant['merchantId']===$currentMerchant['merchantId']&&hash_equals($merchant['fingerprint'],$currentMerchant['fingerprint']),409,'Merchant changed.');
            $hold=$this->hold($hotel,$id,true);
            $current=json_decode($hold->quote_snapshot,true,512,JSON_THROW_ON_ERROR);
            abort_unless($this->digest($cart)===$this->digest($current),409,'Cart changed.');
            $plan=$this->plan($hold,$current,$v['fee']);
            abort_unless($plan['advanceMinor']===$v['amount'],409);
            $zone=config('app.timezone','UTC');
            $paidAt=CarbonImmutable::createFromTimestamp($v['paid_at'],$zone);
            $expiry=CarbonImmutable::parse($hold->expires_at,$zone);
            abort_unless($paidAt->greaterThanOrEqualTo(CarbonImmutable::parse($hold->created_at,$zone)),409,'Payment predates checkout.');
            abort_unless(GatewayProviderIdentity::claim('session',$session,'multi_live',$id,(int)$hotel->id)
                &&GatewayProviderIdentity::claim('payment',$payment,'multi_live',$id,(int)$hotel->id),409,'Provider identity already used.');
            $late=$hold->status!=='pending'||!$expiry->isFuture()||$paidAt->greaterThanOrEqualTo($expiry);
            $fields=['checkout_id'=>$id,'hotel_id'=>$hotel->id,'merchant_id'=>$merchant['merchantId'],'credential_fingerprint'=>$merchant['fingerprint'],
                'provider_session_id'=>$session,'provider_payment_id'=>$payment,'quote_sha256'=>$this->digest($current),
                'gross_minor'=>$v['amount'],'fee_minor'=>$v['fee'],'net_minor'=>$v['net_amount'],'provider_paid_at'=>$paidAt,
                'verified_at'=>now(),'status'=>$late?'late_payment':'verified','created_at'=>now(),'updated_at'=>now()];
            $fields['evidence_sha256']=$this->evidenceHash($hold,(object)$fields);
            $existing=DB::table('multi_room_live_receipts')->where('checkout_id',$id)->lockForUpdate()->first();
            if ($existing!==null) {
                abort_unless(hash_equals($existing->evidence_sha256,$fields['evidence_sha256']),409,'Receipt evidence changed.');
                return ['checkoutId'=>$id,'status'=>$existing->status,'grossMinor'=>(int)$existing->gross_minor,'idempotentReplay'=>true];
            }
            DB::table('multi_room_live_receipts')->insert($fields);
            return ['checkoutId'=>$id,'status'=>$fields['status'],'grossMinor'=>$v['amount'],'idempotentReplay'=>false];
        },3);
    }

    /** Read-only proof validation, independent of activation and current credentials. */
    public function historicalPlan(Hotel $hotel, object $receipt): array
    {
        $hold=$this->hold($hotel,$receipt->checkout_id);
        $cart=json_decode($hold->quote_snapshot,true,512,JSON_THROW_ON_ERROR);
        abort_unless((int)$receipt->hotel_id===(int)$hotel->id
            &&$receipt->quote_sha256===$this->digest($cart)
            &&hash_equals($receipt->evidence_sha256,$this->evidenceHash($hold,$receipt)),409,'Consolidated receipt evidence changed.');
        $plan=$this->plan($hold,$cart,(int)$receipt->fee_minor);
        abort_unless($plan['advanceMinor']===(int)$receipt->gross_minor&&$plan['netMinor']===(int)$receipt->net_minor,409,'Receipt totals changed.');
        $paid=CarbonImmutable::parse($receipt->provider_paid_at,config('app.timezone','UTC'));
        $verified=CarbonImmutable::parse($receipt->verified_at,config('app.timezone','UTC'));
        abort_unless($paid->greaterThanOrEqualTo(CarbonImmutable::parse($hold->created_at,config('app.timezone','UTC')))
            &&$verified->greaterThanOrEqualTo($paid)&&!$verified->isFuture(),409,'Receipt timing changed.');
        foreach (['session'=>$receipt->provider_session_id,'payment'=>$receipt->provider_payment_id] as $kind=>$provider) {
            abort_unless(DB::table('gateway_provider_identity_claims')->where('kind',$kind)->where('provider_id',$provider)
                ->where('owner_kind','multi_live')->where('owner_id',$hold->id)->where('hotel_id',$hotel->id)->exists(),409,'Provider identity claim missing.');
        }
        return ['hold'=>$hold,'cart'=>$cart,'plan'=>$plan];
    }

    private function checkedReceipt(Hotel $hotel,object $hold,array $cart,bool $replayUnapplied=false): object
    {
        abort_unless(DB::transactionLevel()>0,409,'Atomic financial transaction required.');
        self::assertConversionEnabled($hotel);
        $receipt=DB::table('multi_room_live_receipts')->where('hotel_id',$hotel->id)->where('checkout_id',$hold->id)->lockForUpdate()->first();
        abort_unless($receipt!==null&&($replayUnapplied ? ($receipt->status==='unapplied_posted'&&$receipt->receipt_journal_id!==null) : (in_array($receipt->status,['verified','late_payment'],true)&&$receipt->receipt_journal_id===null))
            &&$receipt->quote_sha256===$this->digest($cart)&&hash_equals($receipt->evidence_sha256,$this->evidenceHash($hold,$receipt)),409,'Verified unconsumed live receipt required.');
        $merchant=app(LiveGatewayMerchant::class)->forHotel($hotel);
        abort_unless($receipt->merchant_id===$merchant['merchantId']&&hash_equals($receipt->credential_fingerprint,$merchant['fingerprint']),409,'Merchant changed.');
        $plan=$this->plan($hold,$cart,(int)$receipt->fee_minor);
        abort_unless($plan['advanceMinor']===(int)$receipt->gross_minor&&$plan['netMinor']===(int)$receipt->net_minor
            &&GatewayProviderIdentity::claim('session',$receipt->provider_session_id,'multi_live',$hold->id,(int)$hotel->id)
            &&GatewayProviderIdentity::claim('payment',$receipt->provider_payment_id,'multi_live',$hold->id,(int)$hotel->id),409,'Receipt amounts or identity changed.');
        LiveGatewayExceptionService::assertReceiptClear($hotel,$receipt->provider_payment_id);
        $zone=config('app.timezone','UTC');
        $paid=CarbonImmutable::parse($receipt->provider_paid_at,$zone);
        $verified=CarbonImmutable::parse($receipt->verified_at,$zone);
        abort_unless($paid->greaterThanOrEqualTo(CarbonImmutable::parse($hold->created_at,$zone))&&$verified->greaterThanOrEqualTo($paid)&&!$verified->isFuture(),409,'Invalid evidence timing.');
        $clock=DB::table('financial_business_clocks')->where('hotel_id',$hotel->id)->lockForUpdate()->first();
        abort_unless($clock!==null&&$clock->status==='open'&&$clock->business_date===$paid->setTimezone($hotel->timezone?:'Asia/Manila')->toDateString(),409,'Historical payment requires reviewed reconciliation.');
        return $receipt;
    }

    public function lockForConversion(Hotel $hotel,object $hold,array $cart): object
    {
        $receipt=$this->checkedReceipt($hotel,$hold,$cart);
        $expiry=CarbonImmutable::parse($hold->expires_at,config('app.timezone','UTC'));
        abort_unless($receipt->status==='verified'&&$hold->status==='pending'&&$expiry->isFuture()
            &&CarbonImmutable::parse($receipt->provider_paid_at,config('app.timezone','UTC'))->lessThan($expiry),409,'Late payment requires finance recovery.');
        return $receipt;
    }

    private function lines(array $plan): array
    {
        return array_map(fn($l)=>['account_code'=>$l['accountCode'],'debit_minor'=>$l['debitMinor'],'credit_minor'=>$l['creditMinor']],$plan);
    }

    private function receiptJournal(Hotel $hotel,object $receipt,int $actor): int
    {
        return app(FinancialJournalPostingService::class)->post((int)$hotel->id,'multi-'.$receipt->checkout_id.'-receipt',
            'multi_room_gateway_receipt','multi-'.$receipt->checkout_id,'Verified consolidated gateway receipt',
            $this->lines(GatewayAccountingPlan::receipt((int)$receipt->gross_minor,(int)$receipt->fee_minor,(int)$receipt->net_minor)),$actor);
    }

    public function postForGroup(Hotel $hotel,object $hold,array $cart,object $receipt,int $groupId,array $memberIds,int $actor): void
    {
        abort_unless(DB::transactionLevel()>0,409);
        $stored=$this->checkedReceipt($hotel,$hold,$cart);
        abort_unless($stored->status==='verified'&&hash_equals($stored->evidence_sha256,$receipt->evidence_sha256)
            &&DB::table('website_multi_room_checkouts')->where('id',$hold->id)->where('hotel_id',$hotel->id)->where('status','converting')->exists(),409);
        $plan=$this->plan($hold,$cart,(int)$stored->fee_minor);
        abort_unless(count($memberIds)===count($plan['allocations'])&&count(array_unique($memberIds))===count($memberIds),409,'Group allocation mismatch.');
        $journalId=$this->receiptJournal($hotel,$stored,$actor);
        foreach ($plan['allocations'] as $i=>$allocation) {
            $bookingId=$memberIds[$i];$quote=$cart['rooms'][$i]['quote'];$advance=$allocation['advanceMinor'];
            $member=DB::table('group_reservation_members as m')->join('reservation_records as b','b.id','=','m.reservation_record_id')
                ->where('m.hotel_id',$hotel->id)->where('m.group_reservation_id',$groupId)->where('m.position',$i+1)
                ->where('b.hotel_id',$hotel->id)->where('b.id',$bookingId)->where('b.booking_source','website')->where('b.lifecycle_state','confirmed')
                ->where('b.room_type_id',$quote['roomTypeId'])->where('b.check_in',$hold->check_in)->where('b.check_out',$hold->check_out)->first(['b.id']);
            abort_unless($member!==null,409,'Booking does not match reviewed cart.');
            $folio=app(FolioAccountingService::class)->findFolio($hotel,$bookingId,true);
            $guard=app(TaxAwareDispositionGuard::class);
            abort_unless($folio->currency==='PHP'&&$guard->applies($folio),409,'Tax-aware folio required.');
            $guard->assertIntact($folio);
            $summary=app(FolioAccountingService::class)->summaryFor($folio);
            abort_unless($summary['netRecordedChargesMinor']===$allocation['roomTotalMinor']
                &&!DB::table('folio_payment_records')->where('hotel_id',$hotel->id)->where('folio_id',$folio->id)->exists(),409,'Folio charges changed.');
            $payment=$deposit=null;
            if ($advance>0) {
                $key='multi-'.$hold->id.'-'.($i+1);
                $payment=DB::table('folio_payment_records')->insertGetId([
                    'hotel_id'=>$hotel->id,'folio_id'=>$folio->id,'request_key'=>$key,
                    'payload_sha256'=>$this->digest([$bookingId,$stored->provider_payment_id,$advance]),
                    'method'=>'paymongo','reference'=>$key,'amount_minor'=>$advance,
                    'status'=>'staff_confirmed','recorded_by'=>$actor,'review_note'=>'Verified multi-room live gateway allocation','created_at'=>now(),'updated_at'=>now(),
                ]);
                DB::table('folio_settlement_verifications')->insert([
                    'hotel_id'=>$hotel->id,'folio_id'=>$folio->id,'payment_record_id'=>$payment,'evidence_kind'=>'gateway_receipt',
                    'evidence_reference'=>$stored->provider_payment_id,'status'=>'verified','prepared_by'=>$actor,'reviewed_by'=>null,
                    'review_note'=>'Verified share of consolidated gateway receipt','reviewed_at'=>now(),'created_at'=>now(),'updated_at'=>now(),
                ]);
                $deposit=app(FinancialJournalPostingService::class)->post((int)$hotel->id,$key.'-deposit','multi_room_gateway_deposit',
                    'gateway-payment-'.$payment,'Consolidated receipt assigned to room deposit',$this->lines($allocation['depositJournalLines']),$actor);
            }
            DB::table('multi_room_live_allocations')->insert(['checkout_id'=>$hold->id,'position'=>$i+1,'reservation_record_id'=>$bookingId,
                'folio_payment_record_id'=>$payment,'deposit_journal_id'=>$deposit,'advance_minor'=>$advance]);
        }
        $updated=DB::table('multi_room_live_receipts')->where('checkout_id',$hold->id)->where('status','verified')->update([
            'status'=>'converted','receipt_journal_id'=>$journalId,'updated_at'=>now(),
        ]);
        abort_unless($updated===1,409,'Receipt already consumed.');
    }

    /** Record the original receipt as an unapplied liability only; never refund. */
    public function postUnapplied(Hotel $hotel,string $id,int $actor): array
    {
        return DB::transaction(function () use ($hotel,$id,$actor): array {
            $hotel=PlatformHotelAccess::lock((int)$hotel->id);
            $hold=$this->hold($hotel,$id,true);
            $cart=json_decode($hold->quote_snapshot,true,512,JSON_THROW_ON_ERROR);
            abort_unless($hold->group_reservation_id===null&&(in_array($hold->status,['expired','rejected','released'],true)
                ||($hold->status==='pending'&&CarbonImmutable::parse($hold->expires_at,config('app.timezone','UTC'))->isPast())),409,'Active cart cannot be posted as unapplied.');
            $posted=DB::table('multi_room_live_receipts')->where('checkout_id',$id)->where('hotel_id',$hotel->id)->where('status','unapplied_posted')->exists();
            $receipt=$this->checkedReceipt($hotel,$hold,$cart,$posted);
            abort_unless(!DB::table('multi_room_live_allocations')->where('checkout_id',$id)->exists(),409,'Already allocated.');
            $journal=$this->receiptJournal($hotel,$receipt,$actor);
            if ($posted) abort_unless($journal===(int)$receipt->receipt_journal_id
                && !DB::table('financial_posting_journals')->where('reverses_journal_id',$journal)->exists(),409,'Unapplied receipt journal changed.');
            DB::table('multi_room_live_receipts')->where('checkout_id',$id)->update(['status'=>'unapplied_posted','receipt_journal_id'=>$journal,'updated_at'=>now()]);
            return ['checkoutId'=>$id,'status'=>'unapplied_posted','journalId'=>$journal,'unappliedMinor'=>(int)$receipt->gross_minor,'idempotentReplay'=>$posted];
        },3);
    }
}

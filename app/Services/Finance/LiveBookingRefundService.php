<?php
declare(strict_types=1);
namespace App\Services\Finance;
use App\Domain\Reservations\FolioAccountingService;
use App\Models\Hotel;
use App\Services\PlatformHotelAccess;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class LiveBookingRefundService {
    private function gate():void {
        abort_unless(config('online_payments.live_booking_refund_enabled',false)
            &&config('online_payments.live_refund_posting_enabled',false)
            &&config('online_payments.live_exception_import_enabled',false)
            &&config('online_payments.live_retrieval_enabled',false)
            &&config('financial_accounting.enable_verified_settlement',false),409,'Booking refund posting is disabled.');
    }
    public static function postedPrincipal(int $hotel,int $folio):int {
        if(!Schema::hasTable('live_booking_refund_links'))return 0;
        return (int)DB::table('live_booking_refund_links as l')->join('live_gateway_exceptions as e','e.id','=','l.exception_id')
            ->where('l.hotel_id',$hotel)->where('l.folio_id',$folio)->where('e.hotel_id',$hotel)->where('e.status','posted')->sum('e.amount_minor');
    }
    public static function postedPrincipalByFolio(int $hotel,array $ids):array {
        if($ids===[]||!Schema::hasTable('live_booking_refund_links'))return [];
        return DB::table('live_booking_refund_links as l')->join('live_gateway_exceptions as e','e.id','=','l.exception_id')
            ->where('l.hotel_id',$hotel)->where('e.hotel_id',$hotel)->whereIn('l.folio_id',$ids)->where('e.status','posted')
            ->groupBy('l.folio_id')->selectRaw('l.folio_id, SUM(e.amount_minor) AS total')->pluck('total','folio_id')->all();
    }
    public static function assertNoUnresolved(Hotel $hotel,string $payment):void {
        \App\Domain\Reservations\LiveGatewayWebhookService::assertNoPendingRisk($hotel,$payment);
        abort_if(DB::table('live_gateway_exceptions')->where('hotel_id',$hotel->id)->where('provider_payment_id',$payment)
            ->where('status','!=','posted')->exists(),409,'Unresolved gateway refund or dispute requires review.');
    }
    private function lines(object $e):array {
        $a=(int)$e->amount_minor;$f=(int)$e->fee_minor;$n=(int)$e->deduction_minor;
        abort_unless($e->kind==='refund'&&$a>0&&$f>=0&&$n===$a+$f&&$n<=GatewayAccountingPlan::MAX_MINOR,409,'Invalid refund amounts.');
        $lines=[['account_code'=>'guest_deposit_liability','debit_minor'=>$a,'credit_minor'=>0]];
        if($f>0)$lines[]=['account_code'=>'gateway_processing_fee_expense','debit_minor'=>$f,'credit_minor'=>0];
        $lines[]=['account_code'=>'gateway_clearing','debit_minor'=>0,'credit_minor'=>$n];return $lines;
    }
    public function verifiedPrincipal(Hotel $hotel,object $r,object $folio,object $payment):int {
        if(!Schema::hasTable('live_booking_refund_links'))return 0;
        $sum=0;
        foreach(DB::table('live_gateway_exceptions')->where('hotel_id',$hotel->id)->where('provider_payment_id',$r->provider_payment_id)->where('status','posted')->get() as $e){
            $link=DB::table('live_booking_refund_links')->where('exception_id',$e->id)->where('hotel_id',$hotel->id)->first();
            abort_unless($link!==null&&$e->hold_id===$r->hold_id&&$e->merchant_id===$r->merchant_id
                &&(int)$link->folio_id===(int)$folio->id&&(int)$link->payment_record_id===(int)$payment->id
                &&$e->reviewed_by!==null&&$e->posted_by!==null&&(int)$e->imported_by!==(int)$e->reviewed_by&&(int)$e->imported_by!==(int)$e->posted_by,409,'Refund linkage mismatch.');
            $q=DB::table('financial_posting_journals')->where('hotel_id',$hotel->id);
            $j=(clone $q)->where('source_type','gateway_booking_refund')->where('source_reference',$e->id)->get();
            abort_unless($e->refund_journal_id!==null&&$j->count()===1&&(int)$j[0]->id===(int)$e->refund_journal_id&&$j[0]->currency==='PHP'
                &&$j[0]->reverses_journal_id===null&&!(clone $q)->where('reverses_journal_id',$e->refund_journal_id)->exists(),409,'Refund journal missing or reversed.');
            $actual=DB::table('financial_posting_lines')->where('journal_id',$e->refund_journal_id)->orderBy('line_number')->get()
                ->map(fn($l)=>['account_code'=>$l->account_code,'debit_minor'=>(int)$l->debit_minor,'credit_minor'=>(int)$l->credit_minor])->all();
            abort_unless($actual===$this->lines($e),409,'Refund journal amount mismatch.');
            $req=DB::table('folio_refund_requests')->where('hotel_id',$hotel->id)->where('id',$link->refund_request_id)->first();
            $d=DB::table('folio_refund_disbursement_evidence')->where('hotel_id',$hotel->id)->where('id',$link->disbursement_evidence_id)->first();
            abort_unless($req!==null&&$d!==null&&$req->status==='approved'&&$d->status==='verified'
                &&(int)$req->folio_id===(int)$folio->id&&(int)$d->folio_id===(int)$folio->id
                &&(int)$req->payment_record_id===(int)$payment->id&&(int)$d->payment_record_id===(int)$payment->id
                &&(int)$d->refund_request_id===(int)$req->id&&(int)$req->amount_minor===(int)$e->amount_minor&&(int)$d->amount_minor===(int)$e->amount_minor
                &&$d->external_reference==='gateway:'.$e->provider_resource_id,409,'Refund folio evidence mismatch.');
            $sum+=(int)$e->amount_minor;
        }
        abort_unless($sum<=(int)$r->gross_minor,409,'Refund exceeds receipt.');
        return $sum;
    }
    private function context(Hotel $hotel,object $r,bool $lock=false):array {
        abort_unless($r->status==='converted'&&$r->mode==='live'&&$r->currency==='PHP'&&$r->reservation_record_id!==null,409,'Converted live booking required.');
        $bq=DB::table('reservation_records')->where('hotel_id',$hotel->id)->where('id',$r->reservation_record_id);
        $b=$bq->first();abort_unless($b!==null&&$b->booking_source==='website',409,'Website booking missing.');
        if($lock){DB::table('room_types')->where('hotel_id',$hotel->id)->where('id',$b->room_type_id)->lockForUpdate()->firstOrFail();$b=$bq->lockForUpdate()->firstOrFail();}
        $f=app(FolioAccountingService::class)->findFolio($hotel,(int)$b->id,$lock);
        $p=DB::table('folio_payment_records')->where('hotel_id',$hotel->id)->where('folio_id',$f->id)->where('id',$r->folio_payment_record_id)->first();
        abort_unless($p!==null,409,'Original folio payment missing.');
        app(GatewayDepositApplicationService::class)->verifiedConvertedReceipt($hotel,$f,$p);
        return [$b,$f,$p];
    }
    private function cleanPrearrival(Hotel $hotel,object $b,object $f,object $p):void {
        app(FolioAccountingService::class)->assertNotSigned($hotel,$f);
        app(TaxAwareDispositionGuard::class)->assertIntact($f);
        abort_unless($b->lifecycle_state==='confirmed'&&now($hotel->timezone?:'Asia/Manila')->toDateString()<$b->check_in,409,'Only confirmed pre-arrival stays qualify.');
        foreach(['financial_folio_night_assessments','reservation_pricing_revisions','folio_adjustments','folio_settlement_allocations'] as $table)
            abort_if(DB::table($table)->where('hotel_id',$hotel->id)->where('folio_id',$f->id)->exists(),409,'Assessed, allocated or adjusted folio requires separate reversal.');
        abort_unless(DB::table('folio_payment_records')->where('hotel_id',$hotel->id)->where('folio_id',$f->id)->count()===1,409,'Mixed payments require separate reconciliation.');
        abort_if(DB::table('folio_refund_requests as r')->where('r.hotel_id',$hotel->id)->where('r.folio_id',$f->id)
            ->whereNotExists(fn($q)=>$q->selectRaw('1')->from('live_booking_refund_links as l')->whereColumn('l.refund_request_id','r.id'))->exists(),409,'Other refund activity requires review.');
    }
    private function clock(Hotel $hotel,?string $date=null):object {
        $c=DB::table('financial_business_clocks')->where('hotel_id',$hotel->id)->lockForUpdate()->first();
        abort_unless($c!==null&&$c->status==='open'&&($date===null||$c->business_date===$date)
            &&!DB::table('financial_day_closes')->where('hotel_id',$hotel->id)->where('business_date',$c->business_date)->exists(),409,'Matching open financial date required.');
        abort_unless(DB::table('financial_accounting_periods')->where('hotel_id',$hotel->id)->where('status','open')
            ->whereDate('starts_on','<=',$c->business_date)->whereDate('ends_on','>=',$c->business_date)->lockForUpdate()->get()->count()===1,409,'Exactly one open accounting period required.');
        return $c;
    }
    public function post(Hotel $hotel,int $actor,string $id,string $note):array {
        $this->gate();
        $initial=DB::table('live_gateway_exceptions')->where('hotel_id',$hotel->id)->where('id',$id)->firstOrFail();
        abort_unless($initial->kind==='refund'&&in_array($initial->status,['reviewed','posted'],true),409,'Reviewed refund required.');
        abort_if((int)$initial->imported_by===$actor,403,'Independent posting administrator required.');
        if($initial->status!=='posted')app(LiveGatewayExceptionService::class)->import($hotel,$actor,$initial->provider_payout_id,$initial);
        return DB::transaction(function()use($hotel,$actor,$id,$note,$initial){
            $hotel=PlatformHotelAccess::lock((int)$hotel->id);$this->gate();
            $e=DB::table('live_gateway_exceptions')->where('hotel_id',$hotel->id)->where('id',$id)->lockForUpdate()->firstOrFail();
            abort_unless($e->kind==='refund'&&in_array($e->status,['reviewed','posted'],true)&&hash_equals($initial->evidence_sha256,$e->evidence_sha256)
                &&$e->reviewed_by!==null&&(int)$e->reviewed_by!==(int)$e->imported_by,409,'Reviewed evidence changed.');
            abort_if((int)$e->imported_by===$actor,403,'Independent posting administrator required.');
            $r=DB::table('online_booking_live_receipts')->where('hotel_id',$hotel->id)->where('provider_payment_id',$e->provider_payment_id)->lockForUpdate()->first();
            abort_unless($r!==null&&$r->hold_id===$e->hold_id&&$r->merchant_id===$e->merchant_id,409,'Receipt mismatch.');
            [$b,$f,$p]=$this->context($hotel,$r,true);
            $prior=$this->verifiedPrincipal($hotel,$r,$f,$p);
            if($e->status==='posted')return app(LiveGatewayExceptionService::class)->present($e);
            $this->cleanPrearrival($hotel,$b,$f,$p);
            abort_if(DB::table('live_gateway_exceptions')->where('hotel_id',$hotel->id)->where('provider_payment_id',$r->provider_payment_id)->where('kind','dispute')->exists(),409,'Disputed receipt requires review.');
            $total=(int)DB::table('live_gateway_exceptions')->where('hotel_id',$hotel->id)->where('provider_payment_id',$r->provider_payment_id)->where('kind','refund')->sum('amount_minor');
            abort_unless($total<=(int)$r->gross_minor&&$prior+(int)$e->amount_minor<=(int)$r->gross_minor,409,'Refund exceeds deposit.');
            $time=CarbonImmutable::parse($e->provider_transaction_at,config('app.timezone','UTC'));
            abort_unless($time->greaterThanOrEqualTo(CarbonImmutable::parse($r->provider_paid_at,config('app.timezone','UTC'))),409,'Refund predates payment.');
            $this->clock($hotel,$time->setTimezone($hotel->timezone?:'Asia/Manila')->toDateString());
            $key='gateway-refund-'.$e->id;$now=now();
            $req=DB::table('folio_refund_requests')->insertGetId(['hotel_id'=>$hotel->id,'folio_id'=>$f->id,'payment_record_id'=>$p->id,
                'request_key'=>$key,'payload_sha256'=>$e->evidence_sha256,'amount_minor'=>$e->amount_minor,'reason'=>'Verified PayMongo refund deduction: '.$e->provider_resource_id,
                'status'=>'approved','requested_by'=>$e->imported_by,'reviewed_by'=>$e->reviewed_by,'review_note'=>$e->review_note,'created_at'=>$now,'updated_at'=>$now]);
            $d=DB::table('folio_refund_disbursement_evidence')->insertGetId(['hotel_id'=>$hotel->id,'folio_id'=>$f->id,'payment_record_id'=>$p->id,
                'refund_request_id'=>$req,'amount_minor'=>$e->amount_minor,'external_reference'=>'gateway:'.$e->provider_resource_id,
                'status'=>'verified','recorded_by'=>$e->imported_by,'reviewed_by'=>$actor,'review_note'=>trim($note),'reviewed_at'=>$now,'created_at'=>$now,'updated_at'=>$now]);
            $journal=app(FinancialJournalPostingService::class)->post((int)$hotel->id,$key,'gateway_booking_refund',$e->id,
                'Reconcile verified unused guest deposit refund',$this->lines($e),$actor);
            DB::table('live_booking_refund_links')->insert(['exception_id'=>$e->id,'hotel_id'=>$hotel->id,'folio_id'=>$f->id,
                'payment_record_id'=>$p->id,'refund_request_id'=>$req,'disbursement_evidence_id'=>$d,'created_at'=>$now]);
            DB::table('live_gateway_exceptions')->where('id',$e->id)->update(['status'=>'posted','refund_journal_id'=>$journal,
                'posted_by'=>$actor,'posting_note'=>trim($note),'posted_at'=>$now,'updated_at'=>$now]);
            return app(LiveGatewayExceptionService::class)->present(DB::table('live_gateway_exceptions')->where('id',$e->id)->firstOrFail());
        },3);
    }
    private function freeCancellation(Hotel $hotel,object $r,object $b):bool {
        $hold=DB::table('online_booking_holds')->where('hotel_id',$hotel->id)->where('id',$r->hold_id)->first();
        $quote=json_decode((string)($hold?->quote_snapshot??''),true)['quote']??[];
        $terms=$quote['ratePolicy']??[];
        if(($quote['checkIn']??null)!==$b->check_in||($quote['checkOut']??null)!==$b->check_out||!is_int($terms['freeCancelDays']??null)||$terms['freeCancelDays']<0)return false;
        $cutoff=CarbonImmutable::parse($b->check_in,$hotel->timezone?:'Asia/Manila')->subDays(max(1,$terms['freeCancelDays']))->toDateString();
        return now($hotel->timezone?:'Asia/Manila')->toDateString()<=$cutoff;
    }
    public function cancel(Hotel $hotel,int $actor,string $id,string $note):array {
        $this->gate();
        return DB::transaction(function()use($hotel,$actor,$id,$note){
            $hotel=PlatformHotelAccess::lock((int)$hotel->id);$this->gate();
            $e=DB::table('live_gateway_exceptions')->where('hotel_id',$hotel->id)->where('id',$id)->where('status','posted')->firstOrFail();
            abort_if((int)$e->imported_by===$actor,403,'Independent cancellation administrator required.');
            $r=DB::table('online_booking_live_receipts')->where('hotel_id',$hotel->id)->where('hold_id',$e->hold_id)->lockForUpdate()->firstOrFail();
            [$b,$f,$p]=$this->context($hotel,$r,true);
            $refunded=$this->verifiedPrincipal($hotel,$r,$f,$p);
            $existing=DB::table('live_booking_refund_cancellations')->where('hotel_id',$hotel->id)->where('reservation_record_id',$b->id)->first();
            if($existing!==null){
                $this->verifyCancellation($hotel,$existing,$b,$f,$p,$refunded);
                return ['bookingId'=>(string)$b->id,'status'=>'cancelled','refundIssued'=>false];
            }
            $this->cleanPrearrival($hotel,$b,$f,$p);self::assertNoUnresolved($hotel,$r->provider_payment_id);
            abort_unless($refunded===(int)$p->amount_minor&&$this->freeCancellation($hotel,$r,$b),409,'Full refund and original free-cancellation window required.');
            abort_if($b->assigned_room_id!==null,409,'Assigned room requires staff release first.');
            $this->clock($hotel);
            $amount=app(FolioAccountingService::class)->summaryFor($f)['netRecordedChargesMinor'];
            abort_unless($amount>0,409,'Positive original unassessed charges required.');
            $adjustment=DB::table('folio_adjustments')->insertGetId(['hotel_id'=>$hotel->id,'folio_id'=>$f->id,'request_key'=>'gateway-cancel-'.$b->id,
                'payload_sha256'=>hash('sha256',json_encode([$b->id,$amount,$r->hold_id],JSON_THROW_ON_ERROR)),'kind'=>'credit','amount_minor'=>$amount,
                'reason'=>'Full charge credit: reviewed fully refunded pre-arrival cancellation','actor_id'=>$actor,'created_at'=>now(),'updated_at'=>now()]);
            DB::table('reservation_records')->where('hotel_id',$hotel->id)->where('id',$b->id)->update(['lifecycle_state'=>'cancelled','updated_at'=>now()]);
            DB::table('reservation_booking_events')->insert(['hotel_id'=>$hotel->id,'reservation_record_id'=>$b->id,'actor_id'=>$actor,
                'event_type'=>'cancelled_gateway_refunded','old_state'=>'confirmed','new_state'=>'cancelled','created_at'=>now(),'updated_at'=>now()]);
            DB::table('live_booking_refund_cancellations')->insert(['reservation_record_id'=>$b->id,'hotel_id'=>$hotel->id,'folio_adjustment_id'=>$adjustment,
                'cancelled_by'=>$actor,'reason'=>trim($note),'created_at'=>now()]);
            return ['bookingId'=>(string)$b->id,'status'=>'cancelled','refundIssued'=>false];
        },3);
    }
    private function verifyCancellation(Hotel $hotel,object $c,object $b,object $f,object $p,int $refunded):void {
        $adjustment=DB::table('folio_adjustments')->where('hotel_id',$hotel->id)->where('folio_id',$f->id)->where('id',$c->folio_adjustment_id)->first();
        $summary=app(FolioAccountingService::class)->summaryFor($f);
        abort_unless($adjustment!==null&&$adjustment->kind==='credit'&&$adjustment->request_key==='gateway-cancel-'.$b->id
            &&(int)$adjustment->amount_minor===$summary['roomSubtotalMinor']&&$summary['netRecordedChargesMinor']===0
            &&$b->lifecycle_state==='cancelled'&&$refunded===(int)$p->amount_minor
            &&DB::table('reservation_booking_events')->where('hotel_id',$hotel->id)->where('reservation_record_id',$b->id)
                ->where('event_type','cancelled_gateway_refunded')->count()===1,409,'Cancellation evidence mismatch.');
    }
    public function preview(object $e,?object $r):?array {
        if($r===null||$r->status!=='converted'||$e->kind!=='refund')return null;
        $b=DB::table('reservation_records')->where('hotel_id',$e->hotel_id)->where('id',$r->reservation_record_id)->first();
        if($b===null)return null;
        $hotel=Hotel::findOrFail($e->hotel_id);
        $posted=(int)DB::table('live_gateway_exceptions')->where('hotel_id',$e->hotel_id)->where('provider_payment_id',$r->provider_payment_id)->where('status','posted')->sum('amount_minor');
        $pre=$b->lifecycle_state==='confirmed'&&now($hotel->timezone?:'Asia/Manila')->toDateString()<$b->check_in;
        return ['bookingId'=>(string)$b->id,'reference'=>$b->reference,'bookingStatus'=>$b->lifecycle_state,'refundedMinor'=>$posted,
            'remainingAdvanceMinor'=>max(0,(int)$r->gross_minor-$posted),'canPost'=>$pre&&$e->status==='reviewed',
            'canCancel'=>$pre&&$e->status==='posted'&&$posted===(int)$r->gross_minor&&$b->assigned_room_id===null&&$this->freeCancellation($hotel,$r,$b)];
    }
    public function integrity(Hotel $hotel):array {
        if(!Schema::hasTable('live_booking_refund_links'))return [];
        $issues=[];
        foreach(DB::table('live_booking_refund_links as l')->join('online_booking_live_receipts as r','r.folio_payment_record_id','=','l.payment_record_id')
            ->where('l.hotel_id',$hotel->id)->where('r.hotel_id',$hotel->id)->select('r.*')->distinct()->get() as $r){
            try{[$b,$f,$p]=$this->context($hotel,$r);$total=$this->verifiedPrincipal($hotel,$r,$f,$p);
                $c=DB::table('live_booking_refund_cancellations')->where('hotel_id',$hotel->id)->where('reservation_record_id',$b->id)->first();
                if($c!==null)$this->verifyCancellation($hotel,$c,$b,$f,$p,$total);
            }
            catch(\Throwable){$issues[]=['reason'=>'gateway_booking_refund_integrity_mismatch'];}
        }
        $orphan=DB::table('financial_posting_journals as j')->where('j.hotel_id',$hotel->id)->where('j.source_type','gateway_booking_refund')
            ->whereNotExists(fn($q)=>$q->selectRaw('1')->from('live_gateway_exceptions as e')->join('live_booking_refund_links as l','l.exception_id','=','e.id')
                ->whereColumn('e.refund_journal_id','j.id')->whereColumn('l.hotel_id','j.hotel_id')->where('e.status','posted'))->exists();
        if($orphan)$issues[]=['reason'=>'orphan_gateway_booking_refund_journal'];
        $unlinked=DB::table('live_gateway_exceptions as e')->join('online_booking_live_receipts as r','r.hold_id','=','e.hold_id')
            ->where('e.hotel_id',$hotel->id)->where('r.hotel_id',$hotel->id)->where('e.status','posted')->where('r.status','converted')
            ->whereNotExists(fn($q)=>$q->selectRaw('1')->from('live_booking_refund_links as l')->whereColumn('l.exception_id','e.id')->whereColumn('l.hotel_id','e.hotel_id'))->exists();
        if($unlinked)$issues[]=['reason'=>'posted_booking_refund_link_missing'];
        return $issues;
    }
}

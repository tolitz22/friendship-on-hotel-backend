<?php
declare(strict_types=1);
namespace App\Services\Finance;
use App\Models\Hotel;
use App\Services\PlatformHotelAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

final class LiveGatewayPayoutService
{
    private function gate(): void
    {
        abort_unless(config('online_payments.live_payout_enabled',false)&&config('online_payments.live_retrieval_enabled',false),409,'Live payout reconciliation is disabled.');
    }
    private function query(Hotel $hotel){return DB::table('live_gateway_payouts')->where('hotel_id',$hotel->id);}
    private function lines(int $net): array
    {
        return array_map(fn($l)=>['account_code'=>$l['accountCode'],'debit_minor'=>$l['debitMinor'],'credit_minor'=>$l['creditMinor']],GatewayAccountingPlan::payout($net));
    }
    private function items(string $id): \Illuminate\Support\Collection
    {
        $single=DB::table('live_gateway_payout_items')->where('payout_id',$id)->get()->map(fn($r)=>(object)[...(array)$r,'checkout_id'=>null]);
        $multi=DB::table('live_gateway_payout_multi_items')->where('payout_id',$id)->get()->map(fn($r)=>(object)[...(array)$r,'hold_id'=>null]);
        return $single->concat($multi)->sortBy('provider_payment_id',SORT_STRING)->values();
    }

    private function multiReceipt(Hotel $hotel,object $r,array $item,string $merchant): object
    {
        abort_unless($r->merchant_id===$merchant&&in_array($r->status,['converted','unapplied_posted'],true)
            &&$r->provider_payment_id===$item['provider_payment_id']
            &&(int)$r->gross_minor===$item['gross_minor']&&(int)$r->fee_minor===$item['fee_minor']
            &&(int)$r->net_minor===$item['net_minor'],409,'Consolidated payout receipt mismatch.');
        $integrity=app(MultiRoomDepositIntegrity::class);
        $integrity->validate($hotel,$r);
        $integrity->assertNoRefundOrDispute($hotel,$r->provider_payment_id);
        abort_if(DB::table('multi_room_live_allocations as a')->join('folio_refund_requests as f','f.payment_record_id','=','a.folio_payment_record_id')
            ->where('a.checkout_id',$r->checkout_id)->exists(),409,'Consolidated refund history requires dedicated reconciliation.');
        return (object)[...(array)$r,'hold_id'=>null];
    }

    private function receipt(Hotel $hotel,array $item,string $merchant): object
    {
        $r=DB::table('online_booking_live_receipts')->where('hotel_id',$hotel->id)->where('provider_payment_id',$item['provider_payment_id'])->lockForUpdate()->first();
        if($r===null){
            abort_unless(config('online_payments.multi_room_payout_enabled',false),409,'Multi-room payout reconciliation is disabled.');
            $multi=DB::table('multi_room_live_receipts')->where('hotel_id',$hotel->id)->where('provider_payment_id',$item['provider_payment_id'])->lockForUpdate()->first();
            abort_unless($multi!==null,409,'Payout contains unknown payment.');
            return $this->multiReceipt($hotel,$multi,$item,$merchant);
        }
        abort_unless($r->merchant_id===$merchant&&in_array($r->status,['converted','unapplied_posted','refunded'],true)&&$r->mode==='live'
            && (int)$r->gross_minor===$item['gross_minor']&&(int)$r->fee_minor===$item['fee_minor']&&(int)$r->net_minor===$item['net_minor'],409,'Payout includes unknown, unapplied or mismatched receipt.');
        LiveBookingRefundService::assertNoUnresolved($hotel,$r->provider_payment_id);
        if($r->status!=='converted'){
            app(LiveGatewayRefundPostingService::class)->verifiedUnconvertedReceipt($hotel,$r);
            return (object)[...(array)$r,'checkout_id'=>null];
        }
        $p=DB::table('folio_payment_records')->where('hotel_id',$hotel->id)->where('id',$r->folio_payment_record_id)->first();
        $f=DB::table('reservation_folios')->where('hotel_id',$hotel->id)->where('reservation_record_id',$r->reservation_record_id)->first();
        abort_unless($p!==null&&$f!==null&&(int)$p->folio_id===(int)$f->id,409,'Receipt folio missing.');
        app(GatewayDepositApplicationService::class)->verifiedConvertedReceipt($hotel,$f,$p);
        app(LiveBookingRefundService::class)->verifiedPrincipal($hotel,$r,$f,$p);
        abort_if(DB::table('folio_refund_requests as r')->where('r.hotel_id',$hotel->id)->where('r.payment_record_id',$p->id)
            ->whereNotExists(fn($q)=>$q->selectRaw('1')->from('live_booking_refund_links as l')->whereColumn('l.refund_request_id','r.id')->whereColumn('l.hotel_id','r.hotel_id'))->exists(),409,'Unlinked refund history requires reconciliation.');
        return (object)[...(array)$r,'checkout_id'=>null];
    }
    private function offset(Hotel $hotel,array $proof,string $payoutId,array $batchPayments):object {
        abort_unless(config('online_payments.live_mixed_payout_enabled',false),409,'Mixed payout reconciliation is disabled.');
        $e=DB::table('live_gateway_exceptions')->where('hotel_id',$hotel->id)->where('balance_transaction_id',$proof['balance_transaction_id'])->lockForUpdate()->first();
        abort_unless($e!==null&&$e->status==='posted'&&$e->kind==='refund'&&$e->refund_journal_id!==null
            &&hash_equals($e->evidence_sha256,$proof['evidence_sha256'])&&$e->provider_payout_id===$payoutId,409,'Refund offset must match a previously posted provider deduction.');
        foreach(['merchant_id','organization_id','provider_resource_id','provider_payment_id','balance_transaction_id'] as $key)
            abort_unless($e->{$key}===$proof[$key],409,'Refund identity changed.');
        foreach(['amount_minor','fee_minor','deduction_minor'] as $key)
            abort_unless((int)$e->{$key}===$proof[$key],409,'Refund amount changed.');
        $r=DB::table('online_booking_live_receipts')->where('hotel_id',$hotel->id)->where('hold_id',$e->hold_id)->first();
        abort_unless($r!==null&&$r->provider_payment_id===$e->provider_payment_id&&$r->merchant_id===$e->merchant_id,409,'Refund receipt missing.');
        $this->receipt($hotel,['provider_payment_id'=>$r->provider_payment_id,'gross_minor'=>(int)$r->gross_minor,
            'fee_minor'=>(int)$r->fee_minor,'net_minor'=>(int)$r->net_minor],$e->merchant_id);
        // The original collection must be in this batch or a previously posted batch.
        abort_unless(in_array($e->provider_payment_id,$batchPayments,true)||DB::table('live_gateway_payout_items as i')->join('live_gateway_payouts as p','p.id','=','i.payout_id')
            ->where('p.hotel_id',$hotel->id)->where('p.status','posted')->where('i.provider_payment_id',$e->provider_payment_id)->exists(),409,'Original collection is not reconciled in this or an earlier payout.');
        return $e;
    }
    public function prepare(Hotel $hotel,int $actor,array $input): array
    {
        $this->gate();
        $e=app(LiveGatewayPayoutEvidence::class)->retrieve($hotel,$input['providerPayoutId']);
        abort_unless((int)$input['bankNetMinor']===$e['net_minor']&&$input['bankDepositDate'] >= $e['provider_deposit_date']
            && $input['bankDepositDate'] <= now($hotel->timezone?:'Asia/Manila')->toDateString(),422,'Bank deposit amount or date does not match payout.');
        return DB::transaction(function()use($hotel,$actor,$input,$e){
            $hotel=PlatformHotelAccess::lock((int)$hotel->id);
            $this->gate();
            abort_if(\App\Domain\Reservations\LiveGatewayWebhookService::returnedPayout((int)$hotel->id,$e['provider_payout_id']),409,'Returned payout requires reviewed reconciliation.');
            abort_if(DB::table('live_dispute_recoveries')->where('provider_payout_id',$e['provider_payout_id'])->exists(),409,'Payout reserved for dispute recovery.');
            abort_if(DB::table('live_dispute_recoveries')->where('hotel_id',$hotel->id)->where('bank_reference',trim($input['bankReference']))->exists(),409,'Bank reference reserved for dispute recovery.');
            abort_if(DB::table('live_recovery_dispositions')->where('hotel_id',$hotel->id)->where('bank_reference',trim($input['bankReference']))->exists(),409,'Bank reference reserved for recovery disposition.');
            $existing=$this->query($hotel)->where('provider_payout_id',$e['provider_payout_id'])->first();
            if($existing!==null){
                abort_unless(hash_equals($existing->provider_evidence_sha256,$e['provider_evidence_sha256'])
                    && $existing->bank_reference===trim($input['bankReference'])&&$existing->statement_reference===trim($input['statementReference'])
                    && $existing->statement_sha256===$input['statementSha256']&&$existing->bank_deposit_date===$input['bankDepositDate'],409,'Payout already prepared with different evidence.');
                return $this->present($existing);
            }
            abort_if(DB::table('live_gateway_payouts')->where('provider_payout_id',$e['provider_payout_id'])->exists()
                || $this->query($hotel)->where('bank_reference',trim($input['bankReference']))->exists()
                || DB::table('live_gateway_payout_returns')->where('hotel_id',$hotel->id)->where('bank_reference',trim($input['bankReference']))->exists(),409,'Payout or bank reference already used.');
            $id=(string)Str::uuid();$items=[];$multiItems=[];
            foreach($e['items'] as $item){
                $receipt=$this->receipt($hotel,$item,$e['merchant_id']);
                GatewayPayoutTransactionClaim::claim($hotel,$item['balance_transaction_id'],'payment',$id);
                abort_if(DB::table('live_gateway_payout_items')->where('provider_payment_id',$item['provider_payment_id'])->exists()
                    ||DB::table('live_gateway_payout_multi_items')->where('provider_payment_id',$item['provider_payment_id'])->exists(),409,'Receipt already assigned to payout.');
                if($receipt->checkout_id!==null){
                    abort_if(DB::table('live_gateway_payout_multi_items')->where('checkout_id',$receipt->checkout_id)->exists(),409,'Consolidated receipt already assigned.');
                    $multiItems[]=['payout_id'=>$id,'checkout_id'=>$receipt->checkout_id,...$item];
                }else{
                    abort_if(DB::table('live_gateway_payout_items')->where('hold_id',$receipt->hold_id)->exists(),409,'Receipt already assigned.');
                    $items[]=['payout_id'=>$id,'hold_id'=>$receipt->hold_id,...$item];
                }
            }
            $offsets=[];
            foreach($e['refunds'] as $proof){
                $exception=$this->offset($hotel,$proof,$e['provider_payout_id'],array_column($e['items'],'provider_payment_id'));
                abort_if(DB::table('live_gateway_payout_refunds')->where('exception_id',$exception->id)->orWhere('balance_transaction_id',$exception->balance_transaction_id)->exists()
                    ||DB::table('live_gateway_payout_items')->where('balance_transaction_id',$exception->balance_transaction_id)->exists(),409,'Refund offset already assigned.');
                GatewayPayoutTransactionClaim::claim($hotel,$exception->balance_transaction_id,'refund',$id);
                $offsets[]=['payout_id'=>$id,'exception_id'=>$exception->id,'balance_transaction_id'=>$exception->balance_transaction_id,
                    'deduction_minor'=>(int)$exception->deduction_minor,'evidence_sha256'=>$exception->evidence_sha256];
            }
            $fields=$e;unset($fields['items'],$fields['refunds']);
            DB::table('live_gateway_payouts')->insert(['id'=>$id,'hotel_id'=>$hotel->id,...$fields,
                'bank_deposit_date'=>$input['bankDepositDate'],'bank_reference'=>trim($input['bankReference']),
                'statement_reference'=>trim($input['statementReference']),'statement_sha256'=>$input['statementSha256'],
                'status'=>'pending','prepared_by'=>$actor,'created_at'=>now(),'updated_at'=>now()]);
            if($items!==[])DB::table('live_gateway_payout_items')->insert($items);
            if($multiItems!==[])DB::table('live_gateway_payout_multi_items')->insert($multiItems);
            if($offsets!==[])DB::table('live_gateway_payout_refunds')->insert($offsets);
            return $this->present($this->query($hotel)->where('id',$id)->firstOrFail());
        },3);
    }
    public function review(Hotel $hotel,int $actor,string $id,string $decision,string $note): array
    {
        $this->gate();
        $initial=$this->query($hotel)->where('id',$id)->firstOrFail();
        abort_if((int)$initial->prepared_by===$actor,403,'Another administrator must review bank evidence.');
        $e=$decision==='post'&&$initial->status==='pending'?app(LiveGatewayPayoutEvidence::class)->retrieve($hotel,$initial->provider_payout_id):null;
        return DB::transaction(function()use($hotel,$actor,$id,$decision,$note,$e){
            $hotel=PlatformHotelAccess::lock((int)$hotel->id);
            $this->gate();
            $row=$this->query($hotel)->where('id',$id)->lockForUpdate()->firstOrFail();
            abort_if((int)$row->prepared_by===$actor,403,'Independent reviewer required.');
            $target=$decision==='post'?'posted':'rejected';
            if($row->status===$target){
                if($target==='posted')$this->verifyPosted($hotel,$row,app(LiveGatewayPayoutReturnService::class)->verifiedReversal($hotel,$row));
                return $this->present($row);
            }
            abort_unless($row->status==='pending',409,'Payout already resolved.');
            $journal=null;
            if($target==='posted'){
                abort_if(\App\Domain\Reservations\LiveGatewayWebhookService::returnedPayout((int)$hotel->id,$row->provider_payout_id),409,'Returned payout requires reviewed reconciliation.');
                abort_unless($e!==null&&hash_equals($row->provider_evidence_sha256,$e['provider_evidence_sha256']),409,'Provider payout changed. Reject and investigate.');
                foreach(['provider_payout_id','merchant_id','organization_id','credential_fingerprint','bank_destination_sha256','provider_deposit_date'] as $field)
                    abort_unless($row->{$field}===$e[$field],409,'Stored payout identity changed.');
                foreach(['gross_minor','fee_minor','net_minor','refund_offset_minor'] as $field)
                    abort_unless((int)$row->{$field}===$e[$field],409,'Stored payout amount changed.');
                $clock=DB::table('financial_business_clocks')->where('hotel_id',$hotel->id)->lockForUpdate()->first();
                abort_unless($clock!==null&&$clock->status==='open'&&$clock->business_date===$row->bank_deposit_date,409,'Bank deposit must match the open business date.');
                $stored=$this->items($id);
                abort_unless($stored->count()===count($e['items']),409,'Payout items changed.');
                foreach($e['items'] as $i=>$item){
                    $r=$this->receipt($hotel,$item,$row->merchant_id);
                    $s=$stored[$i];
                    GatewayPayoutTransactionClaim::verify($hotel,$s->balance_transaction_id,'payment',$id,$s->checkout_id!==null);
                    abort_unless($s->hold_id===$r->hold_id&&$s->checkout_id===$r->checkout_id&&$s->provider_payment_id===$item['provider_payment_id']
                        &&$s->balance_transaction_id===$item['balance_transaction_id']&&(int)$s->gross_minor===$item['gross_minor']
                        &&(int)$s->fee_minor===$item['fee_minor']&&(int)$s->net_minor===$item['net_minor'],409,'Payout item evidence changed.');
                }
                $offsets=DB::table('live_gateway_payout_refunds')->where('payout_id',$id)->get()->keyBy('exception_id');
                abort_unless($offsets->count()===count($e['refunds'])&&(int)$row->refund_offset_minor===$e['refund_offset_minor'],409,'Refund offset list changed.');
                foreach($e['refunds'] as $proof){
                    $exception=$this->offset($hotel,$proof,$row->provider_payout_id,array_column($e['items'],'provider_payment_id'));
                    $s=$offsets->get($exception->id);
                    GatewayPayoutTransactionClaim::verify($hotel,$exception->balance_transaction_id,'refund',$id);
                    abort_unless($s!==null&&$s->balance_transaction_id===$exception->balance_transaction_id
                        &&(int)$s->deduction_minor===(int)$exception->deduction_minor&&hash_equals($s->evidence_sha256,$exception->evidence_sha256),409,'Refund offset evidence changed.');
                }
                $journal=app(FinancialJournalPostingService::class)->post((int)$hotel->id,'gateway-payout-'.$id,'gateway_payout',
                    $row->provider_payout_id,'Reviewed PayMongo bank payout',$this->lines((int)$row->net_minor),$actor);
            }
            $this->query($hotel)->where('id',$id)->update(['status'=>$target,'journal_id'=>$journal,'reviewed_by'=>$actor,
                'review_note'=>trim($note),'reviewed_at'=>now(),'updated_at'=>now()]);
            return $this->present($this->query($hotel)->where('id',$id)->firstOrFail());
        },3);
    }
    public function verifyPosted(Hotel $hotel,object $row,?int $reversalId=null): void
    {
        $q=DB::table('financial_posting_journals')->where('hotel_id',$hotel->id);
        $j=(clone $q)->where('source_type','gateway_payout')->where('source_reference',$row->provider_payout_id)->get();
        abort_unless($row->journal_id!==null&&$j->count()===1&&(int)$j[0]->id===(int)$row->journal_id
            &&$j[0]->business_date===$row->bank_deposit_date&&$j[0]->currency==='PHP'&&$j[0]->reverses_journal_id===null
            &&($reversalId===null?!(clone $q)->where('reverses_journal_id',$row->journal_id)->exists():
                (clone $q)->where('reverses_journal_id',$row->journal_id)->where('id',$reversalId)->count()===1),409,'Payout journal identity mismatch.');
        $actual=DB::table('financial_posting_lines')->where('journal_id',$row->journal_id)->orderBy('line_number')->get()
            ->map(fn($l)=>['account_code'=>$l->account_code,'debit_minor'=>(int)$l->debit_minor,'credit_minor'=>(int)$l->credit_minor])->all();
        abort_unless($actual===$this->lines((int)$row->net_minor),409,'Payout journal amount mismatch.');
        $items=$this->items($row->id);
        abort_unless($items->isNotEmpty()&&$items->pluck('provider_payment_id')->unique()->count()===$items->count()
            &&$items->pluck('balance_transaction_id')->unique()->count()===$items->count(),409,'Duplicate or missing payout item.');
        foreach(['gross_minor','fee_minor'] as $field)abort_unless((int)$items->sum($field)===(int)$row->{$field},409,'Payout item total mismatch.');
        $offsets=DB::table('live_gateway_payout_refunds')->where('payout_id',$row->id)->get();
        abort_unless((int)$offsets->sum('deduction_minor')===(int)$row->refund_offset_minor
            &&(int)$items->sum('net_minor')-(int)$row->refund_offset_minor===(int)$row->net_minor,409,'Payout refund offset total mismatch.');
        $refundProofs=[];
        foreach($offsets as $s){
            $e=DB::table('live_gateway_exceptions')->where('hotel_id',$hotel->id)->where('id',$s->exception_id)->first();
            abort_unless($e!==null&&$e->kind==='refund'&&$e->status==='posted'&&$e->refund_journal_id!==null
                &&$e->merchant_id===$row->merchant_id&&$e->organization_id===$row->organization_id&&$e->provider_payout_id===$row->provider_payout_id
                &&$e->balance_transaction_id===$s->balance_transaction_id&&(int)$e->deduction_minor===(int)$s->deduction_minor
                &&hash_equals($e->evidence_sha256,$s->evidence_sha256),409,'Payout refund linkage mismatch.');
            GatewayPayoutTransactionClaim::verify($hotel,$s->balance_transaction_id,'refund',$row->id);
            $refundProofs[$e->provider_resource_id]=['merchant_id'=>$e->merchant_id,'organization_id'=>$e->organization_id,'provider_payout_id'=>$e->provider_payout_id,
                'provider_resource_id'=>$e->provider_resource_id,'balance_transaction_id'=>$e->balance_transaction_id,'provider_payment_id'=>$e->provider_payment_id,'kind'=>'refund',
                'amount_minor'=>(int)$e->amount_minor,'fee_minor'=>(int)$e->fee_minor,'deduction_minor'=>(int)$e->deduction_minor,
                'provider_transaction_at'=>\Carbon\CarbonImmutable::parse($e->provider_transaction_at,config('app.timezone','UTC'))->toDateTimeString(),'evidence_sha256'=>$e->evidence_sha256];
        }
        if($items->contains(fn($i)=>$i->checkout_id!==null)){
            $data=['provider_payout_id'=>$row->provider_payout_id,'merchant_id'=>$row->merchant_id,'organization_id'=>$row->organization_id,
                'credential_fingerprint'=>$row->credential_fingerprint,'bank_destination_sha256'=>$row->bank_destination_sha256,
                'gross_minor'=>(int)$row->gross_minor,'fee_minor'=>(int)$row->fee_minor,'net_minor'=>(int)$row->net_minor,'provider_deposit_date'=>$row->provider_deposit_date];
            $proofs=$items->map(fn($i)=>['provider_payment_id'=>$i->provider_payment_id,'balance_transaction_id'=>$i->balance_transaction_id,
                'gross_minor'=>(int)$i->gross_minor,'fee_minor'=>(int)$i->fee_minor,'net_minor'=>(int)$i->net_minor])->all();
            ksort($refundProofs,SORT_STRING);
            $digest=hash('sha256',json_encode($refundProofs===[]?[$data,$proofs]:[$data,$proofs,array_values($refundProofs)],JSON_THROW_ON_ERROR));
            abort_unless(hash_equals($row->provider_evidence_sha256,$digest)&&$row->reviewed_by!==null&&(int)$row->reviewed_by!==(int)$row->prepared_by,409,'Consolidated payout evidence or independent review mismatch.');
        }
        foreach ($items as $item) {
            GatewayPayoutTransactionClaim::verify($hotel,$item->balance_transaction_id,'payment',$row->id,$item->checkout_id!==null);
            if($item->checkout_id!==null){
                $receipt=DB::table('multi_room_live_receipts')->where('hotel_id',$hotel->id)->where('checkout_id',$item->checkout_id)->first();
                abort_unless($receipt!==null,409,'Consolidated receipt missing.');
                $this->multiReceipt($hotel,$receipt,['provider_payment_id'=>$item->provider_payment_id,'gross_minor'=>(int)$item->gross_minor,'fee_minor'=>(int)$item->fee_minor,'net_minor'=>(int)$item->net_minor],$row->merchant_id);
                continue;
            }
            $r=DB::table('online_booking_live_receipts')->where('hotel_id',$hotel->id)->where('hold_id',$item->hold_id)->first();
            abort_unless($r!==null && $r->mode==='live' && in_array($r->status,['converted','unapplied_posted','refunded'],true) && $r->merchant_id===$row->merchant_id
                && $r->provider_payment_id===$item->provider_payment_id && (int)$r->gross_minor===(int)$item->gross_minor
                && (int)$r->fee_minor===(int)$item->fee_minor && (int)$r->net_minor===(int)$item->net_minor,409,'Payout receipt linkage mismatch.');
        }
    }
    public function hasMultiRoomIntegrityIssue(Hotel $hotel): bool
    {
        if(!Schema::hasTable('live_gateway_payout_multi_items'))return false;
        foreach($this->query($hotel)->where('status','posted')->whereExists(fn($q)=>$q->selectRaw('1')->from('live_gateway_payout_multi_items as m')->whereColumn('m.payout_id','live_gateway_payouts.id'))->get() as $row){
            try{$this->verifyPosted($hotel,$row,app(LiveGatewayPayoutReturnService::class)->verifiedReversal($hotel,$row));}
            catch(\Throwable){return true;}
        }
        return false;
    }
    public function integrity(Hotel $hotel): array
    {
        if(!Schema::hasTable('live_gateway_payouts'))return ['issues'=>[],'metrics'=>[]];
        $receipts=(int)DB::table('online_booking_live_receipts')->where('hotel_id',$hotel->id)->whereIn('status',['converted','unapplied_posted','refunded','charged_back'])->sum('net_minor');
        $multi=app(MultiRoomDepositIntegrity::class)->report($hotel);
        $receipts+=$multi['net'];
        $refunds=(int)DB::table('live_gateway_exceptions')->where('hotel_id',$hotel->id)->where('kind','refund')->where('status','posted')->sum('deduction_minor');
        $chargebacks=(int)DB::table('live_gateway_exceptions')->where('hotel_id',$hotel->id)->where('kind','dispute')->where('status','posted')->sum('deduction_minor');
        $posted=0;$returned=0;$issues=[...app(LiveGatewayRefundPostingService::class)->integrity($hotel),...$multi['issues']];
        $returns=app(LiveGatewayPayoutReturnService::class);
        foreach($this->query($hotel)->where('status','posted')->cursor() as $row){
            $posted+=(int)$row->net_minor;
            try{
                $reversal=$returns->verifiedReversal($hotel,$row);
                $this->verifyPosted($hotel,$row,$reversal);
                if($reversal!==null)$returned+=(int)$row->net_minor;
                elseif(\App\Domain\Reservations\LiveGatewayWebhookService::returnedPayout((int)$hotel->id,$row->provider_payout_id))$issues[]=['reason'=>'gateway_payout_returned','payoutId'=>$row->id];
            }catch(\Throwable){$issues[]=['reason'=>'gateway_payout_journal_mismatch','payoutId'=>$row->id];}
        }
        $balance=DB::table('financial_posting_lines as l')->join('financial_posting_journals as j','j.id','=','l.journal_id')
            ->where('j.hotel_id',$hotel->id)->where('l.account_code','gateway_clearing')->selectRaw('COALESCE(SUM(l.debit_minor),0)-COALESCE(SUM(l.credit_minor),0) AS balance')->first();
        $ledger=(int)$balance->balance;$expected=$receipts-$posted+$returned-$refunds-$chargebacks;
        if($ledger!==$expected)$issues[]=['reason'=>'gateway_clearing_balance_mismatch'];
        $orphan=DB::table('financial_posting_journals as j')->where('j.hotel_id',$hotel->id)->where('j.source_type','gateway_payout')
            ->whereNotExists(fn($q)=>$q->selectRaw('1')->from('live_gateway_payouts as p')->whereColumn('p.journal_id','j.id')->whereColumn('p.hotel_id','j.hotel_id')->where('p.status','posted'))->exists();
        if($orphan)$issues[]=['reason'=>'orphan_gateway_payout_journal'];
        if($returns->hasOrphanJournal($hotel))$issues[]=['reason'=>'orphan_gateway_payout_return_journal'];
        return ['issues'=>$issues,'metrics'=>['receiptNetMinor'=>$receipts,'multiRoomReceiptNetMinor'=>$multi['net'],'multiRoomOutstandingDepositMinor'=>$multi['remaining'],'multiRoomUnappliedReceiptMinor'=>$multi['unapplied'],'postedPayoutMinor'=>$posted,'returnedPayoutMinor'=>$returned,'refundDeductionMinor'=>$refunds,'chargebackDeductionMinor'=>$chargebacks,'expectedClearingMinor'=>$expected,
            'ledgerClearingMinor'=>$ledger,'differenceMinor'=>$ledger-$expected,'reconciled'=>$issues===[]]];
    }
    public function index(Hotel $hotel): array
    {
        return ['hotelId'=>(string)$hotel->id,'enabled'=>(bool)config('online_payments.live_payout_enabled',false),
            'mixedPayoutEnabled'=>(bool)config('online_payments.live_mixed_payout_enabled',false),
            'multiRoomPayoutEnabled'=>(bool)config('online_payments.multi_room_payout_enabled',false),
            'returnEnabled'=>app(LiveGatewayPayoutReturnService::class)->enabled(),
            'payouts'=>$this->query($hotel)->orderByDesc('created_at')->limit(100)->get()->map(fn($r)=>$this->present($r))->all(),
            ...$this->integrity($hotel)];
    }
    private function present(object $r): array
    {
        return ['id'=>$r->id,'providerPayoutId'=>$r->provider_payout_id,'status'=>$r->status,
            'grossMinor'=>(int)$r->gross_minor,'feeMinor'=>(int)$r->fee_minor,'refundOffsetMinor'=>(int)$r->refund_offset_minor,'refundCount'=>DB::table('live_gateway_payout_refunds')->where('payout_id',$r->id)->count(),'netMinor'=>(int)$r->net_minor,
            'providerDepositDate'=>$r->provider_deposit_date,'bankDepositDate'=>$r->bank_deposit_date,
            'bankReference'=>$r->bank_reference,'statementReference'=>$r->statement_reference,'statementSha256'=>$r->statement_sha256,
            'preparedBy'=>(string)$r->prepared_by,'reviewedBy'=>$r->reviewed_by===null?null:(string)$r->reviewed_by,'reviewNote'=>$r->review_note,
            'returnRecord'=>app(LiveGatewayPayoutReturnService::class)->presentFor($r),
            'returnNotified'=>\App\Domain\Reservations\LiveGatewayWebhookService::returnedPayout((int)$r->hotel_id,$r->provider_payout_id),'journalId'=>$r->journal_id===null?null:(string)$r->journal_id,'paymentCount'=>$this->items($r->id)->count(),'multiRoomPaymentCount'=>DB::table('live_gateway_payout_multi_items')->where('payout_id',$r->id)->count(),'multiRoomNetMinor'=>(int)DB::table('live_gateway_payout_multi_items')->where('payout_id',$r->id)->sum('net_minor')];
    }
}

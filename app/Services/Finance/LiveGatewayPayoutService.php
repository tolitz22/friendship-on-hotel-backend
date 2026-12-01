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
    private function receipt(Hotel $hotel,array $item,string $merchant): object
    {
        $r=DB::table('online_booking_live_receipts')->where('hotel_id',$hotel->id)->where('provider_payment_id',$item['provider_payment_id'])->lockForUpdate()->first();
        abort_unless($r!==null&&$r->merchant_id===$merchant&&$r->status==='converted'&&$r->mode==='live'
            && (int)$r->gross_minor===$item['gross_minor']&&(int)$r->fee_minor===$item['fee_minor']&&(int)$r->net_minor===$item['net_minor'],409,'Payout includes unknown, unapplied or mismatched receipt.');
        $p=DB::table('folio_payment_records')->where('hotel_id',$hotel->id)->where('id',$r->folio_payment_record_id)->first();
        $f=DB::table('reservation_folios')->where('hotel_id',$hotel->id)->where('reservation_record_id',$r->reservation_record_id)->first();
        abort_unless($p!==null&&$f!==null&&(int)$p->folio_id===(int)$f->id,409,'Receipt folio missing.');
        app(GatewayDepositApplicationService::class)->verifiedConvertedReceipt($hotel,$f,$p);
        LiveGatewayExceptionService::assertReceiptClear($hotel, $r->provider_payment_id);
        abort_if(DB::table('folio_refund_requests')->where('hotel_id',$hotel->id)->where('payment_record_id',$p->id)->exists(),409,'Receipt has refund history requiring reconciliation.');
        return $r;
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
            $existing=$this->query($hotel)->where('provider_payout_id',$e['provider_payout_id'])->first();
            if($existing!==null){
                abort_unless(hash_equals($existing->provider_evidence_sha256,$e['provider_evidence_sha256'])
                    && $existing->bank_reference===trim($input['bankReference'])&&$existing->statement_reference===trim($input['statementReference'])
                    && $existing->statement_sha256===$input['statementSha256']&&$existing->bank_deposit_date===$input['bankDepositDate'],409,'Payout already prepared with different evidence.');
                return $this->present($existing);
            }
            abort_if(DB::table('live_gateway_payouts')->where('provider_payout_id',$e['provider_payout_id'])->exists()
                || $this->query($hotel)->where('bank_reference',trim($input['bankReference']))->exists(),409,'Payout or bank reference already used.');
            $id=(string)Str::uuid();$items=[];
            foreach($e['items'] as $item){
                $receipt=$this->receipt($hotel,$item,$e['merchant_id']);
                abort_if(DB::table('live_gateway_payout_items')->where('hold_id',$receipt->hold_id)
                    ->orWhere('balance_transaction_id',$item['balance_transaction_id'])->exists(),409,'Receipt already assigned to payout.');
                $items[]=['payout_id'=>$id,'hold_id'=>$receipt->hold_id,...$item];
            }
            $fields=$e;unset($fields['items']);
            DB::table('live_gateway_payouts')->insert(['id'=>$id,'hotel_id'=>$hotel->id,...$fields,
                'bank_deposit_date'=>$input['bankDepositDate'],'bank_reference'=>trim($input['bankReference']),
                'statement_reference'=>trim($input['statementReference']),'statement_sha256'=>$input['statementSha256'],
                'status'=>'pending','prepared_by'=>$actor,'created_at'=>now(),'updated_at'=>now()]);
            DB::table('live_gateway_payout_items')->insert($items);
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
                if($target==='posted')$this->verifyPosted($hotel,$row);
                return $this->present($row);
            }
            abort_unless($row->status==='pending',409,'Payout already resolved.');
            $journal=null;
            if($target==='posted'){
                abort_unless($e!==null&&hash_equals($row->provider_evidence_sha256,$e['provider_evidence_sha256']),409,'Provider payout changed. Reject and investigate.');
                $clock=DB::table('financial_business_clocks')->where('hotel_id',$hotel->id)->lockForUpdate()->first();
                abort_unless($clock!==null&&$clock->status==='open'&&$clock->business_date===$row->bank_deposit_date,409,'Bank deposit must match the open business date.');
                $stored=DB::table('live_gateway_payout_items')->where('payout_id',$id)->orderBy('provider_payment_id')->get();
                abort_unless($stored->count()===count($e['items']),409,'Payout items changed.');
                foreach($e['items'] as $i=>$item){
                    $r=$this->receipt($hotel,$item,$row->merchant_id);
                    $s=$stored[$i];
                    abort_unless($s->hold_id===$r->hold_id&&$s->provider_payment_id===$item['provider_payment_id']
                        &&$s->balance_transaction_id===$item['balance_transaction_id']&&(int)$s->gross_minor===$item['gross_minor']
                        &&(int)$s->fee_minor===$item['fee_minor']&&(int)$s->net_minor===$item['net_minor'],409,'Payout item evidence changed.');
                }
                $journal=app(FinancialJournalPostingService::class)->post((int)$hotel->id,'gateway-payout-'.$id,'gateway_payout',
                    $row->provider_payout_id,'Reviewed PayMongo bank payout',$this->lines((int)$row->net_minor),$actor);
            }
            $this->query($hotel)->where('id',$id)->update(['status'=>$target,'journal_id'=>$journal,'reviewed_by'=>$actor,
                'review_note'=>trim($note),'reviewed_at'=>now(),'updated_at'=>now()]);
            return $this->present($this->query($hotel)->where('id',$id)->firstOrFail());
        },3);
    }
    private function verifyPosted(Hotel $hotel,object $row): void
    {
        $q=DB::table('financial_posting_journals')->where('hotel_id',$hotel->id);
        $j=(clone $q)->where('source_type','gateway_payout')->where('source_reference',$row->provider_payout_id)->get();
        abort_unless($row->journal_id!==null&&$j->count()===1&&(int)$j[0]->id===(int)$row->journal_id
            &&$j[0]->business_date===$row->bank_deposit_date&&$j[0]->currency==='PHP'&&$j[0]->reverses_journal_id===null
            &&!(clone $q)->where('reverses_journal_id',$row->journal_id)->exists(),409,'Payout journal identity mismatch.');
        $actual=DB::table('financial_posting_lines')->where('journal_id',$row->journal_id)->orderBy('line_number')->get()
            ->map(fn($l)=>['account_code'=>$l->account_code,'debit_minor'=>(int)$l->debit_minor,'credit_minor'=>(int)$l->credit_minor])->all();
        abort_unless($actual===$this->lines((int)$row->net_minor),409,'Payout journal amount mismatch.');
        $items=DB::table('live_gateway_payout_items')->where('payout_id',$row->id);
        foreach(['gross_minor','fee_minor','net_minor'] as $field)abort_unless((int)(clone $items)->sum($field)===(int)$row->{$field},409,'Payout item total mismatch.');
        foreach ($items->get() as $item) {
            $r=DB::table('online_booking_live_receipts')->where('hotel_id',$hotel->id)->where('hold_id',$item->hold_id)->first();
            abort_unless($r!==null && $r->mode==='live' && $r->status==='converted' && $r->merchant_id===$row->merchant_id
                && $r->provider_payment_id===$item->provider_payment_id && (int)$r->gross_minor===(int)$item->gross_minor
                && (int)$r->fee_minor===(int)$item->fee_minor && (int)$r->net_minor===(int)$item->net_minor,409,'Payout receipt linkage mismatch.');
        }
    }
    public function integrity(Hotel $hotel): array
    {
        if(!Schema::hasTable('live_gateway_payouts'))return ['issues'=>[],'metrics'=>[]];
        $receipts=(int)DB::table('online_booking_live_receipts')->where('hotel_id',$hotel->id)->whereIn('status',['converted','unapplied_posted','refunded'])->sum('net_minor');
        $refunds=(int)DB::table('live_gateway_exceptions')->where('hotel_id',$hotel->id)->where('status','posted')->sum('deduction_minor');
        $posted=0;$issues=app(LiveGatewayRefundPostingService::class)->integrity($hotel);
        foreach($this->query($hotel)->where('status','posted')->cursor() as $row){
            $posted+=(int)$row->net_minor;
            try{$this->verifyPosted($hotel,$row);}catch(\Throwable){$issues[]=['reason'=>'gateway_payout_journal_mismatch','payoutId'=>$row->id];}
        }
        $balance=DB::table('financial_posting_lines as l')->join('financial_posting_journals as j','j.id','=','l.journal_id')
            ->where('j.hotel_id',$hotel->id)->where('l.account_code','gateway_clearing')->selectRaw('COALESCE(SUM(l.debit_minor),0)-COALESCE(SUM(l.credit_minor),0) AS balance')->first();
        $ledger=(int)$balance->balance;$expected=$receipts-$posted-$refunds;
        if($ledger!==$expected)$issues[]=['reason'=>'gateway_clearing_balance_mismatch'];
        $orphan=DB::table('financial_posting_journals as j')->where('j.hotel_id',$hotel->id)->where('j.source_type','gateway_payout')
            ->whereNotExists(fn($q)=>$q->selectRaw('1')->from('live_gateway_payouts as p')->whereColumn('p.journal_id','j.id')->whereColumn('p.hotel_id','j.hotel_id')->where('p.status','posted'))->exists();
        if($orphan)$issues[]=['reason'=>'orphan_gateway_payout_journal'];
        return ['issues'=>$issues,'metrics'=>['receiptNetMinor'=>$receipts,'postedPayoutMinor'=>$posted,'refundDeductionMinor'=>$refunds,'expectedClearingMinor'=>$expected,
            'ledgerClearingMinor'=>$ledger,'differenceMinor'=>$ledger-$expected,'reconciled'=>$issues===[]]];
    }
    public function index(Hotel $hotel): array
    {
        return ['hotelId'=>(string)$hotel->id,'enabled'=>(bool)config('online_payments.live_payout_enabled',false),
            'payouts'=>$this->query($hotel)->orderByDesc('created_at')->limit(100)->get()->map(fn($r)=>$this->present($r))->all(),
            ...$this->integrity($hotel)];
    }
    private function present(object $r): array
    {
        return ['id'=>$r->id,'providerPayoutId'=>$r->provider_payout_id,'status'=>$r->status,
            'grossMinor'=>(int)$r->gross_minor,'feeMinor'=>(int)$r->fee_minor,'netMinor'=>(int)$r->net_minor,
            'providerDepositDate'=>$r->provider_deposit_date,'bankDepositDate'=>$r->bank_deposit_date,
            'bankReference'=>$r->bank_reference,'statementReference'=>$r->statement_reference,'statementSha256'=>$r->statement_sha256,
            'preparedBy'=>(string)$r->prepared_by,'reviewedBy'=>$r->reviewed_by===null?null:(string)$r->reviewed_by,'reviewNote'=>$r->review_note,
            'journalId'=>$r->journal_id===null?null:(string)$r->journal_id,'paymentCount'=>DB::table('live_gateway_payout_items')->where('payout_id',$r->id)->count()];
    }
}

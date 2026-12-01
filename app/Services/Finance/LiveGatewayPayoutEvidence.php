<?php
declare(strict_types=1);
namespace App\Services\Finance;
use App\Domain\Reservations\LiveGatewayMerchant;
use App\Models\Hotel;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;

/** Retrieves complete payment and supported refund-offset evidence with the hotel's live key. */
final class LiveGatewayPayoutEvidence
{
    public function retrieve(Hotel $hotel,string $id): array
    {
        abort_unless(preg_match('/^po_[A-Za-z0-9]+$/D',$id),422,'Invalid PayMongo payout ID.');
        $merchant=app(LiveGatewayMerchant::class)->forHotel($hotel);
        $configs=json_decode((string)config('online_payments.live_credentials','{}'),true);
        $entry=$configs[(string)$hotel->id]??[];
        $org=$entry['payoutOrganizationId']??null;
        $destination=$entry['payoutBankDestinationSha256']??null;
        abort_unless(is_string($org)&&preg_match('/^org_[A-Za-z0-9]+$/D',$org)
            && is_string($destination)&&preg_match('/^[a-f0-9]{64}$/D',$destination),409,'Payout organization and bank destination are not configured.');
        foreach ($configs as $hotelId=>$other) {
            if ((string)$hotelId !== (string)$hotel->id) abort_if(($other['payoutOrganizationId']??null)===$org
                || ($other['payoutBankDestinationSha256']??null)===$destination,409,'Payout organization or destination shared across hotels.');
        }
        $client=Http::baseUrl('https://api.paymongo.com')->withBasicAuth($merchant['secretKey'],'')->acceptJson()
            ->connectTimeout(4)->timeout(12)->withOptions(['allow_redirects'=>false]);
        try { $resource=$client->get('/v1/payouts/'.$id)->throw()->json('data'); }
        catch (\Throwable) { abort(503,'Provider payout retrieval unavailable.'); }
        $a=$resource['attributes']??[];
        abort_unless(($resource['id']??null)===$id && ($resource['type']??null)==='payout'
            && ($a['organization']['id']??null)===$org && ($a['currency']??null)==='PHP'
            && ($a['status']??null)==='deposited',409,'A deposited PHP payout for this organization is required.');
        $bankId=$a['bank_id']??null; $account=$a['bank_account_number']??null;
        abort_unless(is_string($bankId)&&is_string($account)&&preg_match('/^[0-9]+$/D',$account)
            && hash_equals($destination,hash('sha256',$bankId.':'.$account))
            && ($a['last_payout_transfer']['receiver_account_number']??null)===$account
            && ($a['last_payout_transfer']['status']??null)==='deposited',409,'Payout destination or transfer status not verified.');
        foreach (['adjustment_amount','dispute_amount','digital_tax','digital_withholding_vat_amount','tax_amount','foreign_fee'] as $field) {
            abort_unless(($a[$field]??0)===0,409,'Complex payout deductions require a separate reconciliation workflow.');
        }
        abort_unless(is_int($a['amount']??null)&&is_int($a['fee']??null)&&is_int($a['net_amount']??null)
            && $a['net_amount']>0 && ($a['converted_net_amount']??null)===$a['net_amount']
            && ($a['taxes']??[])===[] && is_int($a['status_updated_at']??null)
            && $a['status_updated_at']>0 && $a['status_updated_at']<=now()->timestamp,409,'Payout totals or date are incomplete.');
        $date=CarbonImmutable::createFromTimestamp($a['status_updated_at'],$hotel->timezone?:'Asia/Manila')->toDateString();
        $refundAmount=$a['refund_amount']??0;
        abort_unless(is_int($refundAmount)&&$refundAmount>=0&&$refundAmount<=GatewayAccountingPlan::MAX_MINOR,409,'Invalid refund total.');
        abort_if($refundAmount>0&&!config('online_payments.live_mixed_payout_enabled',false),409,'Mixed payout reconciliation is disabled.');
        $rows=[];$refunds=[];$balances=[];$cursor=null;$seen=[];$count=0;
        for($page=0;$page<10;$page++){
            try{$body=$client->get('/v1/payouts/'.$id.'/transactions',['limit'=>100,...($cursor===null?[]:['after'=>$cursor])])->throw()->json();}
            catch(\Throwable){abort(503,'Provider payout transactions unavailable.');}
            abort_unless(is_array($body['data']??null)&&array_is_list($body['data'])&&is_array($body['pagination']??null)
                && array_key_exists('next_cursor',$body['pagination']),409,'Incomplete payout transaction pagination.');
            foreach($body['data'] as $tx){
                abort_if(++$count>500,409,'Payout exceeds supported transaction limit.');
                $v=$tx['attributes']??[];$pid=$tx['id']??null;$balance=$v['balance_transaction_id']??null;
                abort_unless(is_string($balance)&&preg_match('/^[A-Za-z0-9_-]{3,120}$/D',$balance)&&!isset($balances[$balance]),409,'Duplicate or invalid balance transaction.');
                $balances[$balance]=true;
                if(($tx['type']??null)==='refund'){
                    abort_unless(config('online_payments.live_mixed_payout_enabled',false)&&$refundAmount>0,409,'Mixed payout reconciliation is disabled or refund total missing.');
                    $payment=$v['payment_id']??null;$amount=$v['amount']??null;$time=$v['transaction_at']??null;
                    abort_unless(is_string($pid)&&preg_match('/^ref_[A-Za-z0-9]+$/D',$pid)&&!isset($refunds[$pid])
                        &&is_string($payment)&&preg_match('/^pay_[A-Za-z0-9]+$/D',$payment)
                        &&($v['organization_id']??null)===$org&&($v['payout_id']??null)===$id&&($v['livemode']??null)===true
                        &&($v['currency']??null)==='PHP'&&is_int($amount)&&$amount>0&&$amount<=GatewayAccountingPlan::MAX_MINOR
                        &&($v['fee']??0)===0&&($v['net_amount']??null)===$amount
                        &&is_int($time)&&$time>0&&$time<=now()->timestamp,409,'Unsupported refund offset or fee.');
                    foreach(['foreign_fee','digital_withholding_vat_amount','tax_amount','dispute_fee'] as $field)abort_unless(($v[$field]??0)===0,409,'Complex refund deduction requires review.');
                    $proof=['merchant_id'=>$merchant['merchantId'],'organization_id'=>$org,'provider_payout_id'=>$id,
                        'provider_resource_id'=>$pid,'balance_transaction_id'=>$balance,'provider_payment_id'=>$payment,'kind'=>'refund',
                        'amount_minor'=>$amount,'fee_minor'=>0,'deduction_minor'=>$amount,
                        'provider_transaction_at'=>CarbonImmutable::createFromTimestamp($time,config('app.timezone','UTC'))->toDateTimeString()];
                    $refunds[$pid]=[...$proof,'evidence_sha256'=>hash('sha256',json_encode($proof,JSON_THROW_ON_ERROR))];
                    continue;
                }
                abort_unless(($tx['type']??null)==='payment' && is_string($pid)&&preg_match('/^pay_[A-Za-z0-9]+$/D',$pid)
                    && is_string($balance)&&preg_match('/^[A-Za-z0-9_-]{3,120}$/D',$balance)
                    && !isset($rows[$pid])&&($v['organization_id']??null)===$org&&($v['payout_id']??null)===$id
                    && ($v['livemode']??null)===true&&($v['currency']??null)==='PHP'
                    && is_int($v['amount']??null)&&is_int($v['fee']??null)&&is_int($v['net_amount']??null),409,'Unsupported or duplicate payout transaction.');
                foreach(['foreign_fee','digital_withholding_vat_amount','tax_amount'] as $field) abort_unless(($v[$field]??0)===0,409,'Complex transaction deductions require review.');
                try{GatewayAccountingPlan::validate($v['amount'],$v['fee'],$v['net_amount']);}
                catch(\InvalidArgumentException){abort(409,'Provider transaction totals do not reconcile.');}
                $rows[$pid]=['provider_payment_id'=>$pid,'balance_transaction_id'=>$balance,'gross_minor'=>$v['amount'],'fee_minor'=>$v['fee'],'net_minor'=>$v['net_amount']];
                abort_if(count($rows)>500,409,'Payout exceeds supported transaction limit.');
            }
            $cursor=$body['pagination']['next_cursor'];
            if($cursor===null)break;
            abort_unless(is_string($cursor)&&$cursor!==''&&strlen($cursor)<=512&&!isset($seen[$cursor]),409,'Invalid payout pagination cursor.');
            $seen[$cursor]=true;
        }
        abort_unless($cursor===null&&$rows!==[],409,'Full payout evidence required.');
        ksort($rows,SORT_STRING);
        ksort($refunds,SORT_STRING);
        $items=array_values($rows);$refundItems=array_values($refunds);
        $gross=array_sum(array_column($items,'gross_minor'));$fee=array_sum(array_column($items,'fee_minor'));
        $offset=array_sum(array_column($refundItems,'deduction_minor'));$net=array_sum(array_column($items,'net_minor'))-$offset;
        abort_unless($offset===$refundAmount&&$net>0,409,'Refund offsets or net payout do not reconcile.');
        abort_unless(count(array_unique(array_column($items,'balance_transaction_id')))===count($items)
            && $gross<=GatewayAccountingPlan::MAX_MINOR&&$gross===$a['amount']&&$fee===$a['fee']&&$net===$a['net_amount'],409,'Payout and transaction totals differ.');
        $data=['provider_payout_id'=>$id,'merchant_id'=>$merchant['merchantId'],'organization_id'=>$org,'credential_fingerprint'=>$merchant['fingerprint'],
            'bank_destination_sha256'=>$destination,'gross_minor'=>$gross,'fee_minor'=>$fee,'net_minor'=>$net,'provider_deposit_date'=>$date];
        // Preserve the original evidence digest for previously prepared payment-only batches.
        $digest=$refundItems===[]?hash('sha256',json_encode([$data,$items],JSON_THROW_ON_ERROR))
            :hash('sha256',json_encode([$data,$items,$refundItems],JSON_THROW_ON_ERROR));
        return [...$data,'refund_offset_minor'=>$offset,'provider_evidence_sha256'=>$digest,'items'=>$items,'refunds'=>$refundItems];
    }
}

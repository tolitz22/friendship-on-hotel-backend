<?php

declare(strict_types=1);

namespace App\Services\Finance;

use App\Models\Hotel;
use Illuminate\Support\Facades\DB;

/** Claim before writing; a rejected or returned payout retains its assignments. */
final class GatewayPayoutTransactionClaim
{
    public static function claim(Hotel $hotel,string $balance,string $kind,string $owner): void
    {
        abort_unless(DB::transactionLevel()>0&&in_array($kind,['payment','refund','recovery'],true)
            &&preg_match('/^[A-Za-z0-9_-]{3,120}$/D',$balance),409,'Invalid payout transaction claim.');
        DB::table('gateway_payout_transaction_claims')->insertOrIgnore([
            'balance_transaction_id'=>$balance,'owner_kind'=>$kind,'owner_id'=>$owner,'hotel_id'=>$hotel->id,'created_at'=>now(),
        ]);
        $row=DB::table('gateway_payout_transaction_claims')->where('balance_transaction_id',$balance)->lockForUpdate()->first();
        abort_unless($row!==null&&$row->owner_kind===$kind&&$row->owner_id===$owner&&(int)$row->hotel_id===(int)$hotel->id,409,'Balance transaction already assigned.');
        foreach ([
            ['live_gateway_payout_items','payment','payout_id'],
            ['live_gateway_payout_multi_items','payment','payout_id'],
            ['live_gateway_payout_refunds','refund','payout_id'],
            ['live_dispute_recoveries','recovery','exception_id'],
        ] as [$table,$type,$column]) {
            $q=DB::table($table)->where('balance_transaction_id',$balance);
            if($type===$kind)$q->where($column,'!=',$owner);
            abort_if($q->exists(),409,'Balance transaction already assigned.');
        }
        if($kind!=='refund') abort_if(DB::table('live_gateway_exceptions')->where('balance_transaction_id',$balance)->exists(),409,'Balance transaction belongs to exception evidence.');
    }

    public static function verify(Hotel $hotel,string $balance,string $kind,string $owner,bool $required=false): void
    {
        $row=DB::table('gateway_payout_transaction_claims')->where('balance_transaction_id',$balance)->first();
        abort_unless(($row===null&&!$required)||($row!==null&&$row->owner_kind===$kind&&$row->owner_id===$owner&&(int)$row->hotel_id===(int)$hotel->id),409,'Payout transaction claim mismatch.');
    }
}

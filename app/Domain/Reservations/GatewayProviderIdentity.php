<?php

declare(strict_types=1);

namespace App\Domain\Reservations;

use Illuminate\Support\Facades\DB;

/** Cross-mode durable uniqueness. Legacy IDs are checked lazily, never reassigned. */
final class GatewayProviderIdentity
{
    public static function claim(string $kind, string $providerId, string $ownerKind, string $ownerId, int $hotelId): bool
    {
        abort_unless(DB::transactionLevel()>0 && in_array($kind,['session','payment'],true)
            && in_array($ownerKind,['single_live','single_test','multi_test','multi_live'],true)
            && preg_match($kind==='session'?'/^cs_[A-Za-z0-9]{1,150}$/D':'/^pay_[A-Za-z0-9]{1,150}$/D',$providerId),409,'Invalid gateway identity claim.');
        $inserted=DB::table('gateway_provider_identity_claims')->insertOrIgnore([
            'kind'=>$kind,'provider_id'=>$providerId,'owner_kind'=>$ownerKind,'owner_id'=>$ownerId,'hotel_id'=>$hotelId,'created_at'=>now(),
        ]);
        $claim=DB::table('gateway_provider_identity_claims')->where('kind',$kind)->where('provider_id',$providerId)->lockForUpdate()->first();
        if ($claim===null || $claim->owner_kind!==$ownerKind || $claim->owner_id!==$ownerId || (int)$claim->hotel_id!==$hotelId) return false;
        $column=$kind==='session'?'provider_session_id':'provider_payment_id';
        $tables=[
            ['online_booking_payments','hold_id','single_test'],
            ['online_booking_live_receipts','hold_id','single_live'],
            ['multi_room_gateway_receipts','attempt_id','multi_test'],
            ['multi_room_live_receipts','checkout_id','multi_live'],
        ];
        if ($kind==='session') {
            $tables[]=['online_booking_live_sessions','hold_id','single_live'];
            $tables[]=['multi_room_gateway_attempts','id','multi_test'];
        }
        foreach ($tables as [$table,$ownerColumn,$owner]) {
            $query=DB::table($table)->where($column,$providerId);
            if ($owner===$ownerKind) $query->where(fn($q)=>$q->where($ownerColumn,'!=',$ownerId)->orWhere('hotel_id','!=',$hotelId));
            if ($query->exists()) {
                if ($inserted) DB::table('gateway_provider_identity_claims')->where('id',$claim->id)->delete();
                return false;
            }
        }
        return true;
    }
}

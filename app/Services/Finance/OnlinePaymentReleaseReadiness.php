<?php
declare(strict_types=1);
namespace App\Services\Finance;

use App\Models\Hotel;
use App\Domain\Reservations\LiveGatewayMerchant;
use App\Services\PlatformHotelAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Local read-only preflight; explicit authorization is an operator attestation, not proof of merchant acceptance. */
final class OnlinePaymentReleaseReadiness
{
    public static function authorized(Hotel $hotel,string $operation):bool
    {
        $key=match($operation){'checkout'=>'live_release_hotel_ids','refund'=>'live_refund_release_hotel_ids',default=>null};
        if($key===null)return false;
        $ids=array_map('trim',explode(',',(string)config('online_payments.'.$key,'')));
        if(array_filter($ids,fn($id)=>!preg_match('/^[1-9][0-9]*$/D',$id))!==[]||count(array_unique($ids))!==count($ids))return false;
        return in_array((string)$hotel->id,$ids,true);
    }

    public function inspect(Hotel $hotel):array
    {
        $checks=[];
        $add=function(string $code,bool $ok)use(&$checks){$checks[]=['check'=>$code,'passed'=>$ok];};
        $add('hotel_accepts_new_bookings',PlatformHotelAccess::state($hotel)==='active');
        $add('checkout_release_authorized',self::authorized($hotel,'checkout'));
        $add('refund_release_authorized',self::authorized($hotel,'refund'));
        foreach(['booking.public_catalog_enabled','booking.public_holds_enabled','booking.public_reservations_enabled',
            'booking.dynamic_pricing_enabled','financial_accounting.enable_verified_settlement','online_payments.live_checkout_enabled',
            'online_payments.live_retrieval_enabled','online_payments.live_conversion_enabled','online_payments.live_webhook_enabled',
            'online_payments.live_webhook_worker_enabled','online_payments.live_exception_import_enabled','online_payments.live_refund_posting_enabled',
            'online_payments.live_refund_submission_enabled','online_payments.live_payout_enabled'] as $flag)$add($flag,(bool)config($flag,false));
        $add('public_catalog_hotel_allowlisted',in_array((string)$hotel->id,array_map('trim',explode(',',(string)config('booking.public_catalog_hotel_ids',''))),true));
        $merchantReady=false;
        try{app(LiveGatewayMerchant::class)->forHotel($hotel);$merchantReady=true;}catch(\Throwable){}
        $add('merchant_credentials_valid',$merchantReady);
        $all=json_decode((string)config('online_payments.live_credentials','{}'),true);
        $entry=is_array($all)?($all[(string)$hotel->id]??[]):[];
        $org=$entry['payoutOrganizationId']??null;$bank=$entry['payoutBankDestinationSha256']??null;$secret=$entry['webhookSecret']??null;
        $uniqueOrg=is_string($org)&&preg_match('/^org_[A-Za-z0-9]+$/D',$org);
        $uniqueSecret=is_string($secret)&&strlen($secret)>=24&&strlen($secret)<=256&&$secret!==($entry['secretKey']??null)&&$secret!==config('paymongo_sandbox.webhook_secret');
        foreach(is_array($all)?$all:[] as $id=>$other)if((string)$id!==(string)$hotel->id&&is_array($other)){
            if(($other['payoutOrganizationId']??null)===$org)$uniqueOrg=false;
            if(($other['webhookSecret']??null)===$secret)$uniqueSecret=false;
        }
        $add('payout_identity_configured',(bool)$uniqueOrg&&is_string($bank)&&preg_match('/^[a-f0-9]{64}$/D',$bank));
        $add('unique_webhook_secret',(bool)$uniqueSecret);
        $actor=$entry['webhookActorId']??null;
        $add('webhook_actor_active',is_int($actor)&&$actor>0&&DB::table('hotel_memberships')->join('users','users.id','=','hotel_memberships.user_id')
            ->where('hotel_memberships.hotel_id',$hotel->id)->where('hotel_memberships.user_id',$actor)
            ->where('hotel_memberships.role','admin')->where('hotel_memberships.is_active',true)->where('users.is_active',true)->exists());
        $add('independent_admin_available',DB::table('hotel_memberships')->join('users','users.id','=','hotel_memberships.user_id')
            ->where('hotel_memberships.hotel_id',$hotel->id)->where('hotel_memberships.role','admin')
            ->where('hotel_memberships.is_active',true)->where('users.is_active',true)->distinct()->count('users.id')>=2);
        $required=['hotel_public_profiles','online_booking_policy_versions','online_booking_holds','online_booking_live_sessions',
            'online_booking_live_receipts','live_gateway_events','live_gateway_payouts','live_gateway_exceptions','live_refund_submissions',
            'live_recovery_dispositions','financial_business_clocks','financial_accounting_periods','financial_posting_journals','financial_posting_lines'];
        $schema=true;foreach($required as $table)if(!Schema::hasTable($table))$schema=false;
        $add('payment_schema_present',$schema);
        if($schema){
            try{
                $profile=DB::table('hotel_public_profiles')->where('hotel_id',$hotel->id)->first();
                $add('property_published',$profile!==null&&(bool)$profile->publication_ready&&is_string($profile->slug)&&$profile->slug!=='');
                // The policy service returns a revision and settings; use stored policy here to avoid presentation dependencies.
                $stored=DB::table('online_booking_policy_versions')->where('hotel_id',$hotel->id)->orderByDesc('revision')->value('settings');
                $settings=json_decode((string)$stored,true);
                $add('online_payment_policy_requested',($settings['activationRequested']??false)===true&&in_array($settings['paymentMode']??null,['online_required','guest_choice'],true));
                $tax=app(BookingTaxChargeActivation::class);
                $add('tax_posting_ready',$tax->requested((int)$hotel->id)&&$tax->ready());
                $today=now($hotel->timezone?:'Asia/Manila')->toDateString();
                $clock=DB::table('financial_business_clocks')->where('hotel_id',$hotel->id)->first();
                $add('open_financial_date_and_period',$clock!==null&&$clock->status==='open'&&$clock->business_date===$today
                    &&!DB::table('financial_day_closes')->where('hotel_id',$hotel->id)->where('business_date',$today)->exists()
                    &&DB::table('financial_accounting_periods')->where('hotel_id',$hotel->id)->where('status','open')
                        ->whereDate('starts_on','<=',$today)->whereDate('ends_on','>=',$today)->count()===1);
                $heartbeat=Schema::hasTable('platform_heartbeats')?DB::table('platform_heartbeats')->where('name','scheduler')->value('observed_at'):null;
                $add('scheduler_recent',$heartbeat!==null&&(int)$heartbeat<=now()->timestamp&&(int)$heartbeat>=now()->subMinutes(5)->timestamp);
                $add('no_gateway_closing_blockers',array_filter(array_keys(app(FinancialBusinessDayCloseService::class)->pendingReviewBlockers((int)$hotel->id)),fn($k)=>str_starts_with($k,'gateway_'))===[]);
                $add('gateway_clearing_integrity',app(LiveGatewayPayoutService::class)->index($hotel)['metrics']['reconciled']===true);
                $add('no_ambiguous_checkout_sessions',!DB::table('online_booking_live_sessions')->where('hotel_id',$hotel->id)->whereIn('status',['creating','creation_unknown','mismatch','expiry_pending'])->exists());
                $add('no_unresolved_webhook_events',!DB::table('live_gateway_events')->where('hotel_id',$hotel->id)->where('status','!=','processed')->exists());
            }catch(\Throwable){$add('local_financial_checks_completed',false);}
        }
        $failed=array_values(array_map(fn($c)=>$c['check'],array_filter($checks,fn($c)=>!$c['passed'])));
        return ['hotelId'=>(string)$hotel->id,'localPreflightPassed'=>$failed===[],'checks'=>$checks,'blockers'=>$failed,
            'providerAcceptanceVerifiedByCommand'=>false,'productionReadyVerifiedByCommand'=>false];
    }
}

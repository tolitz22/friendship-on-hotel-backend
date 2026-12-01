<?php
declare(strict_types=1);
use App\Models\Hotel;
use App\Services\Finance\OnlinePaymentReleaseReadiness;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\DB;

it('keeps real payment release hotel-scoped and rejects malformed or duplicate allowlists',function():void{
    $a=Hotel::create(['name'=>'Release A']);$b=Hotel::create(['name'=>'Release B']);
    config(['online_payments.live_release_hotel_ids'=>'','online_payments.live_refund_release_hotel_ids'=>'']);
    expect(OnlinePaymentReleaseReadiness::authorized($a,'checkout'))->toBeFalse();
    config(['online_payments.live_release_hotel_ids'=>(string)$a->id]);
    expect(OnlinePaymentReleaseReadiness::authorized($a,'checkout'))->toBeTrue();
    expect(OnlinePaymentReleaseReadiness::authorized($b,'checkout'))->toBeFalse();
    expect(OnlinePaymentReleaseReadiness::authorized($a,'refund'))->toBeFalse();
    foreach(['*',(string)$a->id.',bad',$a->id.','.$a->id,$a->id.','] as $invalid){
        config(['online_payments.live_release_hotel_ids'=>$invalid]);
        expect(OnlinePaymentReleaseReadiness::authorized($a,'checkout'))->toBeFalse();
    }
});
it('reports an unreleased hotel without contacting providers or posting records',function():void{
    $hotel=Hotel::create(['name'=>'Release preflight']);
    config(['online_payments.live_release_hotel_ids'=>'','online_payments.live_refund_release_hotel_ids'=>'']);
    Http::preventStrayRequests();Http::fake();
    $r=app(OnlinePaymentReleaseReadiness::class)->inspect($hotel);
    expect($r['localPreflightPassed'])->toBeFalse();
    expect($r['blockers'])->toContain('checkout_release_authorized','refund_release_authorized','merchant_credentials_valid');
    expect($r['providerAcceptanceVerifiedByCommand'])->toBeFalse();
    expect($r['productionReadyVerifiedByCommand'])->toBeFalse();
    $this->artisan('pms:online-payment-readiness',['--hotel'=>$hotel->id,'--json'=>true])->assertExitCode(1);
    Http::assertNothingSent();
    expect(DB::table('financial_posting_journals')->count())->toBe(0);
});

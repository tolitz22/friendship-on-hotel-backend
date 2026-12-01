<?php
declare(strict_types=1);
/** Independent-process refund claim race. All HTTP is fake; never run on a real hotel. */
use App\Models\Hotel;
use App\Models\RoomType;
use App\Models\User;
use App\Models\HotelMembership;
use App\Services\Finance\LiveRefundRequestService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

require __DIR__.'/support/real-engine-race-bootstrap.php';

if(getenv('APP_ENV')!=='testing'||getenv('DB_DATABASE')!=='friendship_on_hotel_test'||!in_array(DB::getDriverName(),['mysql','pgsql'],true)){
    fwrite(STDERR,"Refusing refund race outside isolated CI database.\n");exit(2);
}
function configureRefundRace(int $hotelId):void {
    config(['online_payments.live_retrieval_enabled'=>true,'online_payments.live_exception_import_enabled'=>true,
        'online_payments.live_refund_posting_enabled'=>true,'online_payments.live_refund_submission_enabled'=>true,
        'online_payments.live_refund_release_hotel_ids'=>(string)$hotelId,'online_payments.live_merchant_map'=>$hotelId.':race_merchant',
        'online_payments.live_credentials'=>json_encode([(string)$hotelId=>['merchantId'=>'race_merchant',
            'secretKey'=>'sk_live_synthetic_race_only','returnUrl'=>'https://example.test/return','methods'=>['gcash']]])]);
    Http::preventStrayRequests();
}
if(($argv[1]??null)==='worker'){
    [$_,$cmd,$barrier,$hotelId,$holdId,$actor,$paymentId,$worker]=$argv;
    configureRefundRace((int)$hotelId);
    Http::fake(function($request)use($barrier,$paymentId){
        if($request->method()==='GET'&&$request->url()==='https://api.paymongo.com/v1/payments/'.$paymentId){
            return Http::response(['data'=>['id'=>$paymentId,'type'=>'payment','attributes'=>['livemode'=>true,'currency'=>'PHP','status'=>'paid','amount'=>140000,'refunds'=>[]]]]);
        }
        if($request->method()==='POST'&&$request->url()==='https://api.paymongo.com/v1/refunds'){
            file_put_contents($barrier.'.posts',"POST\n",FILE_APPEND|LOCK_EX);
            usleep(300000);
            return Http::response([],503);
        }
        throw new RuntimeException('Unexpected outbound request in synthetic race');
    });
    file_put_contents($barrier.'.ready.'.$worker,'ready');
    $deadline=microtime(true)+30;
    while(!file_exists($barrier)&&microtime(true)<$deadline)usleep(10000);
    if(!file_exists($barrier))exit(3);
    try{
        $r=app(LiveRefundRequestService::class)->submit(Hotel::findOrFail((int)$hotelId),(int)$actor,$holdId,'Independent synthetic refund race authorization');
        if(!in_array($r['status'],['attempted','unknown'],true))throw new RuntimeException('Unexpected refund result');
        echo $r['status']."\n";exit(0);
    }catch(Throwable $e){fwrite(STDERR,get_class($e).': '.$e->getMessage()."\n");exit(4);}
}
$h=Hotel::create(['name'=>'Synthetic refund race '.Str::random(8),'timezone'=>'Asia/Manila','currency'=>'PHP']);
$type=RoomType::create(['hotel_id'=>$h->id,'name'=>'Race room','max_occupancy'=>2]);
$a=User::create(['name'=>'Refund preparer','email'=>Str::uuid().'@example.test','password'=>'synthetic-only-password']);
$b=User::create(['name'=>'Refund reviewer','email'=>Str::uuid().'@example.test','password'=>'synthetic-only-password']);
foreach([$a,$b] as $u)HotelMembership::create(['hotel_id'=>$h->id,'user_id'=>$u->id,'role'=>'admin','is_active'=>true]);
$id=(string)Str::uuid();$suffix=Str::random(20);$payment='pay_'.$suffix;$session='cs_'.$suffix;
DB::table('online_booking_holds')->insert(['id'=>$id,'hotel_id'=>$h->id,'room_type_id'=>$type->id,
    'check_in'=>now()->addDays(2)->toDateString(),'check_out'=>now()->addDays(3)->toDateString(),
    'status'=>'expired','expires_at'=>now()->subMinute(),'checkout_secret_hash'=>hash('sha256',$id),
    'quote_token_hash'=>hash('sha256','quote-'.$id),'quote_snapshot'=>json_encode(['purpose'=>'public_quote','hotelId'=>(string)$h->id,'quote'=>['paymentChoice'=>'online','currency'=>'PHP','advanceMinor'=>140000]])]);
DB::table('online_booking_live_receipts')->insert(['hold_id'=>$id,'hotel_id'=>$h->id,'merchant_id'=>'race_merchant','provider_session_id'=>$session,
    'provider_payment_id'=>$payment,'mode'=>'live','currency'=>'PHP','gross_minor'=>140000,'fee_minor'=>3500,'net_minor'=>136500,
    'provider_paid_at'=>now(),'verified_at'=>now(),'evidence_sha256'=>str_repeat('a',64),'status'=>'verified']);
DB::table('online_booking_live_sessions')->insert(['hold_id'=>$id,'hotel_id'=>$h->id,'merchant_id'=>'race_merchant',
    'credential_fingerprint'=>hash('sha256','sk_live_synthetic_race_only'),'reference'=>'PMS-LIVE-'.$id,'amount_minor'=>140000,
    'provider_session_id'=>$session,'status'=>'late_payment','created_at'=>now(),'updated_at'=>now()]);
configureRefundRace((int)$h->id);
Http::fake();
app(LiveRefundRequestService::class)->prepare($h,(int)$a->id,$id,'Synthetic unused expired receipt for concurrency test');
Http::assertNothingSent();
$barrier=tempnam(sys_get_temp_dir(),'refund-race-');if($barrier===false)throw new RuntimeException('Cannot allocate barrier');unlink($barrier);
$children=[];$errors=[];
try{
    for($i=0;$i<4;$i++){
        $pipes=[];$proc=proc_open([PHP_BINARY,__FILE__,'worker',$barrier,(string)$h->id,$id,(string)$b->id,$payment,(string)$i],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
        if(!is_resource($proc))throw new RuntimeException('Cannot spawn worker');
        fclose($pipes[0]);$children[]=[$proc,$pipes];
    }
    $deadline=microtime(true)+30;
    while(count(glob($barrier.'.ready.*')?:[])!==count($children)&&microtime(true)<$deadline)usleep(10000);
    if(count(glob($barrier.'.ready.*')?:[])!==count($children))throw new RuntimeException('Worker barrier timed out');
    touch($barrier);
    foreach($children as $i=>[$proc,$pipes]){
        $out=trim(stream_get_contents($pipes[1]));$err=trim(stream_get_contents($pipes[2]));fclose($pipes[1]);fclose($pipes[2]);$exit=proc_close($proc);unset($children[$i]);
        if($exit!==0||!in_array($out,['attempted','unknown'],true))$errors[]="worker $i: $exit $out $err";
    }
    $posts=is_file($barrier.'.posts')?file($barrier.'.posts',FILE_IGNORE_NEW_LINES):[];
    $row=DB::table('live_refund_submissions')->where('hotel_id',$h->id)->where('hold_id',$id)->first();
    if($errors!==[]||count($posts)!==1||$row?->status!=='unknown'||(int)$row->approved_by!==(int)$b->id
        ||DB::table('financial_posting_journals')->where('hotel_id',$h->id)->exists()
        ||DB::table('reservation_records')->where('hotel_id',$h->id)->exists())throw new RuntimeException('Refund race invariant failed: '.implode('; ',$errors));
    echo "PASS: four independent workers, one simulated provider POST, durable uncertain result, no journals or reservations.\n";
}finally{
    foreach($children as [$proc,$pipes]){proc_terminate($proc);foreach($pipes as $pipe)if(is_resource($pipe))fclose($pipe);proc_close($proc);}
    foreach(glob($barrier.'.ready.*')?:[] as $file)@unlink($file);
    @unlink($barrier);@unlink($barrier.'.posts');
}

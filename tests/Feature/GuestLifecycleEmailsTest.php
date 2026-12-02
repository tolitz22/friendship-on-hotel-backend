<?php
declare(strict_types=1);
use App\Models\Hotel;
use App\Models\User;
use App\Domain\Reservations\GuestConfirmationEmailService;
use App\Domain\Reservations\GuestLifecycleEmailService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

it('queues only committed website guest lifecycle events and sends each at most once',function():void{
 $h=Hotel::create(['name'=>'Lifecycle QA','currency'=>'PHP','timezone'=>'Asia/Manila']);
 $other=Hotel::create(['name'=>'Other lifecycle QA']);
 $u=User::create(['name'=>'Lifecycle admin','email'=>Str::uuid().'@example.test','password'=>'test-password']);
 $h->memberships()->create(['user_id'=>$u->id,'role'=>'admin','is_active'=>true]);
 $type=$h->roomTypes()->create(['name'=>'Standard','max_occupancy'=>2]);
 $guest=$h->guests()->create(['first_name'=>'Synthetic','last_name'=>'Guest','email'=>'original@example.test']);
 $start=now()->addDays(3)->toDateString();$end=now()->addDays(4)->toDateString();$later=now()->addDays(5)->toDateString();
 $mailer=app(GuestConfirmationEmailService::class);$service=app(GuestLifecycleEmailService::class);
 $settings=['revision'=>0,'confirmationEmailEnabled'=>false,'lifecycleEmailEnabled'=>true,'arrivalInstructions'=>''];
 expect($mailer->settings($h)['lifecycleEmailEnabled'])->toBeFalse();
 $mailer->save($h,$u->id,$settings);
 config(['booking.guest_email_delivery_enabled'=>true,'booking.guest_email_hotel_ids'=>(string)$h->id,'mail.default'=>'array']);
 $makeHold=function(string $status)use($h,$type,$start,$end):string{
  $id=(string)Str::uuid();
  DB::table('online_booking_holds')->insert(['id'=>$id,'hotel_id'=>$h->id,'room_type_id'=>$type->id,'check_in'=>$start,'check_out'=>$end,
   'status'=>$status,'expires_at'=>now()->addMinutes(15),'checkout_secret_hash'=>hash('sha256',$id),'quote_token_hash'=>hash('sha256','quote'.$id),'quote_snapshot'=>'{}','created_at'=>now(),'updated_at'=>now()]);
  return $id;
 };
 $hold=$makeHold('converted');
 $b=DB::table('reservation_records')->insertGetId(['hotel_id'=>$h->id,'room_type_id'=>$type->id,'guest_id'=>$guest->id,'reference'=>'WEB-LIFECYCLE',
  'booking_source'=>'website','lifecycle_state'=>'confirmed','check_in'=>$start,'check_out'=>$end,'created_at'=>now(),'updated_at'=>now()]);
 DB::table('online_booking_requests')->insert(['hold_id'=>$hold,'hotel_id'=>$h->id,'status'=>'confirmed','reservation_record_id'=>$b,
  'guest_fingerprint'=>str_repeat('a',64),'resolved_by'=>$u->id,'created_at'=>now(),'updated_at'=>now()]);
 DB::transaction(fn()=>$service->bind($h,$b,$guest->id,'original@example.test'));
 $amend=function(string $from,string $to)use($h,$b,$u,$start):void{
  DB::table('reservation_date_amendments')->insert(['hotel_id'=>$h->id,'reservation_record_id'=>$b,'actor_id'=>$u->id,
   'old_check_in'=>$start,'new_check_in'=>$start,'old_check_out'=>$from,'new_check_out'=>$to,'created_at'=>now(),'updated_at'=>now()]);
  DB::table('reservation_records')->where('id',$b)->update(['check_out'=>$to]);
 };
 DB::beginTransaction();$amend($end,$later);DB::rollBack();
 $service->discover();expect(DB::table('guest_lifecycle_emails')->count())->toBe(0);
 $amend($end,$later);$service->discover();$service->discover();
 expect(DB::table('guest_lifecycle_emails')->where('kind','amended')->count())->toBe(1);
 expect(DB::table('guest_lifecycle_emails')->value('payload_encrypted'))->not->toContain('original@example.test');
 expect($mailer->sweep())->toBe(1);expect($mailer->sweep())->toBe(0);
 expect(DB::table('guest_lifecycle_emails')->where('kind','amended')->value('status'))->toBe('submitted');
 $rejected=$makeHold('released');
 DB::transaction(function()use($h,$u,$rejected,$service){
  $request=['hold_id'=>$rejected,'hotel_id'=>$h->id,'status'=>'pending','guest_fingerprint'=>str_repeat('b',64),
   'guest_payload'=>Crypt::encryptString(json_encode(['email'=>'rejected@example.test'])),'created_at'=>now(),'updated_at'=>now()];
  DB::table('online_booking_requests')->insert($request);
  $service->rejected($h,DB::table('online_booking_holds')->where('id',$rejected)->first(),(object)$request);
  DB::table('online_booking_requests')->where('hold_id',$rejected)->update(['status'=>'rejected','resolved_by'=>$u->id,'guest_payload'=>null]);
 });
 expect($mailer->sweep())->toBe(1);expect($mailer->sweep())->toBe(0);
 $f=DB::table('reservation_folios')->insertGetId(['hotel_id'=>$h->id,'reservation_record_id'=>$b,'currency'=>'PHP','created_by'=>$u->id]);
 $p=DB::table('folio_payment_records')->insertGetId(['hotel_id'=>$h->id,'folio_id'=>$f,'request_key'=>'payment-fixture','payload_sha256'=>str_repeat('a',64),'method'=>'bank_transfer','reference'=>'LIFECYCLE-PAYMENT','amount_minor'=>50000,'status'=>'staff_confirmed','recorded_by'=>$u->id]);
 $refund=DB::table('folio_refund_requests')->insertGetId(['hotel_id'=>$h->id,'folio_id'=>$f,'payment_record_id'=>$p,'request_key'=>'refund-fixture','payload_sha256'=>str_repeat('b',64),'amount_minor'=>50000,'reason'=>'Synthetic refund','status'=>'approved','requested_by'=>$u->id]);
 $e=DB::table('folio_refund_disbursement_evidence')->insertGetId(['hotel_id'=>$h->id,'folio_id'=>$f,'refund_request_id'=>$refund,'payment_record_id'=>$p,'amount_minor'=>50000,'external_reference'=>'LIFECYCLE-REFUND','status'=>'pending','recorded_by'=>$u->id]);
 expect($mailer->sweep())->toBe(0);
 DB::table('folio_refund_disbursement_evidence')->where('id',$e)->update(['status'=>'verified','reviewed_by'=>$u->id,'reviewed_at'=>now()]);
 expect($mailer->sweep())->toBe(1);expect($mailer->sweep())->toBe(0);
 DB::table('reservation_booking_events')->insert(['hotel_id'=>$h->id,'reservation_record_id'=>$b,'actor_id'=>$u->id,'event_type'=>'cancelled','old_state'=>'confirmed','new_state'=>'cancelled','created_at'=>now(),'updated_at'=>now()]);
 DB::table('reservation_records')->where('id',$b)->update(['lifecycle_state'=>'cancelled']);
 $service->discover();
 expect(DB::table('guest_lifecycle_emails')->where('kind','cancelled')->count())->toBe(1);
 $guest->update(['email'=>'changed@example.test']);
 expect($mailer->sweep())->toBe(0);
 expect(DB::table('guest_lifecycle_emails')->where('kind','cancelled')->value('status'))->toBe('suppressed');
 expect(DB::table('guest_lifecycle_emails')->whereNotNull('payload_encrypted')->count())->toBe(0);
 expect($mailer->index($other)['deliveries'])->toBe([]);
 expect(collect($mailer->index($h)['deliveries'])->pluck('kind')->sort()->values()->all())->toBe(['amended','cancelled','refund_verified','rejected']);
 $messages=Mail::mailer('array')->getSymfonyTransport()->messages();
 expect($messages)->toHaveCount(3);
 expect(collect($messages)->map(fn($m)=>$m->getOriginalMessage()->getSubject())->all())->toBe(['Your hotel booking dates have changed','Your hotel booking request was not accepted','Your hotel refund has been reviewed']);
 expect(DB::table('financial_posting_journals')->count())->toBe(0);
});

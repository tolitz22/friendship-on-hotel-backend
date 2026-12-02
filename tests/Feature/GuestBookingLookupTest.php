<?php
declare(strict_types=1);
use App\Models\Hotel;
use App\Domain\Reservations\GuestBookingLookupService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

it('requires original email proof, isolates properties, expires secrets and never mutates the booking',function():void{
 $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
 $h=Hotel::create(['name'=>'Lookup QA','currency'=>'PHP','timezone'=>'Asia/Manila']);
 $other=Hotel::create(['name'=>'Other lookup QA']);
 foreach([[$h,'lookup-qa'],[$other,'other-lookup']] as [$hotel,$slug])
  DB::table('hotel_public_profiles')->insert(['hotel_id'=>$hotel->id,'slug'=>$slug,'public_name'=>$hotel->name,'publication_ready'=>true]);
 $type=$h->roomTypes()->create(['name'=>'Standard','max_occupancy'=>2]);
 $g=$h->guests()->create(['first_name'=>'Synthetic','last_name'=>'Guest','email'=>'original@example.test']);
 $start=now()->addDays(3)->toDateString();$end=now()->addDays(4)->toDateString();$hold=(string)Str::uuid();
 DB::table('online_booking_holds')->insert(['id'=>$hold,'hotel_id'=>$h->id,'room_type_id'=>$type->id,'check_in'=>$start,'check_out'=>$end,
 'status'=>'converted','expires_at'=>now()->addMinutes(15),'checkout_secret_hash'=>hash('sha256',$hold),'quote_token_hash'=>hash('sha256','quote'.$hold),
 'quote_snapshot'=>json_encode(['quote'=>['currency'=>'PHP','roomTotalMinor'=>250000,'advanceMinor'=>0,'securityDepositMinor'=>50000,'paymentChoice'=>'hotel','checkIn'=>$start,'checkOut'=>$end,'nights'=>[['totalMinor'=>250000]],'ratePolicy'=>['freeCancelDays'=>1,'lateCancelKind'=>'none','lateCancelValue'=>0]]]),'created_at'=>now(),'updated_at'=>now()]);
 $b=DB::table('reservation_records')->insertGetId(['hotel_id'=>$h->id,'room_type_id'=>$type->id,'guest_id'=>$g->id,'reference'=>'WEB-LOOKUP',
 'booking_source'=>'website','lifecycle_state'=>'confirmed','check_in'=>$start,'check_out'=>$end,'created_at'=>now(),'updated_at'=>now()]);
 DB::table('online_booking_requests')->insert(['hold_id'=>$hold,'hotel_id'=>$h->id,'status'=>'confirmed','reservation_record_id'=>$b,
 'guest_fingerprint'=>str_repeat('a',64),'created_at'=>now(),'updated_at'=>now()]);
 $service=app(GuestBookingLookupService::class);
 DB::transaction(fn()=>$service->bind($h,$b,$g->id,$hold,'original@example.test'));
 $path='/api/v1/public/hotels/lookup-qa/manage-booking';$foreign='/api/v1/public/hotels/other-lookup/manage-booking';
 $input=['reference'=>'WEB-LOOKUP','email'=>'original@example.test'];
 config(['booking.guest_lookup_enabled'=>false,'booking.guest_lookup_hotel_ids'=>$h->id.','.$other->id,
 'booking.guest_email_delivery_enabled'=>true,'booking.guest_email_hotel_ids'=>(string)$h->id,'mail.default'=>'array','financial_accounting.enable_verified_settlement'=>false]);
 $this->postJson($path.'/code',$input)->assertNotFound();
 config(['booking.guest_lookup_enabled'=>true]);
 $miss=$this->postJson($path.'/code',['reference'=>'UNKNOWN','email'=>'unknown@example.test'])->assertAccepted()->json('data');
 $wrong=$this->postJson($path.'/code',[...$input,'email'=>'wrong@example.test'])->assertAccepted()->json('data');
 $valid=$this->postJson($path.'/code',$input)->assertAccepted()->json('data');
 expect($miss['message'])->toBe($valid['message']);expect($wrong['message'])->toBe($valid['message']);
 expect(DB::table('guest_booking_lookup_challenges')->where('status','queued')->count())->toBe(1);
 $row=DB::table('guest_booking_lookup_challenges')->where('id',$valid['challengeId'])->first();
 $code=json_decode(Crypt::decryptString($row->payload_encrypted),true)['code'];
 expect($row->code_hash)->not->toBe($code);
 expect($row->payload_encrypted)->not->toContain('original@example.test');
 $this->postJson($path.'/verify',['challengeId'=>$valid['challengeId'],'code'=>$code])->assertUnprocessable();
 expect($service->sweep())->toBe(1);expect($service->sweep())->toBe(0);
 expect(DB::table('guest_booking_lookup_challenges')->where('id',$valid['challengeId'])->value('payload_encrypted'))->toBeNull();
 expect(Mail::mailer('array')->getSymfonyTransport()->messages())->toHaveCount(1);
 $this->postJson($foreign.'/verify',['challengeId'=>$valid['challengeId'],'code'=>$code])->assertUnprocessable();
 $this->postJson($path.'/verify',['challengeId'=>$miss['challengeId'],'code'=>$code])->assertUnprocessable();
 $bad=$code==='000000'?'111111':'000000';
 $this->postJson($path.'/verify',['challengeId'=>$valid['challengeId'],'code'=>$bad])->assertUnprocessable();
 $token=$this->postJson($path.'/verify',['challengeId'=>$valid['challengeId'],'code'=>$code])->assertOk()->json('data.accessToken');
 expect(strlen($token))->toBe(64);
 expect(DB::table('guest_booking_lookup_sessions')->value('token_hash'))->toBe(hash('sha256',$token));
 $this->postJson($path.'/verify',['challengeId'=>$valid['challengeId'],'code'=>$code])->assertUnprocessable();
 $this->postJson($foreign.'/details',['accessToken'=>$token])->assertNotFound();
 $this->postJson($path.'/details?accessToken='.$token,[])->assertBadRequest();
 $this->postJson($path.'/details',['accessToken'=>$token])->assertOk()->assertJsonPath('data.reference','WEB-LOOKUP')
  ->assertJsonPath('data.roomType','Standard')->assertJsonPath('data.originalBookingTerms.roomTotalMinor',250000)
  ->assertJsonPath('data.cancellation.selfServiceAvailable',false)->assertJsonPath('data.payment',null)
  ->assertJsonMissingPath('data.guest')->assertJsonMissingPath('data.bookingId');
 // A guest request is never a paid cancellation or an inventory release.
 $admin=\App\Models\User::create(['name'=>'Cancellation QA admin','email'=>Str::uuid().'@example.test','password'=>'test-password']);
 $h->memberships()->create(['user_id'=>$admin->id,'role'=>'admin','is_active'=>true]);
 DB::table('online_booking_policy_versions')->insert(['hotel_id'=>$h->id,'revision'=>1,'settings'=>json_encode(['cancellationMode'=>'request']),
  'created_by'=>$admin->id,'created_at'=>now(),'updated_at'=>now()]);
 $this->postJson($path.'/cancellation-preview',['accessToken'=>$token])->assertOk()->assertJsonPath('data.selfServiceAvailable',false);
 config(['booking.guest_cancellation_enabled'=>true]);
 $preview=$this->postJson($path.'/cancellation-preview',['accessToken'=>$token])->assertOk()->assertJsonPath('data.action','request_review')
  ->assertJsonPath('data.estimatedFeeMinor',0)->json('data');
 $body=['accessToken'=>$token,'previewVersion'=>$preview['previewVersion'],'acceptCancellation'=>true];
 $this->postJson($foreign.'/cancellation',$body)->assertNotFound();
 $this->postJson($path.'/cancellation',[...$body,'acceptCancellation'=>false])->assertUnprocessable();
 $this->postJson($path.'/cancellation',[...$body,'previewVersion'=>str_repeat('a',64)])->assertConflict();
 // Changing the policy after the preview invalidates the old guest consent.
 DB::table('online_booking_policy_versions')->insert(['hotel_id'=>$h->id,'revision'=>2,'settings'=>json_encode(['cancellationMode'=>'within_free_window']),
  'created_by'=>$admin->id,'created_at'=>now(),'updated_at'=>now()]);
 $this->postJson($path.'/cancellation',$body)->assertConflict();
 $preview=$this->postJson($path.'/cancellation-preview',['accessToken'=>$token])->assertOk()->assertJsonPath('data.action','request_review')->json('data');
 $body['previewVersion']=$preview['previewVersion'];
 $this->postJson($path.'/cancellation',$body)->assertOk()->assertJsonPath('data.status','pending')->assertJsonPath('data.bookingStatus','confirmed');
 $this->postJson($path.'/cancellation',$body)->assertOk()->assertJsonPath('data.status','pending');
 expect(DB::table('guest_cancellation_requests')->count())->toBe(1);
 expect(DB::table('reservation_records')->where('id',$b)->value('lifecycle_state'))->toBe('confirmed');
 expect(DB::table('online_booking_holds')->where('id',$hold)->value('status'))->toBe('converted');
 $this->postJson($path.'/details',['accessToken'=>$token])->assertOk()->assertJsonPath('data.cancellation.requestStatus','pending');
 $staff=app(\App\Domain\Reservations\GuestCancellationService::class);
 $id=$staff->index($h)['requests'][0]['id'];expect($staff->index($other)['requests'])->toBe([]);
 $alerts=app(\App\Services\HotelNotificationService::class);$alertId='website_cancellation_request:'.$id;
 expect($alerts->current($other,$alertId))->toBeNull();
 expect($alerts->current($h,$alertId)['requestId'])->toBe($id);
 expect(collect($alerts->feed($h,false)['notifications'])->where('id',$alertId))->toHaveCount(0);
 expect(collect($alerts->feed($h,true)['notifications'])->where('id',$alertId))->toHaveCount(1);
 expect(\App\Services\PushAlertPayload::make($h->id,$alerts->current($h,$alertId))['url'])->toBe('/settings?hotel='.$h->id.'&section=cancellations&request='.$id);
 expect(fn()=>$staff->resolve($h,$id,$admin->id,'completed','Synthetic booking still confirmed'))->toThrow(\Symfony\Component\HttpKernel\Exception\HttpException::class);
 expect($staff->resolve($h,$id,$admin->id,'declined','Synthetic decline after staff review')['status'])->toBe('declined');
 $this->postJson($path.'/cancellation',$body)->assertOk()->assertJsonPath('data.status','declined');
 expect($alerts->current($h,$alertId))->toBeNull();
 expect(DB::table('financial_posting_journals')->count())->toBe(0);
 $g->update(['email'=>'changed@example.test']);
 $this->postJson($path.'/details',['accessToken'=>$token])->assertNotFound();
 $g->update(['email'=>'original@example.test']);
 $this->postJson($path.'/details',['accessToken'=>$token])->assertNotFound();
 $this->postJson($path.'/logout',['accessToken'=>$token])->assertOk();
 $this->postJson($path.'/details',['accessToken'=>$token])->assertNotFound();
 $second=$this->postJson($path.'/code',$input)->assertAccepted()->json('data.challengeId');
 $secondCode=json_decode(Crypt::decryptString(DB::table('guest_booking_lookup_challenges')->where('id',$second)->value('payload_encrypted')),true)['code'];
 $limited=$this->postJson($path.'/code',$input)->assertAccepted()->json('data.challengeId');
 expect(DB::table('guest_booking_lookup_challenges')->where('id',$limited)->exists())->toBeFalse();
 expect($service->sweep())->toBe(1);
 for($i=0;$i<5;$i++)$this->postJson($path.'/verify',['challengeId'=>$second,'code'=>'000000'])->assertUnprocessable();
 $this->postJson($path.'/verify',['challengeId'=>$second,'code'=>$secondCode])->assertUnprocessable();
 expect(DB::table('guest_booking_lookup_challenges')->where('id',$second)->value('status'))->toBe('locked');
 $this->travel(61)->minutes();
 $third=$this->postJson($path.'/code',$input)->assertAccepted()->json('data.challengeId');
 $thirdCode=json_decode(Crypt::decryptString(DB::table('guest_booking_lookup_challenges')->where('id',$third)->value('payload_encrypted')),true)['code'];
 expect($service->sweep())->toBe(1);
 $this->travel(11)->minutes();
 $this->postJson($path.'/verify',['challengeId'=>$third,'code'=>$thirdCode])->assertUnprocessable();
 $service->sweep();
 expect(DB::table('guest_booking_lookup_challenges')->where('id',$third)->value('code_hash'))->toBeNull();
 $fourth=$this->postJson($path.'/code',$input)->assertAccepted()->json('data.challengeId');
 $fourthCode=json_decode(Crypt::decryptString(DB::table('guest_booking_lookup_challenges')->where('id',$fourth)->value('payload_encrypted')),true)['code'];
 expect($service->sweep())->toBe(1);
 $token2=$this->postJson($path.'/verify',['challengeId'=>$fourth,'code'=>$fourthCode])->assertOk()->json('data.accessToken');
 $this->travel(16)->minutes();
 $this->postJson($path.'/details',['accessToken'=>$token2])->assertNotFound();
 $service->sweep();expect(DB::table('guest_booking_lookup_sessions')->count())->toBe(0);
 expect(DB::table('reservation_records')->where('id',$b)->value('lifecycle_state'))->toBe('confirmed');
 expect(DB::table('financial_posting_journals')->count())->toBe(0);
});

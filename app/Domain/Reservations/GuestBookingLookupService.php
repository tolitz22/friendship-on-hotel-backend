<?php
declare(strict_types=1);
namespace App\Domain\Reservations;

use App\Models\Hotel;
use App\Mail\GuestBookingLookupCode;
use App\Services\PlatformHotelAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

final class GuestBookingLookupService {
 private function digest(string $purpose,string $value):string {
  return hash_hmac('sha256','guest-booking-lookup:v1:'.$purpose.':'.$value,(string)config('app.key'));
 }
 private function emailHash(Hotel $h,string $email):string{return $this->digest('email:'.$h->id,mb_strtolower(trim($email)));}
 public function enabled(Hotel $h):bool {
  $ids=array_map('trim',explode(',',(string)config('booking.guest_lookup_hotel_ids','')));
  return (bool)config('booking.guest_lookup_enabled',false)
   &&array_filter($ids,fn($v)=>!preg_match('/^[1-9][0-9]*$/D',$v))===[]
   &&count(array_unique($ids))===count($ids)&&in_array((string)$h->id,$ids,true)
   &&PlatformHotelAccess::state($h)!=='suspended';
 }
 private function hotel(string $slug):Hotel {
  // Existing confirmed stays remain accessible if new sales are paused.
  $id=DB::table('hotel_public_profiles')->where('slug',$slug)->value('hotel_id');
  abort_unless($id!==null,404);
  $hotel=Hotel::findOrFail($id);abort_unless($this->enabled($hotel),404);return $hotel;
 }
 public function bind(Hotel $h,int $booking,int $guest,string $hold,string $email):void {
  abort_unless(DB::transactionLevel()>0,500);
  if(strlen($email)>255||filter_var($email,FILTER_VALIDATE_EMAIL)===false)return;
  DB::table('guest_booking_lookup_contacts')->insert(['hotel_id'=>$h->id,'reservation_record_id'=>$booking,'guest_id'=>$guest,
    'hold_id'=>$hold,'recipient_hash'=>$this->emailHash($h,$email),'created_at'=>now()]);
 }
 private function bookings(Hotel $h) {
  return DB::table('guest_booking_lookup_contacts as c')->join('reservation_records as b',function($j){
   $j->on('b.id','=','c.reservation_record_id')->on('b.hotel_id','=','c.hotel_id')->on('b.guest_id','=','c.guest_id');
  })->join('guests as g',function($j){$j->on('g.id','=','c.guest_id')->on('g.hotel_id','=','c.hotel_id');})
  ->join('online_booking_requests as r',function($j){$j->on('r.hold_id','=','c.hold_id')->on('r.hotel_id','=','c.hotel_id')->on('r.reservation_record_id','=','b.id');})
  ->join('online_booking_holds as h',function($j){$j->on('h.id','=','c.hold_id')->on('h.hotel_id','=','c.hotel_id');})
  ->join('room_types as t',function($j){$j->on('t.id','=','b.room_type_id')->on('t.hotel_id','=','b.hotel_id');})
  ->where('c.hotel_id',$h->id)->where('b.booking_source','website')->where('r.status','confirmed')->where('h.status','converted')
  ->whereIn('b.lifecycle_state',['confirmed','checked_in','checked_out','cancelled','no_show'])
  ->where('b.check_out','>=',now($h->timezone?:'Asia/Manila')->subDays(90)->toDateString())
  ->select('b.id','b.reference','b.check_in','b.check_out','b.lifecycle_state','b.guest_id','g.email','c.recipient_hash','h.quote_snapshot','t.name as room_type');
 }
 private function recipientMatches(Hotel $h,?object $booking,string $hash):bool {
  return $booking!==null&&is_string($booking->email)&&hash_equals($booking->recipient_hash,$hash)&&hash_equals($hash,$this->emailHash($h,$booking->email));
 }
 public function requestCode(string $slug,string $reference,string $email):array {
  $h=$this->hotel($slug);$reference=strtoupper(trim($reference));$email=mb_strtolower(trim($email));
  $id=(string)Str::uuid();$refHash=$this->digest('reference:'.$h->id,$reference);$recipient=$this->emailHash($h,$email);
  DB::transaction(function()use($h,$id,$reference,$refHash,$recipient,$email){
   $h=PlatformHotelAccess::lock((int)$h->id);abort_unless($this->enabled($h),404);
   $hour=DB::table('guest_booking_lookup_challenges')->where('hotel_id',$h->id)->where('created_at','>=',now()->subHour());
   // Suppress excess sends without signalling whether the booking exists. Cap both identity and property traffic.
   if((clone $hour)->count()>=120
      ||(clone $hour)->where('reference_hash',$refHash)->count()>=3
      ||(clone $hour)->where('recipient_hash',$recipient)->count()>=3)return;
   $b=$this->bookings($h)->where('b.reference',$reference)->first();
   $mail=app(GuestConfirmationEmailService::class);
   $match=$this->recipientMatches($h,$b,$recipient)&&$mail->allowed((int)$h->id)&&$mail->transportReady();
   $code=(string)random_int(100000,999999);
   DB::table('guest_booking_lookup_challenges')->insert(['id'=>$id,'hotel_id'=>$h->id,
     'reservation_record_id'=>$match?$b->id:null,'reference_hash'=>$refHash,'recipient_hash'=>$recipient,
     'code_hash'=>$match?$this->digest('code:'.$id,$code):null,
     'payload_encrypted'=>$match?Crypt::encryptString(json_encode(['email'=>$email,'code'=>$code],JSON_THROW_ON_ERROR)):null,
     'status'=>$match?'queued':'unavailable','expires_at'=>now()->addMinutes(10),'created_at'=>now(),'updated_at'=>now()]);
  },3);
  return ['challengeId'=>$id,'expiresInSeconds'=>600,'message'=>'If the details match an eligible booking, a verification code will be sent.'];
 }
 public function verify(string $slug,string $id,string $code):array {
  $h=$this->hotel($slug);
  $result=DB::transaction(function()use($h,$id,$code){
   $h=PlatformHotelAccess::lock((int)$h->id);abort_unless($this->enabled($h),404);
   $r=DB::table('guest_booking_lookup_challenges')->where('hotel_id',$h->id)->where('id',$id)->lockForUpdate()->first();
   if($r===null||!in_array($r->status,['sending','submitted','uncertain'],true)||$r->expires_at<=now()->toDateTimeString()||(int)$r->attempts>=5||$r->code_hash===null)return null;
   $valid=hash_equals($r->code_hash,$this->digest('code:'.$id,$code));
   $attempts=(int)$r->attempts+1;
   if(!$valid){
    DB::table('guest_booking_lookup_challenges')->where('id',$id)->update(['attempts'=>$attempts,'updated_at'=>now(),
       ...($attempts>=5?['status'=>'locked','code_hash'=>null,'payload_encrypted'=>null]:[])]);
    return null;
   }
   $b=$this->bookings($h)->where('b.id',$r->reservation_record_id)->first();
   if(!$this->recipientMatches($h,$b,$r->recipient_hash)){
    DB::table('guest_booking_lookup_challenges')->where('id',$id)->update(['status'=>'locked','code_hash'=>null,'payload_encrypted'=>null,'updated_at'=>now()]);
    return null;
   }
   $token=bin2hex(random_bytes(32));
   DB::table('guest_booking_lookup_challenges')->where('id',$id)->update(['status'=>'consumed','code_hash'=>null,'payload_encrypted'=>null,'updated_at'=>now()]);
   // Revoke previous sessions and challenges for the same booking after successful proof.
   DB::table('guest_booking_lookup_challenges')->where('hotel_id',$h->id)->where('reservation_record_id',$b->id)->where('id','!=',$id)
    ->whereIn('status',['queued','sending','submitted','uncertain'])->update(['status'=>'locked','code_hash'=>null,'payload_encrypted'=>null,'updated_at'=>now()]);
   DB::table('guest_booking_lookup_sessions')->where('hotel_id',$h->id)->where('reservation_record_id',$b->id)->delete();
   DB::table('guest_booking_lookup_sessions')->insert(['token_hash'=>hash('sha256',$token),'hotel_id'=>$h->id,'reservation_record_id'=>$b->id,
    'recipient_hash'=>$r->recipient_hash,'expires_at'=>now()->addMinutes(15),'created_at'=>now()]);
   return ['accessToken'=>$token,'expiresInSeconds'=>900];
  },3);
  abort_unless($result!==null,422,'Invalid or expired verification code.');return $result;
 }
 private function session(Hotel $h,string $token):?object {
  return DB::table('guest_booking_lookup_sessions')->where('hotel_id',$h->id)->where('token_hash',hash('sha256',$token))
    ->where('expires_at','>',now())->first();
 }
 public function withBooking(string $slug,string $token,callable $action):array {
  $h=$this->hotel($slug);
  return DB::transaction(function()use($h,$token,$action){
   $h=PlatformHotelAccess::lock((int)$h->id);abort_unless($this->enabled($h),404);
   $s=$this->session($h,$token);abort_unless($s!==null,404);
   $b=$this->bookings($h)->where('b.id',$s->reservation_record_id)->first();
   abort_unless($this->recipientMatches($h,$b,$s->recipient_hash),404);
   return $action($h,$b);
  },3);
 }
 public function details(string $slug,string $token):array {
  $h=$this->hotel($slug);
  return DB::transaction(function()use($h,$token){
   $h=PlatformHotelAccess::lock((int)$h->id);abort_unless($this->enabled($h),404);
   $s=$this->session($h,$token);abort_unless($s!==null,404);
   $b=$this->bookings($h)->where('b.id',$s->reservation_record_id)->first();
   abort_unless($this->recipientMatches($h,$b,$s->recipient_hash),404);
   $p=DB::table('hotel_public_profiles')->where('hotel_id',$h->id)->first();
   $snapshot=json_decode($b->quote_snapshot,true,512,JSON_THROW_ON_ERROR);
   $quote=$snapshot['quote']??[];
   $payment=null;
   if(config('financial_accounting.enable_verified_settlement',false)){
    $statement=app(FolioSettlementService::class)->statement($h,(int)$b->id);
    // Expose aggregate values only. Never expose internal payment evidence, journal IDs or reviewer notes.
    $payment=['currency'=>$statement['currency'],'recordedChargesMinor'=>$statement['netRecordedChargesMinor'],
     'verifiedPaymentsMinor'=>$statement['verifiedPaymentsMinor'],'verifiedRefundsMinor'=>$statement['verifiedRefundsMinor'],
     'allocatedPaymentsMinor'=>$statement['verifiedAllocatedMinor'],'unallocatedVerifiedDepositsMinor'=>$statement['unallocatedVerifiedDepositsMinor'],
     'remainingChargesMinor'=>$statement['remainingMinor'],'balanceFinal'=>false];
   }
   $policy=$quote['ratePolicy']??[];
   return ['reference'=>$b->reference,'status'=>$b->lifecycle_state,'checkIn'=>$b->check_in,'checkOut'=>$b->check_out,'roomType'=>$b->room_type,
    'hotel'=>['name'=>$p?->public_name?:$h->name,'contactEmail'=>$p?->contact_email,'contactPhone'=>$p?->contact_phone,'address'=>$p?->address],
    'payment'=>$payment,'originalBookingTerms'=>['currency'=>$quote['currency']??null,'roomTotalMinor'=>$quote['roomTotalMinor']??null,
      'advanceMinor'=>$quote['advanceMinor']??null,'securityDepositMinor'=>$quote['securityDepositMinor']??null,
      'freeCancelDays'=>$policy['freeCancelDays']??null,'lateCancelKind'=>$policy['lateCancelKind']??null,'lateCancelValue'=>$policy['lateCancelValue']??null],
    'cancellation'=>app(GuestCancellationService::class)->preview($h,$b)];
  },3);
 }
 public function logout(string $slug,string $token):void {
  $h=$this->hotel($slug);DB::table('guest_booking_lookup_sessions')->where('hotel_id',$h->id)->where('token_hash',hash('sha256',$token))->delete();
 }
 public function sweep():int {
  DB::table('guest_booking_lookup_sessions')->where('expires_at','<=',now())->delete();
  DB::table('guest_booking_lookup_challenges')->where('expires_at','<=',now())->whereNotNull('code_hash')
   ->update(['status'=>'expired','code_hash'=>null,'payload_encrypted'=>null,'updated_at'=>now()]);
  DB::table('guest_booking_lookup_challenges')->where('created_at','<',now()->subDay())->delete();
  DB::table('guest_booking_lookup_challenges')->where('status','sending')->where('claimed_at','<=',now()->subMinutes(2))
   ->update(['status'=>'uncertain','payload_encrypted'=>null,'updated_at'=>now()]);
  if(!config('booking.guest_lookup_enabled',false))return 0;
  $count=0;
  $rows=DB::table('guest_booking_lookup_challenges')->where('status','queued')->where('expires_at','>',now())->orderBy('created_at')->limit(20)->get(['id','hotel_id']);
  foreach($rows as $row){
   $payload=DB::transaction(function()use($row){
    $h=PlatformHotelAccess::lock((int)$row->hotel_id);
    $r=DB::table('guest_booking_lookup_challenges')->where('hotel_id',$h->id)->where('id',$row->id)->lockForUpdate()->first();
    if($r===null||$r->status!=='queued'||$r->expires_at<=now()->toDateTimeString())return null;
    $mail=app(GuestConfirmationEmailService::class);
    $b=$this->bookings($h)->where('b.id',$r->reservation_record_id)->first();
    if(!$this->enabled($h)||!$mail->allowed((int)$h->id)||!$mail->transportReady()||!$this->recipientMatches($h,$b,$r->recipient_hash)){
     DB::table('guest_booking_lookup_challenges')->where('id',$r->id)->update(['status'=>'unavailable','code_hash'=>null,'payload_encrypted'=>null,'updated_at'=>now()]);return null;
    }
    try{$p=json_decode(Crypt::decryptString($r->payload_encrypted),true,512,JSON_THROW_ON_ERROR);}
    catch(\Throwable){$p=null;}
    if(!is_array($p)||!is_string($p['email']??null)||!is_string($p['code']??null)
       ||!hash_equals($r->recipient_hash,$this->emailHash($h,$p['email']))||!hash_equals($r->code_hash,$this->digest('code:'.$r->id,$p['code']))){
     DB::table('guest_booking_lookup_challenges')->where('id',$r->id)->update(['status'=>'unavailable','code_hash'=>null,'payload_encrypted'=>null,'updated_at'=>now()]);return null;
    }
    DB::table('guest_booking_lookup_challenges')->where('id',$r->id)->update(['status'=>'sending','claimed_at'=>now(),'payload_encrypted'=>null,'updated_at'=>now()]);
    return $p;
   },3);
   if($payload===null)continue;
   $count++;
   try{$sent=Mail::to($payload['email'])->send(new GuestBookingLookupCode($payload['code']));$status=$sent===null?'uncertain':'submitted';}
   catch(\Throwable){$status='uncertain';}
   DB::table('guest_booking_lookup_challenges')->where('id',$row->id)->where('status','sending')->update(['status'=>$status,'updated_at'=>now()]);
  }
  return $count;
 }
}

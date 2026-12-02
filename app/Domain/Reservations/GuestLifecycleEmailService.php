<?php
declare(strict_types=1);
namespace App\Domain\Reservations;
use App\Models\Hotel;
use App\Services\PlatformHotelAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;

final class GuestLifecycleEmailService {
 private function hash(string $email):string{return hash_hmac('sha256',$email,(string)config('app.key'));}
 private function valid(string $email):bool{return strlen($email)<=255&&filter_var($email,FILTER_VALIDATE_EMAIL)!==false;}
 private function enabled(Hotel $h):bool{return app(GuestConfirmationEmailService::class)->settings($h)['lifecycleEmailEnabled'];}
 public function bind(Hotel $h,int $booking,int $guest,string $email):void {
  if(!$this->enabled($h)||!$this->valid($email))return;
  abort_unless(DB::transactionLevel()>0,500);
  DB::table('guest_lifecycle_contacts')->insert(['hotel_id'=>$h->id,'reservation_record_id'=>$booking,'guest_id'=>$guest,'recipient_hash'=>$this->hash($email),'created_at'=>now()]);
 }
 private function base(Hotel $h,string $email):array {
  $p=DB::table('hotel_public_profiles')->where('hotel_id',$h->id)->first();
  return ['email'=>$email,'hotelName'=>$p?->public_name?:$h->name,'contactEmail'=>$p?->contact_email??'','contactPhone'=>$p?->contact_phone??''];
 }
 private function enqueue(Hotel $h,string $hold,?int $booking,string $key,string $kind,array $payload):void {
  if(DB::table('guest_lifecycle_emails')->where('hotel_id',$h->id)->where('event_key',$key)->exists())return;
  DB::table('guest_lifecycle_emails')->insert(['id'=>(string)Str::uuid(),'hotel_id'=>$h->id,'hold_id'=>$hold,'reservation_record_id'=>$booking,
   'event_key'=>$key,'source_event_id'=>$payload['eventId']??null,'kind'=>$kind,'reference'=>$payload['reference'],'payload_encrypted'=>Crypt::encryptString(json_encode($payload,JSON_THROW_ON_ERROR)),
   'status'=>'queued','next_attempt_at'=>now(),'expires_at'=>now()->addDay(),'created_at'=>now(),'updated_at'=>now()]);
 }
 public function rejected(Hotel $h,object $hold,object $request):void {
  if(!$this->enabled($h)||$request->guest_payload===null)return;
  abort_unless(DB::transactionLevel()>0,500);
  // Use only the original request recipient before PII is scrubbed.
  try{$guest=json_decode(Crypt::decryptString($request->guest_payload),true,512,JSON_THROW_ON_ERROR);}catch(\Throwable){return;}
  $email=$guest['email']??'';
  if(!is_string($email)||!$this->valid($email))return;
  $this->enqueue($h,$hold->id,null,'rejected:'.$hold->id,'rejected',[...$this->base($h,$email),'kind'=>'rejected','reference'=>'Website request',
   'checkIn'=>$hold->check_in,'checkOut'=>$hold->check_out]);
 }
 private function booking(Hotel $h,int $id):?object {
  return DB::table('guest_lifecycle_contacts as c')->join('reservation_records as b',function($j){
    $j->on('b.id','=','c.reservation_record_id')->on('b.hotel_id','=','c.hotel_id')->on('b.guest_id','=','c.guest_id');
  })->join('guests as g',function($j){$j->on('g.id','=','c.guest_id')->on('g.hotel_id','=','c.hotel_id');})
  ->join('online_booking_requests as r',function($j){$j->on('r.reservation_record_id','=','b.id')->on('r.hotel_id','=','b.hotel_id');})
  ->where('c.hotel_id',$h->id)->where('b.id',$id)->where('b.booking_source','website')->where('r.status','confirmed')
  ->first(['b.id','b.reference','b.check_in','b.check_out','b.lifecycle_state','g.email','c.recipient_hash','r.hold_id']);
 }
 public function cancellationRequest(Hotel $h,int $booking,string $id,string $status):void {
  abort_unless(DB::transactionLevel()>0,500);
  if(!$this->enabled($h)||!in_array($status,['pending','declined'],true))return;
  $r=DB::table('guest_cancellation_requests')->where('hotel_id',$h->id)->where('id',$id)->where('reservation_record_id',$booking)->where('status',$status)->first();
  $b=$this->booking($h,$booking);
  if($r===null||$b===null||!is_string($b->email)||!$this->valid($b->email)||!hash_equals($b->recipient_hash,$this->hash($b->email)))return;
  $kind=$status==='pending'?'cancel_requested':'cancel_declined';
  $this->enqueue($h,$b->hold_id,$booking,$kind.':'.$id,$kind,[...$this->base($h,$b->email),'kind'=>$kind,'reference'=>$b->reference,
    'checkIn'=>$b->check_in,'checkOut'=>$b->check_out,'requestId'=>$id]);
 }
 private function eventQuery(string $kind) {
  if($kind==='refund_verified'){
   $q=DB::table('folio_refund_disbursement_evidence as e')->join('folio_refund_requests as r',function($j){
      $j->on('r.id','=','e.refund_request_id')->on('r.hotel_id','=','e.hotel_id')->on('r.folio_id','=','e.folio_id')->on('r.payment_record_id','=','e.payment_record_id')->on('r.amount_minor','=','e.amount_minor');
   })->join('reservation_folios as f',function($j){$j->on('f.id','=','e.folio_id')->on('f.hotel_id','=','e.hotel_id');})
   ->where('e.status','verified')->where('r.status','approved')->where('e.amount_minor','>',0)->whereNotNull('e.reviewed_at');
   return [$q,'f.reservation_record_id','e.reviewed_at',['e.amount_minor','f.currency']];
  }
  if($kind==='cancelled')return [DB::table('reservation_booking_events as e')->where('e.new_state','cancelled')->whereNotNull('e.old_state')->whereColumn('e.old_state','!=','e.new_state'),'e.reservation_record_id','e.created_at',[]];
  return [DB::table('reservation_date_amendments as e')->where(fn($q)=>$q->whereColumn('e.old_check_in','!=','e.new_check_in')->orWhereColumn('e.old_check_out','!=','e.new_check_out')),'e.reservation_record_id','e.created_at',['e.new_check_in','e.new_check_out']];
 }
 public function discover():void {
  if(!config('booking.guest_email_delivery_enabled',false))return;
  foreach(['cancelled','amended','refund_verified'] as $kind){
   [$q,$booking,$time,$fields]=$this->eventQuery($kind);
   $events=$q->join('guest_lifecycle_contacts as c',function($j)use($booking){$j->on('c.reservation_record_id','=',$booking)->on('c.hotel_id','=','e.hotel_id');})
     ->join('online_booking_notification_settings as s','s.hotel_id','=','c.hotel_id')
     ->where('s.lifecycle_email_enabled',true)->where($time,'>=',now()->subDay())->whereColumn($time,'>=','s.lifecycle_enabled_at')->whereColumn($time,'>=','c.created_at')
     ->whereNotExists(fn($n)=>$n->selectRaw('1')->from('guest_lifecycle_emails as m')->whereColumn('m.hotel_id','e.hotel_id')
       ->where('m.kind',$kind)->whereColumn('m.source_event_id','e.id'))
     ->orderBy($time)->orderBy('e.id')->limit(50)->get(['e.id','e.hotel_id',$booking.' as booking_id',...$fields]);
   foreach($events as $e)DB::transaction(function()use($e,$kind){
    $h=PlatformHotelAccess::lock((int)$e->hotel_id);if(!$this->enabled($h))return;
    [$eventQuery,$bookingColumn,$timestamp,$columns]=$this->eventQuery($kind);
    $enabledAt=DB::table('online_booking_notification_settings')->where('hotel_id',$h->id)->value('lifecycle_enabled_at');
    $current=$eventQuery->where('e.hotel_id',$h->id)->where('e.id',$e->id)->where($bookingColumn,$e->booking_id)
        ->where($timestamp,'>=',$enabledAt)->where($timestamp,'>=',now()->subDay())->first(['e.id',...$columns]);
    if($current===null)return;
    foreach($columns as $column){$field=substr($column,strpos($column,'.')+1);$e->{$field}=$current->{$field};}
    $b=$this->booking($h,(int)$e->booking_id);
    if($b===null||!is_string($b->email)||!$this->valid($b->email)||!hash_equals($b->recipient_hash,$this->hash($b->email))){
     $r=DB::table('online_booking_requests')->where('hotel_id',$h->id)->where('reservation_record_id',$e->booking_id)->first();
     if($r!==null&&!DB::table('guest_lifecycle_emails')->where('hotel_id',$h->id)->where('event_key',$kind.':'.$e->id)->exists())
       DB::table('guest_lifecycle_emails')->insert(['id'=>(string)Str::uuid(),'hotel_id'=>$h->id,'hold_id'=>$r->hold_id,'reservation_record_id'=>$e->booking_id,
         'event_key'=>$kind.':'.$e->id,'source_event_id'=>$e->id,'kind'=>$kind,'reference'=>'Website booking','status'=>'suppressed',
         'outcome'=>'recipient_changed','expires_at'=>now(),'created_at'=>now(),'updated_at'=>now()]);
     return;
   }
    $payload=[...$this->base($h,$b->email),'kind'=>$kind,'reference'=>$b->reference,
     'checkIn'=>$kind==='amended'?$e->new_check_in:$b->check_in,'checkOut'=>$kind==='amended'?$e->new_check_out:$b->check_out,
     'eventId'=>(int)$e->id,'amountMinor'=>$kind==='refund_verified'?(int)$e->amount_minor:null,'currency'=>$kind==='refund_verified'?$e->currency:null];
    $this->enqueue($h,$b->hold_id,(int)$b->id,$kind.':'.$e->id,$kind,$payload);
   },3);
  }
 }
 public function stillCurrent(Hotel $h,object $row,array $p):bool {
  if(($p['kind']??null)!==$row->kind||!is_string($p['email']??null)||!$this->valid($p['email']))return false;
  if($row->kind==='rejected')return DB::table('online_booking_requests')->where('hotel_id',$h->id)->where('hold_id',$row->hold_id)->where('status','rejected')->whereNull('reservation_record_id')->exists();
  $b=$this->booking($h,(int)$row->reservation_record_id);
  if($b===null||$b->hold_id!==$row->hold_id||$b->reference!==$p['reference']||$b->email!==$p['email']||!hash_equals($b->recipient_hash,$this->hash($p['email'])))return false;
  if(in_array($row->kind,['cancel_requested','cancel_declined'],true)){
   return $b->lifecycle_state==='confirmed'&&DB::table('guest_cancellation_requests')->where('hotel_id',$h->id)
    ->where('reservation_record_id',$b->id)->where('id',$p['requestId']??'')->where('status',$row->kind==='cancel_requested'?'pending':'declined')->exists();
  }
  if($row->kind==='cancelled'&&$b->lifecycle_state!=='cancelled')return false;
  if($row->kind==='amended'&&(!in_array($b->lifecycle_state,['confirmed','checked_in'],true)||$b->check_in!==$p['checkIn']||$b->check_out!==$p['checkOut']))return false;
  [$q,$booking,$time,$fields]=$this->eventQuery($row->kind);
  $e=$q->where('e.hotel_id',$h->id)->where('e.id',$p['eventId'])->where($booking,$b->id)->first(['e.id',...$fields]);
  return $e!==null&&($row->kind!=='refund_verified'||((int)$e->amount_minor===$p['amountMinor']&&$e->currency===$p['currency']));
 }
}

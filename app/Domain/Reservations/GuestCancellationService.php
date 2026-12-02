<?php
declare(strict_types=1);
namespace App\Domain\Reservations;

use App\Models\Hotel;
use App\Services\PlatformHotelAccess;
use App\Services\Finance\TaxAwareDispositionGuard;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Carbon\CarbonImmutable;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class GuestCancellationService {
 private function enabled(Hotel $h):bool {
  return (bool)config('booking.guest_cancellation_enabled',false)&&app(GuestBookingLookupService::class)->enabled($h);
 }
 private function row(Hotel $h,int $id):?object {
  return DB::table('guest_cancellation_requests')->where('hotel_id',$h->id)->where('reservation_record_id',$id)->first();
 }
 private function actor(Hotel $h):?int {
  $matches=[];
  foreach(explode(',',(string)config('booking.public_actor_map','')) as $entry){
   $parts=explode(':',trim($entry));
   if(count($parts)===2&&$parts[0]===(string)$h->id&&ctype_digit($parts[1]))$matches[]=(int)$parts[1];
  }
  if(count($matches)!==1)return null;
  return DB::table('hotel_memberships as m')->join('users as u','u.id','=','m.user_id')
   ->where('m.hotel_id',$h->id)->where('m.user_id',$matches[0])->where('m.role','admin')->where('m.is_active',true)
   ->where('u.is_active',true)->exists()?$matches[0]:null;
 }
 private function terms(Hotel $h,object $b):array {
  $q=json_decode((string)$b->quote_snapshot,true)['quote']??[];
  $p=$q['ratePolicy']??[];$days=$p['freeCancelDays']??null;$kind=$p['lateCancelKind']??null;$value=$p['lateCancelValue']??null;
  $total=$q['roomTotalMinor']??null;$first=$q['nights'][0]['totalMinor']??null;
  $valid=is_int($days)&&$days>=0&&$days<=365&&is_int($total)&&$total>0&&$total<=1000000000000
   &&is_int($first)&&$first>0&&$first<=$total&&is_int($value)&&$value>=0
   &&in_array($kind,['none','fixed','percent','first_night','full'],true)
   &&($kind!=='percent'||$value<=10000)
   &&($q['currency']??null)==='PHP'&&($q['checkIn']??null)===$b->check_in&&($q['checkOut']??null)===$b->check_out;
  $today=now($h->timezone?:'Asia/Manila')->toDateString();
  $cutoff=$valid?CarbonImmutable::parse($b->check_in,$h->timezone?:'Asia/Manila')->subDays(max(1,$days))->toDateString():null;
  $free=$valid&&$today<=$cutoff;
  $fee=!$valid?null:($free?0:match($kind){
    'none'=>0,'fixed'=>min($total,$value),'first_night'=>$first,'full'=>$total,
    'percent'=>intdiv($total,10000)*$value+intdiv(($total%10000)*$value+5000,10000)
  });
  return ['valid'=>$valid,'quote'=>$q,'today'=>$today,'cutoff'=>$cutoff,'free'=>$free,'fee'=>$fee,'currency'=>$valid?'PHP':null];
 }
 private function clean(Hotel $h,object $b,array $terms):bool {
  if(!$terms['free']||($terms['quote']['advanceMinor']??null)!==0||($terms['quote']['paymentChoice']??null)!=='hotel'||$this->actor($h)===null)return false;
  $record=DB::table('reservation_records')->where('hotel_id',$h->id)->where('id',$b->id)->first();
  if($record===null||$record->assigned_room_id!==null)return false;
  $folio=DB::table('reservation_folios')->where('hotel_id',$h->id)->where('reservation_record_id',$b->id)->first();
  if($folio===null||$folio->currency!=='PHP')return false;
  foreach(['folio_payment_records','folio_adjustments','financial_folio_night_assessments','reservation_pricing_revisions','folio_settlement_allocations','folio_refund_requests','folio_settlement_verifications','folio_settlement_signoffs'] as $table)
   if(DB::table($table)->where('hotel_id',$h->id)->where('folio_id',$folio->id)->exists())return false;
  $contact=DB::table('guest_booking_lookup_contacts')->where('hotel_id',$h->id)->where('reservation_record_id',$b->id)->first();
  if($contact===null)return false;
  if(DB::table('online_booking_live_receipts')->where('hotel_id',$h->id)->where('hold_id',$contact->hold_id)->exists()
   ||DB::table('online_booking_payments')->where('hotel_id',$h->id)->where('hold_id',$contact->hold_id)->exists())return false;
  $clock=DB::table('financial_business_clocks')->where('hotel_id',$h->id)->first();
  if($clock===null||$clock->status!=='open'||$clock->business_date!==$terms['today']
   ||DB::table('financial_day_closes')->where('hotel_id',$h->id)->where('business_date',$clock->business_date)->exists()
   ||DB::table('financial_accounting_periods')->where('hotel_id',$h->id)->where('status','open')->whereDate('starts_on','<=',$clock->business_date)->whereDate('ends_on','>=',$clock->business_date)->count()!==1)return false;
  try{
   $guard=app(TaxAwareDispositionGuard::class);
   if(!$guard->applies($folio))return false;
   $guard->assertUnpaidCancellation($folio);
   $summary=app(FolioAccountingService::class)->summaryFor($folio);
   return $summary['roomSubtotalMinor']===$terms['quote']['roomTotalMinor']&&$summary['netRecordedChargesMinor']===$summary['roomSubtotalMinor'];
  }catch(HttpException){return false;}
 }
 public function preview(Hotel $h,object $b):array {
  $terms=$this->terms($h,$b);
  $policy=app(OnlineBookingPolicyService::class)->current($h);
  $mode=$policy['cancellationMode'];$existing=$this->row($h,(int)$b->id);
  $available=$this->enabled($h)&&in_array($mode,['request','within_free_window'],true)
   &&$b->lifecycle_state==='confirmed'&&$terms['today']<$b->check_in&&$existing===null;
  $auto=$available&&$mode==='within_free_window'&&$this->clean($h,$b,$terms);
  $action=$available?($auto?'cancel_now':'request_review'):'contact_hotel';
  $data=['selfServiceAvailable'=>$available,'contactHotel'=>!$available,'action'=>$action,
   'freeCancellationThrough'=>$terms['cutoff'],'withinFreeWindow'=>$terms['free'],'estimatedFeeMinor'=>$terms['fee'],
   'currency'=>$terms['currency'],'feeEstimateBasis'=>$terms['valid']?'original_gross_room_quote':null,'feeFinal'=>false,'refundAutomatic'=>false,
   'requestStatus'=>$existing?->status,'bookingStatus'=>$b->lifecycle_state];
  $data['previewVersion']=hash_hmac('sha256',json_encode([$h->id,$b->id,$b->check_in,$b->check_out,$terms['today'],$policy['revision'],$data],JSON_THROW_ON_ERROR),(string)config('app.key'));
  return $data;
 }
 public function submit(Hotel $h,object $b,string $version):array {
  abort_unless(DB::transactionLevel()>0,500);
  abort_unless($this->enabled($h),404);
  PlatformHotelAccess::requireWritable($h);
  $old=$this->row($h,(int)$b->id);
  if($old!==null){
   abort_unless(hash_equals($old->preview_version,$version),409,'A cancellation request already exists. Contact the hotel.');
   return $this->publicResult($old,$b->lifecycle_state);
  }
  $preview=$this->preview($h,$b);
  abort_unless($preview['selfServiceAvailable']&&hash_equals($preview['previewVersion'],$version),409,'Cancellation options changed. Review again.');
  $id=(string)Str::uuid();$auto=$preview['action']==='cancel_now';
  $actor=$auto?$this->actor($h):null;
  if($auto){
   abort_unless($actor!==null,409,'Cancellation requires staff review.');
   app(FolioAccountingService::class)->cancelUnpaidPriced($h,(int)$b->id,$actor);
  }
  DB::table('guest_cancellation_requests')->insert(['id'=>$id,'hotel_id'=>$h->id,'reservation_record_id'=>$b->id,
   'status'=>$auto?'completed':'pending','preview_version'=>$version,'currency'=>$preview['currency'],
   'estimated_fee_minor'=>$preview['estimatedFeeMinor'],'requested_check_in'=>$b->check_in,'requested_check_out'=>$b->check_out,
   'free_window'=>$preview['withinFreeWindow'],'resolved_by'=>$actor,'resolved_at'=>$auto?now():null,
   'resolution_note'=>$auto?'Guest verified free unpaid cancellation':null,'created_at'=>now(),'updated_at'=>now()]);
  if(!$auto)app(GuestLifecycleEmailService::class)->cancellationRequest($h,(int)$b->id,$id,'pending');
  return $this->publicResult($this->row($h,(int)$b->id),$auto?'cancelled':$b->lifecycle_state);
 }
 private function publicResult(object $r,string $state):array {
  return ['status'=>$r->status,'bookingStatus'=>$state,'estimatedFeeMinor'=>$r->estimated_fee_minor===null?null:(int)$r->estimated_fee_minor,
   'currency'=>$r->currency,'refundIssued'=>false,'feeFinal'=>false];
 }
 private function staffRow(object $r):array {
  return [...$this->publicResult($r,$r->lifecycle_state),'id'=>$r->id,'bookingId'=>(string)$r->reservation_record_id,
   'reference'=>$r->reference,'checkIn'=>$r->requested_check_in,'checkOut'=>$r->requested_check_out,
   'freeWindow'=>(bool)$r->free_window,'createdAt'=>(string)$r->created_at,'resolutionNote'=>$r->resolution_note];
 }
 private function staffQuery(Hotel $h){
  return DB::table('guest_cancellation_requests as r')->join('reservation_records as b',function($j){
   $j->on('b.id','=','r.reservation_record_id')->on('b.hotel_id','=','r.hotel_id');
  })->where('r.hotel_id',$h->id)->select('r.*','b.reference','b.lifecycle_state');
 }
 public function index(Hotel $h):array {
  return ['hotelId'=>(string)$h->id,'enabled'=>$this->enabled($h),'requests'=>$this->staffQuery($h)
   ->orderByRaw("CASE WHEN r.status = 'pending' THEN 0 ELSE 1 END")->orderByDesc('r.created_at')->limit(100)->get()->map(fn($r)=>$this->staffRow($r))->all()];
 }
 public function resolve(Hotel $h,string $id,int $actor,string $decision,string $note):array {
  return DB::transaction(function()use($h,$id,$actor,$decision,$note){
   $h=PlatformHotelAccess::lock((int)$h->id);PlatformHotelAccess::requireWritable($h);
   $r=$this->staffQuery($h)->where('r.id',$id)->firstOrFail();
   if($r->status===$decision)return $this->staffRow($r);
   abort_unless($r->status==='pending',409,'Request already resolved.');
   // This closes the request only. Actual paid cancellation/refund stays in the existing reviewed booking/finance workflow.
   abort_unless($decision==='completed'?$r->lifecycle_state==='cancelled':$r->lifecycle_state!=='cancelled',409,'Resolve the actual booking first, or decline an uncancelled request.');
   DB::table('guest_cancellation_requests')->where('id',$id)->update(['status'=>$decision,'resolved_by'=>$actor,'resolution_note'=>trim($note),'resolved_at'=>now(),'updated_at'=>now()]);
   if($decision==='declined')app(GuestLifecycleEmailService::class)->cancellationRequest($h,(int)$r->reservation_record_id,$id,'declined');
   return $this->staffRow($this->staffQuery($h)->where('r.id',$id)->firstOrFail());
  },3);
 }
}

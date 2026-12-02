<?php
declare(strict_types=1);
namespace App\Domain\Reservations;

use App\Mail\GuestBookingConfirmation;
use App\Models\Hotel;
use App\Services\PlatformHotelAccess;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

final class GuestConfirmationEmailService {
    private const WAITING=['queued','retry'];
    public function settings(Hotel $hotel):array {
        $r=DB::table('online_booking_notification_settings')->where('hotel_id',$hotel->id)->first();
        return ['hotelId'=>(string)$hotel->id,'revision'=>(int)($r?->revision??0),
            'confirmationEmailEnabled'=>(bool)($r?->confirmation_email_enabled??false),'lifecycleEmailEnabled'=>(bool)($r?->lifecycle_email_enabled??false),
            'arrivalInstructions'=>$r?->arrival_instructions??'',
            'deliveryEnabled'=>$this->allowed((int)$hotel->id),'transportReady'=>$this->transportReady(),
            'guestLookupEnabled'=>app(GuestBookingLookupService::class)->enabled($hotel)];
    }
    public function allowed(int $id):bool {
        if(!config('booking.guest_email_delivery_enabled',false))return false;
        $ids=array_map('trim',explode(',',(string)config('booking.guest_email_hotel_ids','')));
        return array_filter($ids,fn($v)=>!preg_match('/^[1-9][0-9]*$/D',$v))===[]
            &&count(array_unique($ids))===count($ids)&&in_array((string)$id,$ids,true);
    }
    public function transportReady():bool {
        $name=config('mail.default');
        if($name==='array'&&app()->environment('testing'))return true;
        return $name==='smtp'&&filter_var(config('mail.from.address'),FILTER_VALIDATE_EMAIL)!==false
            &&!str_ends_with(strtolower((string)config('mail.from.address')),'.test')
            &&is_string(config('mail.mailers.smtp.host'))&&trim(config('mail.mailers.smtp.host'))!=='';
    }
    public function save(Hotel $hotel,int $actor,array $data):array {
        return DB::transaction(function()use($hotel,$actor,$data){
            $hotel=PlatformHotelAccess::lock((int)$hotel->id);PlatformHotelAccess::requireWritable($hotel);
            $old=$this->settings($hotel);
            abort_unless($old['revision']===(int)$data['revision'],409,'Notification settings changed. Reload before saving.');
            $fields=['confirmation_email_enabled'=>(bool)$data['confirmationEmailEnabled'],
                'lifecycle_email_enabled'=>(bool)($data['lifecycleEmailEnabled']??$old['lifecycleEmailEnabled']),
                'arrival_instructions'=>trim((string)($data['arrivalInstructions']??'')),'revision'=>$old['revision']+1,'updated_by'=>$actor,'updated_at'=>now()];
            if($fields['lifecycle_email_enabled']!==$old['lifecycleEmailEnabled'])$fields['lifecycle_enabled_at']=$fields['lifecycle_email_enabled']?now():null;
            if($old['revision']===0)DB::table('online_booking_notification_settings')->insert(['hotel_id'=>$hotel->id,...$fields,'created_at'=>now()]);
            else DB::table('online_booking_notification_settings')->where('hotel_id',$hotel->id)->update($fields);
            if(!$fields['confirmation_email_enabled'])DB::table('guest_confirmation_emails')->where('hotel_id',$hotel->id)->whereIn('status',self::WAITING)
                ->update(['status'=>'suppressed','payload_encrypted'=>null,'next_attempt_at'=>null,'outcome'=>'hotel_disabled','updated_at'=>now()]);
            if(!$fields['lifecycle_email_enabled'])DB::table('guest_lifecycle_emails')->where('hotel_id',$hotel->id)->whereIn('status',self::WAITING)->update(['status'=>'suppressed','payload_encrypted'=>null,'next_attempt_at'=>null,'outcome'=>'hotel_disabled','updated_at'=>now()]);
            DB::table('catalog_audit_logs')->insert(['hotel_id'=>$hotel->id,'actor_id'=>$actor,'subject_type'=>'hotel','subject_id'=>$hotel->id,
                'changes_before'=>json_encode(['guestEmailRevision'=>$old['revision'],'confirmationEmailEnabled'=>$old['confirmationEmailEnabled'],'lifecycleEmailEnabled'=>$old['lifecycleEmailEnabled']],JSON_THROW_ON_ERROR),
                'changes_after'=>json_encode(['guestEmailRevision'=>$fields['revision'],'confirmationEmailEnabled'=>$fields['confirmation_email_enabled'],'lifecycleEmailEnabled'=>$fields['lifecycle_email_enabled']],JSON_THROW_ON_ERROR),'created_at'=>now()]);
            return $this->settings($hotel);
        },3);
    }
    public function enqueue(Hotel $hotel,object $hold,int $bookingId,string $email,array $quote):void {
        abort_unless(DB::transactionLevel()>0,500,'Confirmation outbox requires booking transaction.');
        $settings=$this->settings($hotel);
        if(!$settings['confirmationEmailEnabled'])return;
        $booking=DB::table('reservation_records')->where('hotel_id',$hotel->id)->where('id',$bookingId)
            ->where('booking_source','website')->where('lifecycle_state','confirmed')->firstOrFail();
        $profile=DB::table('hotel_public_profiles')->where('hotel_id',$hotel->id)->first();
        $valid=filter_var($email,FILTER_VALIDATE_EMAIL)!==false&&strlen($email)<=255;
        $snapshot=['email'=>$email,'hotelName'=>$profile?->public_name?:$hotel->name,'address'=>$profile?->address??'',
            'contactEmail'=>$profile?->contact_email??'','contactPhone'=>$profile?->contact_phone??'',
            'checkInTime'=>$profile?->check_in_time??'14:00','checkOutTime'=>$profile?->check_out_time??'12:00',
            'reference'=>$booking->reference,'guestId'=>(string)$booking->guest_id,'roomType'=>$quote['roomName'],'roomTypeId'=>(string)$hold->room_type_id,
            'checkIn'=>$hold->check_in,'checkOut'=>$hold->check_out,'adults'=>$quote['adults'],'children'=>$quote['children'],
            'currency'=>$quote['currency'],'roomTotalMinor'=>$quote['roomTotalMinor'],'advanceMinor'=>$quote['advanceMinor'],
            'remainingRoomMinor'=>$quote['remainingRoomMinor'],'securityDepositMinor'=>$quote['securityDepositMinor'],
            'dueAtHotelMinor'=>$quote['dueAtHotelMinor'],'instructions'=>$settings['arrivalInstructions']];
        // Only the actual confirmed request's submitted address; no existing guest lookup or public bearer secret.
        DB::table('guest_confirmation_emails')->insert(['id'=>(string)Str::uuid(),'hotel_id'=>$hotel->id,
            'reservation_record_id'=>$bookingId,'hold_id'=>$hold->id,'reference'=>$booking->reference,
            'payload_encrypted'=>$valid?Crypt::encryptString(json_encode($snapshot,JSON_THROW_ON_ERROR)):null,
            'status'=>$valid?'queued':'suppressed','outcome'=>$valid?null:'invalid_recipient','next_attempt_at'=>$valid?now():null,
            'expires_at'=>now()->addDay(),'created_at'=>now(),'updated_at'=>now()]);
    }
    private function terminal(string $id,string $status,string $outcome,string $table):void {
        DB::table($table)->where('id',$id)->update(['status'=>$status,'outcome'=>$outcome,
            'payload_encrypted'=>null,'next_attempt_at'=>null,'updated_at'=>now(),...($status==='submitted'?['submitted_at'=>now()]:[])]);
    }
    public function sweep():int {
        app(GuestLifecycleEmailService::class)->discover();
        return $this->sweepQueue('guest_confirmation_emails')+$this->sweepQueue('guest_lifecycle_emails');
    }
    private function sweepQueue(string $table):int {
        $lifecycle=$table==='guest_lifecycle_emails';
        // A crashed worker could have already transmitted the message; never re-send automatically.
        DB::table($table)->where('status','sending')->where('attempted_at','<=',now()->subMinutes(10))
            ->update(['status'=>'uncertain','outcome'=>'worker_interrupted','payload_encrypted'=>null,'next_attempt_at'=>null,'updated_at'=>now()]);
        DB::table($table)->whereIn('status',self::WAITING)->where('expires_at','<=',now())
            ->update(['status'=>'expired','outcome'=>'delivery_window_elapsed','payload_encrypted'=>null,'next_attempt_at'=>null,'updated_at'=>now()]);
        if(!config('booking.guest_email_delivery_enabled',false))return 0;
        $count=0;
        $ids=DB::table($table)->whereIn('status',self::WAITING)->where('next_attempt_at','<=',now())
            ->orderBy('next_attempt_at')->limit(20)->get(['id','hotel_id']);
        foreach($ids as $id){
            $payload=DB::transaction(function()use($id,$table,$lifecycle){
                $hotel=PlatformHotelAccess::lock((int)$id->hotel_id);
                $row=DB::table($table)->where('id',$id->id)->where('hotel_id',$hotel->id)->lockForUpdate()->first();
                if($row===null||!in_array($row->status,self::WAITING,true)||$row->next_attempt_at>now()->toDateTimeString())return null;
                if(!$this->settings($hotel)[$lifecycle?'lifecycleEmailEnabled':'confirmationEmailEnabled']||PlatformHotelAccess::state($hotel)==='suspended'){
                    $this->terminal($row->id,'suppressed','hotel_disabled_or_suspended',$table);return null;
                }
                if(!$this->allowed((int)$hotel->id)||!$this->transportReady()){
                    $attempts=(int)$row->attempts+1;
                    if($attempts>=8){$this->terminal($row->id,'suppressed','delivery_configuration_unavailable',$table);return null;}
                    DB::table($table)->where('id',$row->id)->update(['status'=>'retry','attempts'=>$attempts,'outcome'=>'delivery_configuration_unavailable',
                        'next_attempt_at'=>now()->addMinutes(min(60,2**$attempts)),'updated_at'=>now()]);return null;
                }
                if(CarbonImmutable::parse($row->expires_at,config('app.timezone','UTC'))->isPast()){$this->terminal($row->id,'expired','delivery_window_elapsed',$table);return null;}
                try{$p=json_decode(Crypt::decryptString($row->payload_encrypted),true,512,JSON_THROW_ON_ERROR);}
                catch(\Throwable){$this->terminal($row->id,'suppressed','snapshot_unavailable',$table);return null;}
                if($lifecycle){
                    if(!app(GuestLifecycleEmailService::class)->stillCurrent($hotel,$row,$p)){
                        $this->terminal($row->id,'suppressed','event_or_recipient_changed',$table);return null;
                    }
                }else{
                $b=DB::table('reservation_records')->where('hotel_id',$hotel->id)->where('id',$row->reservation_record_id)->first();
                $recipient=$b===null?null:DB::table('guests')->where('hotel_id',$hotel->id)->where('id',$b->guest_id)->value('email');
                if($b===null||$recipient!==$p['email']||(isset($p['guestId'])&&(string)$b->guest_id!==$p['guestId'])||$b->lifecycle_state!=='confirmed'||$b->reference!==$p['reference']||$b->check_in!==$p['checkIn']
                    ||$b->check_out!==$p['checkOut']||(string)$b->room_type_id!==$p['roomTypeId']){
                    $this->terminal($row->id,'suppressed','booking_changed',$table);return null;
                }
                }
                DB::table($table)->where('id',$row->id)->update(['status'=>'sending','attempts'=>(int)$row->attempts+1,
                    'attempted_at'=>now(),'next_attempt_at'=>null,'outcome'=>null,'updated_at'=>now()]);
                return $p;
            },3);
            if($payload===null)continue;
            $count++;
            // No transaction held across SMTP. A durable claim prevents concurrent delivery.
            try{
                $sent=Mail::to($payload['email'])->send($lifecycle?new \App\Mail\GuestBookingLifecycle($payload):new GuestBookingConfirmation($payload));
                $status=$sent===null?'uncertain':'submitted';$outcome=$sent===null?'transport_result_unconfirmed':'accepted_by_transport';
            }catch(\Throwable){$status='uncertain';$outcome='transport_result_unconfirmed';}
            // Conditional completion: never overwrite a worker-interruption decision.
            DB::table($table)->where('id',$id->id)->where('status','sending')
                ->update(['status'=>$status,'outcome'=>$outcome,'payload_encrypted'=>null,'updated_at'=>now(),
                    ...($status==='submitted'?['submitted_at'=>now()]:[])]);
        }
        return $count;
    }
    public function index(Hotel $hotel):array {
        $rows=[];
        foreach(['guest_confirmation_emails','guest_lifecycle_emails'] as $table){
            foreach(DB::table($table)->where('hotel_id',$hotel->id)->orderByDesc('created_at')->orderByDesc('id')->limit(100)->get() as $r){
                $rows[]=['id'=>$r->id,'bookingId'=>$r->reservation_record_id===null?null:(string)$r->reservation_record_id,
                    'reference'=>$r->reference,'kind'=>$r->kind??'confirmation','status'=>$r->status,
                    'attempts'=>(int)$r->attempts,'outcome'=>$r->outcome,'createdAt'=>(string)$r->created_at,
                    'submittedAt'=>$r->submitted_at===null?null:(string)$r->submitted_at];
            }
        }
        usort($rows,fn($a,$b)=>strcmp($b['createdAt'],$a['createdAt'])?:strcmp($b['id'],$a['id']));
        return ['settings'=>$this->settings($hotel),'deliveries'=>array_slice($rows,0,100)];
    }
}

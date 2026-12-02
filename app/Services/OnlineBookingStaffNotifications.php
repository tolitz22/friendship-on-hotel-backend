<?php
declare(strict_types=1);
namespace App\Services;
use App\Domain\Reservations\OnlineBookingPolicyService;
use App\Models\Hotel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
final class OnlineBookingStaffNotifications {
    public function enabled(Hotel $hotel):bool {
        return PlatformHotelAccess::state($hotel)!=='suspended'
            &&(bool)app(OnlineBookingPolicyService::class)->current($hotel)['notifyStaff'];
    }
    private function query(Hotel $hotel) {
        return DB::table('online_booking_requests as r')->join('online_booking_holds as h',function($j){
            $j->on('h.id','=','r.hold_id')->on('h.hotel_id','=','r.hotel_id');
        })->where('r.hotel_id',$hotel->id)->where('r.status','pending')->where('h.status','held')
          ->where('h.expires_at','>',now())->where('r.created_at','>=',now()->subDay())
          ->select('r.hold_id','h.check_in','h.expires_at')->orderBy('h.expires_at')->orderBy('r.hold_id');
    }
    private function item(object $r):array {
        return ['id'=>'website_booking_request:'.$r->hold_id,'kind'=>'website_booking_request','requestId'=>$r->hold_id,
            'target'=>'settings','reference'=>'Website request','date'=>$r->check_in];
    }
    public function all(Hotel $hotel,?int $limit=null):iterable {
        if(!$this->enabled($hotel))return;
        $q=$this->query($hotel);
        foreach($limit===null?$q->lazy(200):$q->limit($limit)->get() as $r)yield $this->item($r);
    }
    public function current(Hotel $hotel,string $id):?array {
        $prefix='website_booking_request:';
        if(!str_starts_with($id,$prefix)||!Str::isUuid(substr($id,strlen($prefix)))||!$this->enabled($hotel))return null;
        $r=$this->query($hotel)->where('r.hold_id',substr($id,strlen($prefix)))->first();
        return $r===null?null:$this->item($r);
    }
    public function summary(Hotel $hotel):array {
        // Operational workload remains visible even when staff alerts are disabled.
        $q=$this->query($hotel);
        $first=(clone $q)->first();
        return ['hotelId'=>(string)$hotel->id,'pendingCount'=>(int)(clone $q)->reorder()->count(),
            'firstRequestId'=>$first?->hold_id,'notificationsEnabled'=>$this->enabled($hotel)];
    }
}

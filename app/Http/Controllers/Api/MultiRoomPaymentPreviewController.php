<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\Reservations\PublicBookingCatalogService;
use App\Domain\Reservations\StayPeriod;
use App\Domain\Reservations\WebsiteInventoryService;
use App\Models\Hotel;
use App\Services\Finance\MultiRoomGatewayAccountingPlan;
use App\Services\PlatformHotelAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final class MultiRoomPaymentPreviewController
{
    public function __invoke(Request $request, Hotel $hotel, PublicBookingCatalogService $catalog, WebsiteInventoryService $inventory): JsonResponse
    {
        $input = $request->validate([
            'checkIn'=>['required','date_format:Y-m-d'], 'checkOut'=>['required','date_format:Y-m-d','after:checkIn'],
            'rooms'=>['required','array','list','min:2','max:4'],
            'rooms.*'=>['required','array:roomTypeId,adults,children'],
            'rooms.*.roomTypeId'=>['required','integer','min:1'],
            'rooms.*.adults'=>['required','integer','min:1','max:65535'],
            'rooms.*.children'=>['required','integer','min:0','max:65535'],
            'simulatedFeeMinor'=>['required','integer','min:0','max:100000000'],
            'refunds'=>['sometimes','array','list','max:4'],
            'refunds.*'=>['required','array:position,refundMinor,previousRefundMinor,appliedMinor'],
            'refunds.*.position'=>['required','integer','min:1','max:4','distinct'],
            'refunds.*.refundMinor'=>['required','integer','min:1','max:100000000'],
            'refunds.*.previousRefundMinor'=>['required','integer','min:0','max:100000000'],
            'refunds.*.appliedMinor'=>['required','integer','min:0','max:100000000'],
            'simulatedRefundFeeMinor'=>['sometimes','integer','min:0','max:100000000'],
        ]);
        $result = $this->calculate($hotel, $input, $catalog, $inventory);
        return response()->json(['data'=>$result])->header('Cache-Control','private, no-store');
    }

    /** Shared server-derived proposal for preview and sandbox evidence preparation. */
    public function calculate(Hotel $hotel, array $input, PublicBookingCatalogService $catalog, WebsiteInventoryService $inventory): array
    {
        return DB::transaction(function () use ($hotel, $input, $catalog, $inventory): array {
            $hotel = PlatformHotelAccess::lock((int)$hotel->id);
            PlatformHotelAccess::requireNewBooking($hotel);
            $stay = new StayPeriod($input['checkIn'], $input['checkOut']);
            abort_unless($stay->nights() <= 31, 422, 'Choose at most 31 nights.');
            $counts = array_count_values(array_map(fn($r)=>(int)$r['roomTypeId'], $input['rooms']));
            ksort($counts, SORT_NUMERIC);
            foreach ($counts as $type => $quantity) {
                DB::table('room_types')->where('hotel_id',$hotel->id)->where('id',$type)->lockForUpdate()->firstOrFail();
                $days = $inventory->calendar($hotel,(int)$type,$stay->arrival,
                    \Carbon\CarbonImmutable::parse($stay->departure)->subDay()->toDateString())['days'];
                abort_unless(collect($days)->every(fn($d)=>$d['websiteRemaining'] >= $quantity),409,'Not enough online inventory for every room.');
            }
            $quotes = [];
            foreach ($input['rooms'] as $room) {
                $quotes[] = $catalog->quote($hotel,[...$room,'checkIn'=>$stay->arrival,'checkOut'=>$stay->departure,'paymentChoice'=>'online'],true);
            }
            try {
                $plan = MultiRoomGatewayAccountingPlan::build($quotes,(int)$input['simulatedFeeMinor']);
                $refunds = array_map(fn($r)=>array_map('intval',$r),$input['refunds']??[]);
                $refund = $refunds === [] ? null : MultiRoomGatewayAccountingPlan::refund($plan,$refunds,(int)($input['simulatedRefundFeeMinor']??0));
            } catch (InvalidArgumentException $e) {
                throw ValidationException::withMessages(['payment'=>[$e->getMessage()]]);
            }
            return ['hotelId'=>(string)$hotel->id,'checkIn'=>$stay->arrival,'checkOut'=>$stay->departure,
                'rooms'=>array_map(fn($q)=>array_intersect_key($q,array_flip(['roomTypeId','roomName','adults','children','roomTotalMinor','advanceMinor','securityDepositMinor','taxMinor'])),$quotes),
                'plan'=>$plan,'refund'=>$refund,'previewOnly'=>true,'paymentEnabled'=>false,'inventoryHeld'=>false,
                'providerVerified'=>false,'journalPosted'=>false,
                'blockers'=>['multi_room_provider_receipt_linkage','multi_room_deposit_application','multi_room_refund_dispute_payout_reconciliation']];
        },3);
    }
}

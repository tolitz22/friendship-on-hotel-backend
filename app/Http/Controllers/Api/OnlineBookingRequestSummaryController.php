<?php
declare(strict_types=1);
namespace App\Http\Controllers\Api;
use App\Models\Hotel;
use App\Services\OnlineBookingStaffNotifications;
use Illuminate\Http\JsonResponse;
final class OnlineBookingRequestSummaryController {
 public function __invoke(Hotel $hotel,OnlineBookingStaffNotifications $s):JsonResponse {
    return response()->json(['data'=>$s->summary($hotel)])->header('Cache-Control','private, no-store');
 }
}

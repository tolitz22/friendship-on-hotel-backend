<?php
declare(strict_types=1);
namespace App\Http\Controllers\Api;
use App\Models\Hotel;
use App\Services\Finance\LiveBookingRefundService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
final class LiveBookingRefundController {
    public function post(Request $request,Hotel $hotel,string $exception,LiveBookingRefundService $service):JsonResponse {
        $d=$request->validate(['note'=>['required','string','min:10','max:500','regex:/\S/u'],'accountingReviewed'=>['required','accepted']]);
        return response()->json(['data'=>$service->post($hotel,(int)$request->user()->id,$exception,$d['note'])])->header('Cache-Control','private, no-store');
    }
    public function cancel(Request $request,Hotel $hotel,string $exception,LiveBookingRefundService $service):JsonResponse {
        $d=$request->validate(['note'=>['required','string','min:10','max:500','regex:/\S/u'],'cancellationReviewed'=>['required','accepted']]);
        return response()->json(['data'=>$service->cancel($hotel,(int)$request->user()->id,$exception,$d['note'])])->header('Cache-Control','private, no-store');
    }
}

<?php
declare(strict_types=1);
namespace App\Http\Controllers\Api;
use App\Models\Hotel;
use App\Services\Finance\LiveGatewayChargebackService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
final class LiveGatewayChargebackController {
    public function post(Request $request,Hotel $hotel,string $exception,LiveGatewayChargebackService $service):JsonResponse {
        $d=$request->validate(['decisionReference'=>['required','string','min:6','max:160','regex:/\S/u'],
            'decisionSha256'=>['required','string','regex:/^[a-f0-9]{64}$/D'],'decisionDate'=>['required','date_format:Y-m-d'],
            'note'=>['required','string','min:10','max:500','regex:/\S/u'],'finalLossReviewed'=>['required','accepted'],'historicalCorrectionReviewed'=>['sometimes','boolean'],'historicalReason'=>['nullable','string','min:20','max:500']]);
        return response()->json(['data'=>$service->post($hotel,(int)$request->user()->id,$exception,$d)])->header('Cache-Control','private, no-store');
    }
}

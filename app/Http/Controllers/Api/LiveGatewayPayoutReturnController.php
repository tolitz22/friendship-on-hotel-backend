<?php
declare(strict_types=1);
namespace App\Http\Controllers\Api;
use App\Models\Hotel;
use App\Services\Finance\LiveGatewayPayoutReturnService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
final class LiveGatewayPayoutReturnController {
    public function prepare(Request $request,Hotel $hotel,string $payout,LiveGatewayPayoutReturnService $service):JsonResponse {
        $d=$request->validate(['bankAmountMinor'=>['required','integer','min:1','max:100000000000'],'bankReturnDate'=>['required','date_format:Y-m-d'],
            'bankReference'=>['required','string','min:6','max:160','regex:/\S/u'],'statementReference'=>['required','string','min:6','max:160','regex:/\S/u'],
            'statementSha256'=>['required','string','regex:/^[a-f0-9]{64}$/D'],'bankEvidenceReviewed'=>['required','accepted']]);
        return response()->json(['data'=>$service->prepare($hotel,(int)$request->user()->id,$payout,$d)])->header('Cache-Control','private, no-store');
    }
    public function review(Request $request,Hotel $hotel,string $payout,LiveGatewayPayoutReturnService $service):JsonResponse {
        $d=$request->validate(['note'=>['required','string','min:10','max:500','regex:/\S/u'],'bankEvidenceReviewed'=>['required','accepted']]);
        return response()->json(['data'=>$service->review($hotel,(int)$request->user()->id,$payout,$d['note'])])->header('Cache-Control','private, no-store');
    }
}

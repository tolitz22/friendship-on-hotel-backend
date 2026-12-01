<?php
declare(strict_types=1);
namespace App\Http\Controllers\Api;
use App\Models\Hotel;
use App\Services\Finance\LiveDisputeRecoveryService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
final class LiveDisputeRecoveryController {
    public function prepare(Request $request,Hotel $hotel,string $exception,LiveDisputeRecoveryService $service):JsonResponse {
        $d=$request->validate(['payoutId'=>['required','string','max:120','regex:/^po_[A-Za-z0-9]+$/D'],
            'adjustmentId'=>['required','string','max:120','regex:/^adj_[A-Za-z0-9]+$/D'],
            'bankAmountMinor'=>['required','integer','min:1','max:100000000000'],'bankDate'=>['required','date_format:Y-m-d'],
            'bankReference'=>['required','string','min:6','max:160','regex:/\S/u'],
            'statementReference'=>['required','string','min:6','max:160','regex:/\S/u'],'statementSha256'=>['required','string','regex:/^[a-f0-9]{64}$/D'],
            'decisionReference'=>['required','string','min:6','max:160','regex:/\S/u'],'decisionSha256'=>['required','string','regex:/^[a-f0-9]{64}$/D'],
            'recoveryEvidenceReviewed'=>['required','accepted']]);
        return response()->json(['data'=>$service->prepare($hotel,(int)$request->user()->id,$exception,$d)])->header('Cache-Control','private, no-store');
    }
    public function review(Request $request,Hotel $hotel,string $exception,LiveDisputeRecoveryService $service):JsonResponse {
        $d=$request->validate(['note'=>['required','string','min:20','max:500','regex:/\S/u'],'recoveryEvidenceReviewed'=>['required','accepted']]);
        return response()->json(['data'=>$service->review($hotel,(int)$request->user()->id,$exception,$d['note'])])->header('Cache-Control','private, no-store');
    }
}

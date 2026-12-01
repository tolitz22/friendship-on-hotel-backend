<?php
declare(strict_types=1);
namespace App\Http\Controllers\Api;
use App\Models\Hotel;
use App\Services\Finance\RecoveryDispositionService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
final class RecoveryDispositionController {
    public function prepare(Request $r,Hotel $hotel,string $exception,RecoveryDispositionService $s):JsonResponse{
        $d=$r->validate(['bankAmountMinor'=>['required','integer','min:1','max:100000000000'],'bankDate'=>['required','date_format:Y-m-d'],
            'bankReference'=>['required','string','min:6','max:160'],'statementReference'=>['required','string','min:6','max:160'],
            'statementSha256'=>['required','string','regex:/^[a-f0-9]{64}$/D'],'recipientEvidenceReference'=>['required','string','min:6','max:160'],
            'recipientEvidenceSha256'=>['required','string','regex:/^[a-f0-9]{64}$/D'],'actualDisbursementReviewed'=>['required','accepted']]);
        return response()->json(['data'=>$s->prepare($hotel,(int)$r->user()->id,$exception,$d)])->header('Cache-Control','private, no-store');
    }
    public function review(Request $r,Hotel $hotel,string $exception,RecoveryDispositionService $s):JsonResponse{
        $d=$r->validate(['note'=>['required','string','min:20','max:500'],'actualDisbursementReviewed'=>['required','accepted']]);
        return response()->json(['data'=>$s->review($hotel,(int)$r->user()->id,$exception,$d['note'])])->header('Cache-Control','private, no-store');
    }
}

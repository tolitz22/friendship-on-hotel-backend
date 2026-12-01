<?php
declare(strict_types=1);
namespace App\Http\Controllers\Api;
use App\Models\Hotel;
use App\Services\Finance\LiveGatewayPayoutService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
final class LiveGatewayPayoutController
{
    public function __construct(private LiveGatewayPayoutService $service){}
    private function response(array $data):JsonResponse{return response()->json(['data'=>$data])->header('Cache-Control','private, no-store');}
    public function index(Hotel $hotel):JsonResponse{return $this->response($this->service->index($hotel));}
    public function prepare(Request $request,Hotel $hotel):JsonResponse
    {
        $input=$request->validate(['providerPayoutId'=>['required','string','max:120','regex:/^po_[A-Za-z0-9]+$/D'],
            'bankNetMinor'=>['required','integer','min:1','max:100000000000'],'bankDepositDate'=>['required','date_format:Y-m-d'],
            'bankReference'=>['required','string','min:6','max:160','regex:/\S/u'],'statementReference'=>['required','string','min:6','max:160','regex:/\S/u'],
            'statementSha256'=>['required','string','regex:/^[a-f0-9]{64}$/D']]);
        return $this->response($this->service->prepare($hotel,(int)$request->user()->id,$input));
    }
    public function review(Request $request,Hotel $hotel,string $payout):JsonResponse
    {
        $d=$request->validate(['decision'=>['required','in:post,reject'],'note'=>['required','string','min:10','max:500','regex:/\S/u'],'bankEvidenceReviewed'=>['required_if:decision,post','accepted_if:decision,post']]);
        return $this->response($this->service->review($hotel,(int)$request->user()->id,$payout,$d['decision'],$d['note']));
    }
}

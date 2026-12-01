<?php
declare(strict_types=1);
namespace App\Http\Controllers\Api;
use App\Models\Hotel;
use App\Services\Finance\LiveRefundRequestService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
final class LiveRefundRequestController {
    private function response(array $data):JsonResponse{return response()->json(['data'=>$data])->header('Cache-Control','private, no-store');}
    public function index(Hotel $hotel,LiveRefundRequestService $s):JsonResponse{return $this->response($s->index($hotel));}
    public function prepare(Request $r,Hotel $hotel,string $hold,LiveRefundRequestService $s):JsonResponse{
        $d=$r->validate(['reason'=>['required','string','min:20','max:500']]);return $this->response($s->prepare($hotel,(int)$r->user()->id,$hold,$d['reason']));
    }
    public function submit(Request $r,Hotel $hotel,string $hold,LiveRefundRequestService $s):JsonResponse{
        $d=$r->validate(['note'=>['required','string','min:20','max:500'],'refundAuthorized'=>['required','accepted']]);
        return $this->response($s->submit($hotel,(int)$r->user()->id,$hold,$d['note']));
    }
    public function verify(Request $r,Hotel $hotel,string $hold,LiveRefundRequestService $s):JsonResponse{
        $d=$r->validate(['refundId'=>['required','string','max:160','regex:/^ref_[A-Za-z0-9]+$/D']]);return $this->response($s->verify($hotel,$hold,$d['refundId']));
    }
}

<?php
declare(strict_types=1);
namespace App\Http\Controllers\Api;
use App\Models\Hotel;
use App\Services\Finance\LiveGatewayExceptionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
final class LiveGatewayExceptionController
{
    public function __construct(private LiveGatewayExceptionService $service){}
    private function response(array $data):JsonResponse{return response()->json(['data'=>$data])->header('Cache-Control','private, no-store');}
    public function index(Hotel $hotel):JsonResponse{return $this->response($this->service->index($hotel));}
    public function import(Request $request,Hotel $hotel):JsonResponse{
        $d=$request->validate(['payoutId'=>['required','string','max:120','regex:/^po_[A-Za-z0-9]+$/D']]);
        return $this->response($this->service->import($hotel,(int)$request->user()->id,$d['payoutId']));
    }
    public function review(Request $request,Hotel $hotel,string $exception):JsonResponse{
        $d=$request->validate(['note'=>['required','string','min:10','max:500','regex:/\S/u'],'evidenceReviewed'=>['required','accepted']]);
        return $this->response($this->service->review($hotel,(int)$request->user()->id,$exception,$d['note']));
    }
}

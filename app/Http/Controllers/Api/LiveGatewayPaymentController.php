<?php
declare(strict_types=1);
namespace App\Http\Controllers\Api;
use App\Domain\Reservations\LiveGatewayPaymentService;
use App\Models\Hotel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
final class LiveGatewayPaymentController
{
    public function __construct(private LiveGatewayPaymentService $service) {}
    private function response(array $data): JsonResponse { return response()->json(['data'=>$data])->header('Cache-Control','private, no-store'); }
    public function store(Request $request, string $slug): JsonResponse
    {
        $d=$request->validate(['holdId'=>['required','uuid'],'checkoutSecret'=>['required','string','regex:/^[a-f0-9]{64}$/D']]);
        return $this->response($this->service->create($slug,$d['holdId'],$d['checkoutSecret']));
    }
    public function status(Request $request,string $slug,string $hold): JsonResponse
    {
        $d=$request->validate(['checkoutSecret'=>['required','string','regex:/^[a-f0-9]{64}$/D']]);
        return $this->response($this->service->status($slug,$hold,$d['checkoutSecret']));
    }
    public function index(Hotel $hotel): JsonResponse { return $this->response($this->service->index($hotel)); }
    public function reconcile(Hotel $hotel,string $hold): JsonResponse { return $this->response($this->service->reconcile($hotel,$hold,true)); }
}

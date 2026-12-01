<?php
declare(strict_types=1);
namespace App\Http\Controllers\Api;
use App\Domain\Reservations\LiveGatewayWebhookService;
use App\Models\Hotel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
final class LiveGatewayWebhookController {
    public function __construct(private LiveGatewayWebhookService $service){}
    public function receive(Request $request,string $hotelId):JsonResponse {
        return response()->json(['data'=>$this->service->receive($request,(int)$hotelId)],202)->header('Cache-Control','no-store');
    }
    public function index(Hotel $hotel):JsonResponse{return response()->json(['data'=>$this->service->index($hotel)])->header('Cache-Control','private, no-store');}
    public function retry(Hotel $hotel,string $event):JsonResponse{return response()->json(['data'=>$this->service->retry($hotel,$event)])->header('Cache-Control','private, no-store');}
}

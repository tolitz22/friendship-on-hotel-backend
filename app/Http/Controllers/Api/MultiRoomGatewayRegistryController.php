<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\Reservations\MultiRoomGatewayRegistry;
use App\Models\Hotel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class MultiRoomGatewayRegistryController
{
    public function __construct(private MultiRoomGatewayRegistry $registry) {}

    private function response(array $data, int $status=200): JsonResponse
    {
        return response()->json(['data'=>$data],$status)->header('Cache-Control','private, no-store');
    }

    public function index(Hotel $hotel): JsonResponse
    {
        return $this->response($this->registry->index($hotel));
    }

    public function store(Request $request, Hotel $hotel): JsonResponse
    {
        $input=$request->validate([
            'requestKey'=>['required','string','min:16','max:100','regex:/^[A-Za-z0-9_-]+$/D'],
            'checkIn'=>['required','date_format:Y-m-d'],'checkOut'=>['required','date_format:Y-m-d','after:checkIn'],
            'rooms'=>['required','array','list','min:2','max:4'],
            'rooms.*'=>['required','array:roomTypeId,adults,children'],
            'rooms.*.roomTypeId'=>['required','integer','min:1'],
            'rooms.*.adults'=>['required','integer','min:1','max:65535'],
            'rooms.*.children'=>['required','integer','min:0','max:65535'],
            'acceptTestOnly'=>['required','accepted'],
        ]);
        unset($input['acceptTestOnly']);
        $result=$this->registry->create($hotel,(int)$request->user()->id,$input);
        return $this->response($result,$result['idempotentReplay']?200:201);
    }

    public function reconcile(Request $request, Hotel $hotel, string $attempt): JsonResponse
    {
        $input=$request->validate(['recoverySessionId'=>['sometimes','nullable','string','regex:/^cs_[A-Za-z0-9]{1,110}$/D']]);
        return $this->response($this->registry->reconcile($hotel,$attempt,$input['recoverySessionId']??null));
    }
}

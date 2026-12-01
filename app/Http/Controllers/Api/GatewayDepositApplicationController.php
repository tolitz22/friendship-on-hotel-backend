<?php
declare(strict_types=1);
namespace App\Http\Controllers\Api;
use App\Models\Hotel;
use App\Services\Finance\GatewayDepositApplicationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
final class GatewayDepositApplicationController
{
    public function apply(Request $request, Hotel $hotel, string $booking, string $payment, GatewayDepositApplicationService $service): JsonResponse
    {
        return response()->json(['data'=>$service->apply($hotel,(int)$booking,(int)$payment,(int)$request->user()->id)])
            ->header('Cache-Control','private, no-store');
    }
}

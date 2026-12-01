<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\Reservations\OnlineBookingPaymentService;
use App\Models\Hotel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class OnlineBookingPaymentController
{
    public function __construct(private OnlineBookingPaymentService $payments) {}

    private function response(array $data): JsonResponse
    {
        return response()->json(['data' => $data])->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request, string $slug): JsonResponse
    {
        $data = $request->validate(['holdId' => ['required', 'uuid'], 'checkoutSecret' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/D']]);
        return $this->response($this->payments->create($slug, $data['holdId'], $data['checkoutSecret']));
    }

    public function status(Request $request, string $slug, string $hold): JsonResponse
    {
        $data = $request->validate(['checkoutSecret' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/D']]);
        return $this->response($this->payments->status($slug, $hold, $data['checkoutSecret']));
    }

    public function index(Hotel $hotel): JsonResponse
    {
        return $this->response(['hotelId' => (string) $hotel->id, 'payments' => $this->payments->index($hotel), 'mode' => 'test']);
    }

    public function reconcile(Hotel $hotel, string $hold): JsonResponse
    {
        return $this->response($this->payments->reconcile((int) $hotel->id, $hold));
    }
}

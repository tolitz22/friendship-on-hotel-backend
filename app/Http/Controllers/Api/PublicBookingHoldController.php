<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\Reservations\OnlineBookingHoldService;
use App\Models\Hotel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class PublicBookingHoldController
{
    public function __construct(private OnlineBookingHoldService $holds)
    {
    }

    private function response(array $data, int $status = 200): JsonResponse
    {
        return response()->json(['data' => $data], $status)->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request, string $slug): JsonResponse
    {
        abort_unless(config('booking.public_holds_enabled', false), 404);
        $data = $request->validate([
            'quoteToken' => ['required', 'string', 'max:65536'],
            'checkoutSecret' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/D'],
        ]);
        $result = $this->holds->create($slug, $data['quoteToken'], $data['checkoutSecret']);
        return $this->response($result, $result['idempotentReplay'] ? 200 : 201);
    }

    public function status(Request $request, string $slug, string $hold): JsonResponse
    {
        $data = $request->validate(['checkoutSecret' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/D']]);
        return $this->response($this->holds->access($slug, $hold, $data['checkoutSecret']));
    }

    public function release(Request $request, string $slug, string $hold): JsonResponse
    {
        $data = $request->validate(['checkoutSecret' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/D']]);
        return $this->response($this->holds->access($slug, $hold, $data['checkoutSecret'], true));
    }

    public function index(Hotel $hotel): JsonResponse
    {
        return $this->response(['hotelId' => (string) $hotel->id, 'holds' => $this->holds->list($hotel), 'limit' => 100]);
    }
}

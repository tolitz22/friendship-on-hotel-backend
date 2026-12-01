<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\Reservations\PublicReservationService;
use App\Models\Hotel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class PublicReservationController
{
    public function __construct(private PublicReservationService $service)
    {
    }

    private function response(array $data, int $status = 200): JsonResponse
    {
        return response()->json(['data' => $data], $status)->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request, string $slug): JsonResponse
    {
        abort_unless(config('booking.public_reservations_enabled', false), 404);
        $data = $request->validate([
            'holdId' => ['required', 'uuid'], 'checkoutSecret' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/D'],
            'guest' => ['required', 'array:firstName,lastName,email,phone'],
            'guest.firstName' => ['required', 'string', 'max:120', 'regex:/\S/u'],
            'guest.lastName' => ['required', 'string', 'max:120', 'regex:/\S/u'],
            'guest.email' => ['required', 'email', 'max:255'],
            'guest.phone' => ['required', 'string', 'max:40', 'regex:/\S/u'],
            'acceptTerms' => ['required', 'accepted'],
        ]);
        $result = $this->service->submit($slug, $data['holdId'], $data['checkoutSecret'], $data['guest']);
        return $this->response($result, $result['idempotentReplay'] ? 200 : ($result['status'] === 'confirmed' ? 201 : 202));
    }

    public function status(Request $request, string $slug, string $hold): JsonResponse
    {
        $data = $request->validate(['checkoutSecret' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/D']]);
        return $this->response($this->service->status($slug, $hold, $data['checkoutSecret']));
    }

    public function index(Hotel $hotel): JsonResponse
    {
        return $this->response(['hotelId' => (string) $hotel->id, 'requests' => $this->service->list($hotel), 'limit' => 100]);
    }

    public function confirm(Request $request, Hotel $hotel, string $hold): JsonResponse
    {
        return $this->response($this->service->decide($hotel, $hold, (int) $request->user()->id, true));
    }

    public function reject(Request $request, Hotel $hotel, string $hold): JsonResponse
    {
        return $this->response($this->service->decide($hotel, $hold, (int) $request->user()->id, false));
    }
}

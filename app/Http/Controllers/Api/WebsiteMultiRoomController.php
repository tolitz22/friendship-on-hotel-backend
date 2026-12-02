<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\Reservations\WebsiteMultiRoomService;
use App\Models\Hotel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class WebsiteMultiRoomController
{
    public function __construct(private WebsiteMultiRoomService $service) {}

    private function response(array $data, int $status = 200): JsonResponse
    {
        return response()->json(['data' => $data], $status)->header('Cache-Control','private, no-store');
    }

    public function quote(Request $request, string $slug): JsonResponse
    {
        $data = $request->validate([
            'checkIn' => ['required','date_format:Y-m-d'], 'checkOut' => ['required','date_format:Y-m-d','after:checkIn'],
            'rooms' => ['required','array','list','min:2','max:4'],
            'rooms.*' => ['required','array:roomTypeId,adults,children'],
            'rooms.*.roomTypeId' => ['required','integer','min:1'],
            'rooms.*.adults' => ['required','integer','min:1','max:65535'],
            'rooms.*.children' => ['required','integer','min:0','max:65535'],
            'paymentChoice' => ['required','in:hotel'],
            'websitePromoCode' => ['prohibited'],
        ]);
        return $this->response($this->service->quote($slug, $data));
    }

    private function secretRules(): array
    {
        return ['checkoutSecret' => ['required','string','regex:/^[a-f0-9]{64}$/D']];
    }

    public function hold(Request $request, string $slug): JsonResponse
    {
        $data = $request->validate([...$this->secretRules(), 'quoteToken' => ['required','string','max:100000']]);
        $result = $this->service->hold($slug, $data['quoteToken'], $data['checkoutSecret']);
        return $this->response($result, $result['idempotentReplay'] ? 200 : 201);
    }

    public function status(Request $request, string $slug, string $checkout): JsonResponse
    {
        return $this->response($this->service->access($slug, $checkout, $request->validate($this->secretRules())['checkoutSecret'], false));
    }

    public function release(Request $request, string $slug, string $checkout): JsonResponse
    {
        return $this->response($this->service->access($slug, $checkout, $request->validate($this->secretRules())['checkoutSecret'], true));
    }

    public function submit(Request $request, string $slug, string $checkout): JsonResponse
    {
        $name = ['required','string','max:120','regex:/\S/u'];
        $data = $request->validate([...$this->secretRules(), 'acceptTerms' => ['required','accepted'],
            'guest' => ['required','array:firstName,lastName,email,phone,occupants'],
            'guest.firstName' => $name, 'guest.lastName' => $name, 'guest.email' => ['required','email','max:255'],
            'guest.phone' => ['required','string','max:40','regex:/\S/u'],
            'guest.occupants' => ['required','array','list','min:1','max:3'],
            'guest.occupants.*' => ['required','array:firstName,lastName'],
            'guest.occupants.*.firstName' => $name, 'guest.occupants.*.lastName' => $name,
        ]);
        $result = $this->service->submit($slug, $checkout, $data['checkoutSecret'], $data['guest']);
        return $this->response($result, $result['idempotentReplay'] ? 200 : 202);
    }

    public function index(Hotel $hotel): JsonResponse
    {
        return $this->response(['hotelId' => (string) $hotel->id, 'enabled' => WebsiteMultiRoomService::enabled($hotel), 'checkouts' => $this->service->list($hotel)]);
    }

    public function confirm(Request $request, Hotel $hotel, string $checkout): JsonResponse
    {
        return $this->response($this->service->decide($hotel, (int) $request->user()->id, $checkout, true));
    }

    public function reject(Request $request, Hotel $hotel, string $checkout): JsonResponse
    {
        return $this->response($this->service->decide($hotel, (int) $request->user()->id, $checkout, false));
    }
}

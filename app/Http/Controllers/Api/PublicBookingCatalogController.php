<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Domain\Reservations\PublicBookingCatalogService;
use App\Services\HotelLogo;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class PublicBookingCatalogController
{
    public function __construct(private PublicBookingCatalogService $catalog)
    {
    }

    private function response(mixed $data): JsonResponse
    {
        return response()->json(['data' => $data])->header('Cache-Control', 'no-store');
    }

    public function profile(string $slug): JsonResponse { return $this->response($this->catalog->profile($this->catalog->resolve($slug))); }
    public function logo(string $slug): JsonResponse { return $this->response(HotelLogo::read($this->catalog->resolve($slug))); }
    public function rooms(string $slug): JsonResponse { return $this->response($this->catalog->rooms($this->catalog->resolve($slug))); }
    public function policies(string $slug): JsonResponse { return $this->response($this->catalog->policy($this->catalog->resolve($slug))); }
    public function photo(string $slug, string $type, string $photo): JsonResponse { return $this->response($this->catalog->photo($this->catalog->resolve($slug), (int) $type, $photo)); }

    public function availability(Request $request, string $slug): JsonResponse
    {
        $hotel = $this->catalog->resolve($slug);
        return $this->response($this->catalog->availability($hotel, $request->validate(PublicBookingCatalogService::rules())));
    }

    public function quote(Request $request, string $slug): JsonResponse
    {
        $hotel = $this->catalog->resolve($slug);
        return $this->response($this->catalog->quote($hotel, $request->validate(PublicBookingCatalogService::rules(true)), false));
    }
}
